<?php
declare(strict_types=1);
namespace {
    if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
    require dirname(__DIR__,2).'/helpers.php';
    require dirname(__DIR__,2).'/campaign_reporting.php';
    require dirname(__DIR__,2).'/admin/campaign_navigation.php';
}
namespace CampaignSectionsFixture {
    use PDO;
    use RuntimeException;
    function check(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
    function admin_layout_start(...$args):void{}
    function admin_layout_end():void{}
    function render_campaign_navigation(...$args):void{}
    function getSiteSettings(PDO $pdo):array{return ['campaign_live_sending_enabled'=>'1'];}
    function emailCampaignLocalNow():\DateTimeImmutable{return new \DateTimeImmutable('2026-12-11 12:00:00',new \DateTimeZone('Europe/London'));}
    $pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    $pdo->exec('CREATE TABLE events(id INTEGER,title TEXT)');
    $pdo->exec('CREATE TABLE email_campaign_templates(id INTEGER,template_key TEXT,name TEXT,is_active INTEGER)');
    $pdo->exec('CREATE TABLE email_campaigns(id INTEGER,name TEXT,campaign_type TEXT,status TEXT,scheduled_at TEXT,event_id INTEGER,recipient_count INTEGER,sent_count INTEGER,started_at TEXT)');
    $insert=$pdo->prepare('INSERT INTO email_campaigns VALUES(?,?,?,?,?,NULL,0,0,NULL)');
    foreach(['draft','scheduled','sending','paused'] as $i=>$status)$insert->execute([$i+1,'Pending '.$status,'event_entries_closing',$status,'2026-12-14 09:30:00']);
    for($i=1;$i<=52;$i++)$insert->execute([100+$i,'History '.$i,'event_entries_closing',['sent','cancelled','failed'][$i%3],sprintf('2026-11-%02d 09:30:00',1+($i%28))]);
    $pdo->exec("INSERT INTO email_campaign_templates VALUES(1,'weekly_ride_notice','Weekly fixture',1)");
    $controllerSource=file_get_contents(dirname(__DIR__,2).'/admin/campaigns.php');$controllerSource=substr($controllerSource,strpos($controllerSource,'$automatedTypes='));
    $roleKey='admin';$cases=[['pending',1,4],['completed',1,25],['completed',2,25],['completed',99,2],['setup',1,0],['bad',1,4]];
    foreach($cases as [$casePanel,$requestedPage,$expectedRows]) {
        $_GET=['tab'=>'automatic','panel'=>$casePanel,'page'=>$requestedPage];
        ob_start();eval('namespace CampaignSectionsFixture; '.$controllerSource);$html=ob_get_clean();
        $dom=new \DOMDocument();@$dom->loadHTML($html);$xpath=new \DOMXPath($dom);
        check($xpath->query('//nav[@aria-label="Automatic campaign sections"]//a')->length===3,'Expected three section tabs');
        check($xpath->query('//nav[@aria-label="Automatic campaign sections"]//ul[contains(@class,"admin-tabs")]')->length===1,'Section tabs must use shared Admin styling');
        check($xpath->query('//nav[@aria-label="Automatic campaign sections"]//a[@aria-current="page"]')->length===1,'Expected one active section');
        check(count($automatedRows)===$expectedRows,'Wrong row count or pagination');
        if($casePanel==='setup') {
            check(str_contains($html,'Weekly fixture')&&!str_contains($html,'<th>Scheduled for (UK)</th>'),'Setup mixed with send lists');
            check(str_contains($html,'panel%3Dsetup'),'Template return loses setup');
        } else {
            foreach($automatedRows as $row)check(in_array($row['status'],['sent','cancelled','failed'],true)===($casePanel==='completed'),'History and pending mixed');
            check(!str_contains($html,'Weekly fixture'),'Setup leaked into send list');
            if($casePanel==='completed') {
                check($automaticPage===min(3,$requestedPage),'Page not clamped');
                check(str_contains($html,'52 completed occurrences')&&str_contains($html,'panel%3Dcompleted%26page%3D'.$automaticPage),'Completed count/return page missing');
                check(str_contains($html,'Cleared historical counters'),'Historical evidence explanation missing');
            }
        }
    }
    foreach(['pending','completed','setup'] as $panel) {
        $url='campaigns.php?tab=automatic&panel='.$panel.($panel==='completed'?'&page=3':'');
        check(\campaign_navigation_return($url)===$url,'Return navigation lost section/page');
    }
    check(\campaign_navigation_return('campaigns.php?tab=automatic&panel=bad&page=9')==='campaigns.php?tab=automatic','Invalid section not removed');
    echo "PASS: three separate automatic campaign sections, pending/history status grouping, 25-row pagination and clamping, setup isolation, historical warning and section/page return navigation. In-memory synthetic data only; no mail.\n";
}
