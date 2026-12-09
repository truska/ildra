<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__).'/app_config.php';
require dirname(__DIR__) . '/db.php';
require dirname(__DIR__) . '/migration_rollout.php';

/** Strict delivery validation; original files remain outside the website. */
function readAccountCsv(string $path, bool $allowIncompleteNames = false): array
{
    $real = realpath($path);
    $private = realpath(dirname(__DIR__, 2) . '/private');
    if (!$real || !$private || !str_starts_with($real, $private . '/')) throw new RuntimeException('CSV must be inside the private directory.');
    $f = fopen($real, 'r');
    if (!$f) throw new RuntimeException('Cannot open CSV.');
    try {
        $prefix = fread($f, 3);
        if ($prefix !== "\xEF\xBB\xBF") rewind($f);
        $headers = fgetcsv($f, 0, ',', '"', '');
        $map = ['email address'=>'email', 'email'=>'email', 'first name'=>'first_name', 'first_name'=>'first_name', 'surname'=>'last_name', 'last_name'=>'last_name', 'membership year'=>'membership_year', 'membership_year'=>'membership_year'];
        $headers = array_map(static fn($v) => $map[strtolower(trim($v))] ?? '', $headers ?: []);
        $sorted = $headers; sort($sorted);
        if ($sorted !== ['email','first_name','last_name'] && $sorted !== ['email','first_name','last_name','membership_year']) throw new RuntimeException('Expected email, first name and surname, optionally Membership Year.');
        $rows = []; $seen = []; $line = 1;
        while (($values = fgetcsv($f, 0, ',', '"', '')) !== false) {
            ++$line;
            if ($values === [null]) continue;
            if (count($values) !== count($headers)) throw new RuntimeException("Invalid column count at row $line.");
            $r = array_combine($headers, array_map('trim', $values));
            $r['email'] = strtolower($r['email']);
            if (!filter_var($r['email'], FILTER_VALIDATE_EMAIL) || strlen($r['email']) > 255
                || (!$allowIncompleteNames && ($r['first_name'] === '' || $r['last_name'] === ''))
                || !preg_match('//u', implode('', $r))
                || mb_strlen($r['first_name']) > 120 || mb_strlen($r['last_name']) > 120) throw new RuntimeException("Invalid email/name at row $line.");
            if (isset($r['membership_year'])) {
                if ($r['membership_year'] !== '' && !preg_match('/^20[0-9]{2}$/D', $r['membership_year'])) throw new RuntimeException("Invalid membership year at row $line.");
                $r['membership_year'] = $r['membership_year'] === '' ? null : (int)$r['membership_year'];
            }
            if (isset($seen[$r['email']])) throw new RuntimeException("Duplicate normalised email at row $line.");
            $seen[$r['email']] = true; $r['row'] = $line; $rows[] = $r;
        }
        if (!$rows) throw new RuntimeException('CSV is empty.');
        return $rows;
    } finally { fclose($f); }
}

function previewAccountCsv(PDO $pdo, array $rows): array
{
    $plan = [];
    foreach ($rows as $r) {
        $s = $pdo->prepare('SELECT * FROM users WHERE LOWER(TRIM(email))=?'); $s->execute([$r['email']]); $users = $s->fetchAll();
        if (count($users) > 1) throw new RuntimeException('Ambiguous account at row '.$r['row']);
        $u = $users[0] ?? null;
        if ($u && (!empty($u['is_archived']) || $u['first_name'] !== $r['first_name'] || $u['last_name'] !== $r['last_name'])) throw new RuntimeException('Existing account needs review at row '.$r['row']);
        $s = $pdo->prepare('SELECT * FROM people WHERE LOWER(TRIM(email))=?' . ($u ? ' OR owner_user_id='.(int)$u['id'] : ''));
        $s->execute([$r['email']]); $people = $s->fetchAll();
        $person = null;
        if ($people) {
            if (!$u || count($people) !== 1) throw new RuntimeException('Person ownership needs review at row '.$r['row']);
            $person = $people[0];
            if ((int)$person['owner_user_id'] !== (int)$u['id'] || strtolower(trim((string)$person['email'])) !== $r['email']
                || $person['first_name'] !== $r['first_name'] || $person['last_name'] !== $r['last_name'] || !empty($person['is_archived'])) throw new RuntimeException('Person match needs review at row '.$r['row']);
        }
        $membership = null;
        if (!empty($r['membership_year']) && $person) {
            $s = $pdo->prepare('SELECT * FROM membership_purchases WHERE member_id=? AND membership_year=?');
            $s->execute([(int)$person['id'], $r['membership_year']]);
            $matches = $s->fetchAll();
            if (count($matches) > 1) throw new RuntimeException('Ambiguous membership at row '.$r['row']);
            $membership = $matches[0] ?? null;
            if ($membership && ((int)$membership['membership_type_id'] !== 0 || (float)$membership['amount'] !== 0.0
                || $membership['status'] !== 'active' || (int)$membership['purchased_by_user_id'] !== (int)$u['id'])) {
                throw new RuntimeException('Existing membership needs review at row '.$r['row']);
            }
        }
        $plan[] = ['source'=>$r,'user'=>$u,'person'=>$person,'membership'=>$membership];
    }
    return $plan;
}

/** Transaction-only writer, shared with temporary-table regression tests. */
function applyAccountCsvPlan(PDO $pdo, array $plan): array
{
    if (!$pdo->inTransaction()) throw new RuntimeException('Account import requires a transaction.');
    $role = $pdo->query("SELECT id FROM roles WHERE name='user'")->fetchColumn();
    if (!$role) throw new RuntimeException('Ordinary User role missing.');
    $result = [];
        foreach ($plan as $p) {
            $r = $p['source']; $uid = (int)($p['user']['id'] ?? 0); $pid = (int)($p['person']['id'] ?? 0);
            if (!$uid) {
                $s = $pdo->prepare('INSERT INTO users (email,first_name,last_name,password_hash,role_id,general_email_opt_in,ride_notice_opt_in,renewal_reminder_opt_in) VALUES (?,?,?,?,?,1,1,1)');
                $s->execute([$r['email'],$r['first_name'],$r['last_name'],password_hash(bin2hex(random_bytes(48)),PASSWORD_DEFAULT),$role]); $uid = (int)$pdo->lastInsertId();
            }
            if (!$pid) {
                $s = $pdo->prepare('INSERT INTO people (owner_user_id,email,first_name,last_name,general_email_opt_in,ride_notice_opt_in,renewal_reminder_opt_in) VALUES (?,?,?,?,1,1,1)');
                $s->execute([$uid,$r['email'],$r['first_name'],$r['last_name']]); $pid = (int)$pdo->lastInsertId();
            }
            $membershipId = (int)($p['membership']['id'] ?? 0);
            if (!empty($r['membership_year']) && !$membershipId) {
                // 0 explicitly means unknown legacy category; never allocate a number here.
                // Category-specific privileges are not guessed from a year-only source.
                $s = $pdo->prepare("INSERT INTO membership_purchases (purchased_by_user_id,member_id,membership_type_id,membership_year,amount,status,allows_ride_entries_snapshot,allows_competitive_rides_snapshot,has_voting_rights_snapshot,purchased_at) VALUES (?,?,0,?,0,'active',0,0,0,?)");
                $s->execute([$uid,$pid,$r['membership_year'],null]);
                $membershipId = (int)$pdo->lastInsertId();
            }
            if ($p['user']) {
                $s = $pdo->prepare('SELECT * FROM users WHERE id=?'); $s->execute([$uid]);
                if ($s->fetch() !== $p['user']) throw new RuntimeException('Existing user changed; rolling back.');
            }
            if ($p['person']) {
                $s = $pdo->prepare('SELECT * FROM people WHERE id=?'); $s->execute([$pid]);
                if ($s->fetch() !== $p['person']) throw new RuntimeException('Existing person changed; rolling back.');
            }
            $result[] = ['membership_id'=>$membershipId ?: null,'created_membership'=>!empty($r['membership_year']) && !$p['membership'],'source'=>$r,'user_id'=>$uid,'person_id'=>$pid,'created_user'=>!$p['user'],'created_person'=>!$p['person']];
        }
    return $result;
}

function runAccountCsv(array $argv): void
{
    $path = $argv[1] ?? '';
    $flags = array_slice($argv, 2);
    $apply = in_array('--apply', $flags, true);
    $allowIncompleteNames = in_array('--allow-incomplete-names', $flags, true);
    if (!$path || array_diff($flags, ['--apply','--allow-incomplete-names'])) throw new RuntimeException('Usage: php scripts/import_user_people.php /private/file.csv [--allow-incomplete-names] [--apply]');
    $sourceHash = hash_file('sha256', $path);
    $rows = readAccountCsv($path, $allowIncompleteNames);
    if ($sourceHash !== hash_file('sha256', $path)) throw new RuntimeException('Source changed while reading.');
    $alerts = []; $pdo = createPdo(loadAppConfig(), $alerts);
    if (!$pdo) throw new RuntimeException('Database unavailable.');
    $workspace = migrationAuthorizeImport($pdo);
    $plan = previewAccountCsv($pdo, $rows);
    foreach ($plan as $p) echo json_encode(['row'=>$p['source']['row'],'email'=>$p['source']['email'],'user'=>$p['user'] ? 'preserve' : 'create ordinary User','person'=>$p['person'] ? 'preserve' : 'create','membership_year'=>$p['source']['membership_year'] ?? null,'membership'=>empty($p['source']['membership_year']) ? 'none' : ($p['membership'] ? 'preserve unknown-category entitlement' : 'create unknown-category entitlement; no number'),'incomplete_name'=>$p['source']['first_name'] === '' || $p['source']['last_name'] === ''], JSON_THROW_ON_ERROR)."\n";
    if (!$apply) return;
    if ((int)$pdo->query("SELECT GET_LOCK('ildra-import-reset',0)")->fetchColumn() !== 1) throw new RuntimeException('Another import/reset is running.');
    $backup = null; $file = null;
    try {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'); $pdo->beginTransaction();
        $tables = $pdo->query('SHOW TABLE STATUS')->fetchAll();
        foreach ($tables as $t) {
            if ($t['Engine'] !== 'InnoDB') throw new RuntimeException('Backup requires InnoDB tables.');
            $name = str_replace('`','``',$t['Name']);
            $s = $pdo->query("SELECT * FROM `$name` FOR UPDATE"); while ($s->fetch()) {}
        }
        if ($sourceHash !== hash_file('sha256', $path)) throw new RuntimeException('Source changed since preview.');
        if (previewAccountCsv($pdo, $rows) !== $plan) throw new RuntimeException('Data changed after preview. Rerun.');
        $dir = dirname(__DIR__, 2).'/private/import-workspace-backups';
        $backup = $dir.'/accounts-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(8)).'.jsonl';
        $file = fopen($backup, 'x');
        if (!$file || !chmod($backup,0600)) throw new RuntimeException('Cannot create private backup.');
        $write = static function(array $r) use ($file): void {
            $line = json_encode($r,JSON_THROW_ON_ERROR)."\n";
            if (fwrite($file,$line) !== strlen($line)) throw new RuntimeException('Backup write failed.');
        };
        $write(['format'=>'ildra-account-import-v1','source_sha256'=>hash_file('sha256',$path),'created_at'=>date(DATE_ATOM)]);
        foreach ($tables as $t) {
            $name = str_replace('`','``',$t['Name']);
            $write(['table'=>$t['Name'],'schema'=>$pdo->query("SHOW CREATE TABLE `$name`")->fetch(PDO::FETCH_NUM)[1]]);
            foreach ($pdo->query("SELECT * FROM `$name`") as $r) $write(['table'=>$t['Name'],'row'=>$r]);
        }
        $write(['backup_complete'=>true]);
        if (!fflush($file) || !fsync($file)) throw new RuntimeException('Backup flush failed.');
        fclose($file); $file = null;
        // Verify every other table, including settings, finance and content, remains unchanged.
        require_once __DIR__ . '/launch_cleanup.php';
        $preservedTables = array_values(array_diff(array_column($tables, 'Name'), ['users','people','membership_purchases']));
        $preservedHashes = launchCleanupHashes($pdo, $preservedTables);
        $result = applyAccountCsvPlan($pdo, $plan);
        if (launchCleanupHashes($pdo, $preservedTables) !== $preservedHashes) throw new RuntimeException('Unrelated data changed; rolling back.');
        if ($sourceHash !== hash_file('sha256', $path)) throw new RuntimeException('Source changed during import.');
        // A private receipt anchors source rows to immutable target IDs for later reconciliation.
        $receipt = $backup.'.receipt.json';
        $f = fopen($receipt,'x');
        if (!$f || !chmod($receipt,0600)) throw new RuntimeException('Cannot create private receipt.');
        $json = json_encode(['source_sha256'=>hash_file('sha256',$path),'backup'=>basename($backup),'records'=>$result],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR);
        try { if (fwrite($f,$json) !== strlen($json) || !fflush($f) || !fsync($f)) throw new RuntimeException('Receipt write failed.'); } finally { fclose($f); }
        $pdo->commit();
        echo 'Committed: '.count(array_filter($result,static fn($r)=>$r['created_user'])).' new users, '.count(array_filter($result,static fn($r)=>$r['created_person']))." new people, ".count(array_filter($result,static fn($r)=>$r['created_membership']))." imported memberships (no numbers). Backup: $backup\n";
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if (is_resource($file)) fclose($file);
        if (isset($receipt) && is_file($receipt)) unlink($receipt);
        throw $e;
    } finally { $pdo->query("SELECT RELEASE_LOCK('ildra-import-reset')"); }
}
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try { runAccountCsv($argv); } catch (Throwable $e) { fwrite(STDERR,$e->getMessage()."\n"); exit(1); }
}
