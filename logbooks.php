<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$basePath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/');
$basePath = $basePath === '' ? '' : $basePath;
$siteBase = $basePath ?: '';

$basket = $_SESSION['basket'] ?? [];
$siteSettings = getSiteSettings($pdo);
$pages = fetchPages($pdo, true);
if (!$pages) {
    $pages = defaultPages();
}
$navTree = buildNavTree($pages);
$isLoggedIn = !empty($currentUser);
if (!$isLoggedIn) {
    $_SESSION['flash_alerts'] = [['type' => 'warning', 'message' => 'Please sign in to register a horse or buy a logbook.']];
    header('Location: ' . $basePath . '/account');
    exit;
}
$canViewAdmin = roleCanAccessAdmin((string)($currentUser['role'] ?? ''));
$basketCount = count($basket);
$horses = $isLoggedIn ? array_values(array_filter(
    fetchHorsesForUser($pdo, (int)($currentUser['id'] ?? 0)),
    static fn(array $horse): bool => empty($horse['is_linked'])
)) : [];
$purchasableLogbookType = fetchPurchasableHorseLogbookType($pdo, $siteSettings);
$logbookTypes = $purchasableLogbookType ? [$purchasableLogbookType] : [];
$preselectedHorseId = max(0, (int)($_POST['horse_id'] ?? $_GET['horse_id'] ?? 0));
$preselectedHorse = null;
foreach ($horses as $horse) {
    if ((int)($horse['id'] ?? 0) === $preselectedHorseId) {
        $preselectedHorse = $horse;
        break;
    }
}
$isHorseRegistrationFlow = $preselectedHorse !== null;
$isHorseRenewal = false;
if ($preselectedHorse) {
    foreach (fetchHorseLogbooksForUser($pdo, (int)$currentUser['id']) as $previousLogbook) {
        if ((int)$previousLogbook['horse_id'] === $preselectedHorseId) {
            $isHorseRenewal = true;
            break;
        }
    }
}
$logbookAbout = fetchScreenGuidance($pdo, 'logbook_about');

$horseDetails = $preselectedHorse ?: [];
$horseDetailsErrors = [];
$horseQualifications = fetchHorseQualifications($pdo);
// Historical logbooks do not prove that imported registration details are complete.
$horseCompletionAlerts = [];
$horseDetailsReadOnly = $isHorseRenewal && $preselectedHorse
    && horseLogbookDetailsAreValid($pdo, $preselectedHorse, $horseCompletionAlerts);

$isChoiceStep = isset($_GET['choose']) && $preselectedHorse !== null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'register_only') {
    if (!$isLoggedIn) {
        $_SESSION['flash_alerts'] = [['type'=>'warning','message'=>'Please log in to register a horse.']];
        header('Location: ' . $basePath . '/account');
        exit;
    }
    $horseId = (int)($_POST['horse_id'] ?? 0);
    $horse = $horseId > 0 ? fetchHorseForUserById($pdo, (int)$currentUser['id'], $horseId) : null;
    if ($horse && empty($horse['is_linked'])) {
        $_SESSION['flash_success'] = 'Horse registered successfully. You can now select it on event entry forms.';
        header('Location: ' . $basePath . '/account?view=horses');
        exit;
    }
    $alerts[] = ['type'=>'danger','message'=>'The horse registration could not be confirmed.'];
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'add_logbook') {
    if (!$isLoggedIn) {
        $_SESSION['flash_alerts'] = [['type' => 'warning', 'message' => 'Please log in to buy a logbook.']];
        header('Location: ' . $basePath . '/account');
        exit;
    }

    if (empty($_POST['save_details'])) {
        header('Location: ' . $basePath . '/logbooks?horse_id=' . (int)($_POST['horse_id'] ?? 0));
        exit;
    }
    $horseDetails = $horseDetailsReadOnly
        ? array_replace($preselectedHorse, ['qualification_id' => $_POST['qualification_id'] ?? ''])
        : array_replace($preselectedHorse ?: [], $_POST);
    $isChoiceStep = false;
    $horseDetailsErrors = horseLogbookFormErrors($horseDetails, $horseQualifications, $horseDetailsReadOnly);
    if ($horseDetailsErrors) $alerts[] = ['type'=>'danger', 'message'=>'Please check the highlighted horse details.'];
    if (!$preselectedHorse) $alerts[] = ['type'=>'danger', 'message'=>'Select a horse for this logbook.'];

    $typeId = (int)($_POST['logbook_type_id'] ?? 0);
    $logbookType = fetchPurchasableHorseLogbookType($pdo, $siteSettings);
    if (!$logbookType || (int)$logbookType['id'] !== $typeId) {
        $alerts[] = ['type' => 'danger', 'message' => 'Logbook type not available.'];
    } else {
        $horseId = (int)($_POST['horse_id'] ?? 0);
        $horseName = '';
        foreach ($horses as $h) {
            if ((int)($h['id'] ?? 0) === $horseId) {
                $horseName = (string)($h['name'] ?? '');
                break;
            }
        }
        if ($horseId <= 0 || $horseName === '') {
            $alerts[] = ['type' => 'danger', 'message' => 'Select a horse for this logbook.'];
        }

        $logbookYear = (int)($logbookType['valid_year'] ?? (int)date('Y'));
        // prevent duplicates in basket
        foreach ($basket as $item) {
            if (($item['booking_type'] ?? '') === 'horse_logbook'
                && (int)($item['horse_id'] ?? 0) === $horseId
                && (int)($item['logbook_year'] ?? 0) === $logbookYear) {
                $alerts[] = ['type' => 'warning', 'message' => 'That horse already has this year\'s logbook in the basket.'];
                break;
            }
        }
        // prevent duplicates in DB
        if (!$alerts && horse_has_logbook_for_year($pdo, $horseId, $logbookYear)) {
            $alerts[] = ['type' => 'warning', 'message' => 'That horse already has a logbook for this year.'];
        }

        if (!$alerts) {
            if ($horseDetailsReadOnly) {
                $stmt = $pdo->prepare('UPDATE horses SET qualification_id = ? WHERE id = ? AND owner_user_id = ?');
                $stmt->execute([(int)$horseDetails['qualification_id'], $horseId, (int)$currentUser['id']]);
                $savedId = $horseId;
            } else {
                $savedId = saveHorseForUser($pdo, (int)$currentUser['id'], $horseDetails, $alerts, $horseId);
            }
            $horseName = trim((string)($horseDetails['name'] ?? ''));
        }
        if (!$alerts && !empty($savedId)) {
            $entry = [
                'id' => uniqid('log', true),
                'booking_type' => 'horse_logbook',
                'logbook_type_id' => $logbookType['id'],
                'logbook_year' => $logbookYear,
                'horse_id' => $horseId,
                'horse_name' => $horseName,
                'membership_name' => $logbookType['name'],
                'event_title' => 'Horse logbook: ' . ($horseName !== '' ? $horseName : 'Horse'),
                'class_label' => 'Horse logbook ' . $logbookYear,
                'price' => $logbookType['cost'] ?? '0',
            ];
            $basket[] = $entry;
            $_SESSION['basket'] = $basket;
            $_SESSION['basket_last_added'] = purchasingBasketClock(getSiteSettings($pdo));
            saveBasketForSession($pdo, session_id(), $basket, $currentUser['id'] ?? null, $_SESSION['basket_last_added']);
            $_SESSION['flash_success'] = 'Logbook added to basket.';
            header('Location: ' . $basePath . '/basket');
            exit;
        }
    }
}

$navItemEventsUrl = $basePath . '/events';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Horse logbooks | <?php echo h($siteSettings['hero_title']); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet" crossorigin="anonymous">
    <style>
        :root {
            --green: #146118;
            --green-alt: #1f7c24;
            --cream: #f7f8f1;
            --text-main: #0c2a12;
            --muted: #476146;
        }
        body {
            background: var(--cream);
            color: var(--text-main);
            font-family: 'Manrope', system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', sans-serif;
            line-height: 1.7;
        }
        .page-hero {
            background: linear-gradient(120deg, rgba(20, 97, 24, 0.9), rgba(20, 97, 24, 0.75)), url('<?php echo h($siteSettings['background_image_url']); ?>') center/cover no-repeat;
            color: #fff;
            padding: 2.5rem 0;
            position: relative;
            overflow: hidden;
        }
        .page-hero::after {
            content: '';
            position: absolute;
            inset: 0;
            background: radial-gradient(circle at 25% 20%, rgba(255,255,255,0.12), transparent 32%);
            z-index: 0;
        }
        .page-hero .container { position: relative; z-index: 2; }
        .card-soft {
            border-radius: 18px;
            border: 1px solid rgba(0, 0, 0, 0.04);
            box-shadow: 0 18px 48px rgba(0, 0, 0, 0.08);
            background: #fff;
        }
        .section-title {
            display: flex;
            align-items: center;
            gap: 12px;
            font-weight: 800;
            letter-spacing: 0.02em;
        }
        .section-title::before {
            content: '';
            width: 40px;
            height: 4px;
            border-radius: 999px;
            background: var(--green);
            display: inline-block;
        }
        .chip {
            background: rgba(20, 97, 24, 0.08);
            border: 1px solid rgba(20, 97, 24, 0.2);
            color: var(--green);
            border-radius: 999px;
            padding: 4px 10px;
            font-weight: 700;
            font-size: 0.9rem;
        }
        .cta-row {
            border-radius: 14px;
            background: rgba(20, 97, 24, 0.06);
            padding: 1rem;
        }
        .btn-enter {
            min-width: 180px;
            box-shadow: 0 10px 30px rgba(20, 97, 24, 0.22);
        }
    </style>
    <?php include __DIR__ . '/views/header_styles.php'; ?>
</head>
<body>
    <?php include __DIR__ . '/views/header.php'; ?>

    <header class="page-hero">
        <div class="container">
            <div class="row align-items-center g-3">
                <div class="col-12 col-lg-9">
            <p class="mb-1 text-uppercase small fw-bold text-white-50">Logbooks</p>
            <h1 class="fw-bold mb-1">Horse logbooks</h1>
            <div class="text-white-50">Register or renew a logbook for your horses.</div>
                </div>
                <?php include __DIR__ . '/views/page_heading_actions.php'; ?>
            </div>
        </div>
    </header>

    <main class="py-5">
        <div class="container">
            <?php include __DIR__ . '/views/alerts.php'; ?>
            <div class="card-soft p-4" id="available-logbooks">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <div class="section-title mb-0">Available Logbooks</div>
                </div>
                <?php if (!$logbookTypes): ?>
                    <div class="text-muted small">No logbooks available right now. Your saved horses can still be selected on entry forms.</div>
                    <a class="btn btn-outline-success mt-3" href="<?php echo h($basePath); ?>/account?view=horses">Back to Horses</a>
                <?php else: ?>
                    <div class="row g-3">
                        <?php foreach ($logbookTypes as $type): ?>
                            <div class="col-12">
                                <div class="card-soft h-100 p-4">
                                    <div class="row g-4">
                                        <div class="col-12 <?php echo $isHorseRegistrationFlow && $logbookAbout ? 'col-lg-6' : ''; ?>">
                                            <div class="fw-bold"><?php echo h($type['name']); ?></div>
                                            <div class="text-muted small">Valid year: <?php echo h((string)($type['valid_year'] ?? date('Y'))); ?></div>
                                            <div class="chip my-3"><?php echo h(format_price($type['cost'] ?? 0)); ?></div>
                                    <?php
                                    $description = trim((string)($type['description'] ?? ''));
                                    if ($description !== ''):
                                    ?>
                                        <div class="text-muted small mb-2"><?php echo h($description); ?></div>
                                    <?php endif; ?>
                                    <?php if ($isLoggedIn): ?>
                                        <?php if ($isHorseRegistrationFlow): ?>
                                            <?php if ($isChoiceStep): ?>
                                                <h2 class="h5">Do you want to register <?php echo h($preselectedHorse['name']); ?> for a logbook?</h2>
                                                <div class="screen-guidance mb-3"><?php echo screenGuidanceHtml($pdo, 'logbook_choice_intro'); ?></div>
                                                <a class="btn btn-success" href="<?php echo h($basePath); ?>/logbooks?horse_id=<?php echo (int)$preselectedHorse['id']; ?>">Yes, register for a logbook</a>
                                                <a class="btn btn-outline-success" href="<?php echo h($basePath); ?>/account?view=horses">No, back to Horses</a>
                                            <?php else: ?>
                                                <h2 class="h5">Horse logbook registration</h2>
                                                <div class="text-danger small mb-3 screen-guidance"><?php echo screenGuidanceHtml($pdo, 'logbook_form_intro'); ?></div>
                                                <form method="post" class="row g-3" id="horse-logbook-form" novalidate>
                                                    <input type="hidden" name="action" value="add_logbook">
                                                    <input type="hidden" name="save_details" value="1">
                                                    <input type="hidden" name="logbook_type_id" value="<?php echo (int)$type['id']; ?>">
                                                    <input type="hidden" name="horse_id" value="<?php echo (int)$preselectedHorse['id']; ?>">
<?php $horseDetailsRequired = true; include __DIR__ . '/views/horse_details_fields.php'; ?>
                                                    <div class="col-12 d-flex gap-2"><button class="btn btn-success">Save and add logbook to basket</button>
                                                    <a class="btn btn-outline-secondary" href="<?php echo h($basePath); ?>/account?view=horses">Cancel</a></div>
                                                </form>
                                            <?php endif; ?>
                                        <?php else: ?>
                                        <?php if ($horses): ?>
                                        <form method="POST" class="row g-2 align-items-start mb-2">
                                            <input type="hidden" name="action" value="add_logbook">
                                            <input type="hidden" name="logbook_type_id" value="<?php echo (int)$type['id']; ?>">
                                            <div class="col-12"><label class="form-label small mb-0" for="logbook-horse-<?php echo (int)$type['id']; ?>">Horse</label></div>
                                            <div class="col-12 col-md-6">
                                                <select class="form-select form-select-sm" id="logbook-horse-<?php echo (int)$type['id']; ?>" name="horse_id" required>
                                                    <option value="" <?php echo $preselectedHorseId <= 0 ? 'selected' : ''; ?> disabled>Select a horse…</option>
                                                    <?php foreach ($horses as $horse): ?>
                                                        <option value="<?php echo (int)($horse['id'] ?? 0); ?>" <?php echo $preselectedHorseId === (int)($horse['id'] ?? 0) ? 'selected' : ''; ?>>
                                                            <?php echo h($horse['name'] ?? 'Horse'); ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </select>
                                                <div class="text-muted small mt-1">One logbook per horse per year.</div>
                                            </div>
                                            <div class="col-12 col-md-auto d-grid">
                                                <button class="btn btn-success btn-enter">Continue</button>
                                            </div>
                                        </form>
                                        <?php else: ?>
                                            <p class="text-muted small mb-2">Add a horse to your account before purchasing a logbook.</p>
                                        <?php endif; ?>
                                        <a class="btn btn-secondary btn-sm" href="<?php echo h($basePath); ?>/account?view=horses&amp;add_horse=1">Add Horse</a>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <div class="cta-row d-flex flex-column flex-md-row align-items-md-center justify-content-between gap-3 mt-2">
                                            <div class="text-muted small">Sign in to buy or renew logbooks.</div>
                                            <div class="d-flex flex-column flex-md-row align-items-md-center gap-2 w-100">
                                                <a class="btn btn-success btn-enter w-100" href="<?php echo h($basePath); ?>/account">Login / Register<br>Membership</a>
                                            </div>
                                        </div>
                                    <?php endif; ?>
                                        </div>
                                        <?php if ($isHorseRegistrationFlow && $logbookAbout): ?>
                                            <div class="col-12 col-lg-6">
                                                <div class="cta-row h-100">
                                                    <h2 class="h5 fw-bold"><?php echo h($logbookAbout['heading']); ?></h2>
                                                    <div class="screen-guidance"><?php echo $logbookAbout['body_html']; ?></div>
                                                </div>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    </main>

    <?php include __DIR__ . '/views/footer.php'; ?>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
<?php if ($horseDetailsErrors): ?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    const firstInvalid = document.querySelector('#horse-logbook-form [aria-invalid="true"]');
    if (firstInvalid) {
        firstInvalid.focus({preventScroll:true});
        firstInvalid.closest('.col-12').scrollIntoView({behavior:'smooth', block:'center'});
    }
});
</script>
<?php endif; ?>
</body>
</html>
