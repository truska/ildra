<?php
declare(strict_types=1);

function logbookRequestsAllowed(array $actor): bool
{
    return (int)($actor['id']??0)>0 && in_array(strtolower((string)($actor['role']??'')),['developer','superadmin','admin','manager'],true);
}

function ensureLogbookRequestTables(PDO $pdo): void
{
    if ($pdo->inTransaction()) throw new RuntimeException('Prepare logbook requests before starting a transaction.');
    foreach (explode(';',(string)file_get_contents(__DIR__.'/migrations/2026-12-19-logbook-requests.sql')) as $sql) {
        if (trim($sql)!=='') $pdo->exec($sql);
    }
    foreach (['horse_logbook_requests','horse_logbook_request_items','horse_logbook_purchases','horses','users','horse_qualifications'] as $table) {
        $schema=$pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
        if (!preg_match('/ENGINE=InnoDB\b/i',$schema)) throw new RuntimeException('Logbook requests require transactional tables.');
    }
}

/** A dated purchase is distinct from an imported annual entitlement without a purchase date. */
function pendingLogbookRequests(PDO $pdo, ?int $purchaseId=null, bool $lock=false): array
{
    $sql="SELECT p.id AS purchase_id,p.horse_id,p.valid_year,p.purchase_kind,p.purchased_at,
        h.name AS horse_name,h.logbook_number,h.owner_user_id,h.owner_name AS recorded_owner_name,
        q.name AS qualification,h.year_of_birth,h.dob,h.sex,h.height_cm,h.colour,h.passport_number,
        u.first_name AS owner_first_name,u.last_name AS owner_last_name,u.email AS owner_email
        FROM horse_logbook_purchases p
        JOIN horses h ON h.id=p.horse_id AND h.id<>1 AND h.is_archived=0
        LEFT JOIN users u ON u.id=h.owner_user_id
        LEFT JOIN horse_qualifications q ON q.id=h.qualification_id
        WHERE p.purchased_at IS NOT NULL AND p.status IN ('active','pending','expired')
        AND NOT EXISTS (SELECT 1 FROM horse_logbook_request_items ri WHERE ri.purchase_id=p.id)";
    if ($purchaseId!==null) $sql.=' AND p.id=?';
    $sql.=' ORDER BY p.valid_year,p.id';
    if ($lock) $sql.=' FOR UPDATE';
    $q=$pdo->prepare($sql);$q->execute($purchaseId===null?[]:[$purchaseId]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}

function logbookRequestFingerprint(array $row): string
{
    return hash('sha256',json_encode($row,JSON_THROW_ON_ERROR));
}

/** Schema preparation and authentication/CSRF checks precede this atomic action. */
function createLogbookRequest(PDO $pdo,array $actor,array $ids,string $key,array $expected): int
{
    if (!logbookRequestsAllowed($actor)) throw new RuntimeException('You do not have permission to request logbooks.');
    if (!preg_match('/^[a-f0-9]{48}$/D',$key)) throw new RuntimeException('This preview has expired. Refresh the page.');
    $ids=array_values(array_unique(array_map('intval',$ids)));sort($ids,SORT_NUMERIC);
    if (!$ids || $ids[0]<=0) throw new RuntimeException('Select at least one logbook.');
    if ($pdo->inTransaction()) throw new RuntimeException('A request transaction is already active.');
    try {
        $pdo->beginTransaction();
        $existing=$pdo->prepare('SELECT id,requested_by_user_id FROM horse_logbook_requests WHERE request_key=?');
        $existing->execute([$key]);$old=$existing->fetch(PDO::FETCH_ASSOC);
        if ($old) {
            if ((int)$old['requested_by_user_id']!==(int)$actor['id']) throw new RuntimeException('This preview belongs to another user.');
            $pdo->commit();return (int)$old['id'];
        }
        $rows=[];
        foreach ($ids as $id) {
            $row=pendingLogbookRequests($pdo,$id,true)[0]??null;
            if (!$row || !isset($expected[$id]) || !hash_equals($expected[$id],logbookRequestFingerprint($row))) {
                throw new RuntimeException('The selected logbooks have changed or were already requested. Refresh and review the remaining list.');
            }
            $rows[]=$row;
        }
        $name=trim((string)($actor['first_name']??'').' '.(string)($actor['last_name']??''));
        $q=$pdo->prepare('INSERT INTO horse_logbook_requests(request_key,requested_by_user_id,requested_by_name) VALUES(?,?,?)');
        $q->execute([$key,(int)$actor['id'],$name!==''?mb_substr($name,0,255):'User #'.(int)$actor['id']]);
        $batchId=(int)$pdo->lastInsertId();
        $insert=$pdo->prepare('INSERT INTO horse_logbook_request_items(request_id,purchase_id,horse_id,owner_user_id,snapshot_json) VALUES(?,?,?,?,?)');
        foreach ($rows as $row) $insert->execute([$batchId,$row['purchase_id'],$row['horse_id'],$row['owner_user_id']?:null,json_encode($row,JSON_THROW_ON_ERROR)]);
        $pdo->commit();return $batchId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // A competing click may have committed this exact preview while we waited.
        $q=$pdo->prepare('SELECT id FROM horse_logbook_requests WHERE request_key=? AND requested_by_user_id=?');
        $q->execute([$key,(int)$actor['id']]);$id=$q->fetchColumn();
        if ($id!==false) return (int)$id;
        if ($e instanceof PDOException && ($e->errorInfo[1]??0)===1062) {
            throw new RuntimeException('One of these logbooks was already requested. Refresh and review the remaining list.');
        }
        throw $e;
    }
}

function fetchLogbookRequest(PDO $pdo,int $id): ?array
{
    $q=$pdo->prepare('SELECT * FROM horse_logbook_requests WHERE id=?');$q->execute([$id]);
    $batch=$q->fetch(PDO::FETCH_ASSOC);if (!$batch) return null;
    $q=$pdo->prepare('SELECT snapshot_json FROM horse_logbook_request_items WHERE request_id=? ORDER BY id');$q->execute([$id]);
    $batch['items']=array_map(static fn($json)=>json_decode($json,true,512,JSON_THROW_ON_ERROR),$q->fetchAll(PDO::FETCH_COLUMN));
    return $batch;
}
