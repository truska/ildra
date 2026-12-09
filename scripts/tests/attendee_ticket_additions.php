<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
require_once __DIR__ . '/../../app_config.php';
require dirname(__DIR__,2).'/helpers.php';require dirname(__DIR__,2).'/db.php';require dirname(__DIR__,2).'/cms.php';
function additionCheck(bool $ok,string $message):void{if(!$ok)throw new RuntimeException($message);}
class TicketAdditionTestPDO extends LoggedPDO
{
    public bool $failLegacy=false;
    public function exec(string $sql):int|false{
        if($this->inTransaction()&&preg_match('/\bCREATE\b/i',$sql))throw new RuntimeException('Schema setup inside pricing transaction');
        return parent::exec(preg_replace('/CREATE\s+TABLE\s+IF\s+NOT\s+EXISTS/i','CREATE TEMPORARY TABLE IF NOT EXISTS',$sql));
    }
    public function query(string $sql,?int $mode=null,mixed ...$args):PDOStatement|false{
        if(str_contains($sql,"table_name IN ('ride_classes','ride_scheme_classes','ride_pricing_state','event_pricing_locks')"))$sql='SELECT 4';
        return parent::query($sql,$mode,...$args);
    }
    public function prepare(string $sql,array $options=[]):PDOStatement|false{
        if($this->failLegacy&&str_starts_with($sql,'UPDATE events SET classes_offered'))throw new PDOException('Fixture write failure');
        return parent::prepare($sql,$options);
    }
}
$config=loadAppConfig();$db=$config['db'];
$pdo=new TicketAdditionTestPDO('mysql:host='.$db['host'].';port='.($db['port']??3306).';dbname='.$db['name'].';charset=utf8mb4',$db['user'],$db['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
foreach(['event_types','events','event_pricing_rows'] as $table){$definition=$pdo->query('SHOW CREATE TABLE '.$table)->fetch(PDO::FETCH_NUM)[1];$pdo->exec(preg_replace('/^CREATE TABLE/','CREATE TEMPORARY TABLE',$definition));}
$pdo->exec('CREATE TEMPORARY TABLE ride_pricing_state(migration_key VARCHAR(100) PRIMARY KEY)');$pdo->exec("INSERT INTO ride_pricing_state VALUES('master-ride-classes-v1')");
$pdo->exec('CREATE TEMPORARY TABLE booking_items(id INT PRIMARY KEY,event_id INT,metadata TEXT,is_withdrawn INT DEFAULT 0)');
$pdo->exec("INSERT INTO event_types(id,name,form_profile) VALUES(7,'Ride','ride'),(8,'Dinner','attendees')");
$pdo->exec("INSERT INTO events(id,title,event_date,venue,status,event_type_id,entry_open_at,entry_close_at) VALUES
 (9001,'Booked Dinner Fixture',CURDATE()+INTERVAL 30 DAY,'Fixture','draft',8,NOW()+INTERVAL 10 DAY,NOW()+INTERVAL 20 DAY),
 (9002,'Booked Ride Fixture',CURDATE()+INTERVAL 30 DAY,'Fixture','draft',7,NOW()+INTERVAL 10 DAY,NOW()+INTERVAL 20 DAY),
 (9003,'Open Dinner Fixture',CURDATE()+INTERVAL 30 DAY,'Fixture','published',8,NOW()-INTERVAL 1 DAY,NOW()+INTERVAL 10 DAY)");
$pdo->exec("INSERT INTO event_pricing_rows(id,event_id,sort_order,class_name,class_code,price,rider_eligibility,enabled) VALUES(701,9001,10,'Adult Awards Dinner','ADULT',25,'all',1),(702,9001,20,'Disabled historical ticket','OLD',18,'all',0),(703,9002,10,'Ride class','RIDE',15,'all',1),(704,9003,10,'Adult Awards Dinner','ADULT',25,'all',1)");
$snapshot=['attendees'=>[['name'=>'Original Adult','ticket'=>['pricing_row_id'=>701,'label'=>'Adult Awards Dinner','price'=>25],'components'=>[['label'=>'Main','value'=>[['label'=>'Original meal']]]],'total'=>25]]];
$pdo->prepare('INSERT INTO booking_items(id,event_id,metadata) VALUES(1,9001,?),(2,9002,?)')->execute([json_encode($snapshot),json_encode(['rider_name'=>'Ride fixture','base_price'=>15])]);
$legacy=[['code'=>'ADULT','label'=>'Adult Awards Dinner','price'=>'£25.00']];$pdo->prepare('UPDATE events SET classes_offered=? WHERE id=9001')->execute([json_encode($legacy)]);
additionCheck(eventPricingLocked($pdo,9001)&&eventPricingLocked($pdo,9002)&&eventPricingLocked($pdo,9003),'Fixtures did not exercise booking/open locks');
$existing=$pdo->query('SELECT * FROM event_pricing_rows ORDER BY id')->fetchAll();$bookings=$pdo->query('SELECT * FROM booking_items ORDER BY id')->fetchAll();
$alerts=[];$input=['ticket_name'=>"Child's Dinner",'ticket_code'=>'CHILD','ticket_price'=>'11.90','ticket_enabled'=>'1'];
$id=addEventAttendeeTicket($pdo,9001,$input,$alerts);additionCheck($id!==null&&!$alerts,'New ticket rejected on booked event: '.json_encode($alerts));
foreach($existing as $row){$s=$pdo->prepare('SELECT * FROM event_pricing_rows WHERE id=?');$s->execute([$row['id']]);additionCheck($s->fetch()===$row,'Existing ticket ID/price/availability/metadata changed');}
additionCheck($pdo->query('SELECT * FROM booking_items ORDER BY id')->fetchAll()===$bookings,'Booking snapshots changed');
$row=$pdo->query('SELECT * FROM event_pricing_rows WHERE id='.(int)$id)->fetch();additionCheck($row['class_code']==='CHILD'&&(float)$row['price']===11.90&&(int)$row['event_id']===9001,'Child price/identity not retained');
$classes=json_decode($pdo->query('SELECT classes_offered FROM events WHERE id=9001')->fetchColumn(),true);additionCheck($classes[0]===$legacy[0]&&$classes[1]['code']==='CHILD','Legacy class snapshot was replaced');
$count=(int)$pdo->query('SELECT COUNT(*) FROM event_pricing_rows')->fetchColumn();
foreach([$input,array_replace($input,['ticket_code'=>'child','ticket_name'=>'Different']),array_replace($input,['ticket_code'=>'OTHER','ticket_name'=>'Adult Awards Dinner']),array_replace($input,['event_row_price'=>['id701'=>'1.00']]),array_replace($input,['ticket_code'=>'BAD','ticket_price'=>'-1']),array_replace($input,['ticket_code'=>'BAD','ticket_price'=>'11.901'])] as $bad){$alerts=[];additionCheck(addEventAttendeeTicket($pdo,9001,$bad,$alerts)===null&&(bool)$alerts,'Duplicate/forged/invalid ticket accepted');}
additionCheck((int)$pdo->query('SELECT COUNT(*) FROM event_pricing_rows')->fetchColumn()===$count,'Failed add inserted a row');
$alerts=[];additionCheck(addEventAttendeeTicket($pdo,9002,$input,$alerts)===null,'Ride accepted an arbitrary new ticket');
$alerts=[];additionCheck(addEventAttendeeTicket($pdo,9003,$input,$alerts)!==null,'Open attendee event rejected new ticket');
$locked=fetchEventPricingRows($pdo,9001);$changed=$locked;$changed[0]['price']=27;
additionCheck(replaceEventPricingRows($pdo,9001,$changed),'Booked ticket repricing rejected');
additionCheck((float)fetchEventPricingRows($pdo,9001)[0]['price']===27.0,'Future ticket price not updated');
$deleted=array_slice($changed,1);additionCheck(replaceEventPricingRows($pdo,9001,$deleted),'Ticket withdrawal rejected');
additionCheck((int)$pdo->query('SELECT enabled FROM event_pricing_rows WHERE id=701')->fetchColumn()===0,'Withdrawal removed historical identity');
$ride=fetchEventPricingRows($pdo,9002);$originalRide=$ride[0];$ride[0]['price']=14;$ride[0]['class_name']='Changed 20km';
$ride[]=['sort_order'=>20,'class_name'=>'New 40km','class_code'=>'40KM','price'=>22,'enabled'=>1,'rider_eligibility'=>'all'];
additionCheck(replaceEventPricingRows($pdo,9002,$ride),'Booked ride changes rejected');
$source=file_get_contents(dirname(__DIR__,2).'/event.php');$start=strpos($source,'$eventPricingRows = $event ?');$end=strpos($source,'// Non-ride Event Types',$start);
$publicOptions=static function(PDO $pdo)use($source,$start,$end):array{$event=['id'=>9002,'classes_offered'=>json_encode([['code'=>'STALE','label'=>'Stale fallback','price'=>'99']])];$classOptions=[];eval(substr($source,$start,$end-$start));return $classOptions;};
$options=$publicOptions($pdo);additionCheck(count($options)===2&&$options[0]['label']==='Changed 20km'&&price_to_number($options[0]['price'])===14.0,'Public entry did not use changed future price/distance');
$updated=fetchEventPricingRows($pdo,9002);additionCheck(count($updated)===2&&(int)$updated[0]['id']===703&&(float)$updated[0]['price']===14.0,'Ride ID or new price incorrect');
$bad=$updated;$bad[0]['id']=701;additionCheck(!replaceEventPricingRows($pdo,9002,$bad),'Foreign event ID accepted');
$bad=$updated;$bad[]=$updated[0];additionCheck(!replaceEventPricingRows($pdo,9002,$bad),'Duplicate ID accepted');
additionCheck(fetchEventPricingRows($pdo,9002)===$updated,'Rejected save mutated rows');
$pdo->failLegacy=true;$bad=$updated;$bad[0]['class_name']='Rollback';additionCheck(!replaceEventPricingRows($pdo,9002,$bad),'Legacy failure not reported');$pdo->failLegacy=false;
additionCheck(fetchEventPricingRows($pdo,9002)===$updated,'Failed save was not atomic');
additionCheck(replaceEventPricingRows($pdo,9002,[]),'Withdrawing every distance rejected');
additionCheck((int)$pdo->query('SELECT COUNT(*) FROM event_pricing_rows WHERE event_id=9002 AND enabled=1')->fetchColumn()===0,'Withdrawn ride still available');
additionCheck(json_decode($pdo->query('SELECT classes_offered FROM events WHERE id=9002')->fetchColumn(),true)===[],'Stale fallback after withdrawing all');
additionCheck($publicOptions($pdo)===[],'Public entry resurrected a withdrawn distance from legacy fallback');
additionCheck(!replaceEventPricingRows($pdo,9002,$ride,true),'Initial pricing overwrote a booked catalogue');
$saved=saved_entry_class_options(['pricing_row_id'=>703,'class_code'=>'RIDE','class_label'=>'Original 15km','base_price'=>15,'rider_eligibility'=>'junior'],[],15);
additionCheck($saved[0]['label']==='Original 15km'&&$saved[0]['price_raw']===15.0&&$saved[0]['rider_eligibility']==='junior','Saved ride snapshot lost');
$copy=buildDuplicatedEventPricingRows($pdo,['id'=>9002,'event_type_id'=>0]);additionCheck(!isset($copy[0]['id'])&&$copy[0]['class_name']==='Changed 20km','Copy lost overrides or reused source ID');
$alerts=[];$parsed=parseEventPricingRowsFromPost(['event_row_class_name'=>['id703'=>'Ride'],'event_row_price'=>['id703'=>'14.00']],$alerts);additionCheck(!$alerts&&$parsed[0]['id']===703&&$parsed[0]['enabled']===0,'Parser lost ID or withdrawal');
$alerts=[];additionCheck(parseEventPricingRowsFromPost(['event_row_class_name'=>['id703'=>'Ride'],'event_row_price'=>['id703'=>'-1']],$alerts)===[]&&$alerts,'Invalid price accepted');
$pdo->failLegacy=true;$alerts=[];$before=(int)$pdo->query('SELECT COUNT(*) FROM event_pricing_rows')->fetchColumn();additionCheck(addEventAttendeeTicket($pdo,9001,array_replace($input,['ticket_code'=>'FAIL','ticket_name'=>'Rollback fixture']),$alerts)===null,'Failure was not reported');$pdo->failLegacy=false;
additionCheck((int)$pdo->query('SELECT COUNT(*) FROM event_pricing_rows')->fetchColumn()===$before,'Failed insert was not rolled back');
additionCheck($pdo->query('SELECT * FROM booking_items ORDER BY id')->fetchAll()===$bookings,'Later operations changed saved bookings');
$dir=$argv[1]??'';
if($dir&&is_dir($dir)&&str_starts_with(realpath($dir),'/tmp/')){
    $root=dirname(__DIR__,2);$pricingLocked=true;$event=['form_profile'=>'attendees'];$eventId=9001;$alerts=[];$_POST=[];$_SERVER['REQUEST_METHOD']='GET';
    ob_start();require $root.'/views/admin_add_attendee_ticket.php';$html=ob_get_clean();file_put_contents($dir.'/add-ticket.html','<!doctype html><html><body><fieldset disabled><input name="event_row_price[id701]" value="25.00"></fieldset>'.$html.'</body></html>');
    $pricingLocked=true;$event=['form_profile'=>'ride'];ob_start();require $root.'/views/admin_add_attendee_ticket.php';additionCheck(ob_get_clean()==='','Add ticket form shown for rides');
}
echo "PASS: booked/open attendee append at £11.90, every original row/ID/price/availability unchanged, booking snapshots untouched, duplicates/tampering rejected, flexible booked ride/ticket prices, withdrawals, stable IDs, foreign/duplicate rejection, atomic rollback, snapshot display, copy and price validation verified. Temporary tables only.\n";
