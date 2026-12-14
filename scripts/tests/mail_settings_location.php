<?php
declare(strict_types=1);
namespace {
    if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
    require dirname(__DIR__,2).'/helpers.php';
    require dirname(__DIR__,2).'/email.php';
    require dirname(__DIR__,2).'/admin/campaign_navigation.php';
}
namespace MailLocationFixture {
    use PDO;
    use RuntimeException;
    final class Redirect extends RuntimeException {public int $status; public function __construct(string $message,int $status){parent::__construct($message);$this->status=$status;}}
    final class State {public static array $saved=[];public static array $audits=[];public static int $loads=0;public static int $sends=0;}
    final class OfflinePDO extends PDO {public function __construct(){}}
    function check(bool $ok,string $why):void{if(!$ok)throw new RuntimeException($why);}
    function header(string $header,bool $replace=true,int $response_code=0):void{throw new Redirect($header,$response_code);}
    function roleIsSuperadminOrDeveloper(string $role):bool{return in_array($role,['developer','superadmin'],true);}
    function ensureEmailTables(PDO $pdo):void{State::$loads++;}
    function getEmailSettings(PDO $pdo):array{return array_replace(\defaultEmailSettings(),['email_subject_suffix'=>'Dev','email_from_name'=>'Fixture','email_from_email'=>'fixture@example.invalid','email_delivery_default'=>'ses']);}
    function emailSesSettings(array $settings):array{return array_replace($settings,['email_smtp_host'=>'smtp.example.invalid','email_smtp_username'=>'fixture','email_smtp_password'=>'fixture']);}
    function getSiteSettings(PDO $pdo):array{return ['hero_title'=>'Fixture'];}
    function saveEmailSettings(PDO $pdo,array $data,array &$alerts):bool{State::$saved=$data;return true;}
    function adminAuditSettingsOperation(PDO $pdo,array $actor,string $scope,callable $snapshot,callable $operation):bool{State::$audits[]=[$scope,$actor['id']];$snapshot();return $operation();}
    function send_logged_email(...$args):bool{State::$sends++;throw new RuntimeException('Unexpected transport in location test');}
    $pdo=new OfflinePDO();
    $controllerSource=file_get_contents(dirname(__DIR__,2).'/admin/email_settings_controller.php');
    $controllerSource=preg_replace('/^<\?php\s*declare\(strict_types=1\);/','',$controllerSource);
    $settingsSource=file_get_contents(dirname(__DIR__,2).'/admin/settings.php');
    $start=strpos($settingsSource,'$settingsRole =');$end=strpos($settingsSource,'$siteSettings = getSiteSettings($pdo);',$start);
    $permissionSource=substr($settingsSource,$start,$end-$start);
    $permissionSource=str_replace("require __DIR__.'/email_settings_controller.php';","eval('namespace MailLocationFixture; '.\$controllerSource);",$permissionSource);
    foreach(['developer','superadmin','admin','manager','organiser'] as $role) {
        $currentUser=['id'=>91,'role'=>$role];$alerts=[];$_GET=['tab'=>'email'];$_POST=[];$_SERVER['REQUEST_METHOD']='GET';State::$loads=0;http_response_code(200);
        eval('namespace MailLocationFixture; '.$permissionSource);
        check((State::$loads===1)===in_array($role,['developer','superadmin'],true),'Mail permission changed');
        $_SERVER['REQUEST_METHOD']='POST';$_POST=['action'=>'send_test','settings_section'=>'email','test_to'=>'invalid'];
        eval('namespace MailLocationFixture; '.$permissionSource);
        if(in_array($role,['developer','superadmin'],true)) check(isset($fieldErrors['test_to']),'Mail validation not preserved');
        else check(http_response_code()===403,'Unauthorised mail submission accepted');
    }
    $currentUser=['id'=>91,'role'=>'developer'];$alerts=[];$_GET=['tab'=>'email','return'=>'email.php?page=3&filter_status=failed'];
    $_POST=['action'=>'save_settings','settings_section'=>'email','email_enabled'=>'1','email_subject_suffix'=>'Dev','email_from_name'=>'Fixture','email_from_email'=>'fixture@example.invalid','email_delivery_default'=>'ses','email_cc_default'=>'cc@example.invalid','email_bcc_default'=>'bcc@example.invalid'];
    try{eval('namespace MailLocationFixture; '.$permissionSource);throw new RuntimeException('Save did not redirect');}catch(Redirect $e){check($e->getMessage()==='Location: settings.php?tab=email&return=email.php%3Fpage%3D3%26filter_status%3Dfailed','Save lost destination/history return');}
    check(State::$audits===[['live_email',91]],'Mail audit scope/actor changed');
    check(State::$saved['email_cc_default']==='cc@example.invalid'&&State::$saved['email_bcc_default']==='bcc@example.invalid'&&State::$saved['email_delivery_default']==='ses','Mail fields not saved');
    check(State::$saved['email_subject_suffix']==='Dev','Controller dropped subject suffix');
    check(State::$sends===0,'Location test attempted email');
    // Old menu/bookmark URL redirects, preserving already-open POST requests.
    $legacy=file_get_contents(dirname(__DIR__,2).'/admin/email.php');$start=strpos($legacy,"if ($"."view === 'settings') {");$end=strpos($legacy,"admin_layout_start('Email'",$start);$legacy=substr($legacy,$start,$end-$start);$view='settings';
    foreach(['GET'=>302,'POST'=>307] as $method=>$code){$_SERVER['REQUEST_METHOD']=$method;try{eval('namespace MailLocationFixture; '.$legacy);throw new RuntimeException('Legacy route did not redirect');}catch(Redirect $e){check($e->status===$code&&str_contains($e->getMessage(),'settings.php?tab=email'),'Legacy settings compatibility failed');}}
    check(\campaign_navigation_return('settings.php?tab=email')==='settings.php?tab=email','Email settings log return not allowed');
    check(\campaign_navigation_return('settings.php?tab=global')===null,'Unrelated settings return accepted');
    check(\campaign_navigation_back_label('settings.php?tab=email')==='Back to Email settings','New settings Back label missing');
    $emailSource=file_get_contents(dirname(__DIR__,2).'/admin/email.php');
    check(str_contains($emailSource,'/settings.php?tab=email&amp;return=')&&str_contains($emailSource,'>Email Settings</a>'),'Email History shortcut lost');
    // The actual Email tab renders the shared mail form first, with campaign controls below.
    $start=strpos($settingsSource,"<?php if ($"."canManageCampaignEmail): ?><div class=\"tab-pane fade <?php echo $"."activeSettingsTab === 'email'");
    $end=strpos($settingsSource,"    <div class=\"tab-pane fade <?php echo $"."activeSettingsTab === 'global'",$start);
    $tabSource=substr($settingsSource,$start,$end-$start);
    $emailTabOriginal=$tabSource;
    $tabSource=str_replace("require __DIR__.'/email_settings_form.php';", "echo '<div id=\"mail-form-fixture\">Mail form</div>';",$tabSource);
    $canManageCampaignEmail=true;$activeSettingsTab='email';$siteSettings=[];
    foreach([true,false] as $canManageMailSettings){ob_start();eval('namespace MailLocationFixture; ?>'.$tabSource);$html=ob_get_clean();
        check(str_contains($html,'Save Campaign Settings'),'Campaign controls missing');
        check(str_contains($html,'id="mail-form-fixture"')===$canManageMailSettings,'Mail visibility wrong');
        if($canManageMailSettings)check(strpos($html,'id="mail-form-fixture"')<strpos($html,'Campaign settings'),'Mail must precede campaigns');
    }
    if(isset($argv[1])) {
        $fixtureDir=realpath($argv[1]);check($fixtureDir!==false&&str_starts_with($fixtureDir,'/tmp/'),'Fixture directory must be under /tmp');
        $_SERVER['REQUEST_METHOD']='GET';$_GET=['tab'=>'email'];$_POST=[];$alerts=[];$canManageMailSettings=true;$adminBase='/admin';
        eval('namespace MailLocationFixture; '.$controllerSource);
        $formSource=file_get_contents(dirname(__DIR__,2).'/admin/email_settings_form.php');
        $combinedSource=str_replace("require __DIR__.'/email_settings_form.php';","eval('namespace MailLocationFixture; ?>'.\$formSource);",$emailTabOriginal);
        ob_start();eval('namespace MailLocationFixture; ?>'.$combinedSource);$combinedHtml=ob_get_clean();
        file_put_contents($fixtureDir.'/email-settings.html','<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css"></head><body><main class="container py-4"><div class="tab-content">'.$combinedHtml.'</div></main></body></html>');
    }
    echo "PASS: Settings Email tab placement, separate mail permissions and POST dispatch, invalid test validation without transport, audit/save fields, History return, old GET/POST redirects and new log return allowlist. Offline only; no database or email.\n";
}
