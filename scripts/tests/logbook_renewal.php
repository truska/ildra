<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__, 2) . '/cms.php';
$checks = 0;
foreach (['11-01', '09-15', '12-01'] as $rollover) {
    $settings = ['membership_next_year_from' => $rollover];
    $boundary = new DateTimeImmutable('2026-' . $rollover, new DateTimeZone('Europe/London'));
    foreach ([$boundary->modify('-1 day'), $boundary, $boundary->modify('+1 day')] as $date) {
        $year = $date < $boundary ? 2026 : 2027;
        if (horse_logbook_purchase_year($settings, $date) !== $year || membership_purchase_year($settings, $date) !== $year) throw new RuntimeException('Purchase year mismatch');
        foreach ([[], [['valid_year'=>2026,'status'=>'active']], [['valid_year'=>2027,'status'=>'active']], [['valid_year'=>2023,'status'=>'expired']]] as $rows) {
            $state = horse_logbook_renewal_state($rows, $settings, $date);
            $hasRequired = (bool)array_filter($rows, static fn($row) => $row['valid_year'] === $year && $row['status'] === 'active');
            $label = !$rows ? 'Buy Logbook' : ($hasRequired ? 'Current Logbook' : 'Renew Logbook');
            if ($state['action_label'] !== $label || $state['action_enabled'] !== !$hasRequired) throw new RuntimeException('Wrong renewal action: ' . $date->format('Y-m-d'));
            if ($rows && !$hasRequired && $rows[0]['valid_year'] < $year && $state['label'] !== 'Renewal due') throw new RuntimeException('Missing renewal due status');
            if ($hasRequired && $state['label'] !== '[' . $year . ']') throw new RuntimeException('Valid status must show purchased year');
            $checks++;
        }
    }
}
echo "Logbook renewal: $checks date/history combinations passed.\n";
