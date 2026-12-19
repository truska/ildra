<?php
declare(strict_types=1);

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/user_protection.php';
require_once __DIR__ . '/auth_throttle.php';
require_once __DIR__ . '/auth_sessions.php';
require_once __DIR__ . '/auth_app_security.php';
require_once __DIR__ . '/onboarding_recovery.php';

/** Exact approved authorities and fixed email-link origins. Remove staging here when retired. */
function authEmailOrigins(): array
{
    return [
        'ildra.witecanvas.com' => 'https://ildra.witecanvas.com',
        'enduranceridingireland.com' => 'https://enduranceridingireland.com',
        'dev-ildra.witecanvas.com' => 'https://dev-ildra.witecanvas.com:28086',
        'dev-ildra.witecanvas.com:28085' => 'https://dev-ildra.witecanvas.com:28086',
        'dev-ildra.witecanvas.com:28086' => 'https://dev-ildra.witecanvas.com:28086',
    ];
}

function authEmailOrigin(array $server): ?string
{
    // Host is a lookup key only: never interpolate it, trim malformed input, or trust forwarded hosts.
    $host=$server['HTTP_HOST'] ?? null;
    if (!is_string($host)) return null;
    return authEmailOrigins()[strtolower($host)] ?? null;
}

function ensureUserArchiveColumn(PDO $pdo): void
{
    static $checked = false;
    if ($checked) return;
    if (!$pdo->query("SHOW COLUMNS FROM users LIKE 'is_archived'")->fetch()) {
        $pdo->exec('ALTER TABLE users ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0');
    }
    $checked = true;
}

/** Preserve linked records; remove only accounts with no retained history. */
function deleteOrArchiveUser(PDO $pdo, int $userId, array $actor): string
{
    if (!roleIsSuperadminOrDeveloper((string)($actor['role'] ?? ''))) {
        throw new RuntimeException('Only SuperAdmins and Developers can delete or archive users.');
    }
    if ($userId <= 0 || $userId === (int)($actor['id'] ?? 0)) {
        throw new RuntimeException('You cannot delete your own account or an invalid user.');
    }
    ensureUserArchiveColumn($pdo);
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT u.id, u.is_protected, r.name AS role FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=:id FOR UPDATE');
        $stmt->execute([':id'=>$userId]);
        $target = $stmt->fetch();
        if (!$target) throw new RuntimeException('User not found.');
        if (!empty($target['is_protected'])) throw new RuntimeException('This protected account cannot be deleted or archived.');
        if (strtolower((string)$target['role']) !== 'user') {
            throw new RuntimeException('Only standard user accounts can be deleted or archived here.');
        }
        // Inspect every installed table, including optional payment/membership modules.
        $columns = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA=DATABASE() AND (COLUMN_NAME IN ('user_id','owner_user_id','purchased_by_user_id')
                OR COLUMN_NAME LIKE '%\_user_id')
            UNION SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.KEY_COLUMN_USAGE
            WHERE TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_SCHEMA=DATABASE() AND REFERENCED_TABLE_NAME='users'")->fetchAll();
        $temporary = ['auth_remember_tokens','auth_magic_tokens','auth_password_resets','baskets'];
        $linked = false;
        foreach ($columns as $column) {
            if (in_array($column['TABLE_NAME'], $temporary, true)) continue;
            $table = str_replace('`', '``', $column['TABLE_NAME']);
            $field = str_replace('`', '``', $column['COLUMN_NAME']);
            $check = $pdo->prepare("SELECT 1 FROM `$table` WHERE `$field`=:id LIMIT 1 FOR UPDATE");
            $check->execute([':id'=>$userId]);
            if ($check->fetchColumn() !== false) $linked = true;
        }
        foreach ($columns as $column) {
            if (!in_array($column['TABLE_NAME'], $temporary, true)) continue;
            $table = str_replace('`', '``', $column['TABLE_NAME']);
            $field = str_replace('`', '``', $column['COLUMN_NAME']);
            $pdo->prepare("DELETE FROM `$table` WHERE `$field`=:id")->execute([':id'=>$userId]);
        }
        if ($linked) {
            $pdo->prepare('UPDATE users SET is_archived=1, general_email_opt_in=0, ride_notice_opt_in=0, renewal_reminder_opt_in=0, updated_at=NOW() WHERE id=:id')->execute([':id'=>$userId]);
            authStopArchivedUserOnboarding($pdo,$userId);
        } else {
            $pdo->prepare('DELETE FROM users WHERE id=:id')->execute([':id'=>$userId]);
        }
        $pdo->commit();
        adminAuditLog($pdo, $linked ? 'users.archive' : 'users.delete', $actor, 'user', $userId);
        return $linked ? 'archived' : 'deleted';
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Preserve onboarding history while ensuring manual archives cannot be reminded/reopened by an old link. */
function authStopArchivedUserOnboarding(PDO $pdo, int $uid): void
{
    $updates=[
        "UPDATE migration_enrolments SET current_step='declined',password_setup_required=0 WHERE user_id=? AND completed_at IS NULL",
        "UPDATE migration_invitations SET revoked_at=COALESCE(revoked_at,NOW()),delivery_status=IF(used_at IS NULL,'cancelled',delivery_status) WHERE user_id=?"
    ];
    foreach($updates as $sql){
        try{$pdo->prepare($sql)->execute([$uid]);}
        catch(PDOException $e){if(!in_array((string)$e->getCode(),['42S02','42P01'],true)&&!str_contains($e->getMessage(),'no such table: migration_'))throw $e;}
    }
}

function ensureAuthTables(PDO $pdo): void
{
    // Persistent login ("remember me") tokens.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS auth_remember_tokens (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            selector VARCHAR(64) NOT NULL,
            token_hash CHAR(64) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_used_at DATETIME NULL,
            expires_at DATETIME NOT NULL,
            user_agent VARCHAR(255) NULL,
            ip_address VARCHAR(64) NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_selector (selector),
            KEY idx_user (user_id),
            KEY idx_expires (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");

    // One-time login links ("magic link") tokens.
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS auth_magic_tokens (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            selector VARCHAR(64) NOT NULL,
            token_hash CHAR(64) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            used_at DATETIME NULL,
            expires_at DATETIME NOT NULL,
            ip_address VARCHAR(64) NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_selector (selector),
            KEY idx_user (user_id),
            KEY idx_expires (expires_at),
            KEY idx_used (used_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function tidyAuthTokens(?PDO $pdo): void
{
    if (!$pdo) {
        return;
    }
    try {
        ensureAuthTables($pdo);
        $now = auth_now_string();
        $magicStmt = $pdo->prepare("DELETE FROM auth_magic_tokens WHERE expires_at < :now OR used_at IS NOT NULL");
        $magicStmt->execute([':now' => $now]);
        $rememberStmt = $pdo->prepare("DELETE FROM auth_remember_tokens WHERE expires_at < :now");
        $rememberStmt->execute([':now' => $now]);
    } catch (PDOException $e) {
        // ignore
    }
}

function auth_base_path(): string
{
    $basePath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/');
    if ($basePath === '/') {
        $basePath = '';
    }
    if (substr($basePath, -6) === '/admin') {
        $basePath = rtrim(substr($basePath, 0, -6), '/');
    }
    return $basePath === '' ? '/' : $basePath . '/';
}

function auth_cookie_secure(): bool
{
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        return true;
    }
    return (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
}

function auth_now_ts(): int
{
    return time();
}

function auth_now_string(): string
{
    return date('Y-m-d H:i:s', auth_now_ts());
}

function auth_future_string(int $ttlSeconds): string
{
    return date('Y-m-d H:i:s', auth_now_ts() + $ttlSeconds);
}

function auth_is_expired(?string $dateTime, ?int $nowTs = null): bool
{
    $raw = trim((string)$dateTime);
    if ($raw === '') {
        return true;
    }
    $expiresTs = strtotime($raw);
    if ($expiresTs === false) {
        return true;
    }
    return $expiresTs < ($nowTs ?? auth_now_ts());
}

function ensurePasswordResetTable(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS auth_password_resets (
            id INT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id INT UNSIGNED NOT NULL,
            selector VARCHAR(64) NOT NULL,
            token_hash CHAR(64) NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            used_at DATETIME NULL,
            expires_at DATETIME NOT NULL,
            user_agent VARCHAR(255) NULL,
            ip_address VARCHAR(64) NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_selector (selector),
            KEY idx_user (user_id),
            KEY idx_expires (expires_at),
            KEY idx_used (used_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
    ");
}

function base64url_encode(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function base64url_decode(string $data): string
{
    $data = strtr($data, '-_', '+/');
    $pad = strlen($data) % 4;
    if ($pad) {
        $data .= str_repeat('=', 4 - $pad);
    }
    $decoded = base64_decode($data, true);
    return $decoded === false ? '' : $decoded;
}

function set_remember_me_cookie(string $value, int $ttlSeconds): void
{
    $path = auth_base_path();
    $secure = auth_cookie_secure();
    $ttlSeconds = max(0, $ttlSeconds);
    setcookie('ildra_remember', $value, [
        'expires' => $ttlSeconds > 0 ? time() + $ttlSeconds : 0,
        'path' => $path,
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function clear_remember_me_cookie(): void
{
    $path = auth_base_path();
    $secure = auth_cookie_secure();
    setcookie('ildra_remember', '', [
        'expires' => time() - 3600,
        'path' => $path,
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function issueRememberMeToken(PDO $pdo, int $userId, int $ttlSeconds, string $verifiedHash): void
{
    ensureAuthTables($pdo);
    $ttlSeconds=max(3600,min(31536000,$ttlSeconds));
    $selector=base64url_encode(random_bytes(9));$validator=base64url_encode(random_bytes(24));
    $pdo->beginTransaction();
    try {
        $stmt=$pdo->prepare('SELECT password_hash FROM users WHERE id=? AND is_archived=0 FOR UPDATE');
        $stmt->execute([$userId]);$hash=$stmt->fetchColumn();
        if ($hash===false || !hash_equals($verifiedHash,(string)$hash)) throw new RuntimeException('Credential changed during login.');
        $stmt=$pdo->prepare('INSERT INTO auth_remember_tokens(user_id,selector,token_hash,expires_at,user_agent,ip_address) VALUES(?,?,?,?,?,?)');
        $stmt->execute([$userId,$selector,hash('sha256',$validator),auth_future_string($ttlSeconds),substr((string)($_SERVER['HTTP_USER_AGENT']??''),0,255),substr((string)($_SERVER['REMOTE_ADDR']??''),0,64)]);
        $pdo->commit();
    } catch (Throwable $e) { if($pdo->inTransaction())$pdo->rollBack();throw $e; }
    set_remember_me_cookie($selector.':'.$validator,$ttlSeconds);
}

function rotateRememberMeToken(PDO $pdo, int $tokenId, string $selector, int $ttlSeconds): void
{
    // Clamp to sensible range: 1 hour to 1 year.
    $ttlSeconds = max(3600, min(31536000, $ttlSeconds));

    $newValidator = base64url_encode(random_bytes(24));
    $newHash = hash('sha256', $newValidator);
    $expiresAt = auth_future_string($ttlSeconds);
    $now = auth_now_string();

    $stmt = $pdo->prepare("
        UPDATE auth_remember_tokens
        SET token_hash = :hash, expires_at = :exp, last_used_at = :last_used_at
        WHERE id = :id
    ");
    $stmt->execute([
        ':hash' => $newHash,
        ':exp' => $expiresAt,
        ':last_used_at' => $now,
        ':id' => $tokenId,
    ]);

    set_remember_me_cookie($selector . ':' . $newValidator, $ttlSeconds);
}

function attemptRememberMeLogin(PDO $pdo, array $siteSettings, array &$alerts): ?array
{
    $cookie=(string)($_COOKIE['ildra_remember']??'');
    if ($cookie==='' || strpos($cookie,':')===false) return null;
    [$selector,$validator]=explode(':',$cookie,2);
    $selector=trim($selector);$validator=trim($validator);
    if ($selector==='' || $validator==='') { clear_remember_me_cookie();return null; }
    ensureAuthTables($pdo);tidyAuthTokens($pdo);
    try {
        $pdo->beginTransaction();
        // Lock token and credential together so password replacement cannot be bypassed by restoration.
        $stmt=$pdo->prepare('SELECT t.id,t.user_id,t.token_hash,t.expires_at,u.password_hash AS credential_hash FROM auth_remember_tokens t JOIN users u ON u.id=t.user_id AND u.is_archived=0 WHERE t.selector=? LIMIT 1 FOR UPDATE');
        $stmt->execute([$selector]);$row=$stmt->fetch();
        if (!$row || auth_is_expired((string)$row['expires_at']) || !hash_equals((string)$row['token_hash'],hash('sha256',$validator))) {
            $pdo->prepare('DELETE FROM auth_remember_tokens WHERE selector=?')->execute([$selector]);
            $pdo->commit();clear_remember_me_cookie();return null;
        }
        $stmt=$pdo->prepare('SELECT u.id,u.email,r.name AS role,r.level AS level,u.first_name,u.last_name,u.last_login_at FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND u.is_archived=0');
        $stmt->execute([(int)$row['user_id']]);$user=$stmt->fetch();
        if (!$user) { $pdo->rollBack();clear_remember_me_cookie();return null; }
        rotateRememberMeToken($pdo,(int)$row['id'],$selector,(int)($siteSettings['remember_me_ttl_seconds']??2592000));
        $pdo->commit();
        session_regenerate_id(true);
        authBindCredentialSession((int)$user['id'],(string)$row['credential_hash']);
        $user['level']=(int)$user['level'];$_SESSION['user']=$user;$_SESSION['legacy_balance_login_check']=true;
        return $user;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $alerts[]=['type'=>'danger','message'=>'Could not validate remembered login.'];
        clear_remember_me_cookie();return null;
    }
}

function createPasswordResetToken(PDO $pdo, int $userId, int $ttlSeconds = 3600): string
{
    ensurePasswordResetTable($pdo);
    $ttlSeconds = max(900, min(86400, $ttlSeconds)); // 15 minutes to 24 hours
    $selector = base64url_encode(random_bytes(9));
    $validator = base64url_encode(random_bytes(24));
    $tokenHash = hash('sha256', $validator);
    $expiresAt = auth_future_string($ttlSeconds);
    $ua = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
    $now = auth_now_string();

    // Invalidate prior reset tokens for this user.
    $del = $pdo->prepare("DELETE FROM auth_password_resets WHERE user_id = :uid OR expires_at < :now OR used_at IS NOT NULL");
    $del->execute([':uid' => $userId, ':now' => $now]);

    $stmt = $pdo->prepare("
        INSERT INTO auth_password_resets (user_id, selector, token_hash, expires_at, user_agent, ip_address)
        VALUES (:uid, :sel, :hash, :exp, :ua, :ip)
    ");
    $stmt->execute([
        ':uid' => $userId,
        ':sel' => $selector,
        ':hash' => $tokenHash,
        ':exp' => $expiresAt,
        ':ua' => $ua ?: null,
        ':ip' => $ip ?: null,
    ]);
    return $selector . ':' . $validator;
}

function consumePasswordResetToken(PDO $pdo, string $token): ?int
{
    if (strpos($token, ':') === false) {
        return null;
    }
    [$selector, $validator] = explode(':', $token, 2);
    $selector = trim($selector);
    $validator = trim($validator);
    if ($selector === '' || $validator === '') {
        return null;
    }
    // handlePasswordReset prepares the table before starting its transaction.
    // Even CREATE TABLE IF NOT EXISTS implicitly commits a MySQL transaction.
    if (!$pdo->inTransaction()) ensurePasswordResetTable($pdo);
    try {
        $stmt = $pdo->prepare("
            SELECT id, user_id, token_hash, expires_at, used_at
            FROM auth_password_resets
            WHERE selector = :sel
            LIMIT 1
        " . ($pdo->inTransaction() ? " FOR UPDATE" : ""));
        $stmt->execute([':sel' => $selector]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        if (!empty($row['used_at']) || auth_is_expired((string)($row['expires_at'] ?? null))) {
            $del = $pdo->prepare("DELETE FROM auth_password_resets WHERE id = :id");
            $del->execute([':id' => (int)$row['id']]);
            return null;
        }
        $expectedHash = (string)($row['token_hash'] ?? '');
        $actualHash = hash('sha256', $validator);
        if (!hash_equals($expectedHash, $actualHash)) {
            $del = $pdo->prepare("DELETE FROM auth_password_resets WHERE id = :id");
            $del->execute([':id' => (int)$row['id']]);
            return null;
        }
        $mark = $pdo->prepare("UPDATE auth_password_resets SET used_at = :used_at WHERE id = :id");
        $mark->execute([
            ':used_at' => auth_now_string(),
            ':id' => (int)$row['id'],
        ]);
        return (int)$row['user_id'];
    } catch (PDOException $e) {
        return null;
    }
}

function inspectPasswordResetToken(PDO $pdo, string $token): ?array
{
    if (strpos($token, ':') === false) {
        return null;
    }
    [$selector, $validator] = explode(':', $token, 2);
    $selector = trim($selector);
    $validator = trim($validator);
    if ($selector === '' || $validator === '') {
        return null;
    }
    ensurePasswordResetTable($pdo);
    try {
        $stmt = $pdo->prepare("
            SELECT pr.id, pr.user_id, pr.token_hash, pr.expires_at, pr.used_at, u.email
            FROM auth_password_resets pr
            JOIN users u ON u.id = pr.user_id
            WHERE pr.selector = :sel
            LIMIT 1
        ");
        $stmt->execute([':sel' => $selector]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        if (!empty($row['used_at']) || auth_is_expired((string)($row['expires_at'] ?? null))) {
            return null;
        }
        $expectedHash = (string)($row['token_hash'] ?? '');
        $actualHash = hash('sha256', $validator);
        if (!hash_equals($expectedHash, $actualHash)) {
            return null;
        }
        return [
            'user_id' => (int)$row['user_id'],
            'email' => (string)($row['email'] ?? ''),
        ];
    } catch (PDOException $e) {
        return null;
    }
}

function handlePasswordResetRequest(?PDO $pdo, array &$alerts, ?string &$successMessage): void
{
    $origin=authEmailOrigin($_SERVER);
    if ($origin === null) {
        $successMessage=null;
        $alerts[]=['type'=>'danger','message'=>'This request cannot be processed from this website. Please use an approved ILDRA website to request a sign-in or password-reset link.'];
        return;
    }
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return;
    }
    $email = authThrottleEmail((string)($_POST['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $alerts[] = ['type' => 'danger', 'field' => 'email', 'message' => 'Please provide a valid email address.'];
        return;
    }

    if (!authThrottleEmailRequest($pdo, 'password_reset', $email, $alerts)) return;

    $successMessage = 'If that email is registered, we’ve sent password reset instructions.';

    try {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = :email AND is_archived=0 LIMIT 1");
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch();
        if (!$user) {
            return;
        }
        require_once __DIR__ . '/email.php';
        $token = createPasswordResetToken($pdo, (int)$user['id'], 3600);

        $url = $origin . '/account?reset=' . rawurlencode($token);
        $siteSettings = getSiteSettings($pdo);
        $emailSettings = getEmailSettings($pdo);
        $brandName = trim((string)($siteSettings['hero_title'] ?? defaultSiteSettings()['hero_title']));

        $subject = 'Reset your password';
        $html = wrap_user_email_html(
            $siteSettings,
            $emailSettings,
            '<div style="font-size:16px;font-weight:800;color:#0c2a12;">Reset your password</div>'
            . '<div style="margin-top:10px;color:#476146;line-height:1.6;">We received a request to reset your password for ' . h($brandName) . '.</div>'
            . '<div style="margin-top:8px;color:#476146;line-height:1.6;">This secure link expires in 1 hour and can only be used once.</div>'
            . '<div style="margin-top:18px;">' . email_cta_button_html($url, 'Reset password') . '</div>'
            . '<div style="margin-top:18px;color:#476146;font-size:13px;line-height:1.6;">If you didn’t request this, you can ignore this email.</div>'
        );
        $text = wrap_user_email_text(
            $siteSettings,
            $emailSettings,
            "Reset your password\n\nWe received a request to reset your password for {$brandName}.\n\nUse this secure link within 1 hour:\n{$url}\n\nIf you didn’t request this, you can ignore this email."
        );

        if (send_logged_email($pdo, $email, $subject, $html, $text, ['kind' => 'password_reset']) === false) {
            error_log('Password recovery: email submission failed; see the email delivery log.');
        }
    } catch (Throwable $e) {
        // Keep the public response identical for known and unknown accounts.
        // Do not log tokens, email bodies, passwords or exception messages.
        error_log('Password recovery: preparation failed (' . get_class($e) . ', code ' . (string)$e->getCode() . ').');
    }
}

function handlePasswordReset(?PDO $pdo, array &$alerts, ?string &$successMessage): ?array
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return null;
    }
    $token = trim((string)($_POST['token'] ?? ''));
    $password = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    if ($password === '' || strlen($password) < 8 || strlen($password) > 72) {
        $alerts[] = ['type' => 'danger', 'field' => 'password', 'message' => 'Password must be between 8 and 72 characters.'];
        return null;
    }
    if ($password !== $confirm) {
        $alerts[] = ['type' => 'danger', 'field' => 'confirm_password', 'message' => 'Password confirmation does not match.'];
        return null;
    }
    ensureAuthTables($pdo);ensurePasswordResetTable($pdo);ensureOnboardingRecoveryColumns($pdo);
    try {
        $pdo->beginTransaction();
        $userId=consumePasswordResetToken($pdo,$token);
        if (!$userId) {
            $pdo->rollBack();
            $alerts[]=['type'=>'danger','message'=>'Reset link is invalid or expired. Request a new one.'];
            return null;
        }
        $hash=password_hash($password,PASSWORD_DEFAULT);
        authReplacePassword($pdo,$userId,$hash);
        authOnboardingPasswordRecovered($pdo,$userId);
        // Log the user in
        $userStmt = $pdo->prepare("
            SELECT u.id, u.email, r.name AS role, r.level AS level, u.first_name, u.last_name
            FROM users u
            JOIN roles r ON r.id = u.role_id
            WHERE u.id = :id AND u.is_archived = 0
            LIMIT 1
        ");
        $userStmt->execute([':id' => $userId]);
        $user = $userStmt->fetch();
        if (!$user) throw new RuntimeException('Account unavailable.');
        $pdo->commit();
        $user['password_hash']=$hash; // Bind to the credential this recovery actually set.
        unset($_COOKIE['ildra_remember']);
        $signedIn=finishUserLogin($pdo,$user,[],false,$successMessage);
        $successMessage='Password updated. You are now signed in.';
        return $signedIn;

    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Password recovery: reset failed (' . get_class($e) . ', code ' . (string)$e->getCode() . ').');
        $alerts[] = ['type' => 'danger', 'message' => 'Could not reset password. Please try again.'];
        return null;
    }
}

function createMagicLoginToken(PDO $pdo, int $userId, int $ttlSeconds = 900): string
{
    ensureAuthTables($pdo);
    $ttlSeconds = max(60, min(3600, $ttlSeconds));

    $selector = base64url_encode(random_bytes(9));
    $validator = base64url_encode(random_bytes(24));
    $tokenHash = hash('sha256', $validator);
    $expiresAt = auth_future_string($ttlSeconds);
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);

    $stmt = $pdo->prepare("
        INSERT INTO auth_magic_tokens (user_id, selector, token_hash, expires_at, ip_address)
        VALUES (:uid, :sel, :hash, :exp, :ip)
    ");
    $stmt->execute([
        ':uid' => $userId,
        ':sel' => $selector,
        ':hash' => $tokenHash,
        ':exp' => $expiresAt,
        ':ip' => $ip ?: null,
    ]);

    return $selector . ':' . $validator;
}

function consumeMagicLoginToken(PDO $pdo, string $token, array &$alerts): ?array
{
    if (strpos($token,':')===false) { $alerts[]=['type'=>'danger','message'=>'That sign-in link is not valid.'];return null; }
    [$selector,$validator]=explode(':',$token,2);
    $selector=trim($selector);$validator=trim($validator);
    if ($selector==='' || $validator==='') { $alerts[]=['type'=>'danger','message'=>'That sign-in link is not valid.'];return null; }
    ensureAuthTables($pdo);tidyAuthTokens($pdo);
    try {
        $pdo->beginTransaction();
        $stmt=$pdo->prepare('SELECT t.id,t.user_id,t.token_hash,t.expires_at,t.used_at,u.password_hash AS credential_hash FROM auth_magic_tokens t JOIN users u ON u.id=t.user_id AND u.is_archived=0 WHERE t.selector=? LIMIT 1 FOR UPDATE');
        $stmt->execute([$selector]);$row=$stmt->fetch();
        if (!$row || !empty($row['used_at']) || auth_is_expired((string)$row['expires_at']) || !hash_equals((string)$row['token_hash'],hash('sha256',$validator))) {
            $pdo->prepare('DELETE FROM auth_magic_tokens WHERE selector=?')->execute([$selector]);
            $pdo->commit();$alerts[]=['type'=>'danger','message'=>'That sign-in link is invalid or expired.'];return null;
        }
        $pdo->prepare('UPDATE auth_magic_tokens SET used_at=? WHERE id=?')->execute([auth_now_string(),(int)$row['id']]);
        $stmt=$pdo->prepare('SELECT u.id,u.email,r.name AS role,r.level AS level,u.first_name,u.last_name,u.last_login_at FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND u.is_archived=0');
        $stmt->execute([(int)$row['user_id']]);$user=$stmt->fetch();
        if (!$user) { $pdo->rollBack();$alerts[]=['type'=>'danger','message'=>'Could not sign you in.'];return null; }
        if(authOnboardingNeedsPassword($pdo,$user['email'])){
            $pdo->commit();rememberLoginEmail($user['email']);
            $alerts[]=['type'=>'warning','message'=>'Please use Reset password to finish setting up your account.'];return null;
        }
        $pdo->commit();
        session_regenerate_id(true);
        authBindCredentialSession((int)$user['id'],(string)$row['credential_hash']);
        $user['level']=(int)$user['level'];$_SESSION['user']=$user;$_SESSION['legacy_balance_login_check']=true;
        return $user;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $alerts[]=['type'=>'danger','message'=>'Could not sign you in right now.'];return null;
    }
}


function ensureAuthAppColumns(PDO $pdo): void
{
    $columns = [];
    try {
        $stmt = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'users'");
        $stmt->execute();
        foreach ($stmt->fetchAll() as $row) {
            $columns[(string)$row['COLUMN_NAME']] = true;
        }
    } catch (PDOException $e) {
        return;
    }
    if (empty($columns['auth_app_secret'])) {
        $pdo->exec("ALTER TABLE users ADD COLUMN auth_app_secret VARCHAR(64) NULL AFTER password_hash");
    }
    if (empty($columns['auth_app_enabled'])) {
        $pdo->exec("ALTER TABLE users ADD COLUMN auth_app_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER auth_app_secret");
    }
    if (empty($columns['auth_app_confirmed_at'])) {
        $pdo->exec("ALTER TABLE users ADD COLUMN auth_app_confirmed_at DATETIME NULL AFTER auth_app_enabled");
    }
}

function auth_app_base32_encode(string $bytes): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $bits = '';
    $out = '';
    for ($i = 0, $len = strlen($bytes); $i < $len; $i++) {
        $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
    }
    for ($i = 0, $len = strlen($bits); $i < $len; $i += 5) {
        $chunk = substr($bits, $i, 5);
        if (strlen($chunk) < 5) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
        }
        $out .= $alphabet[bindec($chunk)];
    }
    return $out;
}

function auth_app_base32_decode(string $secret): string
{
    $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
    $secret = strtoupper((string)preg_replace('/[^A-Z2-7]/i', '', $secret));
    $bits = '';
    for ($i = 0, $len = strlen($secret); $i < $len; $i++) {
        $pos = strpos($alphabet, $secret[$i]);
        if ($pos === false) {
            continue;
        }
        $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    for ($i = 0, $len = strlen($bits) - 7; $i < $len; $i += 8) {
        $out .= chr(bindec(substr($bits, $i, 8)));
    }
    return $out;
}

function auth_app_generate_secret(): string
{
    return auth_app_base32_encode(random_bytes(20));
}

function auth_app_format_secret(string $secret): string
{
    return trim(chunk_split(strtoupper($secret), 4, ' '));
}

function auth_app_totp_code(string $secret, ?int $time = null): string
{
    $time = $time ?? time();
    $counter = intdiv($time, 30);
    $key = auth_app_base32_decode($secret);
    if ($key === '') {
        return '';
    }
    $binCounter = pack('N*', 0) . pack('N*', $counter);
    $hash = hash_hmac('sha1', $binCounter, $key, true);
    $offset = ord(substr($hash, -1)) & 0x0F;
    $value = unpack('N', substr($hash, $offset, 4))[1] & 0x7FFFFFFF;
    return str_pad((string)($value % 1000000), 6, '0', STR_PAD_LEFT);
}

function auth_app_verify_code(string $secret, string $code): bool
{
    $code = (string)preg_replace('/\D+/', '', $code);
    if (strlen($code) !== 6) {
        return false;
    }
    $now = time();
    for ($step = -1; $step <= 1; $step++) {
        if (hash_equals(auth_app_totp_code($secret, $now + ($step * 30)), $code)) {
            return true;
        }
    }
    return false;
}

function auth_app_otpauth_uri(array $user, string $secret, array $siteSettings): string
{
    $issuer = trim((string)($siteSettings['hero_title'] ?? defaultSiteSettings()['hero_title']));
    $issuer = $issuer !== '' ? $issuer : 'ILDRA';
    $email = (string)($user['email'] ?? 'account');
    return 'otpauth://totp/' . rawurlencode($issuer . ':' . $email)
        . '?secret=' . rawurlencode($secret)
        . '&issuer=' . rawurlencode($issuer)
        . '&algorithm=SHA1&digits=6&period=30';
}

function auth_app_qr_data_uri(string $otpauthUri): string
{
    if (!function_exists('shell_exec')) {
        return '';
    }
    $png = @shell_exec('qrencode -o - -t PNG ' . escapeshellarg($otpauthUri));
    if (!is_string($png) || $png === '') {
        return '';
    }
    return 'data:image/png;base64,' . base64_encode($png);
}

function fetchLoginUserByEmail(?PDO $pdo, string $email): ?array
{
    if (!$pdo || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        return null;
    }
    try {
        ensureAuthAppColumns($pdo);
        $stmt = $pdo->prepare("SELECT id, email, password_hash, auth_app_secret, auth_app_enabled FROM users WHERE email = :email AND is_archived=0 LIMIT 1");
        $stmt->execute([':email' => $email]);
        return $stmt->fetch() ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

/** Invited unfinished accounts must establish a password through setup or recovery. */
function authOnboardingNeedsPassword(?PDO $pdo, string $email): bool
{
    if(!$pdo)return false;
    try{
        $s=$pdo->prepare("SELECT e.user_id FROM migration_enrolments e JOIN users u ON u.id=e.user_id WHERE LOWER(TRIM(u.email))=? AND u.is_archived=0 AND e.completed_at IS NULL AND e.current_step<>'declined' LIMIT 1");
        $s->execute([authThrottleEmail($email)]);return (bool)$s->fetchColumn();
    }catch(PDOException $e){if(in_array((string)$e->getCode(),['42S02','42P01'],true)||str_contains($e->getMessage(),'no such table: migration_enrolments'))return false;throw $e;}
}

function authOnboardingPasswordRecovered(PDO $pdo, int $uid): void
{
    try{
        $s=$pdo->prepare("SELECT user_id FROM migration_enrolments WHERE user_id=? AND completed_at IS NULL AND current_step<>'declined'".($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE'));$s->execute([$uid]);if(!$s->fetchColumn())return;
    }catch(PDOException $e){if(in_array((string)$e->getCode(),['42S02','42P01'],true)||str_contains($e->getMessage(),'no such table: migration_enrolments'))return;throw $e;}
    $pdo->prepare("UPDATE migration_enrolments SET current_step='user',password_setup_required=0,password_set_at=NOW(),password_recovered_at=NOW(),started_at=COALESCE(started_at,NOW()) WHERE user_id=?")->execute([$uid]);
}

function loginMethodState(?PDO $pdo, string $email, array $siteSettings): array
{
    // The requested migration recovery route differs only for invited unfinished accounts.
    $needsSetup=authOnboardingNeedsPassword($pdo,$email);
    return [
        'email'=>authThrottleEmail($email),
        'password'=>true,
        'auth_app'=>!empty($siteSettings['auth_app_login_enabled']),
        'email_link'=>!$needsSetup,
        'onboarding_pending'=>$needsSetup,
    ];
}

function rememberLoginEmail(string $email): void
{
    $_SESSION['login_email'] = trim($email);
}

function currentLoginEmail(): string
{
    return trim((string)($_POST['email'] ?? $_GET['email'] ?? $_SESSION['login_email'] ?? ''));
}

function finishUserLogin(PDO $pdo, array $user, array $siteSettings, bool $rememberMe, ?string &$successMessage): array
{
    ensureOnboardingRecoveryColumns($pdo);
    session_regenerate_id(true);
    $_SESSION['legacy_balance_login_check'] = true;
    authBindCredentialSession((int)$user['id'], (string)$user['password_hash']);
    $_SESSION['user'] = [
        'id' => (int)$user['id'],
        'email' => $user['email'],
        'role' => $user['role'],
        'level' => (int)$user['level'],
        'first_name' => $user['first_name'] ?? '',
        'last_name' => $user['last_name'] ?? '',
    ];
    unset($_SESSION['login_email']);
    $pdo->beginTransaction();
    try {
        $updateStmt = $pdo->prepare("UPDATE users SET last_login_at = NOW(), updated_at = NOW() WHERE id = :id");
        $updateStmt->execute([':id' => $_SESSION['user']['id']]);
        onboardingRecoveryFinishLogin($pdo,(int)$user['id']);
        $pdo->commit();
    } catch (Throwable $e) { if($pdo->inTransaction())$pdo->rollBack();throw $e; }
    if ($rememberMe) {
        $ttlSeconds = (int)($siteSettings['remember_me_ttl_seconds'] ?? (30 * 86400));
        issueRememberMeToken($pdo, (int)$_SESSION['user']['id'], $ttlSeconds, (string)$user['password_hash']);
    } else {
        clear_remember_me_cookie();
    }
    $successMessage = 'Welcome back!';
    return $_SESSION['user'];
}

function handleLoginLookup(?PDO $pdo, array $siteSettings, array &$alerts): ?array
{
    $email = trim((string)($_POST['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $alerts[] = ['type' => 'danger', 'message' => 'Please provide a valid email address.'];
        return null;
    }
    rememberLoginEmail($email);
    $methods = loginMethodState($pdo, $email, $siteSettings);
    return $methods;
}

function handleAuthAppLogin(?PDO $pdo, array $siteSettings, array &$alerts, ?string &$successMessage): ?array
{
    if (!$pdo) {
        $alerts[]=['type'=>'danger','message'=>'Sign-in is temporarily unavailable. Please try again in a few minutes.'];
        return null;
    }
    if (empty($siteSettings['auth_app_login_enabled'])) {
        $alerts[]=['type'=>'danger','message'=>'Authenticator app login is not enabled for this site.'];
        return null;
    }
    $email=authThrottleEmail(currentLoginEmail());
    $code=is_string($_POST['code'] ?? null) ? $_POST['code'] : '';
    if (!filter_var($email,FILTER_VALIDATE_EMAIL)) {
        $alerts[]=['type'=>'danger','message'=>'Invalid email or sign-in details.'];
        return null;
    }
    try {
        ensureAuthAppColumns($pdo); // DDL must run outside the limiter transaction.
        $result=authThrottleRun($pdo,'login',$email,authThrottleIp(),static function() use($pdo,$email,$code) {
            $stmt=$pdo->prepare('SELECT u.id,u.email,u.password_hash,u.auth_app_secret,u.auth_app_enabled,r.name AS role,r.level AS level,u.first_name,u.last_name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.email=:email AND u.is_archived=0 LIMIT 1');
            $stmt->execute([':email'=>$email]);$user=$stmt->fetch();
            $available=$user && !empty($user['auth_app_enabled']) && !empty($user['auth_app_secret']);
            $valid=auth_app_verify_code($available ? (string)$user['auth_app_secret'] : 'JBSWY3DPEHPK3PXP',$code);
            return $available && $valid ? $user : null;
        });
        if ($result['allowed'] && $result['value']) return finishUserLogin($pdo,$result['value'],$siteSettings,!empty($_POST['remember_me']),$successMessage);
        $alerts[]=['type'=>'danger','message'=>$result['retry_after']>0 ? authThrottleRetryMessage($result['retry_after']) : 'Invalid email or sign-in details.'];
    } catch (Throwable $e) {
        $alerts[]=['type'=>'danger','message'=>'Sign-in is temporarily unavailable. Please try again in a few minutes.'];
    }
    return null;
}

function currentUserAuthAppStatus(?PDO $pdo, int $userId): array
{
    if (!$pdo || $userId <= 0) {
        return ['enabled' => false, 'confirmed_at' => null];
    }
    try {
        ensureAuthAppColumns($pdo);
        $stmt = $pdo->prepare("SELECT auth_app_enabled, auth_app_confirmed_at FROM users WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch() ?: [];
        return [
            'enabled' => !empty($row['auth_app_enabled']),
            'confirmed_at' => $row['auth_app_confirmed_at'] ?? null,
        ];
    } catch (PDOException $e) {
        return ['enabled' => false, 'confirmed_at' => null];
    }
}

function fetchRoleByName(PDO $pdo, string $role): ?array
{
    $stmt = $pdo->prepare("SELECT id, name, level FROM roles WHERE name = :role LIMIT 1");
    $stmt->execute([':role' => $role]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function handleLogout(): void
{
    if (!empty($_SESSION['user']['id']) && isset($_COOKIE['ildra_remember'])) {
        // Best-effort: invalidate the current remember token on logout.
        try {
            $pdo = $GLOBALS['pdo'] ?? null;
            if ($pdo instanceof PDO) {
                ensureAuthTables($pdo);
                $cookie = (string)($_COOKIE['ildra_remember'] ?? '');
                if (strpos($cookie, ':') !== false) {
                    [$selector] = explode(':', $cookie, 2);
                    $del = $pdo->prepare("DELETE FROM auth_remember_tokens WHERE user_id = :uid OR selector = :sel");
                    $del->execute([':uid' => (int)$_SESSION['user']['id'], ':sel' => (string)$selector]);
                }
            }
        } catch (Throwable $e) {
            // ignore
        }
    }
    clear_remember_me_cookie();

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    $basePath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/');
    if ($basePath === '/') {
        $basePath = '';
    }
    if (substr($basePath, -6) === '/admin') {
        $basePath = rtrim(substr($basePath, 0, -6), '/');
    }
    $redirect = ($basePath ?: '') . '/';
    header('Location: ' . $redirect);
    exit;
}

function handleRegister(?PDO $pdo, array &$alerts, ?string &$successMessage): ?array
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return null;
    }

    if (function_exists('ensureEmailCampaignTables')) ensureEmailCampaignTables($pdo);
    $email = trim($_POST['email'] ?? '');
    $password = $_POST['password'] ?? '';
    $confirmPassword = $_POST['confirm_password'] ?? '';
    $role = 'user';
    $firstName = trim($_POST['first_name'] ?? '');
    $lastName = trim($_POST['last_name'] ?? '');

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $alerts[] = ['type' => 'danger', 'message' => 'Please provide a valid email address.'];
    }
    if (strlen($password) < 8) {
        $alerts[] = ['type' => 'danger', 'message' => 'Password must be at least 8 characters.'];
    }
    if ($password !== $confirmPassword) {
        $alerts[] = ['type' => 'danger', 'message' => 'Password confirmation does not match.'];
    }

    if ($alerts) {
        return null;
    }

    try {
        $roleRow = fetchRoleByName($pdo, $role);
        if (!$roleRow) {
            $alerts[] = ['type' => 'danger', 'message' => 'Role configuration missing.'];
            return null;
        }
        $passwordHash = password_hash($password, PASSWORD_DEFAULT);
        $stmt = $pdo->prepare("
            INSERT INTO users (email, password_hash, role_id, first_name, last_name, general_email_opt_in, ride_notice_opt_in, renewal_reminder_opt_in, created_at, updated_at)
            VALUES (:email, :password_hash, :role_id, :first_name, :last_name, :general_opt_in, :ride_notice_opt_in, :renewal_opt_in, NOW(), NOW())
        ");
        $stmt->execute([
            ':email' => $email,
            ':password_hash' => $passwordHash,
            ':role_id' => (int)$roleRow['id'],
            ':first_name' => $firstName ?: null,
            ':last_name' => $lastName ?: null,
            ':general_opt_in' => !empty($_POST['ride_notice_opt_in']) ? 1 : 0,
            ':ride_notice_opt_in' => !empty($_POST['ride_notice_opt_in']) ? 1 : 0,
            ':renewal_opt_in' => !empty($_POST['ride_notice_opt_in']) ? 1 : 0,
        ]);
        $userId = (int)$pdo->lastInsertId();

        // Auto-create an initial Person record for this account owner.
        // People can exist without a membership number; allocation happens when a membership is purchased.
        $newPersonId = null;
        try {
            ensureMembershipTables($pdo);
            $safeFirst = $firstName !== '' ? $firstName : '—';
            $safeLast = $lastName !== '' ? $lastName : '—';
            $ins = $pdo->prepare("
                INSERT INTO people (owner_user_id, member_number, first_name, last_name, dob, email, general_email_opt_in, ride_notice_opt_in, renewal_reminder_opt_in, is_archived, created_at, updated_at)
                VALUES (:uid, NULL, :first_name, :last_name, NULL, :email, :general_opt_in, :ride_notice_opt_in, :renewal_opt_in, 0, NOW(), NOW())
            ");
            $ins->execute([
                ':uid' => $userId,
                ':first_name' => $safeFirst,
                ':last_name' => $safeLast,
                    ':email' => $email,
                    ':general_opt_in' => !empty($_POST['ride_notice_opt_in']) ? 1 : 0,
                    ':ride_notice_opt_in' => !empty($_POST['ride_notice_opt_in']) ? 1 : 0,
                    ':renewal_opt_in' => !empty($_POST['ride_notice_opt_in']) ? 1 : 0,
                ]);
                $newPersonId = (int)$pdo->lastInsertId();
        } catch (Throwable $e) {
            // Non-fatal: the account can exist even if the Person bootstrap fails.
        }

        session_regenerate_id(true);
        authBindCredentialSession($userId, $passwordHash);
        $_SESSION['user'] = [
            'id' => $userId,
            'email' => $email,
            'role' => $role,
            'level' => (int)$roleRow['level'],
            'first_name' => $firstName,
            'last_name' => $lastName,
        ];
        if ($newPersonId) {
            $_SESSION['prompt_person_completion'] = $newPersonId;
        }
        $successMessage = 'Account created and logged in.';
        return $_SESSION['user'];
    } catch (PDOException $e) {
        if ((int)$e->getCode() === 23000) {
            $alerts[] = ['type' => 'danger', 'message' => 'That email is already registered.'];
        } else {
            $alerts[] = ['type' => 'danger', 'message' => 'Registration failed. Please try again.'];
        }
        return null;
    }
}

function handleLogin(?PDO $pdo, array $siteSettings, array &$alerts, ?string &$successMessage): ?array
{
    if (!$pdo) {
        $alerts[]=['type'=>'danger','message'=>'Sign-in is temporarily unavailable. Please try again in a few minutes.'];
        return null;
    }
    $email=authThrottleEmail(currentLoginEmail());
    $password=is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    if (!filter_var($email,FILTER_VALIDATE_EMAIL)) {
        $alerts[]=['type'=>'danger','message'=>'Invalid email or sign-in details.'];
        return null;
    }
    try {
        $result=authThrottleRun($pdo,'login',$email,authThrottleIp(),static function() use($pdo,$email,$password) {
            $stmt=$pdo->prepare('SELECT u.id,u.email,u.password_hash,r.name AS role,r.level AS level,u.first_name,u.last_name FROM users u JOIN roles r ON r.id=u.role_id WHERE u.email=:email AND u.is_archived=0 LIMIT 1');
            $stmt->execute([':email'=>$email]);$user=$stmt->fetch();
            // Verify a fixed dummy hash as well for missing/disabled/passwordless identities.
            $hash=$user && !empty($user['password_hash']) ? $user['password_hash'] : '$2y$12$O.rqCFEI7d0PEcIFx0T3VOp2G6PApwkcFtgOqPhw9NWCKwtFEGDDi';
            $valid=password_verify($password,(string)$hash);
            return $valid && $user && !empty($user['password_hash']) ? $user : null;
        });
        if ($result['allowed'] && $result['value']) return finishUserLogin($pdo,$result['value'],$siteSettings,!empty($_POST['remember_me']),$successMessage);
        $alerts[]=['type'=>'danger','message'=>$result['retry_after']>0 ? authThrottleRetryMessage($result['retry_after']) : 'Invalid email or sign-in details.'];
    } catch (Throwable $e) {
        $alerts[]=['type'=>'danger','message'=>'Sign-in is temporarily unavailable. Please try again in a few minutes.'];
    }
    return null;
}

function handleMagicLinkRequest(?PDO $pdo, array $siteSettings, array &$alerts, ?string &$successMessage): void
{
    $origin=authEmailOrigin($_SERVER);
    if ($origin === null) {
        $successMessage=null;
        $alerts[]=['type'=>'danger','message'=>'This request cannot be processed from this website. Please use an approved ILDRA website to request a sign-in or password-reset link.'];
        return;
    }
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return;
    }
    $email = authThrottleEmail((string)($_POST['email'] ?? ''));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $alerts[] = ['type' => 'danger', 'message' => 'Please provide a valid email address.'];
        return;
    }

    // Do not reveal whether an account exists.
    if (!authThrottleEmailRequest($pdo, 'magic_link', $email, $alerts)) return;

    $successMessage = 'If that email is registered, we’ve sent a sign-in link.';
    if(authOnboardingNeedsPassword($pdo,$email))return;

    try {
        $stmt = $pdo->prepare("SELECT id FROM users WHERE email = :email AND is_archived=0 LIMIT 1");
        $stmt->execute([':email' => $email]);
        $user = $stmt->fetch();
        if (!$user) {
            return;
        }

        require_once __DIR__ . '/email.php';
        $token = createMagicLoginToken($pdo, (int)$user['id'], 15 * 60);

        $url = $origin . '/account?magic=' . rawurlencode($token);
        $siteSettings = getSiteSettings($pdo);
        $emailSettings = getEmailSettings($pdo);
        $brandName = trim((string)($siteSettings['hero_title'] ?? defaultSiteSettings()['hero_title']));

        $subject = 'Your sign-in link';
        $html = wrap_user_email_html(
            $siteSettings,
            $emailSettings,
            '<div style="font-size:16px;font-weight:800;color:#0c2a12;">Sign in to ' . h($brandName) . '</div>'
            . '<div style="margin-top:10px;color:#476146;line-height:1.6;">Use the secure link below to sign in without a password.</div>'
            . '<div style="margin-top:8px;color:#476146;line-height:1.6;">This sign-in link expires in 15 minutes.</div>'
            . '<div style="margin-top:18px;color:#476146;font-size:14px;line-height:1.6;">Use this link to sign in:</div>'
            . '<div style="margin-top:6px;font-size:16px;line-height:1.5;"><a href="' . h($url) . '" style="color:#146118;font-weight:800;text-decoration:none;">Open Sign-in Link</a></div>'
            . '<div style="margin-top:18px;color:#476146;line-height:1.6;">If you didn’t request this email, you can ignore it.</div>'
        );
        $text = wrap_user_email_text(
            $siteSettings,
            $emailSettings,
            "Sign in to {$brandName}\n\nUse the sign-in button in the HTML email. If your email app only shows plain text, copy this exact link into your browser address bar with no spaces:\n{$url}\n\nIf you didn’t request this email, you can ignore it."
        );

        send_logged_email($pdo, $email, $subject, $html, $text, ['kind' => 'magic_login']);
    } catch (Throwable $e) {
        // Ignore failures; do not block user flow.
    }
}

function fetchAllUsersForAdmin(?PDO $pdo, array &$alerts): array
{
    if (!$pdo) {
        return [];
    }
    try {
        $stmt = $pdo->query("
            SELECT u.id, u.email, r.name AS role, r.level AS level, u.first_name, u.last_name, u.last_login_at, u.created_at,
                   u.general_email_opt_in, u.ride_notice_opt_in, u.renewal_reminder_opt_in, u.is_tester, u.is_archived, u.is_protected
            FROM users u
            JOIN roles r ON r.id = u.role_id
            ORDER BY u.created_at DESC
        ");
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not load the user list.'];
        return [];
    }
}

function updateUserRoleAndLevel(?PDO $pdo, int $userId, string $role, int $level, array &$alerts): bool
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }
    $allowedRoles = ['developer', 'superadmin', 'admin', 'manager', 'organiser', 'user'];
    if (!in_array($role, $allowedRoles, true)) {
        $alerts[] = ['type' => 'danger', 'message' => 'Invalid role selected.'];
        return false;
    }
    if (userIsProtected($pdo, $userId)) {
        $alerts[] = ['type'=>'danger', 'message'=>'This protected account’s role cannot be changed.'];
        return false;
    }
    try {
        $roleRow = fetchRoleByName($pdo, $role);
        if (!$roleRow) {
            $alerts[] = ['type' => 'danger', 'message' => 'Role configuration missing.'];
            return false;
        }
        $stmt = $pdo->prepare("UPDATE users SET role_id = :role_id, updated_at = NOW() WHERE id = :id AND is_protected=0");
        $stmt->execute([':role_id' => (int)$roleRow['id'], ':id' => $userId]);
        return true;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not update user.'];
        return false;
    }
}

function resetUserPassword(?PDO $pdo, int $userId, string $password, array &$alerts): bool
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }
    if (strlen($password) < 8) {
        $alerts[] = ['type' => 'danger', 'message' => 'Password must be at least 8 characters.'];
        return false;
    }
    if (userIsProtected($pdo, $userId)) {
        $alerts[] = ['type'=>'danger', 'message'=>'Use the protected account’s own password-change or recovery flow.'];
        return false;
    }
    try {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        authReplacePassword($pdo, $userId, $hash);
        return true;
    } catch (Throwable $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not reset password.'];
        return false;
    }
}

function updateOwnUserDetails(?PDO $pdo, int $userId, array $data, array &$alerts, bool $schemaPrepared = false): ?array
{
    if (!$pdo || $userId <= 0) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return null;
    }

    if (!$schemaPrepared && function_exists('ensureEmailCampaignTables')) ensureEmailCampaignTables($pdo);
    $firstName = trim((string)($data['first_name'] ?? ''));
    $lastName = trim((string)($data['last_name'] ?? ''));
    $email = strtolower(trim((string)($data['email'] ?? '')));
    $currentPassword = (string)($data['current_password'] ?? '');
    if ($firstName === '' || $lastName === '') {
        $alerts[] = ['type' => 'danger', 'message' => 'Enter your first and last names.'];
    }
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $alerts[] = ['type' => 'danger', 'message' => 'Enter a valid email address.'];
    }
    if ($alerts) return null;

    try {
        $stmt = $pdo->prepare('SELECT email, password_hash, is_protected FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $userId]);
        $existing = $stmt->fetch();
        if (!$existing) {
            $alerts[] = ['type' => 'danger', 'message' => 'User account not found.'];
            return null;
        }
        if (strcasecmp($email, (string)$existing['email']) !== 0) {
            if (!empty($existing['is_protected'])) {
                $alerts[] = ['type'=>'danger', 'message'=>'The email address of this protected account cannot be changed.'];
                return null;
            }
            if ($currentPassword === '' || !password_verify($currentPassword, (string)$existing['password_hash'])) {
                $alerts[] = ['type' => 'danger', 'message' => 'Enter your current password to change your email address.'];
                return null;
            }
            $duplicate = $pdo->prepare('SELECT id FROM users WHERE email = :email AND id <> :id LIMIT 1');
            $duplicate->execute([':email' => $email, ':id' => $userId]);
            if ($duplicate->fetch()) {
                $alerts[] = ['type' => 'danger', 'message' => 'That email address is already in use.'];
                return null;
            }
        }
        $generalOptIn = !empty($data['ride_notice_opt_in']) ? 1 : 0;
        $rideNoticeOptIn = !empty($data['ride_notice_opt_in']) ? 1 : 0;
        $renewalReminderOptIn = !empty($data['ride_notice_opt_in']) ? 1 : 0;
        $update = $pdo->prepare('UPDATE users SET first_name = :first_name, last_name = :last_name, email = :email, general_email_opt_in = :general_opt_in, ride_notice_opt_in = :ride_notice_opt_in, renewal_reminder_opt_in = :renewal_opt_in, updated_at = NOW() WHERE id = :id AND (is_protected=0 OR email=:protected_email)');
        $update->execute([':first_name' => $firstName, ':last_name' => $lastName, ':email' => $email, ':general_opt_in' => $generalOptIn, ':ride_notice_opt_in' => $rideNoticeOptIn, ':renewal_opt_in' => $renewalReminderOptIn, ':id' => $userId, ':protected_email' => $email]);
        return ['first_name' => $firstName, 'last_name' => $lastName, 'email' => $email, 'general_email_opt_in' => $generalOptIn, 'ride_notice_opt_in' => $rideNoticeOptIn, 'renewal_reminder_opt_in' => $renewalReminderOptIn];
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not update your account details.'];
        return null;
    }
}

function changeOwnPassword(?PDO $pdo, int $userId, array $data, array &$alerts): bool
{
    if (!$pdo || $userId <= 0) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }
    $current = (string)($data['current_password'] ?? '');
    $password = (string)($data['new_password'] ?? '');
    $confirm = (string)($data['confirm_password'] ?? '');
    if (strlen($password) < 8) {
        $alerts[] = ['type' => 'danger', 'message' => 'New password must be at least 8 characters.'];
    } elseif ($password !== $confirm) {
        $alerts[] = ['type' => 'danger', 'message' => 'The new passwords do not match.'];
    }
    if ($alerts) return false;

    try {
        $stmt = $pdo->prepare('SELECT password_hash FROM users WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $userId]);
        $hash = (string)($stmt->fetchColumn() ?: '');
        if ($hash === '' || !password_verify($current, $hash)) {
            $alerts[] = ['type' => 'danger', 'message' => 'Your current password is incorrect.'];
            return false;
        }
        $newHash=password_hash($password,PASSWORD_DEFAULT);
        authReplacePassword($pdo,$userId,$newHash,$hash);
        if ((int)($_SESSION['user']['id']??0)===$userId && empty($_SESSION['act_as_original_user'])) {
            session_regenerate_id(true);
            authBindCredentialSession($userId,$newHash);
            unset($_COOKIE['ildra_remember']);clear_remember_me_cookie();
        }
        return true;
    } catch (Throwable $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not change your password.'];
        return false;
    }
}
