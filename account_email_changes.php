<?php
declare(strict_types=1);

// Follow-up changes always use server-held addresses and candidate IDs.
function accountEmailChangePrompt(PDO $pdo, int $userId, string $old, string $new, string $direction): array
{
    $old = strtolower(trim($old));
    $new = strtolower(trim($new));
    $rows = [];
    if ($direction === 'people') {
        $q = $pdo->prepare('SELECT id,first_name,last_name FROM people WHERE owner_user_id=? AND is_archived=0 AND LOWER(TRIM(email))=? ORDER BY first_name,last_name,id');
        $q->execute([$userId, $old]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    } else {
        $q = $pdo->prepare('SELECT id,first_name,last_name FROM users WHERE id=? AND is_archived=0 AND is_protected=0 AND LOWER(TRIM(email))=?');
        $q->execute([$userId, $old]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
    }
    return ['user_id'=>$userId, 'old'=>$old, 'new'=>$new, 'direction'=>$direction, 'rows'=>$rows, 'token'=>bin2hex(random_bytes(24)), 'expires'=>time()+900];
}

function accountEmailChangeApply(PDO $pdo, int $userId, array $pending, array $data): int
{
    if (($pending['user_id'] ?? 0) !== $userId || ($pending['expires'] ?? 0) < time()
        || !hash_equals((string)($pending['token'] ?? ''), (string)($data['email_change_token'] ?? ''))) {
        throw new RuntimeException('This email update offer has expired. Please review your account details.');
    }
    $ids = array_map('intval', array_column($pending['rows'], 'id'));
    $selected = ($data['email_change_choice'] ?? '') === 'all' ? $ids : array_map('intval', (array)($data['email_change_ids'] ?? []));
    if (array_diff($selected, $ids)) throw new RuntimeException('Please select only the listed records.');
    $selected = array_values(array_unique($selected));
    if (!$selected) throw new RuntimeException('Select at least one record to update, or choose Leave unchanged.');
    $ownTransaction = !$pdo->inTransaction();
    if ($ownTransaction) $pdo->beginTransaction();
    try {
        if ($pending['direction'] === 'people') {
            $q = $pdo->prepare('UPDATE people SET email=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND owner_user_id=? AND is_archived=0 AND LOWER(TRIM(email))=?');
            $count = 0;
            foreach ($selected as $id) {
                $q->execute([$pending['new'], $id, $userId, $pending['old']]);
                $count += $q->rowCount();
            }
        } else {
            $q = $pdo->prepare('SELECT password_hash FROM users WHERE id=? AND is_archived=0 AND is_protected=0 AND LOWER(TRIM(email))=? FOR UPDATE');
            $q->execute([$userId, $pending['old']]);
            $hash = $q->fetchColumn();
            if (!$hash || !password_verify((string)($data['current_password'] ?? ''), $hash)) {
                throw new RuntimeException('Enter your current login password. The login must still use the old email address.');
            }
            $q = $pdo->prepare('SELECT id FROM users WHERE LOWER(TRIM(email))=? AND id<>?');
            $q->execute([$pending['new'], $userId]);
            if ($q->fetchColumn()) throw new RuntimeException('That login email address is already in use.');
            $q = $pdo->prepare('UPDATE users SET email=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND is_archived=0 AND is_protected=0 AND LOWER(TRIM(email))=?');
            $q->execute([$pending['new'], $userId, $pending['old']]);
            $count = $q->rowCount();
        }
        if ($count !== count($selected)) throw new RuntimeException('A listed record has changed. No additional emails were updated; please review your People and login details.');
        if ($ownTransaction) $pdo->commit();
        return $count;
    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
        if ($e instanceof PDOException) throw new RuntimeException('The additional email updates could not be saved. Please review the addresses and try again.');
        throw $e;
    }
}
