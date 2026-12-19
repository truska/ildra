<?php
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../finance.php';
require_once __DIR__ . '/../entry_credits.php';
require_once __DIR__ . '/../bookings_store.php';

$isAdmin = roleCanAccessAdmin((string)($currentUser['role'] ?? ''));
if (!$isAdmin) {
    header('Location: index.php');
    exit;
}

$eventId = isset($_GET['event_id']) ? (int)$_GET['event_id'] : 0;
$organiserView = !empty($_GET['organiser']);
$organiserReturn = [];
parse_str((string)($_GET['return_query'] ?? ''), $organiserReturn);
$organiserReturn = array_filter(array_intersect_key($organiserReturn, array_flip(['q', 'period', 'venue_filter', 'organiser_filter', 'sort', 'dir', 'p', 'per_page'])), 'is_scalar');
$organiserReturnQuery = http_build_query($organiserReturn);
$organiserContext = $organiserView ? '&organiser=1&return_query=' . rawurlencode($organiserReturnQuery) : '';
$entriesBackUrl = $organiserView ? 'ride_organiser.php?' . $organiserReturnQuery : 'events.php';

$sortKey = $_GET['sort'] ?? 'placed';
$sortDir = strtolower($_GET['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
$requestedPrint = (string)($_GET['print'] ?? '');
$printType = in_array($requestedPrint, ['organiser_list', 'rider_info_list'], true) ? $requestedPrint : ($requestedPrint === 'ride_list' ? 'organiser_list' : '');
$printMode = $printType !== '';

$sortFields = [
    'booking_ref' => 'b.booking_ref',
    'placed' => 'b.created_at',
    'contact' => 'b.contact_name',
    'entry' => 'bi.event_title',
    'class' => 'meta_class_label',
    'rider' => 'meta_rider_name',
    'horse' => 'meta_horse_name',
    'price' => 'bi.price',
];
$event = $eventId ? fetchEventById($pdo, $eventId) : null;
if ($event && !canAccessRideOrganiserEvent($currentUser, $event)) {
    http_response_code(403);
    exit('You do not have access to this event.');
}
$isAttendeeEvent = $event && (($event['form_profile'] ?? 'ride') === 'attendees');
$siteSettings = getSiteSettings($pdo);
$canCreditEntry = $pdo && entryCreditAllowed($pdo, $currentUser);
$entryCreditErrorId = 0;
if (empty($_SESSION['admin_entry_cancel_csrf'])) {
    $_SESSION['admin_entry_cancel_csrf'] = bin2hex(random_bytes(24));
}
$adminEntryCancelCsrf = (string)$_SESSION['admin_entry_cancel_csrf'];
$paymentRequestSummary=$_SESSION['entry_payment_request_summary']??null;unset($_SESSION['entry_payment_request_summary']);

// Ensure withdrawal columns exist before running entry list queries.
if ($pdo && $eventId > 0) {
    ensure_bookings_tables($pdo);
}

function sort_link_entries(int $eventId, string $key, string $label, string $currentKey, string $currentDir): string
{
    $dir = ($currentKey === $key && $currentDir === 'asc') ? 'desc' : 'asc';
    $arrow = '↕';
    if ($currentKey === $key) {
        $arrow = $currentDir === 'asc' ? '↑' : '↓';
    }
    global $organiserContext;
    $url = '?event_id=' . $eventId . '&sort=' . urlencode($key) . '&dir=' . urlencode($dir) . $organiserContext;
    return '<a class="text-decoration-none text-dark sort-link" href="' . h($url) . '">' . h($label) . '<span class="sort-arrow">' . h($arrow) . '</span></a>';
}

function fetch_entries_for_event(PDO $pdo, int $eventId, string $orderBy, string $orderDir, string $scope): array
{
    $orderDir = strtoupper($orderDir) === 'ASC' ? 'ASC' : 'DESC';
    $allowedCols = [
        'b.booking_ref',
        'b.created_at',
        'b.contact_name',
        'bi.event_title',
        'meta_class_label',
        'meta_rider_name',
        'meta_horse_name',
        'bi.price'
    ];
    if (!in_array($orderBy, $allowedCols, true)) {
        $orderBy = 'b.created_at';
    }
    $withdrawnClause = 'COALESCE(bi.is_withdrawn, 0) = 0';
    if ($scope === 'withdrawn') {
        $withdrawnClause = 'COALESCE(bi.is_withdrawn, 0) = 1';
    } elseif ($scope === 'all') {
        $withdrawnClause = '1=1';
    }
    $stmt = $pdo->prepare("
        SELECT
            bi.*,
            JSON_UNQUOTE(JSON_EXTRACT(bi.metadata, '$.class_label')) AS meta_class_label,
            JSON_UNQUOTE(JSON_EXTRACT(bi.metadata, '$.rider_name')) AS meta_rider_name,
            JSON_UNQUOTE(JSON_EXTRACT(bi.metadata, '$.horse_name')) AS meta_horse_name,
            b.booking_ref,
            b.created_at AS booking_created_at,
            b.user_id,
            b.contact_name,
            b.contact_email,
            b.contact_phone,
            credit_user.email AS credit_account_email,
            credit_user.first_name AS credit_first_name,credit_user.last_name AS credit_last_name
        FROM booking_items bi
        LEFT JOIN bookings b ON (bi.booking_id = b.new_id)
        LEFT JOIN users credit_user ON credit_user.id=b.user_id AND credit_user.is_archived=0
        WHERE bi.event_id = :eid
          AND $withdrawnClause
        ORDER BY $orderBy $orderDir, bi.id $orderDir
    ");
    $stmt->execute([':eid' => $eventId]);
    $rows = $stmt->fetchAll() ?: [];
    return array_map('hydrate_booking_item', $rows);
}

function format_fee_status(float $paid, float $due): array
{
    $diff = $paid - $due;
    if (abs($due) < 0.005 && abs($paid) < 0.005) {
        return ['label' => 'NIL (£0.00)', 'class' => 'fee-nil'];
    }
    if (abs($diff) < 0.005) {
        return ['label' => 'PAID (' . format_price($due) . ')', 'class' => 'fee-paid'];
    }
    if ($diff > 0) {
        return ['label' => 'OVERPAID by ' . format_price($diff), 'class' => 'fee-overpaid'];
    }
    return ['label' => 'UNDERPAID by ' . format_price(abs($diff)), 'class' => 'fee-underpaid'];
}

function entry_rosette_label(array $entry): string
{
    $meta = $entry['metadata'] ?? [];
    $components = is_array($meta['components'] ?? null) ? $meta['components'] : [];
    foreach ($components as $component) {
        if (!is_array($component)) {
            continue;
        }
        $name = trim((string)($component['name'] ?? $component['label'] ?? ''));
        if (strcasecmp($name, 'Rosette') !== 0) {
            continue;
        }
        $inputKind = (string)($component['input_kind'] ?? 'checkbox');
        if ($inputKind === 'quantity') {
            return max(0, (int)($component['quantity'] ?? $component['value'] ?? 0)) > 0 ? 'Yes' : 'No';
        }
        if ($inputKind === 'checkbox') {
            return 'Yes';
        }
        $value = trim((string)($component['value'] ?? ''));
        return $value !== '' ? 'Yes' : 'No';
    }
    return 'No';
}

function rider_name_parts(array $entry): array
{
    $meta = $entry['metadata'] ?? [];
    $rider = trim((string)($meta['rider_name'] ?? $entry['rider_name'] ?? ''));
    if ($rider === '') {
        return ['first' => '', 'surname' => ''];
    }
    $parts = preg_split('/\s+/', $rider) ?: [$rider];
    if (count($parts) === 1) {
        return ['first' => '', 'surname' => $parts[0]];
    }
    $surname = (string)array_pop($parts);
    $first = trim(implode(' ', $parts));
    return ['first' => $first, 'surname' => $surname];
}

$orderBy = $sortFields[$sortKey] ?? 'b.created_at';
$entries = ($event && $pdo) ? fetch_entries_for_event($pdo, $eventId, $orderBy, strtoupper($sortDir), 'active') : [];
$withdrawnEntries = ($event && $pdo) ? fetch_entries_for_event($pdo, $eventId, $orderBy, strtoupper($sortDir), 'withdrawn') : [];

$printNameOrder = ($_GET['name_order'] ?? '') === 'first' ? 'first' : 'surname';
$printEntries = $entries;
usort($printEntries, static function (array $a, array $b) use ($printNameOrder): int {
    $nameA = rider_name_parts($a);
    $nameB = rider_name_parts($b);
    $keys = $printNameOrder === 'first' ? ['first', 'surname'] : ['surname', 'first'];
    foreach ($keys as $key) {
        $compare = strcasecmp($nameA[$key], $nameB[$key]);
        if ($compare !== 0) return $compare;
    }
    return (int)($a['id'] ?? 0) <=> (int)($b['id'] ?? 0);
});

// Identify which withdrawn entries were also refunded (using finance transaction metadata.booking_item_id).
$withdrawnCount = 0;
$refundedCount = 0;
$refundedIds = [];
if ($event && $pdo) {
    try {
        $stmt = $pdo->prepare("SELECT id FROM booking_items WHERE event_id = :eid AND COALESCE(is_withdrawn, 0) = 1");
        $stmt->execute([':eid' => $eventId]);
        $withdrawnIdsAll = array_map('intval', array_column($stmt->fetchAll() ?: [], 'id'));
        $withdrawnCount = count($withdrawnIdsAll);

        if ($withdrawnIdsAll) {
            $placeholders = implode(',', array_fill(0, count($withdrawnIdsAll), '?'));
            $q = $pdo->prepare("
                SELECT JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.booking_item_id')) AS booking_item_id
                FROM finance_transactions
                WHERE type IN ('entry_refund','entry_stripe_refund','entry_credit')
                  AND JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.booking_item_id')) IN ($placeholders)
            ");
            $q->execute($withdrawnIdsAll);
            foreach ($q->fetchAll() ?: [] as $row) {
                $id = (int)($row['booking_item_id'] ?? 0);
                if ($id > 0) {
                    $refundedIds[$id] = true;
                }
            }
            $refundedCount = count($refundedIds);
        }
    } catch (PDOException $e) {
        $withdrawnCount = 0;
        $refundedCount = 0;
        $refundedIds = [];
    }
}

$bookingTotals = [];
if ($event && $pdo && ($entries || $withdrawnEntries)) {
    $refs = [];
    foreach (array_merge($entries, $withdrawnEntries) as $entry) {
        $ref = trim((string)($entry['booking_ref'] ?? ''));
        if ($ref !== '') {
            $refs[$ref] = true;
        }
    }
    if ($refs) {
        $placeholders = implode(',', array_fill(0, count($refs), '?'));
        $refValues = array_keys($refs);
        try {
            $stmt = $pdo->prepare("
                SELECT
                    b.booking_ref,
                    SUM(bi.price) AS total_all,
                    SUM(CASE WHEN COALESCE(bi.is_withdrawn, 0) = 0 THEN bi.price ELSE 0 END) AS total_active,
                    SUM(CASE WHEN COALESCE(bi.is_withdrawn, 0) = 1 THEN bi.price ELSE 0 END) AS total_withdrawn
                FROM booking_items bi
                LEFT JOIN bookings b ON bi.booking_id = b.new_id
                WHERE b.booking_ref IN ($placeholders)
                GROUP BY b.booking_ref
            ");
            $stmt->execute($refValues);
            foreach ($stmt->fetchAll() ?: [] as $row) {
                $ref = (string)($row['booking_ref'] ?? '');
                if ($ref === '') {
                    continue;
                }
                $bookingTotals[$ref] = [
                    'all' => (float)($row['total_all'] ?? 0),
                    'active' => (float)($row['total_active'] ?? 0),
                    'withdrawn' => (float)($row['total_withdrawn'] ?? 0),
                    'refund' => 0.0,
                ];
            }
        } catch (PDOException $e) {
            $bookingTotals = [];
        }
        if ($bookingTotals && ensure_finance_tables($pdo)) {
            try {
                $stmt = $pdo->prepare("
                    SELECT reference, SUM(ABS(amount)) AS refund_total
                    FROM finance_transactions
                    WHERE type IN ('entry_refund','entry_stripe_refund','entry_credit')
                      AND reference IN ($placeholders)
                    GROUP BY reference
                ");
                $stmt->execute($refValues);
                foreach ($stmt->fetchAll() ?: [] as $row) {
                    $ref = (string)($row['reference'] ?? '');
                    if ($ref !== '' && isset($bookingTotals[$ref])) {
                        $bookingTotals[$ref]['refund'] = (float)($row['refund_total'] ?? 0);
                    }
                }
            } catch (PDOException $e) {
                // ignore refund totals on failure
            }
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $event && $pdo) {
    ensure_bookings_tables($pdo);
    $action = $_POST['action'] ?? '';
    $itemId = isset($_POST['item_id']) ? (int)$_POST['item_id'] : 0;
    if ($action === 'credit_entry') {
        $token = (string)($_POST['credit_token'] ?? '');
        $expected = (string)($_SESSION['entry_credit_tokens'][$itemId] ?? '');
        if (!$canCreditEntry || $expected === '' || !hash_equals($expected,$token)) {
            $alerts[] = ['type'=>'danger','message'=>'This credit form has expired or you do not have permission. Please refresh the entry list.'];
        } else {
            $result = applyEntryCredit($pdo,$currentUser,$eventId,$itemId,(string)($_POST['credit_amount']??''),(string)($_POST['credit_reason']??''),$token,$alerts);
            if ($result) {
                unset($_SESSION['entry_credit_tokens'][$itemId]);
                $_SESSION['flash_success'] = format_price($result['credit_amount']) . ' credited to ' . $result['email'] . ' for booking ' . $result['booking_ref'] . '. The entry remains active.';
                header('Location: event_entries.php?event_id=' . $eventId . $organiserContext);
                exit;
            }
        }
        $entryCreditErrorId = $itemId;
    } elseif ($action === 'admin_cancel_entry') {
        $alerts = [];
        if (!hash_equals($adminEntryCancelCsrf, (string)($_POST['csrf'] ?? ''))) {
            $alerts[] = ['type' => 'danger', 'message' => 'Your cancellation form has expired. Please try again.'];
        }
        $row = $itemId > 0 ? fetch_entry_cancellation_record($pdo, $itemId) : null;
        if (!$row || (int)($row['event_id'] ?? 0) !== $eventId) {
            $alerts[] = ['type' => 'danger', 'message' => 'Entry not found.'];
        }
        if (!$alerts) {
            $actorName = trim((string)(($currentUser['first_name'] ?? '') . ' ' . ($currentUser['last_name'] ?? '')));
            if ($actorName === '') {
                $actorName = (string)($currentUser['email'] ?? 'Admin');
            }
            $method = (string)($_POST['cancellation_method'] ?? 'refund');
            $amount = price_to_number($_POST['cancellation_amount'] ?? 0);
            $reason = trim((string)($_POST['reason'] ?? ''));
            $result = cancel_event_entry($pdo, $config, $row, $method, $amount, $reason, (int)($currentUser['id'] ?? 0), $actorName, $alerts);
            if ($result) {
                $label = $result['method'] === 'credit' ? 'account credit' : 'Stripe refund';
                $alerts[] = ['type' => 'success', 'message' => 'Entry cancelled and ' . format_price((float)$result['amount']) . ' recorded as ' . $label . '.'];
            }
        }
        $_SESSION['flash_alerts'] = $alerts;
    } elseif ($itemId <= 0) {
        $_SESSION['flash_alerts'] = [['type' => 'danger', 'message' => 'Invalid entry.']];
    } else {
        $stmt = $pdo->prepare("
            SELECT bi.id, bi.price, COALESCE(bi.is_withdrawn, 0) AS is_withdrawn, bi.booking_id, b.booking_ref, b.user_id
            FROM booking_items bi
            LEFT JOIN bookings b ON bi.booking_id = b.new_id
            WHERE bi.id = :id
            LIMIT 1
        ");
        $stmt->execute([':id' => $itemId]);
        $row = $stmt->fetch();
        if (!$row) {
            $_SESSION['flash_alerts'] = [['type' => 'danger', 'message' => 'Entry not found.']];
        } elseif ((int)$row['is_withdrawn'] === 1) {
            $_SESSION['flash_alerts'] = [['type' => 'warning', 'message' => 'Entry is already withdrawn.']];
        } else {
            $alerts = [];
            if ($action === 'withdraw_refund') {
                $userId = (int)($row['user_id'] ?? 0);
                if ($userId <= 0) {
                    $alerts[] = ['type' => 'danger', 'message' => 'Cannot refund: booking has no user.'];
                } else {
                    $actorName = trim((string)(($currentUser['first_name'] ?? '') . ' ' . ($currentUser['last_name'] ?? '')));
                    if ($actorName === '') {
                        $actorName = (string)($currentUser['email'] ?? 'Admin');
                    }
                    $refundAmount = price_to_number($row['price'] ?? 0);
                    $refundNotes = 'Entry refunded and withdrawn by admin';
                    if ($actorName !== '') {
                        $refundNotes .= ' (' . $actorName . ')';
                    }
                    record_finance_transaction($pdo, [
                        'user_id' => $userId,
                        'type' => 'entry_refund',
                        'amount' => $refundAmount,
                        'reference' => (string)($row['booking_ref'] ?? null),
                        'notes' => $refundNotes,
                        'metadata' => [
                            'event_id' => $eventId,
                            'booking_item_id' => $itemId,
                            'actor_user_id' => (int)($currentUser['id'] ?? 0),
                            'actor_name' => $actorName,
                        ],
                    ], $alerts);
                }
            }
            if (!$alerts && ($action === 'withdraw' || $action === 'withdraw_refund')) {
                $upd = $pdo->prepare("
                    UPDATE booking_items
                    SET is_withdrawn = 1,
                        withdrawn_at = NOW(),
                        withdrawn_by_user_id = :by
                    WHERE id = :id
                    LIMIT 1
                ");
                $upd->execute([':by' => (int)($currentUser['id'] ?? 0), ':id' => $itemId]);
            }
            $_SESSION['flash_alerts'] = $alerts ?: [['type' => 'success', 'message' => 'Entry withdrawn.']];
        }
    }
    $redir = 'event_entries.php?event_id=' . $eventId . $organiserContext;
    $redir .= '&sort=' . urlencode((string)$sortKey) . '&dir=' . urlencode((string)$sortDir);
    if (!$entryCreditErrorId) {
        header('Location: ' . $redir);
        exit;
    }
}

$pageTitle = $event ? (string)($event['title'] ?? 'Event') : 'Event entries';

if ($event && $printMode) {
    $rideDateText = admin_display_date($event['event_date'] ?? null, 'Date TBC');
    $isRiderInfoPrint = $printType === 'rider_info_list';
    $printListTitle = $isRiderInfoPrint ? 'Entry Rider Info List' : 'Entry Organiser List';
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo h(($event['title'] ?? 'Event') . ' — ' . $printListTitle); ?></title>
    <style>
        @page {
            size: A4 portrait;
            margin: 12mm;
        }
        body {
            font-family: Arial, Helvetica, sans-serif;
            color: #111;
            margin: 0;
            font-size: 12px;
            line-height: 1.35;
        }
        .print-shell {
            width: 90%;
            max-width: 1100px;
            margin: 0 auto;
            padding: 14px 0 18px;
        }
        .print-actions {
            display: flex;
            justify-content: flex-end;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 14px;
        }
        .print-actions form { display: flex; align-items: center; gap: 6px; }
        .print-actions select { padding: 6px; font: inherit; }
        .organiser-table { table-layout: fixed; font-size: 11px; }
        .organiser-table th, .organiser-table td { padding: 5px 4px; overflow-wrap: anywhere; }
        .organiser-table tr { break-inside: avoid; }
        .print-actions a,
        .print-actions button {
            border: 1px solid #888;
            background: #fff;
            color: #111;
            padding: 7px 10px;
            font-size: 12px;
            text-decoration: none;
            cursor: pointer;
        }
        h1 {
            font-size: 20px;
            margin: 0 0 4px;
        }
        .header-row {
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            gap: 16px;
            margin-bottom: 14px;
        }
        .header-main {
            flex: 1 1 auto;
            min-width: 0;
        }
        .header-organiser {
            flex: 0 0 auto;
            text-align: right;
            font-size: 12px;
            white-space: nowrap;
        }
        .subtitle {
            margin: 0;
            font-size: 13px;
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            border: 1px solid #333;
            padding: 6px 7px;
            vertical-align: top;
        }
        th {
            text-align: left;
            background: #f2f2f2;
        }
        td.blank-col {
            height: 24px;
        }
        .small-note {
            margin-top: 8px;
            color: #444;
            font-size: 11px;
        }
        @media print {
            .print-shell {
                width: 100%;
                max-width: none;
                margin: 0;
                padding: 0;
            }
            .print-actions {
                display: none;
            }
        }
    </style>
</head>
<body>
    <div class="print-shell">
        <div class="print-actions">
            <?php if (!$isRiderInfoPrint): ?>
            <form method="get">
                <input type="hidden" name="event_id" value="<?php echo (int)$eventId; ?>">
                <input type="hidden" name="print" value="organiser_list">
                <?php if ($organiserView): ?>
                <input type="hidden" name="organiser" value="1">
                <input type="hidden" name="return_query" value="<?php echo h($organiserReturnQuery); ?>">
                <?php endif; ?>
                <label for="name-order">Name order</label>
                <select id="name-order" name="name_order" onchange="this.form.submit()">
                    <option value="surname" <?php echo $printNameOrder === 'surname' ? 'selected' : ''; ?>>Surname first</option>
                    <option value="first" <?php echo $printNameOrder === 'first' ? 'selected' : ''; ?>>First name first</option>
                </select>
            </form>
            <?php endif; ?>
            <button type="button" onclick="window.print()">Print</button>
            <button type="button" onclick="window.close()">Close Window</button>
        </div>

        <div class="header-row">
            <div class="header-main">
                <h1><?php echo h((string)($event['title'] ?? 'Event')); ?></h1>
                <div class="subtitle"><?php echo h($printListTitle); ?> · Ride date: <?php echo h($rideDateText); ?></div>
            </div>
            <?php if (!empty($event['organiser'])): ?>
                <div class="header-organiser">Ride Organiser: <?php echo h((string)$event['organiser']); ?></div>
            <?php endif; ?>
        </div>

        <table class="<?php echo $isRiderInfoPrint ? '' : 'organiser-table'; ?>">
            <thead>
                <?php if ($isRiderInfoPrint): ?>
                <tr>
                    <th style="width:18%;">First name</th>
                    <th style="width:18%;">Surname</th>
                    <th style="width:20%;">Phone</th>
                    <th style="width:24%;">Emergency contact name</th>
                    <th style="width:20%;">Emergency contact phone</th>
                </tr>
                <?php else: ?>
                <tr>
                    <th style="width:4%;">#</th>
                    <th style="width:14%;"><?php echo $printNameOrder === 'first' ? 'First name' : 'Surname'; ?></th>
                    <th style="width:14%;"><?php echo $printNameOrder === 'first' ? 'Surname' : 'First name'; ?></th>
                    <th style="width:18%;">Horse Name</th>
                    <th style="width:17%;">Class</th>
                    <th style="width:8%;">Rosette</th>
                    <th style="width:9%;" title="Arrived">Arrive</th>
                    <th style="width:8%;">Out</th>
                    <th style="width:8%;">In</th>
                </tr>
                <?php endif; ?>
            </thead>
            <tbody>
                <?php foreach ($printEntries as $index => $entry): ?>
                    <?php
                        $meta = $entry['metadata'] ?? [];
                        $nameParts = rider_name_parts($entry);
                        $horse = trim((string)($meta['horse_name'] ?? $entry['horse_name'] ?? ''));
                        $classLabel = trim((string)($meta['class_label'] ?? $entry['class_label'] ?? ''));
                        $rosetteLabel = entry_rosette_label($entry);
                        $phone = trim((string)($meta['contact_phone'] ?? $entry['contact_phone'] ?? ''));
                        $emergencyContactName = trim((string)($meta['emergency_contact_name'] ?? ''));
                        $emergencyContactPhone = trim((string)($meta['emergency_contact_phone'] ?? ''));
                    ?>
                    <?php if ($isRiderInfoPrint): ?>
                    <tr>
                        <td><?php echo h($nameParts['first'] !== '' ? $nameParts['first'] : '—'); ?></td>
                        <td><?php echo h($nameParts['surname'] !== '' ? $nameParts['surname'] : '—'); ?></td>
                        <td><?php echo h($phone !== '' ? $phone : '—'); ?></td>
                        <td><?php echo h($emergencyContactName !== '' ? $emergencyContactName : '—'); ?></td>
                        <td><?php echo h($emergencyContactPhone !== '' ? $emergencyContactPhone : '—'); ?></td>
                    </tr>
                    <?php else: ?>
                    <tr>
                        <td><?php echo (int)($index + 1); ?></td>
                        <?php foreach ($printNameOrder === 'first' ? ['first', 'surname'] : ['surname', 'first'] as $nameKey): ?>
                        <td><?php echo h($nameParts[$nameKey] !== '' ? $nameParts[$nameKey] : '—'); ?></td>
                        <?php endforeach; ?>
                        <td><?php echo h($horse !== '' ? $horse : '—'); ?></td>
                        <td><?php echo h($classLabel !== '' ? $classLabel : '—'); ?></td>
                        <td><?php echo h($rosetteLabel); ?></td>
                        <td class="blank-col"></td>
                        <td class="blank-col"></td>
                        <td class="blank-col"></td>
                    </tr>
                    <?php endif; ?>
                <?php endforeach; ?>
                <?php if (!$printEntries): ?>
                    <tr>
                        <td colspan="<?php echo $isRiderInfoPrint ? 5 : 9; ?>">No accepted entries yet.</td>
                    </tr>
                <?php endif; ?>
            </tbody>
        </table>
        <div class="small-note">This print view is suitable for A4 portrait and can also be saved as PDF from the browser print dialog.</div>
    </div>
</body>
</html>
<?php
    exit;
}

admin_layout_start($pageTitle, $organiserView ? 'ride_organiser' : 'events');
?>
<style>
    .entries-card { border-radius: 18px; border: 1px solid rgba(0,0,0,0.06); background: #fff; box-shadow: 0 14px 40px rgba(0,0,0,0.06); }
    .entries-table thead th { background: #f5f7f3; text-transform: uppercase; font-size: 0.9rem; letter-spacing: 0.03em; }
    .entries-table td { vertical-align: middle; }
    .sort-link { display: inline-flex; align-items: center; gap: 0.35rem; }
    .sort-arrow { display: inline-block; width: 1ch; text-align: center; color: #888; }
    .withdrawn-row { opacity: 0.75; }
    .fee-badge { display: inline-flex; align-items: center; gap: 0.35rem; padding: 0.35rem 0.6rem; border-radius: 999px; font-weight: 700; letter-spacing: 0.02em; white-space: nowrap; }
    .fee-paid { background: #1f7c24; color: #fff; }
    .fee-nil { background: #f3f4f6; color: #111827; border: 1px solid rgba(0,0,0,0.08); }
    .fee-overpaid { background: #f3f4f6; color: #111827; border: 1px solid rgba(0,0,0,0.08); }
    .fee-underpaid { background: #b91c1c; color: #fff; }
</style>

<div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
    <div>
        <?php if ($event): ?>
            <?php
                $entryCount = count($entries);
                $limitEnabled = !empty($event['capacity_enabled']);
                $limit = (int)($event['capacity_limit'] ?? 0);
                $isLimited = $limitEnabled && $limit > 0;
                $withdrawnOnlyCount = max(0, $withdrawnCount - $refundedCount);
            ?>
            <div class="small text-muted">Event entries</div>
            <div class="fw-semibold"><?php echo (int)$entryCount; ?> Accepted</div>
            <?php if ($isLimited): ?>
                <div class="text-muted small">Event limited to <?php echo (int)$limit; ?></div>
            <?php endif; ?>
            <div class="text-muted small"><?php echo (int)$withdrawnCount; ?> Withdrawn</div>
            <div class="text-muted small">
                Of which <?php echo (int)$withdrawnOnlyCount; ?> Withdrawn Only,
                <?php echo (int)$refundedCount; ?> Withdrawn &amp; Refunded
            </div>
        <?php else: ?>
            <div class="text-muted small">Select an event to view entries.</div>
        <?php endif; ?>
    </div>
    <div class="admin-page-actions">
        <a class="btn btn-outline-secondary has-icon" href="<?php echo h($entriesBackUrl); ?>"><i class="fa-solid fa-arrow-left btn-icon"></i><span class="btn-label">Back To Events</span></a>
        <?php if ($event): ?>
            <?php if ($isAttendeeEvent): ?>
                <a class="btn btn-outline-primary has-icon" href="attendee_report.php?event_id=<?php echo (int)$eventId; ?>" rel="noopener"><i class="fa-solid fa-print btn-icon"></i><span class="btn-label">Attendee Reports</span></a>
            <?php else: ?>
                <a class="btn btn-outline-primary has-icon" href="event_entries.php?event_id=<?php echo (int)$eventId; ?>&amp;print=organiser_list<?php echo h($organiserContext); ?>" target="_blank" rel="noopener"><i class="fa-solid fa-print btn-icon"></i><span class="btn-label">Entry Organiser List</span></a>
                <a class="btn btn-outline-primary has-icon" href="event_entries.php?event_id=<?php echo (int)$eventId; ?>&amp;print=rider_info_list<?php echo h($organiserContext); ?>" target="_blank" rel="noopener"><i class="fa-solid fa-print btn-icon"></i><span class="btn-label">Entry Rider Info List</span></a>
            <?php endif; ?>
        <?php endif; ?>
        <?php if ($event && !$organiserView): ?>
            <a class="btn btn-outline-success has-icon" href="event_edit.php?id=<?php echo (int)$eventId; ?>"><i class="fa-solid fa-pen-to-square btn-icon"></i><span class="btn-label">Edit Event</span></a>
        <?php endif; ?>
    </div>
</div>

<?php if (!$event): ?>
    <div class="alert alert-info">No event selected. Use the entry list link from the events page.</div>
<?php else: ?>
    <div class="entries-card p-3">
        <div class="table-responsive">
        <table class="table table-sm align-middle entries-table">
	            <thead>
	                <tr>
                    <th><?php echo sort_link_entries((int)$eventId, 'booking_ref', 'Booking ref', $sortKey, $sortDir); ?></th>
                    <th><?php echo sort_link_entries((int)$eventId, 'placed', 'Placed', $sortKey, $sortDir); ?></th>
                    <th><?php echo sort_link_entries((int)$eventId, 'contact', 'Contact', $sortKey, $sortDir); ?></th>
                    <th><?php echo sort_link_entries((int)$eventId, 'entry', 'Entry', $sortKey, $sortDir); ?></th>
                    <th>Attendees / selections</th>
                    <?php if (!$isAttendeeEvent): ?>
                        <th><?php echo sort_link_entries((int)$eventId, 'class', 'Class', $sortKey, $sortDir); ?></th>
                        <th><?php echo sort_link_entries((int)$eventId, 'rider', 'Rider', $sortKey, $sortDir); ?></th>
                        <th><?php echo sort_link_entries((int)$eventId, 'horse', 'Horse', $sortKey, $sortDir); ?></th>
                        <th>Rosette</th>
                    <?php endif; ?>
                    <th><?php echo sort_link_entries((int)$eventId, 'price', 'Fees Due (£)', $sortKey, $sortDir); ?></th>
	                    <th class="text-end">Actions</th>
	                </tr>
            </thead>
            <tbody>
                <?php $adminCancellationModals = []; ?>
                <?php foreach ($entries as $entry): ?>
                    <?php
                        $meta = $entry['metadata'] ?? [];
                        $classLabel = $meta['class_label'] ?? ($entry['class_label'] ?? '');
                        $rider = $meta['rider_name'] ?? ($entry['rider_name'] ?? '');
                        $horse = $meta['horse_name'] ?? ($entry['horse_name'] ?? '');
                        $entryPrice = price_to_number($entry['price'] ?? 0);
                        $price = format_price($entryPrice);
                        $placedAt = $entry['booking_created_at'] ?? $entry['created_at'] ?? null;
                        $placedText = admin_display_datetime($placedAt, '—');
                        $contactName = $entry['contact_name'] ?? '';
                        if ($contactName === '' && !empty($entry['contact_email'])) {
                            $contactName = $entry['contact_email'];
                        }
                        $bookingRef = (string)($entry['booking_ref'] ?? '');
                        $totals = $bookingRef !== '' && isset($bookingTotals[$bookingRef]) ? $bookingTotals[$bookingRef] : ['all' => 0.0, 'active' => 0.0, 'withdrawn' => 0.0, 'refund' => 0.0];
                        $paidPool = $totals['all'] - $totals['refund'];
                        $activeTotal = $totals['active'] > 0 ? $totals['active'] : 0.0;
                        $isWithdrawnRow = !empty($entry['is_withdrawn']);
                        if ($isWithdrawnRow) {
                            $withdrawnTotal = $totals['withdrawn'] > 0 ? $totals['withdrawn'] : 0.0;
                            $refundShare = $withdrawnTotal > 0 ? ($totals['refund'] * ($entryPrice / $withdrawnTotal)) : 0.0;
                            $paidForEntry = max(0.0, $entryPrice - $refundShare);
                            $feeDue = 0.0;
                        } else {
                            $paidForEntry = $activeTotal > 0 ? ($paidPool * ($entryPrice / $activeTotal)) : 0.0;
                            $feeDue = $entryPrice;
                        }
                        $feeStatus = format_fee_status($paidForEntry, $feeDue);
                        $rosetteLabel = entry_rosette_label($entry);
                        $attendeeDetails = attendee_booking_details(is_array($meta) ? $meta : []);
                    ?>
                    <tr class="<?php echo !empty($entry['is_withdrawn']) ? 'withdrawn-row' : ''; ?>">
                        <td class="fw-semibold text-muted text-dark"><?php echo h($entry['booking_ref'] ?? ''); ?></td>
                        <td class="small text-muted"><?php echo h($placedText); ?></td>
                        <td class="small">
                            <div><?php echo h($contactName ?: '—'); ?></div>
                            <?php if (!empty($entry['contact_email'])): ?><div class="text-muted"><?php echo h($entry['contact_email']); ?></div><?php endif; ?>
                            <?php if (!empty($entry['contact_phone'])): ?><div class="text-muted"><?php echo h($entry['contact_phone']); ?></div><?php endif; ?>
                        </td>
                        <td class="small fw-semibold">
                            <?php echo h($entry['event_title'] ?? ''); ?>
                            <?php if (!empty($entry['is_withdrawn'])): ?>
                                <span class="badge bg-light text-dark border ms-2">Withdrawn</span>
                            <?php endif; ?>
                        </td>
                        <td class="small">
                            <?php if ($attendeeDetails): ?>
                                <?php foreach ($attendeeDetails as $attendee): ?>
                                    <div class="mb-1"><span class="fw-semibold"><?php echo h($attendee['name']); ?></span><?php echo $attendee['ticket'] !== '' ? ' · ' . h($attendee['ticket']) : ''; ?><?php foreach ($attendee['choices'] as $choice): ?><div class="text-muted"><?php echo h($choice); ?></div><?php endforeach; ?></div>
                                <?php endforeach; ?>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                        <?php if (!$isAttendeeEvent): ?>
                            <td class="small"><?php echo h($classLabel ?: '—'); ?></td>
                            <td class="small"><?php echo h($rider ?: '—'); ?></td>
                            <td class="small"><?php echo h($horse ?: '—'); ?></td>
                            <td class="small"><?php echo h($rosetteLabel); ?></td>
                        <?php endif; ?>
                        <td class="small"><span class="fee-badge <?php echo h($feeStatus['class']); ?>"><?php echo h($feeStatus['label']); ?></span></td>
                        <td class="text-end">
                            <?php
                            $itemId = (int)($entry['id'] ?? 0);
                            $adminCancelModalId = 'admin-cancel-entry-' . $itemId;
                            $entryCloseTs = strtotime((string)($event['entry_close_at'] ?? ''));
                            $adminCancellationModals[] = [
                                'id' => $adminCancelModalId,
                                'item_id' => $itemId,
                                'title' => (string)($entry['event_title'] ?? $event['title'] ?? 'Entry'),
                                'rider' => (string)($rider ?: $contactName),
                                'price' => $entryPrice,
                                'refund_default' => max(0, $entryPrice - price_to_number($siteSettings['event_stripe_refund_fee'] ?? '5.00')),
                                'refund_fee' => price_to_number($siteSettings['event_stripe_refund_fee'] ?? '5.00'),
                                'closed' => $entryCloseTs !== false && $entryCloseTs <= time(),
                                'close_label' => $entryCloseTs !== false ? admin_display_datetime($event['entry_close_at'] ?? null, '') : '',
                            ];
                            ?>
                            <div class="btn-group-mobile" role="group" aria-label="Entry actions">
                                <a class="btn btn-sm btn-outline-secondary has-icon" href="entry_item.php?item_id=<?php echo $itemId; ?>&event_id=<?php echo (int)$eventId; ?>"><i class="fa-solid fa-eye btn-icon"></i><span class="btn-label">View</span></a>
                                <?php if (!empty($entry['contact_email'])): ?><a class="btn btn-sm btn-outline-primary has-icon" href="finance.php?tab=requests&amp;payment_event_id=<?php echo (int)$eventId; ?>&amp;payment_entry_id=<?php echo $itemId; ?>&amp;payment_return_event_id=<?php echo (int)$eventId; ?>&amp;payment_email=<?php echo rawurlencode((string)$entry['contact_email']); ?>"><i class="fa-solid fa-sterling-sign btn-icon"></i><span class="btn-label">Request Payment</span></a><?php endif; ?>
                                <?php if ($canCreditEntry && !empty($entry['credit_account_email'])): ?>
                                    <button type="button" class="btn btn-sm btn-outline-success has-icon" data-entry-credit data-entry-id="<?php echo $itemId; ?>" data-booking-ref="<?php echo h((string)$entry['booking_ref']); ?>" data-account="<?php echo h(trim((string)$entry['credit_first_name'].' '.(string)$entry['credit_last_name']).' ('.(string)$entry['credit_account_email'].')'); ?>" data-rider="<?php echo h((string)$rider); ?>" data-price="<?php echo h(format_price($entryPrice)); ?>" data-credit-token="<?php if (empty($_SESSION['entry_credit_tokens'][$itemId])) $_SESSION['entry_credit_tokens'][$itemId]=bin2hex(random_bytes(24)); echo h($_SESSION['entry_credit_tokens'][$itemId]); ?>" data-bs-toggle="modal" data-bs-target="#entryCreditModal"><i class="fa-solid fa-coins btn-icon"></i><span class="btn-label">Credit</span></button>
                                <?php endif; ?>
                                <?php if (!$isAttendeeEvent): ?><a class="btn btn-sm btn-outline-success has-icon" href="entry_item.php?item_id=<?php echo $itemId; ?>&mode=edit&event_id=<?php echo (int)$eventId; ?>"><i class="fa-solid fa-pen-to-square btn-icon"></i><span class="btn-label">Edit</span></a><?php endif; ?>
                                <button type="button" class="btn btn-sm btn-outline-danger has-icon" data-bs-toggle="modal" data-bs-target="#<?php echo h($adminCancelModalId); ?>"><i class="fa-solid fa-ban btn-icon"></i><span class="btn-label">Cancel</span></button>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$entries): ?>
                    <tr><td colspan="10" class="text-muted small">No entries yet.</td></tr>
                <?php endif; ?>
            </tbody>
        </table>
        </div>
    </div>
    <?php foreach ($adminCancellationModals as $modal): ?>
        <div class="modal fade" id="<?php echo h($modal['id']); ?>" tabindex="-1" aria-labelledby="<?php echo h($modal['id']); ?>-label" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered"><div class="modal-content">
                <div class="modal-header"><div><div class="text-uppercase small fw-bold text-danger">Admin cancellation</div><h2 class="modal-title h5 mb-0" id="<?php echo h($modal['id']); ?>-label"><?php echo h($modal['title']); ?></h2></div><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <form method="post">
                    <div class="modal-body">
                        <p class="mb-2">Cancel this entry for <strong><?php echo h($modal['rider'] ?: 'the booking contact'); ?></strong>. The entry line price was <strong><?php echo format_price((float)$modal['price']); ?></strong>.</p>
                        <?php if ($modal['closed']): ?><div class="alert alert-warning py-2 small">Entry closing time <?php echo h($modal['close_label']); ?> has passed. Customer cancellation is closed, but an administrator may still cancel this entry.</div><?php endif; ?>
                        <div class="mb-3"><label class="form-label fw-semibold" for="<?php echo h($modal['id']); ?>-method">Cancellation method</label><select class="form-select" id="<?php echo h($modal['id']); ?>-method" name="cancellation_method" data-admin-cancel-method data-credit-default="<?php echo h(number_format((float)$modal['price'], 2, '.', '')); ?>" data-refund-default="<?php echo h(number_format((float)$modal['refund_default'], 2, '.', '')); ?>" data-amount-id="<?php echo h($modal['id']); ?>-amount"><option value="refund">Stripe refund</option><option value="credit">Account credit</option></select><div class="form-text">Stripe refund defaults to the entry amount less the <?php echo format_price((float)$modal['refund_fee']); ?> refund fee. Credit defaults to the full entry amount.</div></div>
                        <div class="mb-3"><label class="form-label fw-semibold" for="<?php echo h($modal['id']); ?>-amount">Amount</label><input class="form-control" id="<?php echo h($modal['id']); ?>-amount" type="number" name="cancellation_amount" min="0.01" max="<?php echo h(number_format((float)$modal['price'], 2, '.', '')); ?>" step="0.01" value="<?php echo h(number_format((float)$modal['refund_default'], 2, '.', '')); ?>" required><div class="form-text">Maximum: <?php echo format_price((float)$modal['price']); ?>, the amount paid for this entry.</div></div>
                        <div><label class="form-label fw-semibold" for="<?php echo h($modal['id']); ?>-reason">Reason (optional)</label><textarea class="form-control" id="<?php echo h($modal['id']); ?>-reason" name="reason" rows="2" placeholder="Add an internal cancellation note"></textarea></div>
                        <input type="hidden" name="action" value="admin_cancel_entry"><input type="hidden" name="item_id" value="<?php echo (int)$modal['item_id']; ?>"><input type="hidden" name="csrf" value="<?php echo h($adminEntryCancelCsrf); ?>">
                    </div>
                    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button><button type="submit" class="btn btn-danger">Cancel Entry And Apply</button></div>
                </form>
            </div></div>
        </div>
    <?php endforeach; ?>
<?php endif; ?>

<?php if ($event && $withdrawnEntries): ?>
    <div class="entries-card p-3 mt-3">
        <div class="small text-muted mb-2">Withdrawn entries</div>
        <div class="table-responsive">
        <table class="table table-sm align-middle entries-table">
            <thead>
                <tr>
                    <th>Booking ref</th>
                    <th>Placed</th>
                    <th>Contact</th>
                    <th>Entry</th>
                    <th>Class</th>
                    <th>Rider</th>
                    <th>Horse</th>
                    <th>Rosette</th>
                    <th>Fees Due (£)</th>
                    <th class="text-end">Status</th>
                </tr>
            </thead>
            <tbody>
	                <?php foreach ($withdrawnEntries as $entry): ?>
	                    <?php
	                        $meta = $entry['metadata'] ?? [];
	                        $classLabel = $meta['class_label'] ?? ($entry['class_label'] ?? '');
	                        $rider = $meta['rider_name'] ?? ($entry['rider_name'] ?? '');
	                        $horse = $meta['horse_name'] ?? ($entry['horse_name'] ?? '');
	                        $entryPrice = price_to_number($entry['price'] ?? 0);
	                        $price = format_price($entryPrice);
	                        $placedAt = $entry['booking_created_at'] ?? $entry['created_at'] ?? null;
	                        $placedText = admin_display_datetime($placedAt, '—');
	                        $contactName = $entry['contact_name'] ?? '';
	                        if ($contactName === '' && !empty($entry['contact_email'])) {
	                            $contactName = $entry['contact_email'];
	                        }
                            $isRefunded = !empty($refundedIds[(int)($entry['id'] ?? 0)]);
                            $bookingRef = (string)($entry['booking_ref'] ?? '');
                            $totals = $bookingRef !== '' && isset($bookingTotals[$bookingRef]) ? $bookingTotals[$bookingRef] : ['all' => 0.0, 'active' => 0.0, 'withdrawn' => 0.0, 'refund' => 0.0];
                            $withdrawnTotal = $totals['withdrawn'] > 0 ? $totals['withdrawn'] : 0.0;
                            $refundShare = $withdrawnTotal > 0 ? ($totals['refund'] * ($entryPrice / $withdrawnTotal)) : 0.0;
                            $paidForEntry = max(0.0, $entryPrice - $refundShare);
                            $feeStatus = format_fee_status($paidForEntry, 0.0);
                            $rosetteLabel = entry_rosette_label($entry);
	                    ?>
	                    <tr class="withdrawn-row">
	                        <td class="fw-semibold text-muted text-dark"><?php echo h($entry['booking_ref'] ?? ''); ?></td>
	                        <td class="small text-muted"><?php echo h($placedText); ?></td>
	                        <td class="small">
	                            <div><?php echo h($contactName ?: '—'); ?></div>
	                            <?php if (!empty($entry['contact_email'])): ?><div class="text-muted"><?php echo h($entry['contact_email']); ?></div><?php endif; ?>
	                        </td>
	                        <td class="small fw-semibold"><?php echo h($entry['event_title'] ?? ''); ?></td>
	                        <td class="small"><?php echo h($classLabel ?: '—'); ?></td>
	                        <td class="small"><?php echo h($rider ?: '—'); ?></td>
	                        <td class="small"><?php echo h($horse ?: '—'); ?></td>
                            <td class="small"><?php echo h($rosetteLabel); ?></td>
	                        <td class="small"><span class="fee-badge <?php echo h($feeStatus['class']); ?>"><?php echo h($feeStatus['label']); ?></span></td>
                        <td class="text-end small text-muted"><div><?php echo $isRefunded ? 'Withdrawn &amp; refunded' : 'Withdrawn'; ?></div><button type="button" class="btn btn-sm btn-secondary disabled mt-1" disabled>Cancelled</button></td>
	                    </tr>
	                <?php endforeach; ?>
	            </tbody>
	        </table>
            </div>
	    </div>
<?php endif; ?>

<?php include __DIR__.'/entry_credit_modal.php'; ?>
<?php if(is_array($paymentRequestSummary)): ?><div class="modal fade" id="paymentRequestCompleteModal" tabindex="-1" aria-hidden="true"><div class="modal-dialog"><div class="modal-content"><div class="modal-header"><h5 class="modal-title">Payment request successful</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body"><p>The payment request has been emailed.</p><dl class="row mb-0"><dt class="col-sm-4">Recipient</dt><dd class="col-sm-8"><?php echo h((string)$paymentRequestSummary['email']); ?></dd><dt class="col-sm-4">Amount</dt><dd class="col-sm-8"><?php echo format_price((float)$paymentRequestSummary['amount']); ?></dd><dt class="col-sm-4">Description</dt><dd class="col-sm-8"><?php echo h((string)$paymentRequestSummary['description']); ?></dd></dl></div><div class="modal-footer"><button type="button" class="btn btn-success" data-bs-dismiss="modal">Close</button></div></div></div></div><?php endif; ?>

<script>
document.querySelectorAll('[data-admin-cancel-method]').forEach((select) => {
    select.addEventListener('change', () => {
        const amount = document.getElementById(select.dataset.amountId);
        if (amount) amount.value = select.value === 'credit' ? select.dataset.creditDefault : select.dataset.refundDefault;
    });
});
window.addEventListener('load',()=>{const modal=document.getElementById('paymentRequestCompleteModal');if(modal&&window.bootstrap)new window.bootstrap.Modal(modal).show();});
</script>

<?php
admin_layout_end();
