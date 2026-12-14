<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$basePath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/');
$basePath = $basePath === '' ? '' : $basePath;
$siteBase = $basePath ?: '';

$stripeConfig = stripe_config($config);
$stripeEnabled = stripe_is_enabled($stripeConfig);
$sessionId = isset($_GET['session_id']) ? (string)$_GET['session_id'] : '';
$pendingCheckout = $_SESSION['pending_checkout'] ?? null;

$orderId = isset($_GET['id']) ? (string)$_GET['id'] : '';
$order = $orderId ? find_booking_by_id($orderId, $pdo, $alerts) : null;

$siteSettings = getSiteSettings($pdo);
$pages = fetchPages($pdo, true);
if (!$pages) {
    $pages = defaultPages();
}
$navTree = buildNavTree($pages);
$isLoggedIn = !empty($currentUser);
$canViewAdmin = roleCanAccessAdmin((string)($currentUser['role'] ?? ''));
$basketCount = count($_SESSION['basket'] ?? []);
$navItemEventsUrl = $basePath . '/events';

if (!$order && $sessionId !== '' && $stripeEnabled) {
    try {
        $completed = basketCheckoutFulfil($pdo, $stripeConfig, $sessionId);
        $order = $completed['order'];
        try { basketCheckoutDispatch($pdo, $completed['id']); }
        catch (Throwable $e) { error_log('Basket receipt dispatch requires review: '.$completed['id']); }
        // Clear only the original purchaser's unchanged basket. Fulfilment itself needs no login/session.
        if ((int)($currentUser['id'] ?? 0) === (int)$order['user_id']
            && ($pendingCheckout['session_id'] ?? '') === $sessionId) {
            if (hash_equals((string)($pendingCheckout['basket_sha'] ?? ''), hash('sha256',json_encode($_SESSION['basket'] ?? [],JSON_THROW_ON_ERROR)))) {
                $_SESSION['basket'] = [];
                unset($_SESSION['basket_coupon_code'],$_SESSION['basket_last_added']);
                $basketCount = 0;
            }
            unset($_SESSION['pending_checkout']);
        }
    } catch (Throwable $e) {
        error_log('Basket payment completion requires review: '.get_class($e));
        $alerts[] = ['type'=>'danger','message'=>'We could not confirm this checkout yet. Please retry, or contact us with your Stripe payment reference. Do not pay again.'];
    }
}

// Option A policy: booking details require login and must belong to the current user.
if (!$isLoggedIn) {
    $_SESSION['flash_alerts'] = [['type' => 'warning', 'message' => 'Please sign in to view booking details.']];
    header('Location: ' . $basePath . '/account');
    exit;
}

if ($order) {
    $userId = (int)($currentUser['id'] ?? 0);
    $userEmail = strtolower((string)($currentUser['email'] ?? ''));
    $matchesUser = ($userId > 0 && (int)($order['user_id'] ?? 0) === $userId)
        || ($userEmail !== '' && strtolower((string)($order['contact_email'] ?? '')) === $userEmail);
    if (!$matchesUser && !$canViewAdmin) {
        // Avoid confirming whether a booking id exists.
        $order = null;
    }
}
?>
<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?php echo $order ? 'Booking complete' : 'Booking not found'; ?> | <?php echo h($siteSettings['hero_title']); ?></title>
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
            #confettiCanvas {
                position: fixed;
                inset: 0;
                width: 100%;
                height: 100%;
                pointer-events: none;
                z-index: 9999;
            }
            /* Hide hero everywhere unless explicitly opted in */
            .page-hero { display: none; }
            body.show-page-hero .page-hero { display: block; }
        </style>
        <?php include __DIR__ . '/views/header_styles.php'; ?>
    </head>
    <body>
        <?php if ($order): ?>
            <canvas id="confettiCanvas" aria-hidden="true"></canvas>
        <?php endif; ?>
        <?php include __DIR__ . '/views/header.php'; ?>

    <header class="page-hero">
        <div class="container">
<div class="row align-items-center g-3">
<div class="col-12 col-lg-9">
            <p class="mb-1 text-uppercase small fw-bold text-white-50">Checkout</p>
            <h1 class="fw-bold mb-1"><?php echo $order ? 'Thank you' : 'Booking not found'; ?></h1>
            <div class="text-white-50"><?php echo $order ? 'We have recorded your entries.' : 'Please return to the bookings list.'; ?></div>

</div>
<?php include __DIR__ . '/views/page_heading_actions.php'; ?>
</div>
</div>
    </header>

    <main class="py-5">
        <div class="container">
            <?php if ($order): ?>
                <div class="card-soft p-4 mb-3">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-3">
                        <div>
                            <h1 class="section-title h5 mb-3">Receipt</h1>
                            <div class="fw-bold">Reference</div>
                            <div class="text-muted small"><?php echo h($order['booking_ref'] ?? $order['id']); ?></div>
                        </div>
                        <div class="d-flex align-items-stretch justify-content-end flex-wrap gap-2">
                            <button type="button" class="btn btn-outline-secondary btn-sm d-inline-flex align-items-center gap-2" data-bs-toggle="modal" data-bs-target="#cancellationPolicyModal"><span>Cancellation Policy</span><i class="fa-solid fa-circle-info" aria-hidden="true"></i></button>
                            <a class="btn btn-outline-success btn-sm" href="<?php echo h($basePath); ?>/bookings">View all Bookings</a>
                        </div>
                    </div>
                    <div class="row mt-3">
                        <div class="col-md-4">
                            <div class="fw-semibold">Placed</div>
                            <div class="text-muted"><?php echo h(format_display_datetime($order['created_at'] ?? null, '')); ?></div>
                        </div>
                        <div class="col-md-4">
                            <div class="fw-semibold">Contact</div>
                            <div class="text-muted"><?php echo h($order['contact_name']); ?> · <?php echo h($order['contact_email']); ?></div>
                            <?php if (!empty($order['contact_phone'])): ?>
                                <div class="text-muted small"><?php echo h($order['contact_phone']); ?></div>
                            <?php endif; ?>
                        </div>
                        <div class="col-md-4">
                            <div class="fw-semibold">Total</div>
                            <div class="text-muted"><?php echo isset($order['total']) ? '£' . number_format((float)$order['total'], 2) : '—'; ?></div>
                        </div>
                    </div>
                    <div class="mt-3">
                        <div class="fw-semibold mb-1">Items</div>
                        <ul class="list-group list-group-flush">
                            <?php foreach (($order['items'] ?? []) as $item): ?>
                                <li class="list-group-item">
                                    <?php
                                        $bookingType = $item['booking_type'] ?? 'ride';
                                        $meta = is_array($item['metadata'] ?? null) ? $item['metadata'] : [];
                                        $membershipName = trim((string)($item['membership_name'] ?? $meta['membership_name'] ?? ''));
                                        $bookingTypeLabel = $bookingType === 'membership'
                                            ? ($membershipName !== '' ? $membershipName : 'Membership')
                                            : ($bookingType === 'horse_logbook' ? 'Horse Logbook' : ucfirst($bookingType));
                                    ?>
                                    <?php
                                        $memberName = trim((string)($item['member_name'] ?? $item['rider_name'] ?? $meta['member_name'] ?? $meta['rider_name'] ?? ''));
                                        $horseName = trim((string)($item['horse_name'] ?? $meta['horse_name'] ?? ''));
                                        $itemTitle = match ($bookingType) {
                                            'membership' => $memberName !== '' ? 'Membership: ' . $memberName : (string)($item['event_title'] ?? 'Membership'),
                                            'horse_logbook' => $horseName !== '' ? 'Horse Logbook: ' . $horseName : (string)($item['event_title'] ?? 'Horse Logbook'),
                                            default => (string)($item['event_title'] ?? ''),
                                        };
                                        $chips = [];
                                        if (isset($meta['class_label'])) {
                                            $chips[] = $meta['class_label'];
                                        }
                                        if (isset($meta['rider_name']) || isset($meta['horse_name'])) {
                                            $chips[] = 'Rider: ' . ($meta['rider_name'] ?? '—') . ' · Horse: ' . ($meta['horse_name'] ?? '—');
                                        }
                                        if (isset($meta['contact_email']) || isset($meta['contact_phone'])) {
                                            $chips[] = 'Contact: ' . ($meta['contact_email'] ?? '') . (empty($meta['contact_phone']) ? '' : ' · ' . $meta['contact_phone']);
                                        }
                                        $componentsSummary = entry_components_summary($meta, true);
                                        if ($componentsSummary !== '') {
                                            $chips[] = 'Extras: ' . $componentsSummary;
                                        }
                                    ?>
                                    <div class="fw-semibold"><?php echo h($itemTitle); ?><?php echo !in_array($bookingType, ['membership', 'horse_logbook'], true) && $chips ? ' (' . h(implode(' • ', $chips)) . ')' : ''; ?></div>
                                    <?php echo render_attendee_booking_summary($meta); ?>
                                    <div class="text-muted small">Price: <?php echo h(format_price($item['price'] ?? 0)); ?></div>
                                    <div class="text-muted small">Type: <?php echo h($bookingTypeLabel); ?></div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    </div>
                </div>
            <?php else: ?>
                <div class="card-soft p-4">
                    <div class="fw-bold mb-1">Booking not found</div>
                    <div class="text-muted mb-3">Try selecting an order from the list.</div>
                    <a class="btn btn-outline-success" href="<?php echo h($basePath); ?>/bookings">Back to Bookings</a>
                </div>
            <?php endif; ?>
        </div>
    </main>

    <?php include __DIR__ . '/views/footer.php'; ?>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
    <?php if ($order): ?>
        <script>
            (function () {
                if (window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches) return;

                var canvas = document.getElementById("confettiCanvas");
                if (!canvas) return;
                var ctx = canvas.getContext("2d");
                if (!ctx) return;

                var DPR = Math.max(1, Math.min(2, window.devicePixelRatio || 1));
                function resize() {
                    canvas.width = Math.floor(window.innerWidth * DPR);
                    canvas.height = Math.floor(window.innerHeight * DPR);
                }
                resize();
                window.addEventListener("resize", resize, { passive: true });

                function rand(min, max) { return min + Math.random() * (max - min); }

                var colors = ["#FF3B30", "#FF9500", "#FFCC00", "#34C759", "#007AFF", "#AF52DE", "#FF2D55", "#00C7BE"];
                var pieces = [];

                var originX = canvas.width * 0.5;
                var originY = canvas.height * 0.62;

                var count = 180;
                for (var i = 0; i < count; i++) {
                    var angle = rand(-Math.PI * 0.95, -Math.PI * 0.05); // upward "mushroom cloud"
                    var speed = rand(8, 18) * DPR;
                    pieces.push({
                        x: originX + rand(-6, 6) * DPR,
                        y: originY + rand(-6, 6) * DPR,
                        vx: Math.cos(angle) * speed,
                        vy: Math.sin(angle) * speed,
                        size: rand(6, 12) * DPR,
                        rot: rand(0, Math.PI * 2),
                        vr: rand(-0.25, 0.25),
                        color: colors[(Math.random() * colors.length) | 0],
                        shape: Math.random() < 0.65 ? "rect" : "circle",
                        life: rand(0.8, 1.6), // seconds (fades)
                        age: 0
                    });
                }

                var start = performance.now();
                var last = start;
                var duration = 2000;
                var gravity = 26 * DPR; // px/s^2
                var drag = 0.985;

                function frame(now) {
                    var dt = Math.min(0.05, (now - last) / 1000);
                    last = now;

                    ctx.clearRect(0, 0, canvas.width, canvas.height);
                    var elapsed = now - start;
                    var t = Math.min(1, elapsed / duration);

                    for (var j = 0; j < pieces.length; j++) {
                        var p = pieces[j];
                        p.age += dt;
                        if (p.age > p.life) continue;

                        p.vx *= drag;
                        p.vy = p.vy * drag + gravity * dt;
                        p.x += p.vx;
                        p.y += p.vy;
                        p.rot += p.vr;

                        var alpha = 1;
                        var fadeStart = p.life * 0.65;
                        if (p.age > fadeStart) {
                            alpha = Math.max(0, 1 - (p.age - fadeStart) / (p.life - fadeStart));
                        }
                        // also fade out as the overall effect ends
                        alpha *= (1 - Math.max(0, t - 0.85) / 0.15);

                        ctx.save();
                        ctx.globalAlpha = alpha;
                        ctx.translate(p.x, p.y);
                        ctx.rotate(p.rot);
                        ctx.fillStyle = p.color;
                        if (p.shape === "circle") {
                            ctx.beginPath();
                            ctx.arc(0, 0, p.size * 0.35, 0, Math.PI * 2);
                            ctx.fill();
                        } else {
                            ctx.fillRect(-p.size * 0.4, -p.size * 0.15, p.size * 0.8, p.size * 0.3);
                        }
                        ctx.restore();
                    }

                    if (elapsed < duration) {
                        requestAnimationFrame(frame);
                        return;
                    }

                    canvas.parentNode && canvas.parentNode.removeChild(canvas);
                    window.removeEventListener("resize", resize);
                }

                requestAnimationFrame(frame);
            })();
        </script>
    <?php endif; ?>
</body>
</html>
