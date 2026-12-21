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

// Front-end saves only: a shared address has one notification choice.
function accountSyncNotificationPreferences(PDO $pdo, int $userId, ?int $personId, bool $enabled): void
{
    $q = $pdo->prepare('SELECT email FROM users WHERE id=? AND is_archived=0');
    $q->execute([$userId]);
    $email = strtolower(trim((string)$q->fetchColumn()));
    if ($email === '') return;
    if ($personId !== null) {
        $q = $pdo->prepare('SELECT id FROM people WHERE id=? AND owner_user_id=? AND is_archived=0 AND LOWER(TRIM(email))=?');
        $q->execute([$personId, $userId, $email]);
        if (!$q->fetchColumn()) return;
    }
    $choice = (int)$enabled;
    $q = $pdo->prepare('UPDATE users SET general_email_opt_in=?,ride_notice_opt_in=?,renewal_reminder_opt_in=?,updated_at=CURRENT_TIMESTAMP WHERE id=? AND is_archived=0');
    $q->execute([$choice, $choice, $choice, $userId]);
    $q = $pdo->prepare('UPDATE people SET general_email_opt_in=?,ride_notice_opt_in=?,renewal_reminder_opt_in=?,updated_at=CURRENT_TIMESTAMP WHERE owner_user_id=? AND is_archived=0 AND LOWER(TRIM(email))=?');
    $q->execute([$choice, $choice, $choice, $userId, $email]);
}

function accountSaveNotificationDetails(PDO $pdo, int $userId, array $data, array &$alerts, ?int $personId = null)
{
    // Both writers can prepare schema; do that before opening the transaction.
    ensureMembershipTables($pdo);
    ensureEmailCampaignTables($pdo);
    $pdo->beginTransaction();
    try {
        $result = $personId === null
            ? updateOwnUserDetails($pdo, $userId, $data, $alerts, true)
            : savePersonForUser($pdo, $userId, $data, $alerts, $personId > 0 ? $personId : null, true);
        if (!$result || array_filter($alerts, static fn(array $a): bool => empty($a['non_blocking']))) {
            $pdo->rollBack();
            return null;
        }
        accountSyncNotificationPreferences($pdo, $userId, $personId === null ? null : (int)$result, !empty($data['ride_notice_opt_in']));
        $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $alerts[] = ['type'=>'danger', 'message'=>'Your details and notification preferences could not be saved. Please try again.'];
        return null;
    }
}
