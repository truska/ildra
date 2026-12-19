<?php
declare(strict_types=1);
namespace {
    if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
    require_once dirname(__DIR__).'/helpers.php';
    require_once dirname(__DIR__).'/admin/campaign_navigation.php';
}
namespace DeliveryFixture {
    use PDO;
    use RuntimeException;
    final class State {
        public static array $settings = [];
        public static array $private = [];
        public static array $legacy = [];
        public static array $log = [];
        public static array $sent = [];
        public static bool $fail = false;
        public static array $saved = [];
    }
    final class OfflinePDO extends PDO {
        public function __construct() {}
        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false { return new OfflineStatement(); }
        public function prepare(string $query, array $options = []): \PDOStatement|false { return new OfflineStatement(); }
    }
    final class OfflineStatement extends \PDOStatement {
        public function fetchAll(int $mode = PDO::FETCH_DEFAULT, mixed ...$args): array {
            $rows = [];
            foreach (State::$settings as $key => $value) $rows[] = ['setting_key' => $key, 'setting_value' => $value];
            return $rows;
        }
        public function execute(?array $params = null): bool { State::$saved[$params[':k']] = $params[':v']; return true; }
    }
    function email_environment_config(): array { return State::$private; }
    function getEmailSettings(?PDO $pdo): array { return State::$settings; }
    function ensureEmailTables(PDO $pdo): void {}
    function legacyEmailCsvSettings(): array { return State::$legacy; }
    function logEmail(PDO $pdo, array $row): int { State::$log = $row; return 1; }
    function updateEmailLog(PDO $pdo, int $id, array $row): void { State::$log = array_replace(State::$log, $row); }
    function emailDeliveryRecordTransport(PDO $pdo,int $id,array $receipt,int $duration): void {}
    function emailDebugSnapshot(array $settings, array $meta): array { return []; }
    function defaultSiteSettings(): array { return ['hero_title' => 'Fixture']; }
    function csrf_input(): string { return '<input type="hidden" name="csrf" value="fixture-token">'; }
    function admin_layout_start(...$args): void {}
    function admin_layout_end(): void {}
    function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
    function smtp_send_mail(...$args): array {
        State::$sent[] = $args;
        if (State::$fail) throw new RuntimeException('Fixture SMTP failure');
        return ['message_id'=>'fixture-provider-message-id','response'=>'250 Ok fixture-provider-message-id'];
    }
    function php_mail_send(...$args): void { throw new RuntimeException('Unexpected PHP mail fallback'); }
    function check(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }

    // Load actual sending/routing functions into this namespace. No production config,
    // database or transport is loaded: every connection and log write stays in memory.
    $source = file_get_contents(dirname(__DIR__) . '/email.php');
    foreach (['defaultEmailSettings', 'emailDeliveryTypes', 'emailDeliveryRoutes', 'emailDeliverySystem',
        'emailSesSettings', 'emailSesReady', 'send_logged_email', 'email_site_code',
        'email_generate_bounce_token', 'email_bounce_sender', 'email_message_id',
        'email_safe_debug_error', 'parseEmailList', 'saveEmailSettings', 'email_subject_suffix', 'subject_with_prefix'] as $name) {
        $start = strpos($source, 'function ' . $name . '(');
        check($start !== false, 'Missing production function ' . $name);
        $end = strpos($source, "\nfunction ", $start + 1);
        eval('namespace DeliveryFixture; use \\PDO; use \\RuntimeException; use \\Throwable; ' . substr($source, $start, $end - $start));
    }
    // Exercise the actual resolver with an in-memory settings query and private config.
    $start = strpos($source, 'function getEmailSettings(');
    $end = strpos($source, "\nfunction ", $start + 1);
    eval('namespace DeliveryFixture; use \\PDO; ' . str_replace('function getEmailSettings(', 'function resolvedEmailSettings(', substr($source, $start, $end - $start)));
    $base = array_replace(defaultEmailSettings(), [
        'email_enabled' => '1', 'email_smtp_host' => 'truska.invalid',
        'email_smtp_username' => 'truska-user', 'email_smtp_password' => 'fixture-truska-secret',
        'email_from_email' => 'truska@example.test', 'email_from_name' => 'Truska sender',
        'email_reply_to' => 'contact@example.test', 'email_ses_from_email' => 'ses@example.test',
        'email_ses_from_name' => 'SES sender', 'email_cc_default' => 'cc@example.test',
        'email_bcc_default' => 'bcc@example.test',
    ]);
    State::$private = ['ses' => ['username' => 'ses-user', 'password' => 'fixture-ses-secret']];
    State::$settings = $base;
    $pdo = new OfflinePDO();
    $send = static function (array $meta): bool {
        global $pdo;
        State::$sent = []; State::$log = [];
        return send_logged_email($pdo, 'recipient@example.test', 'Fixture', '<p>Fixture</p>', 'Fixture', $meta, [['filename' => 'fixture.txt', 'content' => 'fixture']], ['additional@example.test']);
    };
    check($send(['kind'=>'campaign_completion','suppress_default_copies'=>true]),'Manager summary fixture failed');
    check(State::$sent[0][4]===[] && State::$sent[0][5]===[],'Manager summary duplicated CC/BCC copies');
    foreach ([
        [[], 'Subject'],
        [['email_subject_suffix'=>''], 'Subject'],
        [['email_subject_suffix'=>'   '], 'Subject'],
        [['email_subject_suffix'=>' Dev '], 'Subject Dev'],
        [['email_subject_suffix'=>'- ILDRA'], 'Subject - ILDRA'],
        [['email_subject_prefix'=>'ILDRA |','email_subject_suffix'=>'— automated'], 'ILDRA | Subject — automated'],
        [['email_subject_prefix'=>'ILDRA','email_subject_suffix'=>'Dev'], 'ILDRA Subject Dev'],
    ] as [$subjectSettings,$expected]) check(subject_with_prefix($subjectSettings,'Subject')===$expected,'Subject prefix/suffix formatting');
    State::$settings=array_replace($base,['email_subject_suffix'=>'Dev']);
    foreach (array_keys(emailDeliveryTypes()) as $kind) {
        check($send(['type'=>$kind]),'Suffix fixture send failed for '.$kind);
        check(State::$log['subject']==='Fixture Dev' && State::$sent[0][6]==='Fixture Dev','Suffix missing from log/transport for '.$kind);
    }
    $decorated=subject_with_prefix(State::$settings,'Subject');
    State::$sent=[];
    check(send_logged_email($pdo,'recipient@example.test',$decorated,'<p>Fixture</p>','Fixture',['type'=>'test']),'Decorated fixture failed');
    check(State::$sent[0][6]===$decorated && substr_count($decorated,' Dev')===1,'Suffix added twice');
    State::$settings=$base;State::$sent=[];State::$log=[];
    foreach ([
        [],
        ['cc_default'=>'private-cc@example.test','bcc_default'=>'private-bcc@example.test'],
        ['cc_default'=>'','bcc_default'=>''],
        ['cc_default'=>''],
        ['bcc_default'=>''],
    ] as $overrides) {
        State::$settings = $base;
        State::$private = ['outbound'=>array_replace(['host'=>'smtp.example.test','from_name'=>'Fixture'], $overrides), 'ses'=>['username'=>'ses-user','password'=>'fixture-ses-secret']];
        $resolved = resolvedEmailSettings($pdo);
        check($resolved['email_cc_default'] === $base['email_cc_default'] && $resolved['email_bcc_default'] === $base['email_bcc_default'], 'Private transport changed Admin CC/BCC');
        State::$settings = array_replace($resolved, ['email_test_redirect_enabled'=>'1','email_test_redirect_to'=>'redirect@example.test']);
        foreach (['truska','ses'] as $system) {
            check($send(['type'=>'test','delivery_system'=>$system]), 'Resolved redirect send failed');
            check(State::$sent[0][3] === 'redirect@example.test' && State::$sent[0][4] === [] && State::$sent[0][5] === [], 'Resolved settings redirect leaked original CC/BCC');
        }
    }
    // Empty Admin defaults must not revive old CSV or private recipients.
    State::$settings = array_replace($base, ['email_cc_default'=>'','email_bcc_default'=>'']);
    State::$legacy = ['email_cc_default'=>'legacy-cc@example.test','email_bcc_default'=>'legacy-bcc@example.test'];
    $resolved = resolvedEmailSettings($pdo);
    check($resolved['email_cc_default'] === '' && $resolved['email_bcc_default'] === '', 'Legacy settings replaced empty Admin defaults');
    State::$legacy = [];
    State::$settings = $base;
    State::$private = ['ses'=>['username'=>'ses-user','password'=>'fixture-ses-secret']];
    check($send(['kind' => 'password_reset']), 'Legacy send failed');
    check(State::$sent[0][0]['email_smtp_host'] === 'truska.invalid', 'Legacy transport changed');
    check(State::$log['provider'] === 'smtp', 'Legacy provider changed');
    foreach (emailDeliveryTypes() as $kind => $label) {
        State::$settings = array_replace($base, ['email_delivery_routes' => json_encode([$kind => 'ses'])]);
        foreach (['kind', 'type'] as $key) {
            check($send([$key => $kind]), 'SES route failed: ' . $kind);
            $sent = State::$sent[0];
            check($sent[0]['email_smtp_host'] === 'email-smtp.eu-north-1.amazonaws.com', 'Wrong SES endpoint');
            check($sent[0]['email_smtp_username'] === 'ses-user', 'Credentials mixed');
            check($sent[1] === 'ses@example.test' && $sent[9] === 'ses@example.test', 'SES sender/envelope incorrect');
            check($sent[0]['email_reply_to'] === 'contact@example.test', 'Reply-to lost');
            check(count($sent[4]) === 2 && count($sent[5]) === 1 && count($sent[11]) === 1, 'CC/BCC/attachment lost');
            check(State::$log['provider'] === 'ses_smtp', 'SES provider missing from log');
            check(!str_contains(State::$log['meta_json'], 'fixture-ses-secret'), 'Secret leaked');
        }
    }
    State::$private['ses']['configuration_set']='fixture-status-events';
    State::$settings=array_replace($base,['email_delivery_default'=>'ses']);
    check($send(['type'=>'contact']), 'SES status headers send failed');
    $headers=State::$sent[0][10];
    check(($headers['X-SES-CONFIGURATION-SET']??'')==='fixture-status-events','Configuration set header missing');
    check(str_contains($headers['X-SES-MESSAGE-TAGS']??'','cms_log_id=1') && str_contains($headers['X-SES-MESSAGE-TAGS'],'cms_token='),'SES correlation tags missing');
    $loggedMeta=json_decode(State::$log['meta_json'],true);
    check(($loggedMeta['provider_message_id']??'')==='fixture-provider-message-id' && isset($loggedMeta['delivery_duration_ms']),'Transport status metadata missing');
    unset(State::$private['ses']['configuration_set']);
    State::$settings = array_replace($base, ['email_delivery_default' => 'ses', 'email_delivery_routes' => '{"magic_login":"truska"}']);
    check($send(['kind' => 'unknown']), 'Unknown kind should use default');
    check(State::$log['provider'] === 'ses_smtp', 'Default ignored');
    check($send(['kind' => 'magic_login']), 'Override failed');
    check(State::$sent[0][0]['email_smtp_host'] === 'truska.invalid', 'Explicit Truska ignored');
    check($send(['type' => 'test', 'delivery_system' => 'ses']), 'Explicit SES test failed');
    check(State::$log['provider'] === 'ses_smtp', 'Test system ignored');
    State::$settings['email_test_redirect_enabled'] = '1';
    State::$settings['email_test_redirect_to'] = 'redirect@example.test';
    foreach (['truska', 'ses'] as $system) {
        check($send(['type' => 'test', 'delivery_system' => $system]), 'Redirect send failed');
        check(State::$sent[0][3] === 'redirect@example.test' && State::$sent[0][4] === [] && State::$sent[0][5] === [], 'Redirect leaked recipients');
    }
    // A reviewed migration batch must never fall through to original recipients if redirect settings change.
    check($send(['kind'=>'account_migration','required_test_redirect'=>'redirect@example.test']), 'Pinned redirect send failed');
    check(State::$sent[0][3]==='redirect@example.test' && State::$sent[0][4]===[] && State::$sent[0][5]===[], 'Pinned redirect leaked To/CC/BCC');
    check(!$send(['kind'=>'account_migration','required_test_redirect'=>'different@example.test']) && State::$sent===[], 'Changed redirect attempted transport');
    State::$settings['email_test_redirect_enabled']='0';
    check(!$send(['kind'=>'account_migration','required_test_redirect'=>'redirect@example.test']) && State::$sent===[], 'Disabled redirect attempted transport');
    State::$settings['email_test_redirect_enabled']='1';
    State::$fail = true;
    check(!$send(['type' => 'test', 'delivery_system' => 'ses']), 'SMTP failure ignored');
    check(count(State::$sent) === 1 && State::$log['status'] === 'failed', 'Failed SES fell back or was not logged');
    State::$fail = false; State::$private = [];
    check(!$send(['type' => 'test', 'delivery_system' => 'ses']), 'Missing SES credentials accepted');
    check(State::$sent === [] && State::$log['status'] === 'failed', 'Unconfigured SES attempted transport');
    check(!$send(['type' => 'test', 'delivery_system' => 'invalid']), 'Invalid system accepted');
    State::$settings['email_enabled'] = '0';
    check(!$send(['kind' => 'magic_login']) && State::$sent === [], 'Disabled email sent');
    State::$settings = $base;
    $alerts = [];
    check(!saveEmailSettings($pdo, ['email_delivery_routes' => '{"password_reset":"ses"}'], $alerts), 'Unconfigured SES route saved');
    check(State::$saved === [], 'Invalid routes wrote settings');
    State::$private = ['ses' => ['username' => 'ses-user', 'password' => 'fixture-ses-secret']];
    $alerts = [];
    check(saveEmailSettings($pdo, ['email_delivery_routes' => '{"password_reset":"ses"}'], $alerts), 'Valid routes not saved');
    check(json_decode(State::$saved['email_delivery_routes'], true)['password_reset'] === 'ses', 'Saved route incorrect');
    check(State::$saved['email_smtp_password'] === '' && !str_contains(json_encode(State::$saved), 'fixture-ses-secret'), 'Secrets persisted');
    State::$saved = []; $alerts = [];
    check(!saveEmailSettings($pdo, ['email_delivery_routes' => '{"password_reset":"invalid"}'], $alerts) && State::$saved === [], 'Invalid provider saved');
    $alerts = [];
    check(!saveEmailSettings($pdo, ['email_delivery_routes' => '{"unknown":"ses"}'], $alerts), 'Unknown message type saved');
    State::$saved=[];$alerts=[];
    check(saveEmailSettings($pdo,['email_subject_suffix'=>' Dev '],$alerts) && State::$saved['email_subject_suffix']==='Dev','Suffix setting not saved/trimmed');
    State::$saved=[];$alerts=[];
    check(saveEmailSettings($pdo,['email_subject_suffix'=>''],$alerts) && State::$saved['email_subject_suffix']==='','Suffix cannot be cleared');
    foreach(["bad\nsuffix",str_repeat('x',121)] as $badSuffix){
        State::$saved=[];$alerts=[];
        check(!saveEmailSettings($pdo,['email_subject_suffix'=>$badSuffix],$alerts)&&!State::$saved,'Invalid suffix saved');
        check($alerts[0]['fields']===['email_subject_suffix'],'Suffix validation not linked to its field');
    }
    // Render the actual settings template offline and inspect its form controls.
    $controller = file_get_contents(dirname(__DIR__) . '/admin/email_settings_controller.php');
    $template = substr($controller, strpos($controller, '    // Keep field validation beside its control'))
        . '?>' . file_get_contents(dirname(__DIR__) . '/admin/email_settings_form.php');
    $start = 0; $end = strlen($template);
    $canManageMailSettings = true;
    $emailSettings = $base; $adminBase = '/admin'; $testResult = null; $roleKey='developer'; $_GET=[]; $_POST=[];
    $alerts = [['type' => 'danger', 'fields' => ['email_reply_to'], 'message' => 'Reply-to must be a valid email address.']];
    $emailSettings['email_reply_to'] = 'invalid-address';
    ob_start();
    eval('namespace DeliveryFixture; ' . substr($template, $start, $end - $start));
    $html = ob_get_clean();
    $dom = new \DOMDocument();
    @$dom->loadHTML($html);
    $xpath = new \DOMXPath($dom);
    check($xpath->query('//input[@id="email_reply_to" and @aria-invalid="true" and @aria-describedby="email_reply_to_error" and @value="invalid-address"]')->length === 1, 'Invalid field lost its value or accessible error association');
    check($xpath->query('//input[@id="email_reply_to" and contains(@class,"is-invalid")]')->length === 1, 'Invalid field border missing');
    check($xpath->query('//div[@id="email_reply_to_error" and @role="alert"]')->length === 1, 'Inline warning missing');
    check($xpath->query('//input[@id="email_reply_to"]/preceding-sibling::*[2][@id="email_reply_to_error"]')->length === 1, 'Warning must appear above the field label');
    check($xpath->query('//input[@id="email_from_email" and @aria-invalid]')->length === 0, 'Unrelated field marked invalid');
    check($xpath->query('//select[@name="email_delivery_default"]/option')->length === 2, 'Default system options missing');
    check($xpath->query('//form[contains(@action,"settings.php?tab=email")]')->length === 1, 'Mail form must submit to Settings Email tab');
    check($xpath->query('//input[@name="email_subject_suffix" and @maxlength="120"]')->length===1,'Suffix control missing');
    check($xpath->query('//input[@name="email_subject_prefix"]/parent::div/following-sibling::div[1]/input[@name="email_subject_suffix"]')->length===1,'Suffix not beside prefix');
    check($xpath->query('//input[@name="settings_section" and @value="email"]')->length === 1, 'Mail settings section marker missing');

    check($xpath->query('//select[@name="test_system"]/option')->length === 2, 'Test system options missing');
    foreach (emailDeliveryTypes() as $kind => $label) {
        check($xpath->query('//select[@name="email_routes[' . $kind . ']"]/option')->length === 3, 'Routing control missing: ' . $kind);
    }
    check($xpath->query('//input[@name="email_ses_region" and @value="eu-north-1"]')->length === 1, 'SES region missing');
    check(!str_contains($html, 'fixture-ses-secret') && !str_contains($html, 'fixture-truska-secret'), 'Settings template exposed a password');
    foreach ([['ses', null, 'ses'], ['truska', null, 'truska'], ['ses', 'truska', 'truska'], ['truska', 'ses', 'ses']] as [$default, $choice, $expected]) {
        $emailSettings = array_replace($base, ['email_delivery_default'=>$default]);
        $_POST = $choice === null ? [] : ['test_system'=>$choice];
        ob_start();
        eval('namespace DeliveryFixture; ' . substr($template, $start, $end - $start));
        $testHtml = ob_get_clean();
        @$dom->loadHTML($testHtml);
        $testXpath = new \DOMXPath($dom);
        check($testXpath->query('//select[@name="test_system"]/option[@selected and @value="'.$expected.'"]')->length === 1, 'Test system must follow saved default or explicit choice');
        check($testXpath->query('//select[@name="test_system"]/option')->length === 2, 'Test system choices lost');
    }
    echo "PASS: email routing, separate credentials/senders, defaults, all message kinds, tests, redirect, logs, attachments and failure isolation. No emails sent.\n";
}
