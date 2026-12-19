<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }


require_once __DIR__ . '/../../app_config.php';
require dirname(__DIR__, 2) . '/db.php';
require dirname(__DIR__, 2) . '/helpers.php';
require dirname(__DIR__, 2) . '/cms.php';
$config = loadAppConfig();
$alerts = [];
$pdo = createPdo($config, $alerts);
if (!$pdo) throw new RuntimeException('Database unavailable.');

// Shadow production tables: neither product configuration nor purchases change.
foreach (['horses', 'horse_qualifications', 'horse_logbook_types', 'horse_logbook_purchases', 'site_settings'] as $table) {
    $schema = $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1];
    $pdo->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', $schema));
}
ensureHorsesTables($pdo);
$pdo->exec("INSERT INTO horses (id,owner_user_id,name) VALUES (999999,2,'Number test'),(999998,2,'Second horse')");
$pdo->exec("INSERT INTO horse_logbook_types (id,name,cost,status,valid_year)
    VALUES (1,'Horse Logbook',7.50,'published',2020)");
$settings = ['membership_next_year_from' => '11-01'];
foreach (['2026-10-31' => 2026, '2026-11-01' => 2027, '2027-11-01' => 2028] as $date => $year) {
    $type = fetchPurchasableHorseLogbookType($pdo, $settings, new DateTimeImmutable($date));
    if (!$type || (int)$type['id'] !== 1 || (int)$type['valid_year'] !== $year) {
        throw new RuntimeException('Product rollover failed on ' . $date);
    }
}
if ((int)$pdo->query('SELECT valid_year FROM horse_logbook_types WHERE id=1')->fetchColumn() !== 2020) {
    throw new RuntimeException('Stored product year changed.');
}
echo "One unchanged product covers successive renewal years: passed\n";

$year = horse_logbook_purchase_year(getSiteSettings($pdo));
$purchase = ['horse_id' => 999999, 'logbook_type_id' => 1, 'valid_year' => $year, 'amount' => '7.50'];
if (!saveHorseLogbookPurchase($pdo, $purchase, $alerts)) {
    throw new RuntimeException('Purchase failed: ' . json_encode($alerts));
}
if ((int)$pdo->query('SELECT valid_year FROM horse_logbook_purchases')->fetchColumn() !== $year) {
    throw new RuntimeException('Incorrect purchase year.');
}
if ((int)$pdo->query('SELECT logbook_number FROM horses WHERE id=999999')->fetchColumn() !== 1001) throw new RuntimeException('First number must be 1001.');
if ($pdo->query('SELECT purchase_kind FROM horse_logbook_purchases WHERE horse_id=999999')->fetchColumn() !== 'new') throw new RuntimeException('First logbook not classified new.');
// Simulate a gap in annual renewals, retaining the permanent horse number.
$pdo->exec('UPDATE horse_logbook_purchases SET valid_year=valid_year-3');
if (!saveHorseLogbookPurchase($pdo, $purchase, $alerts)) throw new RuntimeException('Renewal failed.');
if ($pdo->query('SELECT purchase_kind FROM horse_logbook_purchases WHERE horse_id=999999 ORDER BY valid_year DESC LIMIT 1')->fetchColumn() !== 'renewal') throw new RuntimeException('Renewal after a gap not recorded.');
if ((int)$pdo->query('SELECT logbook_number FROM horses WHERE id=999999')->fetchColumn() !== 1001) throw new RuntimeException('Renewal changed number.');
if (!saveHorseLogbookPurchase($pdo, array_replace($purchase,['horse_id'=>999998]), $alerts)) throw new RuntimeException('Second horse failed.');
if ((int)$pdo->query('SELECT logbook_number FROM horses WHERE id=999998')->fetchColumn() !== 1002) throw new RuntimeException('Second number incorrect.');
$before = $pdo->query("SELECT setting_value FROM site_settings WHERE setting_key='next_horse_logbook_number'")->fetchColumn();
$alerts = [];
if (saveHorseLogbookPurchase($pdo, $purchase, $alerts)) throw new RuntimeException('Duplicate accepted.');
if ($pdo->query("SELECT setting_value FROM site_settings WHERE setting_key='next_horse_logbook_number'")->fetchColumn() !== $before) throw new RuntimeException('Duplicate consumed a number.');
$pdo->beginTransaction();
$pdo->exec('DELETE FROM horse_logbook_purchases WHERE horse_id=999998');
$pdo->exec('UPDATE horses SET logbook_number=NULL WHERE id=999998');
if (!saveHorseLogbookPurchase($pdo, array_replace($purchase,['horse_id'=>999998]), $alerts)) throw new RuntimeException('Nested purchase failed.');
$pdo->rollBack();
if ((int)$pdo->query('SELECT logbook_number FROM horses WHERE id=999998')->fetchColumn() !== 1002) throw new RuntimeException('Rollback lost number.');
echo "Permanent numbers, renewal after a gap, sequential allocation and rollback: passed\n";
// Imported/older rows lack a purchase-time classification but still establish renewal history.
$pdo->exec('DELETE FROM horse_logbook_purchases WHERE horse_id=999998');
$pdo->prepare("INSERT INTO horse_logbook_purchases(horse_id,logbook_type_id,valid_year,amount,status) VALUES(999998,0,?,0,'expired')")->execute([$year-4]);
$alerts=[];
if (!saveHorseLogbookPurchase($pdo,array_replace($purchase,['horse_id'=>999998]),$alerts)) throw new RuntimeException('Imported renewal failed.');
if ($pdo->query('SELECT purchase_kind FROM horse_logbook_purchases WHERE horse_id=999998 ORDER BY valid_year DESC LIMIT 1')->fetchColumn() !== 'renewal') throw new RuntimeException('Imported history ignored.');
if ($pdo->query('SELECT purchase_kind FROM horse_logbook_purchases WHERE horse_id=999998 ORDER BY valid_year LIMIT 1')->fetchColumn() !== null) throw new RuntimeException('Historical record was backfilled.');
if (horseLogbookPurchaseKind($pdo,999998,$year-5)!=='new') throw new RuntimeException('Later years incorrectly establish earlier renewal.');
echo "Stored new/renewal, imported history, gaps and unchanged historical classification: passed\n";

$alerts = [];
if (saveHorseLogbookPurchase($pdo, array_replace($purchase, ['valid_year' => $year - 1]), $alerts)) {
    throw new RuntimeException('Wrong purchase year accepted.');
}
$pdo->exec("UPDATE horse_logbook_types SET status='draft' WHERE id=1");
if (fetchPurchasableHorseLogbookType($pdo, $settings)) throw new RuntimeException('Draft offered for sale.');
echo "Purchase year, duplicate protection and draft availability: passed\n";
