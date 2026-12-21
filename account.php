<?php
declare(strict_types=1);

require __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/account_email_changes.php';

// Return the invited pilot here after ordinary password/authenticator sign-in.
if ($currentUser && $pdo && !isset($_GET['logout']) && !isset($_GET['reset'])
    && !empty($_SESSION['migration_invite']) && migrationAvailable($pdo)
    && migrationInspectInvitation($pdo,(string)$_SESSION['migration_invite'])) {
    header('Location: /migrate.php',true,303);exit;
}

$basePath = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? ''), '/');
$basePath = $basePath === '' ? '' : $basePath;
$siteBase = $basePath ?: '';
$activeTab = (($_POST['action'] ?? '') === 'register' || (empty($_POST) && ($_GET['auth'] ?? '') === 'register')) ? 'register' : 'login';
// A fixed destination survives password, authenticator and magic-link sign-in.
if (($_GET['email_preferences'] ?? '') === 'ride_notice' && !$currentUser) {
    $_SESSION['ride_notice_preferences_pending'] = true;
}
if ($currentUser && !empty($_SESSION['ride_notice_preferences_pending'])) {
    unset($_SESSION['ride_notice_preferences_pending']);
    header('Location: ' . $basePath . '/account?view=people&email_preferences=ride_notice');
    exit;
}
$authView = (string)($_GET['auth'] ?? '');
$allowedAuthViews = ['forgot', 'reset-sent', 'magic', 'choose', 'password', 'app'];
if (!in_array($authView, $allowedAuthViews, true)) {
    $authView = 'default';
}
$resetToken = trim((string)($_POST['action'] ?? '') === 'password_reset' ? (string)($_POST['token'] ?? '') : (string)($_GET['reset'] ?? ''));
$resetTokenInfo = null;
if ($resetToken !== '' && $pdo) {
    $resetTokenInfo = inspectPasswordResetToken($pdo, $resetToken);
    $activeTab = 'login';
    $authView = 'reset';
}

if (isset($_GET['logout'])) {
    handleLogout();
}

if ($resetToken !== '' || in_array($authView, ['forgot', 'reset-sent', 'reset'], true)) {
    header('Cache-Control: no-store, private');
    header('Referrer-Policy: no-referrer');
}

$siteSettings = getSiteSettings($pdo);
$loginEmail = currentLoginEmail();
$loginMethods = $loginEmail !== '' ? loginMethodState($pdo, $loginEmail, $siteSettings) : null;

// Magic-link sign-in (passwordless)
if (!$currentUser && $pdo && isset($_GET['magic'])) {
    $token = (string)($_GET['magic'] ?? '');
    $user = consumeMagicLoginToken($pdo, $token, $alerts);
    if ($user) {
        $_SESSION['flash_success'] = 'Signed in.';
        header('Location: ' . $basePath . '/account');
        exit;
    }
}

$legacyBalanceReady = $pdo && legacyBalancesAvailable($pdo);
$legacyBalancePending = false;
$legacyBalanceNotifications = [];
if ($legacyBalanceReady && isset($_GET['legacy_confirm'])) {
    $confirmation = (string)$_GET['legacy_confirm'];
    if (preg_match('/^[a-f0-9]{64}$/D', $confirmation)) $_SESSION['legacy_balance_confirmation'] = $confirmation;
    header('Location: ' . $basePath . '/account'); exit;
}
if ($legacyBalanceReady && $currentUser && empty($_SESSION['act_as_original_user'])) {
    try {
        ensure_finance_tables($pdo, $alerts);
        if (!empty($_SESSION['legacy_balance_confirmation'])) {
            $confirmation = (string)$_SESSION['legacy_balance_confirmation'];
            unset($_SESSION['legacy_balance_confirmation']);
            legacyBalanceVerify($pdo, $currentUser, $confirmation);
        }
        legacyBalanceAutoAllocate($pdo, $currentUser);
        $legacyBalancePending = legacyBalancePending($pdo, $currentUser);
        if (!empty($_SESSION['legacy_balance_login_check'])) {
            unset($_SESSION['legacy_balance_login_check']);
            if ($legacyBalancePending && legacyBalanceSendConfirmation($pdo, $currentUser, $basePath)) $successMessage = 'Please check your email to confirm the opening balance transfer from the previous system.';
        }
        $notificationQuery = $pdo->prepare('SELECT id,opening_amount FROM legacy_balances WHERE allocated_user_id=:user AND notification_seen_at IS NULL ORDER BY id');
        $notificationQuery->execute([':user'=>(int)$currentUser['id']]);
        $legacyBalanceNotifications = $notificationQuery->fetchAll() ?: [];
    } catch (Throwable $e) {
        $alerts[] = ['type'=>'warning','message'=>$e instanceof PDOException ? 'Your opening balance could not be checked. Please try again or contact an administrator.' : $e->getMessage()];
    }
}

$pages = fetchPages($pdo, true);
if (!$pages) {
    $pages = defaultPages();
}
$navTree = buildNavTree($pages);
$isLoggedIn = !empty($currentUser);
$userId = (int)($currentUser['id'] ?? 0);
$authAppManagementEnabled = !empty($siteSettings['auth_app_login_enabled']);
$authAppStatus = $isLoggedIn && $authAppManagementEnabled ? currentUserAuthAppStatus($pdo, $userId) : ['enabled' => false, 'confirmed_at' => null];
$authAppSetup = $isLoggedIn && $authAppManagementEnabled ? pendingAuthAppSetup($currentUser ?: [], $siteSettings) : null;
$accountView = (string)($_GET['view'] ?? '');
$accountFocusHorses = $accountView === 'horses';
// People and Horses links/bookmarks now open the same account dashboard.
if ($accountView === '' || $accountView === 'horses') $accountView = 'people';
// Keep old Security links/bookmarks working now that security lives in My Account.
if ($accountView === 'security') {
    $accountView = 'my-account';
}
if (!in_array($accountView,['people','shares','recognition','my-account'],true)) $accountView='people';
$accountSectionLabels = [
    'people' => 'Your account',
    'horses' => 'Horse Management',
    'shares' => 'Share Management',
    'recognition' => 'External Recognition',
    'my-account' => 'My Account',
];
$isAccountManagementView = isset($accountSectionLabels[$accountView]);
$accountSectionTitle = $accountSectionLabels[$accountView] ?? 'Account Overview';
$canViewAdmin = roleCanAccessAdmin((string)($currentUser['role'] ?? ''));
$basket = $_SESSION['basket'] ?? [];
$basketCount = count($basket);
$recentBookings = [];
$userBookingCount = 0;
$userCreditBalance = 0.0;
$incomingShareRequests = [];
$allBookings = load_all_bookings($pdo);
if ($isLoggedIn) {
    $userId = (int)($currentUser['id'] ?? 0);
    $userEmail = strtolower((string)($currentUser['email'] ?? ''));
    $userCreditBalance = fetch_user_credit_balance($pdo, $userId);
    $incomingShareRequests = fetchIncomingShareRequests($pdo, $userId);
    foreach ($allBookings as $booking) {
        $matchesUser = ($userId > 0 && (int)($booking['user_id'] ?? 0) === $userId)
            || ($userEmail !== '' && strtolower((string)($booking['contact_email'] ?? '')) === $userEmail);
        if ($matchesUser) {
            $userBookingCount++;
            $recentBookings[] = $booking;
        }
    }
}
$userMembershipPurchases = [];
$renewalMembershipTypes = [];
if ($isLoggedIn) {
    $userMembershipPurchases = array_values(array_filter(fetchMemberships($pdo), static function (array $row) use ($userId): bool {
        return (int)($row['purchased_by_user_id'] ?? $row['user_id'] ?? 0) === (int)$userId;
    }));
    $renewalMembershipTypes = fetchPublicMembershipTypes($pdo);
}
$activeMembershipPurchases = [];
$previousMembershipPurchases = [];
if ($isLoggedIn) {
    $activeMembershipPurchases = array_values(array_filter($userMembershipPurchases, static function (array $row): bool {
        return strtolower((string)($row['status'] ?? 'active')) !== 'expired';
    }));
    $previousMembershipPurchases = array_values(array_filter($userMembershipPurchases, static function (array $row): bool {
        return strtolower((string)($row['status'] ?? '')) === 'expired';
    }));
}
$userHorseLogbooks = $isLoggedIn ? fetchHorseLogbooksForUser($pdo, $userId) : [];
// Count covered people/horses once during overlapping annual renewal periods.
$activeHorseLogbookCount = count(array_unique(array_map('intval', array_column(array_filter($userHorseLogbooks,
    static fn(array $row): bool => ($row['status'] ?? '') === 'active' && (int)($row['horse_id'] ?? 0) > 0), 'horse_id'))));
$activeMembershipCount = count(array_unique(array_map('intval', array_column(array_filter($activeMembershipPurchases,
    static fn(array $row): bool => (int)($row['member_id'] ?? 0) > 0 && membership_purchase_is_current($row, $siteSettings)), 'member_id'))));
$previousMembershipCount = count($previousMembershipPurchases);
$loggedInMembershipNumber = '';
if ($isLoggedIn && $activeMembershipPurchases) {
    $accountEmail = strtolower(trim((string)($currentUser['email'] ?? '')));
    $accountFirst = strtolower(trim((string)($currentUser['first_name'] ?? '')));
    $accountLast = strtolower(trim((string)($currentUser['last_name'] ?? '')));
    $ownedPeople = fetchMembersForUser($pdo, $userId);
    $activeMemberIds = array_map('intval', array_column($activeMembershipPurchases, 'member_id'));
    foreach ($ownedPeople as $person) {
        if (!in_array((int)$person['id'], $activeMemberIds, true)) continue;
        $emailMatches = $accountEmail !== '' && strtolower(trim((string)($person['email'] ?? ''))) === $accountEmail;
        $nameMatches = $accountFirst !== '' && $accountLast !== ''
            && strtolower(trim((string)($person['first_name'] ?? ''))) === $accountFirst
            && strtolower(trim((string)($person['last_name'] ?? ''))) === $accountLast;
        if ($emailMatches || $nameMatches) {
            $loggedInMembershipNumber = trim((string)($person['member_number'] ?? ''));
            break;
        }
    }
}
$navItemEventsUrl = $basePath . '/events';
$accountName = trim(($currentUser['first_name'] ?? '') . ' ' . ($currentUser['last_name'] ?? '')) ?: ($currentUser['email'] ?? 'Your account');
$scriptName = basename($_SERVER['SCRIPT_NAME'] ?? '');
$showPageHero = $scriptName === 'index.php';

if ($recentBookings) {
    usort($recentBookings, static function (array $a, array $b): int {
        $va = (string)($a['created_at'] ?? '');
        $vb = (string)($b['created_at'] ?? '');
        if ($va === $vb) {
            return 0;
        }
        // Descending: newest first.
        return $va < $vb ? 1 : -1;
    });
    $recentBookings = array_slice($recentBookings, 0, 5);
}

$promptPersonId = 0;
$promptPerson = null;
if ($isLoggedIn) {
    $promptPersonId = (int)($_SESSION['prompt_person_completion'] ?? 0);
    if ($promptPersonId > 0 && $pdo) {
        $promptPerson = fetchPersonForUserById($pdo, $userId, $promptPersonId);
    }
    if ($promptPersonId > 0) {
        unset($_SESSION['prompt_person_completion']);
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = $_POST['action'] ?? '';
    if ($action === 'legacy_balance_email' && $currentUser && $legacyBalanceReady && empty($_SESSION['act_as_original_user'])) {
        try {
            $sent = legacyBalanceSendConfirmation($pdo, $currentUser, $basePath);
            $_SESSION['flash_success'] = $sent ? 'Confirmation email sent. Please check your inbox.' : 'No confirmation email was sent. Please try again or contact an administrator.';
        } catch (Throwable $e) { $_SESSION['flash_alerts'] = [['type'=>'warning','message'=>$e instanceof PDOException ? 'The confirmation email could not be prepared.' : $e->getMessage()]]; }
        header('Location: '.$basePath.'/account'); exit;
    } elseif ($action === 'legacy_balance_acknowledge' && $currentUser && $legacyBalanceReady && empty($_SESSION['act_as_original_user'])) {
        $ids = array_values(array_filter(array_map('intval', explode(',', (string)($_POST['balance_ids'] ?? ''))), static fn(int $id): bool => $id > 0));
        if ($ids) {
            $sql = 'UPDATE legacy_balances SET notification_seen_at=NOW() WHERE allocated_user_id=? AND id IN ('.implode(',',array_fill(0,count($ids),'?')).')';
            $pdo->prepare($sql)->execute(array_merge([(int)$currentUser['id']],$ids));
        }
        $returnToCheckout = !empty($_SESSION['legacy_balance_return_checkout']);
        unset($_SESSION['legacy_balance_return_checkout']);
        header('Location: '.$basePath.($returnToCheckout ? '/checkout' : '/account')); exit;
    } elseif ($action === 'register') {
        $user = handleRegister($pdo, $alerts, $successMessage);
        if ($user) {
            $currentUser = $user;
            unset($_SESSION['legacy_balance_login_check']); // Signup itself does not trigger migration email.
            $_SESSION['flash_success'] = $successMessage;
            header('Location: ' . $basePath . '/account');
            exit;
        }
    } elseif ($action === 'login_lookup') {
        $loginMethods = handleLoginLookup($pdo, $siteSettings, $alerts);
        $loginEmail = currentLoginEmail();
        if ($loginMethods && !$alerts) {
            $authView = 'choose';
        }
    } elseif ($action === 'login') {
        $authView = 'password';
        $loginEmail = currentLoginEmail();
        rememberLoginEmail($loginEmail);
        $loginMethods = $loginEmail !== '' ? loginMethodState($pdo, $loginEmail, $siteSettings) : null;
        $user = handleLogin($pdo, $siteSettings, $alerts, $successMessage);
        if ($user) {
            $currentUser = $user;
            $_SESSION['flash_success'] = $successMessage;
            header('Location: ' . $basePath . '/account');
            exit;
        }
    } elseif ($action === 'auth_app_login') {
        $authView = 'app';
        $loginEmail = currentLoginEmail();
        rememberLoginEmail($loginEmail);
        $loginMethods = $loginEmail !== '' ? loginMethodState($pdo, $loginEmail, $siteSettings) : null;
        $user = handleAuthAppLogin($pdo, $siteSettings, $alerts, $successMessage);
        if ($user) {
            $currentUser = $user;
            $_SESSION['flash_success'] = $successMessage;
            header('Location: ' . $basePath . '/account');
            exit;
        }
    } elseif ($action === 'magic_link') {
        $authView = 'magic';
        $loginEmail = currentLoginEmail();
        if ($loginEmail !== '') {
            $_POST['email'] = $loginEmail;
            rememberLoginEmail($loginEmail);
        }
        handleMagicLinkRequest($pdo, $siteSettings, $alerts, $successMessage);
        if (!$alerts && $successMessage) {
            $_SESSION['flash_success'] = $successMessage;
            header('Location: ' . $basePath . '/account?auth=magic');
            exit;
        }
    } elseif ($action === 'password_reset_request') {
        $authView = 'forgot';
        handlePasswordResetRequest($pdo, $alerts, $successMessage);
        if (!$alerts && $successMessage) {
            $_SESSION['flash_success'] = $successMessage;
            header('Location: ' . $basePath . '/account?auth=reset-sent');
            exit;
        }
    } elseif ($action === 'password_reset') {
        $authView = 'reset';
        $user = handlePasswordReset($pdo, $alerts, $successMessage);
        if ($user && !$alerts) {
            $currentUser = $user;
            $_SESSION['flash_success'] = $successMessage;
            header('Location: ' . $basePath . '/account');
            exit;
        }
    } elseif ($isLoggedIn) {
        $userId = (int)($currentUser['id'] ?? 0);
        if ($action === 'email_change_followup') {
            $pending = $_SESSION['account_email_change'] ?? [];
            try {
                if (($pending['user_id'] ?? 0) !== $userId || ($pending['expires'] ?? 0) < time() || !hash_equals((string)($pending['token'] ?? ''), (string)($_POST['email_change_token'] ?? ''))) {
                    throw new RuntimeException('This email change offer has expired. Please enter your change again.');
                }
                if (!in_array($_POST['email_change_choice'] ?? '', ['cancel','original','selected','all'], true)) throw new RuntimeException('Choose how to save the email change.');
                if (($_POST['email_change_choice'] ?? '') === 'cancel') {
                    unset($_SESSION['account_email_change']);
                    $_SESSION['flash_success'] = 'Email change cancelled. No changes were saved.';
                } else {
                    // Schema preparation must precede the atomic primary/follow-up save.
                    ensureMembershipTables($pdo);
                    ensureEmailCampaignTables($pdo);
                    $pdo->beginTransaction();
                    $table = $pending['direction'] === 'people' ? 'users' : 'people';
                    $ownershipClause = $table === 'people' ? ' AND owner_user_id=? AND is_archived=0' : ' AND id=? AND is_archived=0';
                    $check = $pdo->prepare("SELECT email FROM $table WHERE id=?$ownershipClause FOR UPDATE");
                    $check->execute([$pending['primary_id'], $userId]);
                    if (strtolower(trim((string)$check->fetchColumn())) !== $pending['old']) throw new RuntimeException('The original email has changed. Cancel and review the record before trying again.');
                    $details = $pending['data'];
                    $details['current_password'] = (string)($_POST['current_password'] ?? '');
                    $saveAlerts = [];
                    if ($pending['direction'] === 'people') {
                        $updated = updateOwnUserDetails($pdo, $userId, $details, $saveAlerts, true);
                        if (!$updated) throw new RuntimeException(implode(' ', array_column($saveAlerts, 'message')));
                    } else {
                        $saved = savePersonForUser($pdo, $userId, $details, $saveAlerts, $pending['primary_id'], true);
                        $blocking = array_filter($saveAlerts, static fn($a) => empty($a['non_blocking']));
                        if (!$saved || $blocking) throw new RuntimeException(implode(' ', array_column($saveAlerts, 'message')));
                    }
                    $count = 0;
                    if (($_POST['email_change_choice'] ?? '') !== 'original') {
                        $count = accountEmailChangeApply($pdo, $userId, $pending, $_POST);
                    }
                    accountSyncNotificationPreferences($pdo, $userId, $pending['direction'] === 'people' ? null : (int)$pending['primary_id'], !empty($details['ride_notice_opt_in']));
                    $pdo->commit();
                    if ($pending['direction'] === 'people') $_SESSION['user'] = array_merge($_SESSION['user'], $updated);
                    elseif ($count) $_SESSION['user']['email'] = $pending['new'];
                    unset($_SESSION['account_email_change']);
                    $_SESSION['flash_success'] = 'Email change saved. ' . $count . ' additional email address(es) updated.';
                }
                header('Location: ' . $basePath . '/account?view=' . ($pending['direction'] === 'people' ? 'my-account' : 'people'));
                exit;
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) $pdo->rollBack();
                $alerts[] = ['type'=>'danger', 'message'=>$e instanceof PDOException ? 'No changes were saved. Please review the email addresses and try again.' : $e->getMessage()];
            }
        } elseif ($action === 'save_user_details') {
            $accountView = 'my-account';
            $requestedEmail = strtolower(trim((string)($_POST['email'] ?? '')));
            if (filter_var($requestedEmail, FILTER_VALIDATE_EMAIL) && strcasecmp(trim((string)$currentUser['email']), $requestedEmail) !== 0) {
                $pending = accountEmailChangePrompt($pdo, $userId, (string)$currentUser['email'], $requestedEmail, 'people');
                $pending['primary_id'] = $userId;
                $pending['data'] = array_intersect_key($_POST, array_flip(['first_name','last_name','email','ride_notice_opt_in']));
                $_SESSION['account_email_change'] = $pending;
                header('Location: ' . $basePath . '/account?view=my-account');
                exit;
            }
            $updatedDetails = accountSaveNotificationDetails($pdo, $userId, $_POST, $alerts);
            if ($updatedDetails && !$alerts) {
                $_SESSION['user'] = array_merge($_SESSION['user'] ?? [], $updatedDetails);
                $_SESSION['flash_success'] = 'Your account details have been updated.';
                header('Location: ' . $basePath . '/account?view=my-account');
                exit;
            }
        } elseif ($action === 'change_own_password') {
            $accountView = 'my-account';
            if (changeOwnPassword($pdo, $userId, $_POST, $alerts)) {
                $_SESSION['flash_success'] = 'Your password has been changed.';
                header('Location: ' . $basePath . '/account?view=my-account');
                exit;
            }
        } elseif (!$authAppManagementEnabled && in_array($action, ['auth_app_begin_setup','auth_app_confirm_setup','auth_app_disable'], true)) {
            authAppClearPendingSetup();
            $accountView = 'my-account';
            $alerts[] = ['type'=>'warning', 'message'=>'Authenticator app access is currently disabled.'];
        } elseif ($action === 'auth_app_begin_setup') {
            $authAppSetup = beginAuthAppSetup($pdo, $currentUser ?: [], $siteSettings, $alerts);
            $accountView = 'my-account';
        } elseif ($action === 'auth_app_confirm_setup') {
            $accountView = 'my-account';
            if (confirmAuthAppSetup($pdo, $userId, $alerts)) {
                $_SESSION['flash_success'] = 'Authenticator app login enabled.';
                header('Location: ' . $basePath . '/account?view=my-account');
                exit;
            }
            $authAppSetup = pendingAuthAppSetup($currentUser ?: [], $siteSettings);
        } elseif ($action === 'auth_app_disable') {
            $accountView = 'my-account';
            if (disableAuthApp($pdo, $userId, $alerts)) {
                $_SESSION['flash_success'] = 'Authenticator app login disabled.';
                header('Location: ' . $basePath . '/account?view=my-account');
                exit;
            }
        } elseif ($action === 'save_person') {
            $personId = (int)($_POST['person_id'] ?? 0);
            $oldPersonQuery = $pdo->prepare('SELECT email FROM people WHERE id=? AND owner_user_id=? AND is_archived=0');
            $oldPersonQuery->execute([$personId, $userId]);
            $oldPersonEmail = (string)($oldPersonQuery->fetchColumn() ?: '');
            $requestedEmail = strtolower(trim((string)($_POST['email'] ?? '')));
            if ($oldPersonEmail !== '' && filter_var($requestedEmail, FILTER_VALIDATE_EMAIL) && strcasecmp(trim($oldPersonEmail), $requestedEmail) !== 0) {
                $pending = accountEmailChangePrompt($pdo, $userId, $oldPersonEmail, $requestedEmail, 'login');
                $pending['primary_id'] = $personId;
                $pending['data'] = array_intersect_key($_POST, array_flip(['first_name','last_name','email','dob','ride_notice_opt_in','phone','address','postcode','junior_or_senior','qualification_id','emergency_contact_name','emergency_contact_phone','require_contact_details','junior_senior_auto_corrected']));
                $_SESSION['account_email_change'] = $pending;
                header('Location: ' . $basePath . '/account?view=people');
                exit;
            }
            $savedId = accountSaveNotificationDetails($pdo, $userId, $_POST, $alerts, $personId);
            if ($promptPerson && $personId === (int)$promptPerson['id']) $promptPerson = array_merge($promptPerson, $_POST);
            foreach ($alerts as $personAlert) {
                if (($personAlert['field'] ?? '') === 'dob') $personDobError = (string)$personAlert['message'];
            }
            $hasSaveError = (bool)array_filter($alerts, static fn(array $alert): bool => ($alert['type'] ?? '') === 'danger' && empty($alert['non_blocking']));
            if ($savedId && !$hasSaveError) {
                $_SESSION['flash_success'] = $personId > 0 ? 'Person updated.' : 'Person added.';
                if ($alerts) {
                    $_SESSION['flash_alerts'] = $alerts;
                }
                header('Location: ' . $basePath . '/account?view=people');
                exit;
            }
        } elseif ($action === 'apply_external_recognition') {
            $accountView = 'recognition';
            if (saveExternalRecognitionApplication($pdo, $userId, $_POST, $alerts)) {
                $_SESSION['flash_success'] = 'External recognition application submitted for review.';
                header('Location: ' . $basePath . '/account?view=recognition');
                exit;
            }
        } elseif ($action === 'archive_person') {
            $personId = (int)($_POST['person_id'] ?? 0);
            if ($personId > 0 && archivePersonForUser($pdo, $userId, $personId, $alerts)) {
                $_SESSION['flash_success'] = 'Person archived.';
                header('Location: ' . $basePath . '/account?view=people');
                exit;
            }
        } elseif ($action === 'create_share') {
            $entityType = (string)($_POST['entity_type'] ?? '');
            $entityId = (int)($_POST['entity_id'] ?? 0);
            $entityRef = (string)($_POST['entity_ref'] ?? '');
            if ($entityRef !== '' && strpos($entityRef, ':') !== false) {
                [$entityType, $entityIdRaw] = explode(':', $entityRef, 2);
                $entityId = (int)$entityIdRaw;
            }
            $recipient = trim((string)($_POST['recipient'] ?? ''));
            $request = createShareRequest($pdo, $userId, $entityType, $entityId, $recipient, $alerts);
            if ($request && !$alerts) {
                if (!empty($request['target_user_id'])) {
                    $_SESSION['flash_success'] = 'Share request sent to their dashboard.';
                } else {
                    $_SESSION['flash_success'] = 'Share code created: ' . (string)$request['code'];
                }
                header('Location: ' . $basePath . '/account?view=shares');
                exit;
            }
        } elseif ($action === 'create_external_share_code') {
            $entityType = (string)($_POST['entity_type'] ?? '');
            $entityId = (int)($_POST['entity_id'] ?? 0);
            $entityRef = (string)($_POST['entity_ref'] ?? '');
            if ($entityRef !== '' && strpos($entityRef, ':') !== false) {
                [$entityType, $entityIdRaw] = explode(':', $entityRef, 2);
                $entityId = (int)$entityIdRaw;
            }
            $request = createExternalShareCode($pdo, $userId, $entityType, $entityId, $alerts);
            if ($request && !$alerts) {
                $_SESSION['flash_success'] = 'External share code created: ' . (string)$request['code'];
                header('Location: ' . $basePath . '/account?view=shares');
                exit;
            }
        } elseif ($action === 'accept_share_request') {
            $requestId = (int)($_POST['request_id'] ?? 0);
            if (acceptShareRequest($pdo, $userId, $requestId, $alerts)) {
                $_SESSION['flash_success'] = 'Share accepted.';
                header('Location: ' . $basePath . '/account');
                exit;
            }
        } elseif ($action === 'decline_share_request') {
            $requestId = (int)($_POST['request_id'] ?? 0);
            if (declineShareRequest($pdo, $userId, $requestId, $alerts)) {
                $_SESSION['flash_success'] = 'Share declined.';
                header('Location: ' . $basePath . '/account');
                exit;
            }
        } elseif ($action === 'accept_share_code') {
            $code = (string)($_POST['share_code'] ?? '');
            if (acceptShareCode($pdo, $userId, $code, $alerts)) {
                $_SESSION['flash_success'] = 'Share code accepted.';
                header('Location: ' . $basePath . '/account');
                exit;
            }
        } elseif ($action === 'cancel_share_request') {
            $requestId = (int)($_POST['request_id'] ?? 0);
            if (cancelShareRequest($pdo, $userId, $requestId, $alerts)) {
                $_SESSION['flash_success'] = 'Pending share cancelled.';
                header('Location: ' . $basePath . '/account?view=shares');
                exit;
            }
        } elseif ($action === 'revoke_shared_access') {
            $entityType = (string)($_POST['entity_type'] ?? '');
            $linkId = (int)($_POST['link_id'] ?? 0);
            if (revokeSharedAccess($pdo, $userId, $entityType, $linkId, $alerts)) {
                $_SESSION['flash_success'] = 'Shared access removed.';
                header('Location: ' . $basePath . '/account?view=shares');
                exit;
            }
        } elseif ($action === 'unlink_shared_record') {
            $entityType = (string)($_POST['entity_type'] ?? '');
            $entityId = (int)($_POST['entity_id'] ?? 0);
            if (unlinkSharedRecord($pdo, $userId, $entityType, $entityId, $alerts)) {
                $_SESSION['flash_success'] = 'Linked record removed from your account.';
                header('Location: ' . $basePath . '/account?view=' . ($entityType === 'horse' ? 'horses' : 'people'));
                exit;
            }
        } elseif ($action === 'save_horse') {
            $horseId = (int)($_POST['horse_id'] ?? 0);
            $existingHorse = $horseId > 0 ? fetchHorseForUserById($pdo, $userId, $horseId) : null;
            if ($horseId > 0 && (!$existingHorse || !empty($existingHorse['is_linked']))) {
                $alerts[] = ['type' => 'danger', 'message' => 'Horse not available to edit.'];
                $savedId = null;
            } else {
                $horseData = $existingHorse ?: [];
                $editableFields = $existingHorse
                    ? ['name', 'owner_name', 'breed', 'colour', 'sex', 'height_cm', 'qualification_id', 'year_of_birth', 'passport_number']
                    : ['name'];
                foreach ($editableFields as $field) {
                    if (array_key_exists($field, $_POST)) $horseData[$field] = $_POST[$field];
                }
                $savedId = null;
                if (!$existingHorse || horseLogbookDetailsAreValid($pdo, $horseData, $alerts)) {
                    $savedId = saveHorseForUser($pdo, $userId, $horseData, $alerts, $horseId > 0 ? $horseId : null);
                }
            }
            if ($savedId && !$alerts) {
                if ($horseId <= 0) {
                    header('Location: ' . $basePath . '/logbooks?horse_id=' . (int)$savedId . '&choose=1');
                } else {
                    $_SESSION['flash_success'] = 'Horse updated.';
                    header('Location: ' . $basePath . '/account?view=horses');
                }
                exit;
            }
        } elseif ($action === 'archive_horse') {
            $horseId = (int)($_POST['horse_id'] ?? 0);
            if ($horseId > 0 && archiveHorseForUser($pdo, $userId, $horseId, $alerts)) {
                $_SESSION['flash_success'] = 'Horse archived.';
                header('Location: ' . $basePath . '/account?view=horses');
                exit;
            }
        } elseif ($action === 'add_logbook') {
            header('Location: ' . $basePath . '/logbooks?horse_id=' . (int)($_POST['horse_id'] ?? 0));
            exit;
        }
    }
    $activeTab = $action === 'register' ? 'register' : 'login';
}

$isLoggedIn = !empty($currentUser) && !in_array($authView, ['forgot', 'reset-sent', 'reset'], true);
$showOnboardingWelcome = $isLoggedIn && migrationConsumeAccountWelcome($pdo,$currentUser);
$accountIntroModal = $isLoggedIn && $isAccountManagementView ? fetchAccountIntroModal($pdo, $accountView) : null;
$horseAccountIntroModal = $isLoggedIn && $accountView === 'people' ? fetchAccountIntroModal($pdo, 'horses') : null;
$personConsentModals = $isLoggedIn ? [
    'general_email' => fetchAccountIntroModal($pdo, 'person_general_email'),
    'ride_notice' => fetchAccountIntroModal($pdo, 'person_ride_notice'),
    'renewal_reminder' => fetchAccountIntroModal($pdo, 'person_renewal_reminder'),
] : [];
$accountIntroAutoOpen = false;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo $isLoggedIn ? 'Account' : 'Login'; ?> | <?php echo h($siteSettings['hero_title']); ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/css/bootstrap.min.css" rel="stylesheet" crossorigin="anonymous">
	    <style>
        :root {
            --green: #146118;
            --green-alt: #1f7c24;
            --cream: #f7f8f1;
            --text-main: #0c2a12;
            --muted: #476146;
            --accent: var(--green);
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
        .card-strong { box-shadow: 0 20px 60px rgba(0,0,0,0.12); }
	        .badge-role {
            background: rgba(20, 97, 24, 0.12);
            color: var(--green);
            border: 1px solid rgba(20, 97, 24, 0.2);
            border-radius: 999px;
            padding: 4px 12px;
            font-weight: 700;
            letter-spacing: 0.02em;
	        }
	        .sort-link { display: inline-flex; align-items: center; gap: 0.35rem; }
	        .sort-arrow { display: inline-block; width: 1ch; text-align: center; color: #888; }
        .meta-chip {
            background: rgba(20, 97, 24, 0.12);
            color: var(--green);
            padding: 6px 10px;
            border-radius: 999px;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-weight: 700;
        }
        .divider {
            height: 1px;
            background: linear-gradient(90deg, transparent, rgba(0, 0, 0, 0.08), transparent);
            margin: 1.25rem 0;
        }
        .stat-pill {
            display: flex;
            align-items: center;
            gap: 10px;
            padding: 12px 14px;
            border-radius: 14px;
            background: rgba(20, 97, 24, 0.08);
            color: var(--green);
            font-weight: 700;
        }
        .stat-pill .small { color: #23492a; }
        .quick-actions .btn { min-width: 130px; }
        .account-stat-label-phone { display: none; }
        @media (max-width: 575.98px) {
            .account-summary-layout {
                display: flex !important;
                flex-direction: column !important;
                align-items: start !important;
                gap: 0.6rem !important;
            }
            .account-summary-identity {
                flex-direction: column;
                align-items: flex-start !important;
                gap: 0.55rem !important;
                min-width: 0;
                width: 100%;
            }
            .account-summary-layout .account-member-metrics {
                display: grid;
                grid-template-columns: minmax(135px, 1fr) minmax(0, 1fr);
                align-items: stretch;
                gap: 0.5rem;
                width: 100%;
            }
            .account-summary-layout .account-member-metrics > .border { min-width: 0 !important; }
            .account-mobile-stats {
                display: grid;
                grid-template-rows: repeat(2, minmax(0, 1fr));
                gap: 0.35rem;
            }
            .account-mobile-stats .stat-pill {
                display: flex;
                align-items: baseline;
                justify-content: center;
                gap: 0.3rem;
                padding: 0.35rem 0.45rem;
            }
            .account-summary-actions {
                display: grid !important;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 0.4rem !important;
                width: 100%;
            }
            .account-summary-actions .btn {
                width: 100%;
                padding: 0.4rem 0.3rem;
                font-size: 0.78rem;
            }
            .account-stats,
            .account-stats-divider { display: none !important; }
            .account-stat-label-full { display: none; }
            .account-stat-label-phone { display: inline; }
        }
        .account-mobile-stats { display: none; }
        @media (max-width: 575.98px) {
            .account-mobile-stats { display: grid; }
            .account-bookings-table th,
            .account-bookings-table td {
                white-space: nowrap;
                padding: 0.3rem;
            }
        }
        .table thead th { font-size: 0.85rem; letter-spacing: 0.01em; }
        .table td, .table th { vertical-align: middle; }
        .small-link {
            font-size: 0.95rem;
            font-weight: 700;
            color: var(--green-alt);
        }
        .auth-helper {
            background: rgba(255, 255, 255, 0.8);
            border: 1px solid rgba(0, 0, 0, 0.04);
            border-radius: 14px;
        }
        .glass-card {
            background: rgba(255, 255, 255, 0.8);
            backdrop-filter: blur(12px);
            -webkit-backdrop-filter: blur(12px);
            border: 1px solid rgba(0, 0, 0, 0.04);
            box-shadow: 0 12px 40px rgba(15, 23, 42, 0.12), inset 0 1px 0 rgba(255, 255, 255, 0.5);
        }
        .btn-toggle {
            background: var(--site-btn-quiet-bg, #f2f5ee);
            color: var(--site-btn-quiet-text, var(--green));
            border: 1px solid var(--site-btn-quiet-border, rgba(20, 97, 24, 0.2));
            border-radius: 12px;
            padding: 0.65rem 1.4rem;
            transition: background-color 0.22s ease, border-color 0.22s ease, color 0.22s ease, box-shadow 0.22s ease, transform 0.22s ease;
        }
        .btn-toggle:hover,
        .btn-toggle:focus-visible {
            background: rgba(20, 97, 24, 0.12);
            border-color: rgba(20, 97, 24, 0.38);
            color: var(--green-alt);
            transform: translateY(-1px);
            box-shadow: var(--site-btn-hover-shadow, 0 10px 24px rgba(20, 97, 24, 0.16));
        }
        .btn-toggle.active {
            color: #f8fbf7;
            background: var(--accent);
            border-color: var(--accent);
            box-shadow: 0 10px 30px rgba(20, 97, 24, 0.28);
        }
        .btn-toggle.active:hover,
        .btn-toggle.active:focus-visible {
            color: #f8fbf7;
            background: var(--green-alt);
            border-color: var(--green-alt);
        }
        .auth-link-row {
            display: flex;
            justify-content: space-between;
            align-items: center;
            gap: 0.75rem;
            flex-wrap: wrap;
        }
        .auth-link-row .btn {
            min-width: 0;
        }
        .auth-link-btn {
            padding: 0.5rem 0.9rem;
            font-size: 0.9rem;
            font-weight: 700;
            border-radius: 10px;
        }
        .form-control, .form-select {
            background: rgba(255, 255, 255, 0.9);
            border: 1px solid rgba(0, 0, 0, 0.06);
            color: var(--text-main);
            border-radius: 12px;
        }
        .form-control:focus, .form-select:focus {
            border-color: var(--accent);
            box-shadow: 0 0 0 0.25rem rgba(20, 97, 24, 0.18);
            background: #fff;
            color: var(--text-main);
        }
        .placeholder-muted::placeholder {
            color: var(--muted);
            transition: color 0.2s ease;
        }
        .linked-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            border-radius: 999px;
            border: 1px solid rgba(20, 97, 24, 0.2);
            color: var(--green);
            background: rgba(20, 97, 24, 0.08);
            padding: 2px 8px;
            font-size: 0.75rem;
            font-weight: 800;
        }
        .btn-logbook-action {
            width: 140px;
            white-space: nowrap;
        }
        .btn-logbook-action:disabled,
        .btn-logbook-action.disabled {
            background: #e5e7e9;
            border-color: #e5e7e9;
            color: #555b61;
            opacity: 1;
            box-shadow: none;
        }
        .person-type-icon {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 1.45rem;
            height: 1.45rem;
            border-radius: 999px;
            border: 1px solid rgba(20, 97, 24, 0.18);
            color: var(--green);
            background: rgba(20, 97, 24, 0.08);
            font-size: 0.78rem;
            vertical-align: middle;
        }
        .person-type-select {
            font-family: "Manrope", system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", sans-serif;
            font-weight: 400;
        }
        .account-people-table .btn:disabled,
        .account-people-table .btn.disabled {
            background: #e5e7e9;
            border-color: #e5e7e9;
            color: #555b61;
            opacity: 1;
            box-shadow: none;
        }
        .membership-status {
            display: inline-flex;
            align-items: center;
            gap: 0.35rem;
            white-space: nowrap;
        }
        .membership-status-active { color: #198754; }
        .membership-status-renewed { color: #b26a00; }
        .membership-status-inactive { color: #dc3545; }
        .account-person-contact{display:grid;gap:1rem 1.5rem;grid-template-columns:minmax(0,1fr)}
        @media(min-width:768px){.account-person-contact{grid-template-columns:repeat(2,minmax(0,1fr));grid-template-areas:"phone address" "postcode address"}.account-contact-phone{grid-area:phone}.account-contact-postcode{grid-area:postcode}.account-contact-address{grid-area:address;display:flex;flex-direction:column}.account-contact-address textarea{flex:1;min-height:0}}
        .account-detail-list { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.5fr); margin: 0; }
        .account-detail-list dt,
        .account-detail-list dd { margin: 0; padding: 0.7rem 0; border-bottom: 1px solid rgba(0, 0, 0, 0.08); }
        .account-detail-list dt { padding-right: 1rem; color: var(--muted); font-size: 0.85rem; }
        .account-detail-list dd { overflow-wrap: anywhere; white-space: pre-line; font-weight: 700; }
        @media (max-width: 767.98px) {
            .membership-purchased-column { display: none; }
            .membership-actions-column { display: none; }
            .account-horse-logbooks-table .horse-logbook-purchased-column { display: none; }
            .booking-reference-column { display: none; }
            .booking-item-column { min-width: 8rem; white-space: normal !important; overflow-wrap: anywhere; }
            .account-people-table .person-type-icon,
            .people-postcode-column,
            .people-email-column,
            .people-phone-column,
            .people-actions-column { display: none; }
            .account-people-table th,
            .account-people-table td {
                padding-left: 0.25rem;
                padding-right: 0.25rem;
            }
            .people-membership-heading-full { display: none; }
            .people-membership-heading-mobile { display: inline !important; }
            .people-data-row > td { border-bottom: 0; }
            .people-mobile-actions-cell {
                padding: 0.25rem 0.3rem 0.75rem !important;
                border-bottom-color: #c5c9c5 !important;
            }
            .people-mobile-actions {
                display: grid;
                grid-template-columns: repeat(3, 1fr);
                gap: 0.35rem;
            }
            .people-mobile-actions > *,
            .people-mobile-actions .btn {
                width: 100%;
                min-width: 0;
            }
            .people-mobile-actions > form {
                display: flex;
                height: 100%;
            }
            .people-mobile-actions .btn {
                display: flex;
                align-items: center;
                justify-content: center;
                min-height: 2.5rem;
                height: 100%;
                padding: 0.4rem 0.2rem;
                font-size: 0.75rem;
                line-height: 1.15;
                white-space: normal;
            }
            .horse-breed-column,
            .horse-actions-column { display: none; }
            .account-horses-table th,
            .account-horses-table td {
                padding-left: 0.25rem;
                padding-right: 0.25rem;
            }
            .horse-data-row > td { border-bottom: 0; }
            .horse-mobile-actions-cell {
                padding: 0.25rem 0.3rem 0.75rem !important;
                border-bottom-color: #c5c9c5 !important;
            }
            .horse-mobile-actions {
                display: grid;
                grid-template-columns: repeat(3, 1fr);
                gap: 0.35rem;
            }
            .horse-mobile-actions > *,
            .horse-mobile-actions .btn {
                width: 100%;
                min-width: 0;
            }
            .horse-mobile-actions > form {
                display: flex;
                height: 100%;
            }
            .horse-mobile-actions .btn {
                display: flex;
                align-items: center;
                justify-content: center;
                min-height: 2.5rem;
                height: 100%;
                padding: 0.4rem 0.2rem;
                font-size: 0.75rem;
                line-height: 1.15;
                white-space: normal;
            }
            .js-account-detail-row { cursor: pointer; }
            .membership-status-cell,
            .membership-status-heading { width: 1%; padding-left: 0.3rem !important; padding-right: 0.3rem !important; text-align: center; }
            .membership-status-label,
            .membership-status-heading-label {
                position: absolute !important;
                width: 1px !important;
                height: 1px !important;
                padding: 0 !important;
                margin: -1px !important;
                overflow: hidden !important;
                clip: rect(0, 0, 0, 0) !important;
                white-space: nowrap !important;
                border: 0 !important;
            }
        }
        .people-membership-heading-mobile { display: none; }
    </style>
    <?php include __DIR__ . '/views/header_styles.php'; ?>
</head>
<body class="<?php echo $showPageHero ? 'show-page-hero' : ''; ?>">
    <?php include __DIR__ . '/views/header.php'; ?>

	    <header class="page-hero">
	        <div class="container">
<div class="row align-items-center g-3">
<div class="col-12 col-lg-9">
	            <p class="mb-1 text-uppercase small fw-bold text-white-50">Account</p>
	            <h1 class="fw-bold mb-1">
                    <?php
                    if (!$isLoggedIn) {
                        echo 'Sign in to manage your account';
                    } elseif ($accountView === 'people') {
                        echo 'Your account';
                    } elseif ($accountView === 'horses') {
                        echo 'Your horses';
                    } elseif ($accountView === 'shares') {
                        echo 'Shares';
                    } elseif ($accountView === 'my-account') {
                        echo 'My Account';
                    } else {
                        echo 'Your account';
                    }
                    ?>
                </h1>
	            <div class="text-white-50">
	                <?php echo $isLoggedIn ? 'Manage memberships, people, horses, and your basket.' : 'Create an account to manage bookings and memberships.'; ?>
	            </div>
	            <div class="d-flex flex-wrap gap-2 mt-3">
	                <span class="meta-chip">Memberships: <?php echo $activeMembershipCount; ?> active<?php echo $previousMembershipCount ? ' · ' . $previousMembershipCount . ' previous' : ''; ?></span>
	                <span class="meta-chip">Basket: <?php echo $basketCount; ?></span>
	                <?php if ($isLoggedIn): ?>
	                    <span class="meta-chip text-white bg-success border-0">Role: <?php echo h($currentUser['role'] ?? 'user'); ?></span>
	                <?php endif; ?>
            </div>

</div>
<?php include __DIR__ . '/views/page_heading_actions.php'; ?>
</div>
</div>
    </header>

    <main class="py-5">
        <div class="container">
            <?php include __DIR__ . '/views/alerts.php'; ?>
            <?php include __DIR__ . '/views/legacy_balance_notice.php'; ?>

	            <?php if ($isLoggedIn): ?>
	                <div class="row g-4">
	                    <div class="col-12">
	                        <div class="card-soft <?php echo $isAccountManagementView ? 'p-3' : 'p-4'; ?>">
	                            <?php if ($isAccountManagementView): ?>
	                                <h2 class="h4 fw-bold mb-3"><?php echo h($accountSectionTitle); ?></h2>
	                            <?php endif; ?>
	                            <div class="d-flex flex-column flex-md-row justify-content-between align-items-start gap-3 account-summary-layout">
	                                <div class="d-flex flex-wrap align-items-center gap-3 account-summary-identity">
	                                    <div>
	                                    <div class="text-uppercase small text-muted">Signed in as</div>
	                                    <div class="fw-bold h3 mb-1"><?php echo h($accountName); ?></div>
	                                    <div class="text-muted small"><?php echo h($currentUser['email'] ?? ''); ?></div>
	                                    </div>
	                                    <div class="account-member-metrics">
	                                    <?php if ($loggedInMembershipNumber !== ''): ?>
	                                        <div class="border rounded-3 px-3 py-2 bg-light text-center" style="min-width:135px;">
	                                            <div class="text-uppercase text-muted" style="font-size:.68rem;line-height:1.1;">Membership Number</div>
	                                            <div class="fw-bold fs-4 lh-sm mt-1"><?php echo h($loggedInMembershipNumber); ?></div>
	                                        </div>
	                                    <?php else: ?>
	                                        <a href="<?php echo h($basePath); ?>/memberships" class="d-block border border-warning rounded-3 px-3 py-2 bg-warning-subtle text-center text-body text-decoration-none" style="min-width:135px;">
	                                            <div class="text-uppercase text-muted" style="font-size:.68rem;line-height:1.1;">Membership</div>
	                                            <div class="fw-bold lh-sm mt-1">Join Now</div>
	                                        </a>
	                                    <?php endif; ?>
	                                        <div class="account-mobile-stats">
	                                            <div class="stat-pill"><div class="fw-bold"><?php echo $basketCount; ?></div><div class="small text-uppercase">Basket</div></div>
	                                            <div class="stat-pill"><div class="fw-bold"><?php echo '£' . number_format((float)$userCreditBalance, 2); ?></div><div class="small text-uppercase">Credit</div></div>
	                                        </div>
	                                    </div>
	                                </div>
	                                <div class="d-flex flex-wrap gap-2 align-items-center account-summary-actions">
	                                    <?php if ($canViewAdmin): ?>
	                                        <a class="btn btn-outline-success" href="<?php echo h($basePath); ?>/admin/index.php">Admin</a>
	                                    <?php endif; ?>
	                                </div>
	                            </div>

	                            <div class="divider account-stats-divider"></div>

	                            <div class="d-flex flex-wrap gap-2 account-stats">
	                                <div class="stat-pill account-stat-memberships">
	                                    <div class="fw-bold"><?php echo $activeMembershipCount; ?></div>
	                                    <div class="small text-uppercase">Active memberships</div>
	                                </div>
	                                <div class="stat-pill account-stat-horse-logbooks">
	                                    <div class="fw-bold"><?php echo $activeHorseLogbookCount; ?></div>
	                                    <div class="small text-uppercase">Active Horse Logbooks</div>
	                                </div>
	                                <div class="stat-pill account-stat-basket">
	                                    <div class="fw-bold"><?php echo $basketCount; ?></div>
	                                    <div class="small text-uppercase"><span class="account-stat-label-full">Basket items</span><span class="account-stat-label-phone">Basket</span></div>
	                                </div>
	                                <div class="stat-pill account-stat-bookings">
	                                    <div class="fw-bold"><?php echo $userBookingCount; ?></div>
	                                    <div class="small text-uppercase">Bookings</div>
	                                </div>
		                                <div class="stat-pill account-stat-credit">
		                                    <div class="fw-bold"><?php echo '£' . number_format((float)$userCreditBalance, 2); ?></div>
		                                    <div class="small text-uppercase"><span class="account-stat-label-full">Credit balance</span><span class="account-stat-label-phone">Credit</span></div>
		                                </div>
		                            </div>
		                        </div>

                                <?php if ($incomingShareRequests): ?>
                                <div class="card-soft p-4 mt-4 border border-danger-subtle bg-danger-subtle" id="share-requests">
                                    <div>
                                        <div class="fw-bold text-danger-emphasis">Shared with you</div>
                                        <div class="text-muted small">Accept or decline pending share requests.<br>
                                            Once accepted, you can use the shared person or horse when making ride entries.
                                        </div>
                                    </div>
                                        <div class="divider"></div>
                                        <div class="table-responsive">
                                            <table class="table table-sm align-middle mb-0">
                                                <thead class="table-light">
                                                    <tr>
                                                        <th><span class="d-md-none">Person</span><span class="d-none d-md-inline">Record</span></th>
                                                        <th>Shared by</th>
                                                        <th class="d-none d-md-table-cell">Expires</th>
                                                        <th class="text-end">Actions</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($incomingShareRequests as $request): ?>
                                                        <?php
                                                        $creator = trim((string)($request['creator_first_name'] ?? '') . ' ' . (string)($request['creator_last_name'] ?? ''));
                                                        if ($creator === '') {
                                                            $creator = (string)($request['creator_email'] ?? 'User');
                                                        }
                                                        ?>
                                                        <tr>
                                                            <td class="fw-semibold"><span class="d-none d-md-inline"><?php echo h(ucfirst((string)$request['entity_type'])); ?>: </span><?php echo h((string)$request['entity_label']); ?></td>
                                                            <td class="text-muted small"><?php echo h($creator); ?></td>
                                                            <td class="text-muted small d-none d-md-table-cell"><?php echo h(format_display_date($request['expires_at'] ?? null, '—')); ?></td>
                                                            <td class="text-end">
                                                                <form method="post" class="d-inline">
                                                                    <input type="hidden" name="action" value="accept_share_request">
                                                                    <input type="hidden" name="request_id" value="<?php echo (int)$request['id']; ?>">
                                                                    <button class="btn btn-sm btn-success" type="submit">Accept</button>
                                                                </form>
                                                                <form method="post" class="d-inline">
                                                                    <input type="hidden" name="action" value="decline_share_request">
                                                                    <input type="hidden" name="request_id" value="<?php echo (int)$request['id']; ?>">
                                                                    <button class="btn btn-sm btn-outline-secondary" type="submit">Decline</button>
                                                                </form>
                                                            </td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                </div>
                                <?php endif; ?>

                            <?php if ($accountView === 'my-account'): ?>
                                <div class="card-soft p-4 mt-4">
                                    <div class="d-flex flex-column flex-md-row justify-content-between align-items-start gap-3 mb-3">
                                        <div>
                                            <div class="text-uppercase small text-muted">User account</div>
                                            <h4 class="fw-bold mb-1">Login details</h4>
                                            <p class="text-muted small mb-0">These details belong to your website user account, not a person or membership record.</p>
                                        </div>
                                        <?php if ($accountIntroModal): ?>
                                            <button class="btn btn-sm btn-outline-secondary text-nowrap" type="button" data-bs-toggle="modal" data-bs-target="#accountIntroModal">
                                                <i class="fa-solid fa-circle-info" aria-hidden="true"></i> More Information
                                            </button>
                                        <?php endif; ?>
                                    </div>
                                    <form method="POST" class="row g-3">
                                        <input type="hidden" name="action" value="save_user_details">
                                        <div class="col-md-6">
                                            <label class="form-label" for="user_first_name">First name</label>
                                            <input class="form-control" id="user_first_name" name="first_name" value="<?php echo h((string)($_POST['first_name'] ?? $currentUser['first_name'] ?? '')); ?>" autocomplete="given-name" required>
                                        </div>
                                        <div class="col-md-6">
                                            <label class="form-label" for="user_last_name">Last name</label>
                                            <input class="form-control" id="user_last_name" name="last_name" value="<?php echo h((string)($_POST['last_name'] ?? $currentUser['last_name'] ?? '')); ?>" autocomplete="family-name" required>
                                        </div>
                                        <div class="col-md-7">
                                            <label class="form-label" for="user_email">Login email</label>
                                            <input class="form-control" type="email" id="user_email" name="email" value="<?php echo h((string)($_POST['email'] ?? $currentUser['email'] ?? '')); ?>" autocomplete="email" required>
                                        </div>
                                        <div class="col-md-5">
                                            <div class="form-text mt-4">Changing your login email opens a confirmation with matching People. Your current password will be requested there.</div>
                                        </div>
                                        <div class="col-12">
                                            <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="user_ride_notice" name="ride_notice_opt_in" value="1" <?php echo !empty(($action ?? '') === 'save_user_details' ? ($_POST['ride_notice_opt_in'] ?? 0) : ($currentUser['ride_notice_opt_in'] ?? 0)) ? 'checked' : ''; ?>><label class="form-check-label" for="user_ride_notice">Ride Reminders and Updates</label></div>
                                            <div class="form-text">This choice does not stop essential emails about events you have entered.</div>
                                        </div>
                                        <div class="col-12"><button class="btn btn-success">Save Login Details</button></div>
                                    </form>
                                </div>

                                <div class="card-soft p-4 mt-4">
                                    <div class="text-uppercase small text-muted">Security</div>
                                    <h4 class="fw-bold mb-1">Change Password</h4>
                                    <p class="text-muted small">Enter your new password twice so it can be checked before saving.</p>
                                    <form method="POST" class="row g-3">
                                        <input type="hidden" name="action" value="change_own_password">
                                        <div class="col-md-4"><label class="form-label" for="password_current">Current password</label><input class="form-control" type="password" id="password_current" name="current_password" autocomplete="current-password" required></div>
                                        <div class="col-md-4"><label class="form-label" for="password_new">New password</label><input class="form-control" type="password" id="password_new" name="new_password" minlength="8" autocomplete="new-password" required></div>
                                        <div class="col-md-4"><label class="form-label" for="password_confirm">Repeat new password</label><input class="form-control" type="password" id="password_confirm" name="confirm_password" minlength="8" autocomplete="new-password" required></div>
                                        <div class="col-12"><button class="btn btn-success">Change Password</button></div>
                                    </form>
                                </div>

                                <?php if ($authAppManagementEnabled): ?>
                                <div class="card-soft p-4 mt-4">
                                    <div class="d-flex flex-column flex-md-row justify-content-between align-items-start gap-3 mb-3">
                                        <div>
                                            <div class="text-uppercase small text-muted">Security</div>
                                            <h4 class="fw-bold mb-1">Authenticator app</h4>
                                            <div class="text-muted small">Use a 6-digit code from an authentication app as a sign-in option.</div>
                                        </div>
                                        <div class="d-flex align-items-center gap-2">
                                            <?php if ($accountIntroModal): ?><button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="modal" data-bs-target="#accountIntroModal"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> Information</button><?php endif; ?>
                                            <span class="badge-role"><?php echo !empty($authAppStatus['enabled']) ? 'Enabled' : 'Not set up'; ?></span>
                                        </div>
                                    </div>
                                    <?php if (!empty($authAppStatus['enabled'])): ?><p class="text-muted small mb-3">Confirmed <?php echo h(format_display_date($authAppStatus['confirmed_at'] ?? null, 'recently')); ?>.</p><?php endif; ?>
                                    <?php if (!$authAppSetup): ?>
                                        <form method="POST" class="row g-3">
                                            <div class="col-12"><p class="text-muted small mb-0">For your security, enter your current password<?php echo !empty($authAppStatus['enabled']) ? ' or a code from your existing authenticator app' : ''; ?> before changing authenticator access. If you cannot provide this, log out and use Forgot Password to recover your account.</p></div>
                                            <div class="col-md-6"><label class="form-label" for="auth-security-password">Current password</label><input type="password" name="auth_password" id="auth-security-password" class="form-control" autocomplete="current-password"></div>
                                            <?php if (!empty($authAppStatus['enabled'])): ?><div class="col-md-6"><label class="form-label" for="auth-existing-code">Existing authenticator code (instead of password)</label><input type="text" name="auth_existing_code" id="auth-existing-code" class="form-control" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code"></div><?php endif; ?>
                                            <div class="col-12 d-flex flex-wrap gap-2"><button class="btn btn-success" name="action" value="auth_app_begin_setup"><?php echo !empty($authAppStatus['enabled']) ? 'Replace Authenticator App' : 'Verify and Set Up Authenticator App'; ?></button>
                                            <?php if (!empty($authAppStatus['enabled'])): ?><button class="btn btn-outline-danger" name="action" value="auth_app_disable" onclick="return confirm('Disable authenticator app login for this account?');">Verify and Disable Authenticator App</button><?php endif; ?></div>
                                        </form>
                                    <?php else: ?>
                                        <p class="text-muted small">Complete setup within <?php echo (int)(authAppSecurityPolicy()['setup_verification_seconds']/60); ?> minutes of verification.<?php if (!empty($authAppStatus['enabled'])): ?> Your existing authenticator stays active until the replacement is confirmed.<?php endif; ?></p>
                                            <div class="row g-4 align-items-start">
                                                <div class="col-md-auto">
                                                    <?php if (!empty($authAppSetup['qr_data_uri'])): ?>
                                                        <img src="<?php echo h($authAppSetup['qr_data_uri']); ?>" alt="Authenticator app QR code" width="220" height="220" class="border rounded bg-white p-2">
                                                    <?php else: ?>
                                                        <div class="border rounded bg-white p-3 text-muted small" style="max-width: 220px;">QR generation is unavailable on this server. Enter the setup key manually.</div>
                                                    <?php endif; ?>
                                                </div>
                                                <div class="col-md">
                                                    <label class="form-label fw-semibold">Setup key</label>
                                                    <div class="form-control bg-white fw-bold" style="height: auto; word-break: break-word;"><?php echo h($authAppSetup['formatted_secret'] ?? ''); ?></div>
                                                    <div class="text-muted small mt-2">Scan the QR code or enter this key in your authenticator app, then type the current 6-digit code below.</div>
                                                    <form method="POST" class="row g-3 mt-1">
                                                        <input type="hidden" name="action" value="auth_app_confirm_setup">
                                                        <div class="col-sm-7 col-lg-5">
                                                            <label class="form-label">Code</label>
                                                            <input type="text" name="code" class="form-control" placeholder="123456" inputmode="numeric" pattern="[0-9]*" autocomplete="one-time-code" required>
                                                        </div>
                                                        <div class="col-12">
                                                            <button class="btn btn-success">Verify and Enable</button>
                                                        </div>
                                                    </form>
                                                </div>
                                            </div>
                                    <?php endif; ?>
                                </div>

                                <?php endif; ?>

                            <?php elseif ($accountView === 'recognition'): ?>
                                <?php
                                $recognitionPeople = array_values(array_filter(fetchMembersForUser($pdo, $userId), static fn(array $p): bool => empty($p['is_linked'])));
                                $recognitionHorses = array_values(array_filter(fetchHorsesForUser($pdo, $userId), static fn(array $h): bool => empty($h['is_linked'])));
                                $recognitionOrganisations = fetchRecognisedOrganisations($pdo);
                                $recognitionApplications = fetchExternalRecognitionsForUser($pdo, $userId);
                                $recognitionPersonId = (int)($_GET['person_id'] ?? 0);
                                ?>
                                <div class="alert alert-info">External recognition allows an eligible visiting rider or horse to enter applicable rides. It does not create ILDRA membership, an ILDRA membership number or an ILDRA horse logbook.</div>
                                <div class="row g-4">
                                    <div class="col-12 col-lg-5">
                                        <div class="border rounded p-3">
                                            <h3 class="h6 fw-bold">Apply for recognition</h3>
                                            <form method="post" class="row g-3" id="recognitionApplicationForm">
                                                <input type="hidden" name="action" value="apply_external_recognition">
                                                <div class="col-12"><label class="form-label">Recognition for</label><select class="form-select" name="subject_type" id="recognitionSubjectType"><option value="rider">Rider</option><option value="horse">Horse</option></select></div>
                                                <div class="col-12" id="recognitionRiderField"><label class="form-label">Person</label><select class="form-select" name="subject_id" data-recognition-subject="rider"><option value="">Choose...</option><?php foreach($recognitionPeople as $person): ?><option value="<?php echo (int)$person['id']; ?>" <?php echo (int)$person['id'] === $recognitionPersonId ? 'selected' : ''; ?>><?php echo h(trim((string)$person['first_name'].' '.(string)$person['last_name'])); ?></option><?php endforeach; ?></select></div>
                                                <div class="col-12 d-none" id="recognitionHorseField"><label class="form-label">Horse</label><select class="form-select" data-recognition-subject="horse"><option value="">Choose...</option><?php foreach($recognitionHorses as $horse): ?><option value="<?php echo (int)$horse['id']; ?>"><?php echo h((string)$horse['name']); ?></option><?php endforeach; ?></select></div>
                                                <div class="col-12"><label class="form-label">Organisation</label><select class="form-select" name="organisation_id" id="recognitionOrganisation"><option value="">Other organisation</option><?php foreach($recognitionOrganisations as $organisation): ?><option value="<?php echo (int)$organisation['id']; ?>"><?php echo h((string)$organisation['name'].' ['.(string)$organisation['country_code'].']'); ?></option><?php endforeach; ?></select></div>
                                                <div class="col-12" id="recognitionOtherFields"><div class="row g-3"><div class="col-md-8"><label class="form-label">Other organisation name</label><input class="form-control" name="other_organisation_name"></div><div class="col-md-4"><label class="form-label">Country</label><input class="form-control text-uppercase" name="organisation_country_code" maxlength="2" placeholder="IE"></div></div></div>
                                                <div class="col-md-7"><label class="form-label">External membership or registration number</label><input class="form-control" name="credential_number" required></div>
                                                <div class="col-md-5"><label class="form-label">Valid until</label><input class="form-control" type="date" name="valid_until" required></div>
                                                <div class="col-12"><label class="form-label">Notes <span class="text-muted">(optional)</span></label><textarea class="form-control" name="applicant_notes" rows="2"></textarea></div>
                                                <div class="col-12"><button class="btn btn-success">Submit for Review</button></div>
                                            </form>
                                        </div>
                                    </div>
                                    <div class="col-12 col-lg-7"><h3 class="h6 fw-bold">Applications</h3><div class="table-responsive"><table class="table table-sm align-middle"><thead><tr><th>For</th><th>Organisation</th><th>Number</th><th>Valid until</th><th>Status</th></tr></thead><tbody><?php foreach($recognitionApplications as $application): ?><tr><td><?php echo h((string)($application['person_name'] ?: $application['horse_name'])); ?></td><td><?php echo h((string)($application['organisation_name'] ?: $application['other_organisation_name'])); ?></td><td><?php echo h((string)$application['credential_number']); ?></td><td><?php echo h(format_display_date($application['valid_until'])); ?></td><td class="text-capitalize"><?php echo h(str_replace('_',' ',(string)$application['status'])); ?></td></tr><?php endforeach; ?><?php if(!$recognitionApplications): ?><tr><td colspan="5" class="text-muted">No applications submitted.</td></tr><?php endif; ?></tbody></table></div></div>
                                </div>
                                <script>
                                (() => { const type=document.getElementById('recognitionSubjectType'), rider=document.getElementById('recognitionRiderField'), horse=document.getElementById('recognitionHorseField'), org=document.getElementById('recognitionOrganisation'), other=document.getElementById('recognitionOtherFields'); const sync=()=>{const isHorse=type.value==='horse'; rider.classList.toggle('d-none',isHorse); horse.classList.toggle('d-none',!isHorse); const riderSelect=rider.querySelector('select'),horseSelect=horse.querySelector('select'); riderSelect.name=isHorse?'':'subject_id'; horseSelect.name=isHorse?'subject_id':'';}; type.addEventListener('change',sync); org.addEventListener('change',()=>other.classList.toggle('d-none',org.value!=='')); sync(); })();
                                </script>
                            <?php elseif ($accountView === 'people'): ?>
                                <?php
                                $userId = (int)($currentUser['id'] ?? 0);
                                $peopleAll = fetchMembersForUser($pdo, $userId, true);
                                $activePeople = array_values(array_filter($peopleAll, static fn(array $p): bool => (int)($p['is_archived'] ?? 0) === 0));
                                $archivedPeople = array_values(array_filter($peopleAll, static fn(array $p): bool => (int)($p['is_archived'] ?? 0) === 1));
                                $personMembershipYears = [];
                                foreach (fetchMemberships($pdo) as $membershipPurchase) {
                                    $membershipPersonId = (int)($membershipPurchase['member_id'] ?? 0);
                                    $membershipYear = (int)($membershipPurchase['membership_year'] ?? 0);
                                    if ($membershipPersonId > 0 && $membershipYear > ($personMembershipYears[$membershipPersonId] ?? 0)) {
                                        $personMembershipYears[$membershipPersonId] = $membershipYear;
                                    }
                                }
                                $editPersonId = (int)($_GET['person_id'] ?? 0);
                                if (!$editPersonId && ($_GET['email_preferences'] ?? '') === 'ride_notice') {
                                    $ownedPeople = array_values(array_filter($activePeople, static fn(array $person): bool => empty($person['is_linked']) && (int)$person['owner_user_id'] === $userId));
                                    $matchingPeople = array_values(array_filter($ownedPeople, static fn(array $person): bool =>
                                        strcasecmp(trim((string)$person['first_name']), trim((string)($currentUser['first_name'] ?? ''))) === 0
                                        && strcasecmp(trim((string)$person['last_name']), trim((string)($currentUser['last_name'] ?? ''))) === 0
                                        && trim((string)$person['first_name']) !== ''
                                        && trim((string)$person['last_name']) !== ''
                                    ));
                                    if (count($matchingPeople) === 1) $editPersonId = (int)$matchingPeople[0]['id'];
                                }
                                $editPerson = $editPersonId > 0 ? fetchPersonForUserById($pdo, $userId, $editPersonId) : null;
                                if ($editPerson && !empty($editPerson['is_linked'])) {
                                    $editPerson = null;
                                }
                                if (($action ?? '') === 'save_person' && !empty($alerts)) {
                                    $editPerson = array_merge($editPerson ?: [], $_POST);
                                    $editPerson['id'] = (int)($_POST['person_id'] ?? 0);
                                }
                                $accountIntroAutoOpen = !$activePeople && !$editPerson && !(($action ?? '') === 'save_person' && !empty($alerts));
                                $riderQualifications = fetchHorseQualifications($pdo);
                                ?>

	                                <div class="card-soft p-4 mt-4" id="people">
                                    <?php if (($_GET['email_preferences'] ?? '') === 'ride_notice'): ?>
                                        <div class="alert alert-info">To receive Ride Reminders and Updates, edit your person record, tick Ride Reminders and Updates and save your changes.</div>
                                    <?php endif; ?>
	                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
	                                        <div>
	                                            <div class="fw-bold">People</div>
	                                            <div class="text-muted small"><?php echo count($activePeople); ?> active<?php echo $archivedPeople ? ' · ' . count($archivedPeople) . ' archived' : ''; ?></div>
	                                        </div>
	                                        <div class="d-flex gap-2">
                                                <?php if ($accountIntroModal): ?><button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="modal" data-bs-target="#accountIntroModal"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> Information</button><?php endif; ?>
	                                            <button class="btn btn-success btn-sm" type="button" data-bs-toggle="modal" data-bs-target="#personEditorModal">Add Person</button>
                                            </div>
	                                    </div>
                                    <div class="table-responsive">
                                        <table class="table table-sm align-middle account-people-table">
                                            <thead class="table-light">
                                                <tr>
                                                    <th>Name</th>
                                                    <th>Member #</th>
                                                    <th><span class="people-membership-heading-full">Membership</span><span class="people-membership-heading-mobile">Mem</span></th>
                                                    <th class="people-email-column">Email</th>
                                                    <th class="people-phone-column">Phone</th>
                                                    <th class="people-postcode-column">Postcode</th>
                                                    <th class="text-end people-actions-column">Actions</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php if (!$activePeople): ?>
                                                    <tr><td colspan="7" class="text-muted small">No people yet.</td></tr>
                                                <?php endif; ?>
	                                                <?php foreach ($activePeople as $p): ?>
                                                        <?php
                                                        $personType = personRecordType($p, $currentUser ?? []);
                                                        $membershipState = membership_renewal_state((int)($personMembershipYears[(int)$p['id']] ?? 0), $siteSettings);
                                                        ?>
	                                                    <tr class="people-data-row">
	                                                        <td class="fw-semibold">
                                                                <span class="person-type-icon me-1" title="<?php echo h(ucfirst($personType)); ?>" aria-label="<?php echo h(ucfirst($personType)); ?>">
                                                                    <i class="<?php echo h(personRecordTypeIcon($personType)); ?>" aria-hidden="true"></i>
                                                                </span>
                                                                <?php echo h(trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? ''))); ?>
                                                            </td>
	                                                        <td class="text-muted small"><?php echo $p['member_number'] ? (int)$p['member_number'] : '—'; ?></td>
	                                                        <td class="small"><span class="<?php echo h($membershipState['class']); ?> d-inline-flex align-items-center" title="<?php echo h($membershipState['title']); ?>"><i class="<?php echo h($membershipState['icon']); ?>" aria-hidden="true"></i><span class="small ms-1"><?php echo h($membershipState['label']); ?></span></span></td>
	                                                        <td class="text-muted small people-email-column"><?php $personEmail=trim((string)($p['email']??'')); echo $personEmail!==''?'<a href="mailto:'.h($personEmail).'">'.h($personEmail).'</a>':'—'; ?></td>
	                                                        <td class="text-muted small people-phone-column"><?php $personPhone=trim((string)($p['phone']??''));$personTel=preg_replace('/[^0-9+]/','',$personPhone)?:'';echo $personPhone!==''&&$personTel!==''?'<a href="tel:'.h($personTel).'">'.h($personPhone).'</a>':'—'; ?></td>
	                                                        <td class="text-muted small text-uppercase people-postcode-column"><?php echo h($p['postcode'] ?? '—'); ?></td>
	                                                        <td class="text-end people-actions-column">
                                                                <?php if (!empty($p['is_linked'])): ?>
                                                                    <form method="post" class="d-inline">
                                                                        <input type="hidden" name="action" value="unlink_shared_record">
                                                                        <input type="hidden" name="entity_type" value="person">
                                                                        <input type="hidden" name="entity_id" value="<?php echo (int)$p['id']; ?>">
                                                                        <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Remove this linked person from your account?');">Remove Link</button>
                                                                    </form>
                                                                <?php else: ?>
                                                                    <?php if (!empty($membershipState['action_enabled'])): ?>
                                                                        <a class="btn btn-sm btn-outline-success" href="<?php echo h($basePath); ?>/memberships?member_id=<?php echo (int)$p['id']; ?>"><?php echo h($membershipState['action_label']); ?></a>
                                                                    <?php else: ?>
                                                                        <button class="btn btn-sm btn-outline-success" type="button" disabled title="<?php echo h($membershipState['action_title']); ?>"><?php echo h($membershipState['action_label']); ?></button>
                                                                    <?php endif; ?>
                                                                    <a class="btn btn-sm btn-outline-secondary" href="<?php echo h($basePath); ?>/account?view=people&person_id=<?php echo (int)$p['id']; ?>">Edit</a>
                                                                    <form method="post" class="d-inline">
                                                                        <input type="hidden" name="action" value="archive_person">
                                                                        <input type="hidden" name="person_id" value="<?php echo (int)$p['id']; ?>">
                                                                        <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Archive this person?');">Archive</button>
                                                                    </form>
                                                                <?php endif; ?>
                                                        </td>
                                                    </tr>
                                                    <tr class="d-md-none">
                                                        <td colspan="7" class="people-mobile-actions-cell">
                                                            <div class="people-mobile-actions">
                                                                <?php if (!empty($p['is_linked'])): ?>
                                                                    <form method="post">
                                                                        <input type="hidden" name="action" value="unlink_shared_record">
                                                                        <input type="hidden" name="entity_type" value="person">
                                                                        <input type="hidden" name="entity_id" value="<?php echo (int)$p['id']; ?>">
                                                                        <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Remove this linked person from your account?');">Remove Link</button>
                                                                    </form>
                                                                <?php else: ?>
                                                                    <?php if (!empty($membershipState['action_enabled'])): ?>
                                                                        <a class="btn btn-sm btn-outline-success" href="<?php echo h($basePath); ?>/memberships?member_id=<?php echo (int)$p['id']; ?>"><?php echo h($membershipState['action_label']); ?></a>
                                                                    <?php else: ?>
                                                                        <button class="btn btn-sm btn-outline-success" type="button" disabled title="<?php echo h($membershipState['action_title']); ?>"><?php echo h($membershipState['action_label']); ?></button>
                                                                    <?php endif; ?>
                                                                    <a class="btn btn-sm btn-outline-secondary" href="<?php echo h($basePath); ?>/account?view=people&amp;person_id=<?php echo (int)$p['id']; ?>">Edit</a>
                                                                    <form method="post">
                                                                        <input type="hidden" name="action" value="archive_person">
                                                                        <input type="hidden" name="person_id" value="<?php echo (int)$p['id']; ?>">
                                                                        <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Archive this person?');">Archive</button>
                                                                    </form>
                                                                <?php endif; ?>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>

                                    <?php if ($archivedPeople): ?>
                                        <div class="divider"></div>
                                        <div class="fw-bold mb-2">Archived</div>
                                        <div class="table-responsive">
                                            <table class="table table-sm align-middle account-people-table">
                                                <thead class="table-light">
                                                    <tr>
                                                        <th>Name</th>
                                                        <th>Member #</th>
                                                        <th><span class="people-membership-heading-full">Membership</span><span class="people-membership-heading-mobile">Mem</span></th>
                                                        <th class="people-email-column">Email</th>
                                                        <th class="people-phone-column">Phone</th>
                                                        <th class="people-postcode-column">Postcode</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($archivedPeople as $p): ?>
                                                        <?php $personType = personRecordType($p, $currentUser ?? []); $archivedMembershipState = membership_renewal_state((int)($personMembershipYears[(int)$p['id']] ?? 0), $siteSettings); ?>
                                                        <tr class="text-muted">
                                                            <td>
                                                                <span class="person-type-icon me-1" title="<?php echo h(ucfirst($personType)); ?>" aria-label="<?php echo h(ucfirst($personType)); ?>">
                                                                    <i class="<?php echo h(personRecordTypeIcon($personType)); ?>" aria-hidden="true"></i>
                                                                </span>
                                                                <?php echo h(trim(($p['first_name'] ?? '') . ' ' . ($p['last_name'] ?? ''))); ?>
                                                            </td>
                                                            <td class="small"><?php echo $p['member_number'] ? (int)$p['member_number'] : '—'; ?></td>
                                                            <td class="small"><span class="<?php echo h($archivedMembershipState['class']); ?>" title="<?php echo h($archivedMembershipState['title']); ?>"><i class="<?php echo h($archivedMembershipState['icon']); ?>" aria-hidden="true"></i><span class="small ms-1"><?php echo h($archivedMembershipState['label']); ?></span></span></td>
                                                            <td class="small people-email-column"><?php $personEmail=trim((string)($p['email']??'')); echo $personEmail!==''?'<a href="mailto:'.h($personEmail).'">'.h($personEmail).'</a>':'—'; ?></td>
                                                            <td class="small people-phone-column"><?php $personPhone=trim((string)($p['phone']??''));$personTel=preg_replace('/[^0-9+]/','',$personPhone)?:'';echo $personPhone!==''&&$personTel!==''?'<a href="tel:'.h($personTel).'">'.h($personPhone).'</a>':'—'; ?></td>
                                                            <td class="small text-uppercase people-postcode-column"><?php echo h($p['postcode'] ?? '—'); ?></td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
	                                    <?php endif; ?>
	                                </div>

	                                <div class="modal fade" id="personEditorModal" tabindex="-1" aria-labelledby="personEditorModalLabel" aria-hidden="true">
	                                    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-dialog-centered">
	                                        <div class="modal-content">
	                                            <div class="modal-header">
	                                                <div>
	                                                    <h4 class="modal-title fw-bold mb-1" id="personEditorModalLabel"><?php echo !empty($editPerson['id']) ? 'Edit person' : 'Add person'; ?></h4>
	                                                    <div class="text-muted small">People can be selected on event entry forms to pre-fill details.</div>
	                                                </div>
	                                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
	                                            </div>
	                                            <div class="modal-body">
                                    <form method="post" class="row g-3 person-form" data-address-lookup>
                                        <input type="hidden" name="action" value="save_person">
                                        <input type="hidden" name="person_id" value="<?php echo $editPerson ? (int)$editPerson['id'] : 0; ?>">
                                        <input type="hidden" name="require_contact_details" value="1">
                                        <div class="col-12">
                                            <label class="form-label fw-bold">Email (optional)</label>
                                            <input type="email" class="form-control" name="email" value="<?php echo h($editPerson['email'] ?? ''); ?>">
                                        </div>
<div class="col-12 col-md-6">
                                            <label class="form-label fw-bold">First name <span class="text-danger">*</span></label>
                                            <input class="form-control" name="first_name" required value="<?php echo h($editPerson['first_name'] ?? ''); ?>">
                                        </div>
<div class="col-12 col-md-6">
                                            <label class="form-label fw-bold">Last name <span class="text-danger">*</span></label>
                                            <input class="form-control" name="last_name" required value="<?php echo h($editPerson['last_name'] ?? ''); ?>">
                                        </div>
<div class="col-12"><div class="account-person-contact"><div class="account-contact-phone">
                                            <label class="form-label fw-bold">Phone <span class="text-danger">*</span></label>
                                            <input class="form-control" name="phone" placeholder="+44..." value="<?php echo h($editPerson['phone'] ?? ''); ?>" required>
                                        </div><div class="account-contact-postcode">
                                            <label class="form-label fw-bold">Postcode <span class="text-danger">*</span></label>
                                            <input class="form-control text-uppercase" name="postcode" placeholder="BT12 3AB" value="<?php echo h($editPerson['postcode'] ?? ''); ?>" required>
                                        </div><div class="account-contact-address">
                                            <label class="form-label fw-bold">Address <span class="text-danger">*</span></label>
                                            <textarea class="form-control" name="address" rows="4" placeholder="House number, street, town" required><?php echo h($editPerson['address'] ?? ''); ?></textarea>
                                        </div></div></div>
<div class="col-12 col-md-6">
                                            <label class="form-label fw-bold">Rider qualification level</label>
                                            <select class="form-select" name="qualification_id">
                                                <option value="">None</option>
                                                <?php foreach ($riderQualifications as $qualification): ?>
                                                    <option value="<?php echo (int)($qualification['id'] ?? 0); ?>" <?php echo ((int)($editPerson['qualification_id'] ?? 0) === (int)($qualification['id'] ?? 0)) ? 'selected' : ''; ?>><?php echo h($qualification['name'] ?? ''); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div class="col-12 col-md-6">
                                            <div class="form-check">
                                                <input class="form-check-input" type="checkbox" id="person_ride_notice" name="ride_notice_opt_in" value="1" <?php echo !empty(($action ?? '') === 'save_person' ? ($_POST['ride_notice_opt_in'] ?? 0) : ($editPerson['ride_notice_opt_in'] ?? 0)) ? 'checked' : ''; ?> aria-describedby="person_ride_notice_help">
                                                <label class="form-check-label" for="person_ride_notice">Weekly Ride Notifications</label>
                                                <div class="form-text" id="person_ride_notice_help">Receive the weekly ride notification and other reminders and updates. Untick to opt out.</div>
                                            </div>
                                        </div>
<div class="col-12 col-md-6">
                                            <label class="form-label fw-bold">Emergency contact name <span class="text-danger">*</span></label>
                                            <input class="form-control" name="emergency_contact_name" placeholder="Who we call in an emergency" value="<?php echo h($editPerson['emergency_contact_name'] ?? ''); ?>" required>
                                        </div>
                                        <div class="col-12 col-md-6">
                                            <label class="form-label fw-bold">Emergency contact phone <span class="text-danger">*</span></label>
                                            <input class="form-control" name="emergency_contact_phone" placeholder="Emergency phone" value="<?php echo h($editPerson['emergency_contact_phone'] ?? ''); ?>" required>
                                        </div>
                                        <div class="col-12 col-md-6">
                                            <label class="form-label fw-bold">Junior or Senior</label>
                                            <select class="form-select" name="junior_or_senior">
                                                <option value="">Select...</option>
                                                <option value="Junior" <?php echo (isset($editPerson['junior_or_senior']) && $editPerson['junior_or_senior'] === 'Junior') ? 'selected' : ''; ?>>Junior</option>
                                                <option value="Senior" <?php echo (isset($editPerson['junior_or_senior']) && $editPerson['junior_or_senior'] === 'Senior') ? 'selected' : ''; ?>>Senior</option>
                                            </select>
                                        </div>
                                        <div class="col-12 col-md-6">
                                            <label class="form-label fw-bold">Date of birth (required for juniors)</label>
                                            <?php if (!empty($personDobError)): ?><div class="text-danger small mb-1" id="personDobError"><?php echo h($personDobError); ?></div><?php endif; ?>
                                            <input type="date" class="form-control<?php echo !empty($personDobError) ? ' is-invalid' : ''; ?>" <?php if (!empty($personDobError)): ?>aria-invalid="true" aria-describedby="personDobError"<?php endif; ?> name="dob" max="<?php echo date('Y-m-d'); ?>" value="<?php echo h($editPerson['dob'] ?? ''); ?>">
                                        </div>
                                        <div class="col-12 d-flex flex-wrap gap-2">
                                            <button class="btn btn-success fw-bold" type="submit"><?php echo !empty($editPerson['id']) ? 'Save changes' : 'Add person'; ?></button>
	                                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                                            <?php if (!empty($editPerson['id'])): ?>
                                                <a class="btn btn-outline-success ms-md-auto" href="<?php echo h($basePath); ?>/account?view=recognition&amp;person_id=<?php echo (int)$editPerson['id']; ?>">Apply as a Non-ILDRA Member</a>
                                            <?php endif; ?>
	                                        </div>
	                                    </form>
	                                            </div>
	                                        </div>
	                                    </div>
	                                </div>
                                <button class="btn btn-sm btn-outline-secondary mt-3" type="button" data-bs-toggle="collapse" data-bs-target="#accountMembershipHistory" aria-expanded="false" aria-controls="accountMembershipHistory" data-account-history-toggle data-show-label="Show membership details" data-hide-label="Hide membership details">Show membership details</button>
                                <div class="collapse" id="accountMembershipHistory">

                                <div class="card-soft p-4 mt-2" id="my-memberships">
	                            <div class="d-flex justify-content-between align-items-center mb-3">
	                                <div class="fw-bold">Memberships</div>
	                                <a title="Join Now - Membership Open" class="btn btn-sm btn-outline-success" href="<?php echo h($basePath); ?>/memberships">Buy / Renew</a>
	                            </div>

	                            <?php
                            $renderMembershipRows = static function (array $purchases, bool $isPrevious = false) use ($userMembershipPurchases, $renewalMembershipTypes, $basePath, $siteSettings): void {
	                                foreach ($purchases as $purchase) {
	                                    $memberLabel = trim((string)($purchase['member_name'] ?? ''));
	                                    $memberNumber = trim((string)($purchase['member_number'] ?? ''));
	                                    $membershipStatus = trim((string)($purchase['status'] ?? 'active')) ?: 'active';
	                                    $purchaseYear = (int)($purchase['membership_year'] ?? 0);
	                                    $memberId = (int)($purchase['member_id'] ?? 0);
	                                    $hasRenewed = $isPrevious && array_filter($userMembershipPurchases, static fn(array $candidate): bool =>
	                                        (int)($candidate['member_id'] ?? 0) === $memberId
	                                        && (int)($candidate['membership_year'] ?? 0) > $purchaseYear
	                                    );
	                                    $displayStatus = $hasRenewed ? 'Renewed' : ucfirst($membershipStatus);
	                                    $membershipIsActive = !$isPrevious && strtolower($membershipStatus) === 'active';
	                                    $statusClass = $hasRenewed ? 'membership-status-renewed' : ($membershipIsActive ? 'membership-status-active' : 'membership-status-inactive');
	                                    $statusIcon = $hasRenewed ? 'fa-arrows-rotate' : ($membershipIsActive ? 'fa-circle-check' : 'fa-circle-xmark');
                                    $renewalState = membership_renewal_state($purchaseYear, $siteSettings);
	                                    $renewalActionEnabled = $isPrevious ? !$hasRenewed : !empty($renewalState['action_enabled']);
	                                    $renewalType = null;
	                                    $isAdminAllocated = membershipIsAdminAllocated(['name' => $purchase['membership_name'] ?? '', 'admin_allocation_only' => $purchase['admin_allocation_only'] ?? 0]);
                                    $renewalActionEnabled = $renewalActionEnabled && !$isAdminAllocated;
                                    if ($renewalActionEnabled) {
                                        $renewalType = membership_renewal_type($purchase, $renewalMembershipTypes);
                                    }
	                                    $renewUrl = $renewalType
	                                        ? $basePath . '/memberships?member_id=' . $memberId . '&membership_type_id=' . (int)$renewalType['id'] . '#membership-type-' . (int)$renewalType['id']
	                                        : ($renewalActionEnabled && $memberId > 0 ? $basePath . '/memberships?member_id=' . $memberId : '');
	                                    $renewDisabled = !$renewalActionEnabled || (!$isPrevious && $renewUrl === '');
	                                    $renewTitle = $hasRenewed
	                                        ? 'This membership has been renewed'
	                                        : ($renewDisabled ? (string)($renewalState['action_title'] ?? 'Renewal is not available yet') : 'Renew membership');
	                                    $membershipDetails = [
	                                        ['label' => 'Member', 'value' => $memberLabel !== '' ? $memberLabel : 'Not assigned'],
	                                        ['label' => 'Membership number', 'value' => $memberNumber !== '' ? $memberNumber : '—'],
	                                        ['label' => 'Membership', 'value' => (string)($purchase['membership_name'] ?? 'Membership')],
	                                        ['label' => 'Membership year', 'value' => (string)(int)($purchase['membership_year'] ?? 0)],
                                        ['label' => 'Status', 'value' => $displayStatus],
                                        ['label' => 'Purchase date', 'value' => format_display_date($purchase['purchased_at'] ?? null, '—')],
	                                        ['label' => 'Amount', 'value' => '£' . number_format((float)($purchase['amount'] ?? 0), 2)],
	                                        ['label' => 'Reference', 'value' => '#' . (int)($purchase['id'] ?? 0)],
	                                    ];
	                                    $membershipDetailsJson = json_encode($membershipDetails, JSON_HEX_APOS | JSON_HEX_QUOT);
	                                    ?>
	                                    <tr class="js-account-detail-row" data-account-detail-title="Membership details" data-account-detail-items="<?php echo h((string)$membershipDetailsJson); ?>" data-account-detail-action-label="Renew" data-account-detail-action-url="<?php echo h($renewUrl); ?>" data-account-detail-action-disabled="<?php echo $renewDisabled ? '1' : '0'; ?>">
	                                        <td class="small"><?php echo h($memberLabel !== '' ? $memberLabel : 'Not assigned'); ?></td>
	                                        <td class="small"><?php echo h($memberNumber !== '' ? $memberNumber : '—'); ?></td>
	                                        <td class="small fw-semibold"><?php echo h($purchase['membership_name'] ?? 'Membership'); ?></td>
	                                        <td class="small"><?php echo (int)($purchase['membership_year'] ?? 0); ?></td>
	                                        <td class="membership-status-cell small text-capitalize">
	                                            <span class="membership-status <?php echo h($statusClass); ?>">
	                                                <i class="fa-solid <?php echo h($statusIcon); ?>" aria-hidden="true"></i>
	                                                <span class="membership-status-label"><?php echo h($displayStatus); ?></span>
	                                            </span>
	                                        </td>
	                                        <td class="membership-purchased-column text-muted small"><?php echo h(format_display_date($purchase['purchased_at'] ?? null, '—')); ?></td>
	                                        <td class="text-end small fw-semibold"><?php echo '£' . number_format((float)($purchase['amount'] ?? 0), 2); ?></td>
	                                        <td class="membership-actions-column text-end text-nowrap">
	                                            <?php if (!$isAdminAllocated): ?>
	                                            <?php if ($renewDisabled): ?><button class="btn btn-sm btn-secondary" type="button" disabled title="<?php echo h($renewTitle); ?>">Renew</button>
	                                            <?php else: ?><a class="btn btn-sm btn-success" href="<?php echo h($renewUrl); ?>" title="<?php echo h($renewTitle); ?>">Renew</a><?php endif; ?>
                                            <?php endif; ?>
	                                            <button class="btn btn-sm btn-outline-secondary" type="button" data-account-detail-open>View</button>
	                                        </td>
	                                    </tr>
	                                    <?php
	                                }
	                            };
	                            ?>

	                            <?php if (!$userMembershipPurchases): ?>
	                                <div class="text-muted small">No memberships yet.</div>
	                            <?php else: ?>
	                                <div class="mb-3">
	                                    <div class="fw-bold mb-2">Active</div>
	                                    <?php if (!$activeMembershipPurchases): ?>
	                                        <div class="text-muted small">No active memberships.</div>
	                                    <?php else: ?>
	                                        <div class="table-responsive">
	                                            <table class="table table-sm align-middle mb-0">
	                                                <thead class="table-light">
	                                                    <tr>
                                                        <th>Member</th>
                                                        <th>#</th>
                                                        <th>Membership</th>
                                                        <th>Year</th>
	                                                        <th class="membership-status-heading"><span class="membership-status-heading-label">Status</span></th>
	                                                        <th class="membership-purchased-column">Purchased</th>
	                                                        <th class="text-end">Amount</th>
	                                                        <th class="membership-actions-column text-end">Actions</th>
	                                                    </tr>
	                                                </thead>
	                                                <tbody>
	                                                    <?php $renderMembershipRows($activeMembershipPurchases); ?>
	                                                </tbody>
	                                            </table>
	                                        </div>
	                                        <div class="d-md-none small text-muted text-start mt-1">Click a row for more details</div>
	                                    <?php endif; ?>
	                                </div>

	                                <div class="divider"></div>

	                                <div>
	                                    <div class="fw-bold mb-2">Previous</div>
	                                    <?php if (!$previousMembershipPurchases): ?>
	                                        <div class="text-muted small">No previous memberships.</div>
	                                    <?php else: ?>
	                                        <div class="table-responsive">
	                                            <table class="table table-sm align-middle mb-0">
	                                                <thead class="table-light">
	                                                    <tr>
                                                        <th>Member</th>
                                                        <th>#</th>
                                                        <th>Membership</th>
                                                        <th>Year</th>
	                                                        <th class="membership-status-heading"><span class="membership-status-heading-label">Status</span></th>
	                                                        <th class="membership-purchased-column">Purchased</th>
	                                                        <th class="text-end">Amount</th>
	                                                        <th class="membership-actions-column text-end">Actions</th>
	                                                    </tr>
	                                                </thead>
	                                                <tbody>
	                                                    <?php $renderMembershipRows($previousMembershipPurchases, true); ?>
	                                                </tbody>
	                                            </table>
	                                        </div>
	                                        <div class="d-md-none small text-muted text-start mt-1">Click a row for more details</div>
	                                    <?php endif; ?>
	                                </div>
	                            <?php endif; ?>
	                        </div>

	                                                        </div>
                            <?php endif; ?>
                            <?php if ($accountView === 'shares'): ?>
                                <?php
                                $userId = (int)($currentUser['id'] ?? 0);
                                $sharePeople = array_values(array_filter(
                                    fetchMembersForUser($pdo, $userId),
                                    static fn(array $p): bool => empty($p['is_linked']) && (int)($p['is_archived'] ?? 0) === 0
                                ));
                                $shareHorses = array_values(array_filter(
                                    fetchHorsesForUser($pdo, $userId),
                                    static fn(array $h): bool => empty($h['is_linked']) && (int)($h['is_archived'] ?? 0) === 0
                                ));
                                $outgoingShares = fetchOutgoingSharesForUser($pdo, $userId);
                                ?>
                                <div class="card-soft p-4 mt-4" id="shares">
                                    <div class="row g-4 align-items-start">
                                        <div class="col-12 col-lg-6">
                                            <div class="text-uppercase small text-muted">Shares</div>
                                            <h4 class="fw-bold mb-1">Share with another user.</h4>
                                            <div class="text-muted small">Share a rider or horse to allow a friend to make entries on your behalf.<br>They cannot change your information or use any payment methods you have used.</div>
                                            <hr class="my-4">
                                            <div>
                                                <div class="d-flex justify-content-between align-items-start gap-2">
                                                    <div>
                                                        <div class="text-uppercase small text-muted">Shared with you</div>
                                                        <h4 class="fw-bold mb-1">Accept a share code.</h4>
                                                    </div>
                                                    <?php if ($accountIntroModal): ?><button class="btn btn-sm btn-outline-secondary text-nowrap" type="button" data-bs-toggle="modal" data-bs-target="#accountIntroModal"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> Information</button><?php endif; ?>
                                                </div>
                                                <div class="text-muted small mb-3">Enter a code someone has sent you to add their shared person or horse to your account.</div>
                                                <form method="post" class="d-flex flex-column flex-sm-row gap-2">
                                                    <input type="hidden" name="action" value="accept_share_code">
                                                    <input class="form-control" name="share_code" placeholder="Share code" style="min-width: 180px;" required>
                                                    <button class="btn btn-outline-success fw-bold text-nowrap" type="submit">Accept Code</button>
                                                </form>
                                            </div>
                                        </div>
                                        <div class="col-12 col-lg-6">
                                            <div class="fw-bold mb-2">Create a share</div>
                                            <form method="post" class="row g-3">
                                        <div class="col-12">
                                            <label class="form-label fw-bold">Person or horse</label>
                                            <select class="form-select" name="entity_ref" required>
                                                <option value="">Choose...</option>
                                                <?php if ($sharePeople): ?>
                                                    <optgroup label="People">
                                                        <?php foreach ($sharePeople as $person): ?>
                                                            <?php $label = trim((string)($person['first_name'] ?? '') . ' ' . (string)($person['last_name'] ?? '')) ?: ('Person #' . (int)$person['id']); ?>
                                                            <option value="person:<?php echo (int)$person['id']; ?>"><?php echo h($label); ?></option>
                                                        <?php endforeach; ?>
                                                    </optgroup>
                                                <?php endif; ?>
                                                <?php if ($shareHorses): ?>
                                                    <optgroup label="Horses">
                                                        <?php foreach ($shareHorses as $horse): ?>
                                                            <option value="horse:<?php echo (int)$horse['id']; ?>"><?php echo h((string)($horse['name'] ?? ('Horse #' . (int)$horse['id']))); ?></option>
                                                        <?php endforeach; ?>
                                                    </optgroup>
                                                <?php endif; ?>
                                            </select>
                                        </div>
                                        <div class="col-12">
                                            <label class="form-label fw-bold">Recipient <span class="fw-normal text-muted">(for an invite)</span></label>
                                            <input class="form-control" name="recipient" placeholder="Email address or member number">
                                        </div>
                                        <div class="col-12 d-flex flex-column flex-sm-row gap-2">
                                            <button class="btn btn-success fw-bold" type="submit" name="action" value="create_share">Send Invite</button>
                                            <button class="btn btn-outline-success fw-bold" type="submit" name="action" value="create_external_share_code">Create Code</button>
                                        </div>
                                        <div class="col-12 text-muted small">
                                            Send invite uses the recipient's dashboard when their account is recognised; otherwise it emails them a code. Create code lets you pass the code on yourself.
                                        </div>
                                            </form>
                                        </div>
                                    </div>
                                </div>

                                <div class="card-soft p-4 mt-4">
                                    <div class="fw-bold mb-3">Current links</div>
                                    <?php
                                    $hasCurrentLinks = false;
                                    foreach ([['person', $sharePeople], ['horse', $shareHorses]] as $group):
                                        [$entityType, $entities] = $group;
                                        foreach ($entities as $entity):
                                            $links = fetchLinkedAccessForOwner($pdo, $userId, $entityType, (int)$entity['id']);
                                            if (!$links) {
                                                continue;
                                            }
                                            $hasCurrentLinks = true;
                                            $entityLabel = $entityType === 'person'
                                                ? (trim((string)($entity['first_name'] ?? '') . ' ' . (string)($entity['last_name'] ?? '')) ?: ('Person #' . (int)$entity['id']))
                                                : (string)($entity['name'] ?? ('Horse #' . (int)$entity['id']));
                                    ?>
                                            <div class="table-responsive mb-3">
                                                <table class="table table-sm align-middle mb-0">
                                                    <thead class="table-light">
                                                        <tr>
                                                            <th><?php echo h(ucfirst($entityType)); ?></th>
                                                            <th>Linked account</th>
                                                            <th class="text-end">Actions</th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <?php foreach ($links as $link): ?>
                                                            <tr>
                                                                <td class="fw-semibold small"><?php echo h($entityLabel); ?></td>
                                                                <td class="small"><?php echo h(userDisplayName($link)); ?><br><span class="text-muted"><?php echo h($link['email'] ?? ''); ?></span></td>
                                                                <td class="text-end">
                                                                    <form method="post">
                                                                        <input type="hidden" name="action" value="revoke_shared_access">
                                                                        <input type="hidden" name="entity_type" value="<?php echo h($entityType); ?>">
                                                                        <input type="hidden" name="link_id" value="<?php echo (int)$link['id']; ?>">
                                                                        <button class="btn btn-sm btn-outline-danger" type="submit" onclick="return confirm('Remove this shared access?');">Remove</button>
                                                                    </form>
                                                                </td>
                                                            </tr>
                                                        <?php endforeach; ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                    <?php
                                        endforeach;
                                    endforeach;
                                    ?>
                                    <?php if (!$hasCurrentLinks): ?>
                                        <div class="text-muted small">No accepted links yet.</div>
                                    <?php endif; ?>
                                </div>

                                <div class="card-soft p-4 mt-4">
                                    <div class="fw-bold mb-3">Recent requests and codes</div>
                                    <?php if (!$outgoingShares): ?>
                                        <div class="text-muted small">No share requests yet.</div>
                                    <?php else: ?>
                                        <div class="table-responsive">
                                            <table class="table table-sm align-middle mb-0">
                                                <thead class="table-light">
                                                    <tr>
                                                        <th>Record</th>
                                                        <th>Recipient / code</th>
                                                        <th>Status</th>
                                                        <th class="text-end">Actions</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($outgoingShares as $share): ?>
                                                        <tr>
                                                            <td class="small fw-semibold"><?php echo h(ucfirst((string)$share['entity_type'])); ?>: <?php echo h((string)$share['entity_label']); ?></td>
                                                            <td class="small">
                                                                <?php echo h($share['target_user_email'] ?? $share['target_email'] ?? 'External code'); ?>
                                                                <?php if (!empty($share['code']) && $share['status'] === 'pending'): ?><br><span class="fw-bold"><?php echo h((string)$share['code']); ?></span><?php endif; ?>
                                                            </td>
                                                            <td class="text-muted small"><?php echo h((string)$share['status']); ?><?php if (!empty($share['expires_at'])): ?> · expires <?php echo h(format_display_date($share['expires_at'] ?? null, '—')); ?><?php endif; ?></td>
                                                            <td class="text-end">
                                                                <?php if (($share['status'] ?? '') === 'pending'): ?>
                                                                    <form method="post">
                                                                        <input type="hidden" name="action" value="cancel_share_request">
                                                                        <input type="hidden" name="request_id" value="<?php echo (int)$share['id']; ?>">
                                                                        <button class="btn btn-sm btn-outline-secondary" type="submit">Cancel</button>
                                                                    </form>
                                                                <?php endif; ?>
                                                            </td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
                                    <?php endif; ?>
                                </div>
                            <?php endif; ?>
                            <?php if ($accountView === 'people'): ?>
                                <?php
                                $userId = (int)($currentUser['id'] ?? 0);
                                $horsesAll = fetchHorsesForUser($pdo, $userId, true);
                                $activeHorses = array_values(array_filter($horsesAll, static fn(array $h): bool => (int)($h['is_archived'] ?? 0) === 0));
                                $archivedHorses = array_values(array_filter($horsesAll, static fn(array $h): bool => (int)($h['is_archived'] ?? 0) === 1));
                                $editHorseId = (int)(($action ?? '') === 'save_horse' ? ($_POST['horse_id'] ?? 0) : ($_GET['horse_id'] ?? 0));
                                $editHorse = $editHorseId > 0 ? fetchHorseForUserById($pdo, $userId, $editHorseId) : null;
                                if ($editHorse && !empty($editHorse['is_linked'])) {
                                    $editHorse = null;
                                }
                                // The dashboard's People introduction owns automatic opening.
                                $horseQualifications = fetchHorseQualifications($pdo);
                                $horseQualificationLookup = [];
                                foreach ($horseQualifications as $hq) {
                                    $horseQualificationLookup[(int)($hq['id'] ?? 0)] = (string)($hq['name'] ?? '');
                                }
                                $logbookType = fetchPurchasableHorseLogbookType($pdo, $siteSettings);
                                $logbooks = $userHorseLogbooks;
                                $horseLogbooksByHorse = [];
                                foreach ($logbooks as $horseLogbook) {
                                    $registeredHorseId = (int)($horseLogbook['horse_id'] ?? 0);
                                    if ($registeredHorseId > 0) $horseLogbooksByHorse[$registeredHorseId][] = $horseLogbook;
                                }
                                ?>

	                                <div class="card-soft p-4 mt-4" id="horses">
	                                    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
	                                        <div>
	                                            <div class="fw-bold">Horses</div>
	                                            <div class="text-muted small"><?php echo count($activeHorses); ?> active<?php echo $archivedHorses ? ' · ' . count($archivedHorses) . ' archived' : ''; ?></div>
	                                        </div>
	                                        <div class="d-flex gap-2">
                                                <?php if ($horseAccountIntroModal): ?><button class="btn btn-sm btn-outline-secondary" type="button" data-bs-toggle="modal" data-bs-target="#horseAccountIntroModal"><i class="fa-solid fa-circle-info" aria-hidden="true"></i> Information</button><?php endif; ?>
	                                            <button class="btn btn-success btn-sm" type="button" data-bs-toggle="modal" data-bs-target="#horseEditorModal">Add Horse</button>
                                            </div>
	                                    </div>
                                    <div class="table-responsive">
                                        <table class="table table-sm align-middle account-horses-table">
                                            <thead class="table-light">
                                                <tr>
                                                    <th>Name</th>
                                                    <th>Logbook#</th>
                                                    <th>Logbook</th>
                                                    <th>Birth Year</th>
                                                    <th class="horse-breed-column">Breed</th>
                                                    <th>Qualification</th>
                                                    <th class="text-end horse-actions-column">Actions</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                <?php if (!$activeHorses): ?>
                                                    <tr><td colspan="7" class="text-muted small">No horses yet.</td></tr>
                                                <?php endif; ?>
	                                                <?php foreach ($activeHorses as $h): ?>
                                                    <?php
                                                    $logbookStatus = horse_logbook_renewal_state($horseLogbooksByHorse[(int)$h['id']] ?? [], $siteSettings);
                                                    $horseLogbookActionEnabled = !empty($logbookStatus['action_enabled']);
                                                    $horseLogbookActionLabel = $logbookStatus['action_label'];
                                                    ?>
                                                    <tr class="horse-data-row">
                                                        <td class="fw-semibold">
                                                            <?php echo h($h['name'] ?? ''); ?>
                                                            <?php if (!empty($h['is_linked'])): ?><span class="linked-badge ms-1">link</span><?php endif; ?>
                                                        </td>
                                                        <td class="small"><?php echo h($h['logbook_number'] ?? '—'); ?></td>
                                                        <td class="small">
                                                            <span class="<?php echo h($logbookStatus['class']); ?> d-inline-flex align-items-center gap-1" title="<?php echo h($logbookStatus['title']); ?>">
                                                                <i class="<?php echo h($logbookStatus['icon']); ?>" aria-hidden="true"></i>
                                                                <span class="small"><?php echo h($logbookStatus['label']); ?></span>
                                                            </span>
                                                        </td>
                                                        <td class="text-muted small"><?php echo h($h['year_of_birth'] ?? '—'); ?></td>
                                                        <td class="text-muted small horse-breed-column"><?php echo h($h['breed'] ?? '—'); ?></td>
                                                        <td class="text-muted small"><?php echo h($horseQualificationLookup[(int)($h['qualification_id'] ?? 0)] ?? '—'); ?></td>
                                                        <td class="text-end horse-actions-column">
                                                            <?php if (!empty($h['is_linked'])): ?>
                                                                <form method="post" class="d-inline">
                                                                    <input type="hidden" name="action" value="unlink_shared_record">
                                                                    <input type="hidden" name="entity_type" value="horse">
                                                                    <input type="hidden" name="horse_id" value="<?php echo (int)$h['id']; ?>">
                                                                    <input type="hidden" name="entity_id" value="<?php echo (int)$h['id']; ?>">
                                                                    <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Remove this linked horse from your account?');">Remove Link</button>
                                                                </form>
                                                            <?php else: ?>
                                                                <?php if ($logbookType): ?>
                                                                    <form method="post" class="d-inline">
                                                                        <input type="hidden" name="action" value="add_logbook">
                                                                        <input type="hidden" name="logbook_type_id" value="<?php echo (int)($logbookType['id'] ?? 0); ?>">
                                                                        <input type="hidden" name="horse_id" value="<?php echo (int)$h['id']; ?>">
                                                                        <button type="submit" class="btn btn-sm btn-outline-success btn-logbook-action" <?php echo $horseLogbookActionEnabled ? '' : 'disabled'; ?> title="<?php echo h($logbookStatus['action_title']); ?>"><?php echo h($horseLogbookActionLabel); ?></button>
                                                                    </form>
                                                                <?php endif; ?>
                                                                <form method="post" class="d-inline">
                                                                    <input type="hidden" name="action" value="archive_horse">
                                                                    <input type="hidden" name="horse_id" value="<?php echo (int)$h['id']; ?>">
                                                                    <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Archive this horse?');">Archive</button>
                                                               </form>
                                                            <?php endif; ?>
                                                        </td>
                                                    </tr>
                                                    <tr class="d-md-none">
                                                        <td colspan="7" class="horse-mobile-actions-cell">
                                                            <div class="horse-mobile-actions">
                                                                <?php if (!empty($h['is_linked'])): ?>
                                                                    <form method="post">
                                                                        <input type="hidden" name="action" value="unlink_shared_record">
                                                                        <input type="hidden" name="entity_type" value="horse">
                                                                        <input type="hidden" name="horse_id" value="<?php echo (int)$h['id']; ?>">
                                                                        <input type="hidden" name="entity_id" value="<?php echo (int)$h['id']; ?>">
                                                                        <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Remove this linked horse from your account?');">Remove Link</button>
                                                                    </form>
                                                                <?php else: ?>
                                                                    <?php if ($logbookType): ?>
                                                                        <form method="post">
                                                                            <input type="hidden" name="action" value="add_logbook">
                                                                            <input type="hidden" name="logbook_type_id" value="<?php echo (int)($logbookType['id'] ?? 0); ?>">
                                                                            <input type="hidden" name="horse_id" value="<?php echo (int)$h['id']; ?>">
                                                                            <button type="submit" class="btn btn-sm btn-outline-success btn-logbook-action" <?php echo $horseLogbookActionEnabled ? '' : 'disabled'; ?> title="<?php echo h($logbookStatus['action_title']); ?>"><?php echo h($horseLogbookActionLabel); ?></button>
                                                                        </form>
                                                                    <?php endif; ?>
                                                                    <form method="post">
                                                                        <input type="hidden" name="action" value="archive_horse">
                                                                        <input type="hidden" name="horse_id" value="<?php echo (int)$h['id']; ?>">
                                                                        <button type="submit" class="btn btn-sm btn-outline-danger" onclick="return confirm('Archive this horse?');">Archive</button>
                                                                    </form>
                                                                <?php endif; ?>
                                                            </div>
                                                        </td>
                                                    </tr>
                                                <?php endforeach; ?>
                                            </tbody>
                                        </table>
                                    </div>

                                    <?php if ($archivedHorses): ?>
                                        <div class="divider"></div>
                                        <div class="fw-bold mb-2">Archived</div>
                                        <div class="table-responsive">
                                            <table class="table table-sm align-middle account-horses-table">
                                                <thead class="table-light">
                                                    <tr>
                                                        <th>Name</th>
                                                    <th>Logbook#</th>
                                                        <th>Logbook</th>
                                                        <th>Birth Year</th>
                                                        <th class="horse-breed-column">Breed</th>
                                                        <th>Qualification</th>
                                                    </tr>
                                                </thead>
                                                <tbody>
                                                    <?php foreach ($archivedHorses as $h): ?>
                                                        <?php $archivedLogbookStatus = horse_logbook_renewal_state($horseLogbooksByHorse[(int)$h['id']] ?? [], $siteSettings); ?>
                                                        <tr class="text-muted">
                                                            <td><?php echo h($h['name'] ?? ''); ?></td>
                                                            <td class="small"><?php echo h($h['logbook_number'] ?? '—'); ?></td>
                                                            <td class="small"><?php echo h($h['year_of_birth'] ?? '—'); ?></td>
                                                            <td class="small horse-breed-column"><?php echo h($h['breed'] ?? '—'); ?></td>
                                                            <td class="small"><?php echo h($horseQualificationLookup[(int)($h['qualification_id'] ?? 0)] ?? '—'); ?></td>
                                                            <td class="small"><span class="<?php echo h($archivedLogbookStatus['class']); ?> d-inline-flex align-items-center" title="<?php echo h($archivedLogbookStatus['title']); ?>"><i class="<?php echo h($archivedLogbookStatus['icon']); ?>" aria-hidden="true"></i><span class="small ms-1"><?php echo h($archivedLogbookStatus['label']); ?></span></span></td>
                                                        </tr>
                                                    <?php endforeach; ?>
                                                </tbody>
                                            </table>
                                        </div>
	                                    <?php endif; ?>
	                                </div>

	                                <div class="modal fade" id="horseEditorModal" tabindex="-1" aria-labelledby="horseEditorModalLabel" aria-hidden="true">
	                                    <div class="modal-dialog <?php echo $editHorse ? 'modal-lg' : ''; ?> modal-dialog-scrollable modal-dialog-centered">
	                                        <div class="modal-content">
	                                            <div class="modal-header">
	                                                <div>
	                                                    <h4 class="modal-title fw-bold mb-1" id="horseEditorModalLabel"><?php echo $editHorse ? 'Edit horse' : 'Add Horse'; ?></h4>
	                                                    <div class="text-muted small screen-guidance"><?php echo screenGuidanceHtml($pdo, $editHorse ? 'horse_edit_intro' : 'horse_add_intro'); ?></div>
	                                                </div>
	                                                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
	                                            </div>
	                                            <div class="modal-body">
	                                    <form method="post" class="row g-3">
	                                        <input type="hidden" name="action" value="save_horse">
	                                        <input type="hidden" name="horse_id" value="<?php echo $editHorse ? (int)$editHorse['id'] : 0; ?>">
<?php if ($editHorse): ?>
    <div class="col-12"><p class="text-danger small mb-0">All fields are required.</p></div>
    <?php
    $horseDetails = $editHorse;
    if (($action ?? '') === 'save_horse') $horseDetails = array_replace($horseDetails, $_POST);
    $horseDetailsRequired = true;
    include __DIR__ . '/views/horse_details_fields.php';
    ?>
<?php else: ?>
<div class="col-12">
    <label class="form-label fw-bold">Horse name</label>
    <input class="form-control" name="name" required maxlength="255" value="<?php echo h($_POST['name'] ?? ''); ?>">
</div>
<?php endif; ?>
                                        <div class="col-12 d-flex gap-2">
                                            <button class="btn btn-success fw-bold" type="submit"><?php echo $editHorse ? 'Save changes' : 'Save'; ?></button>
	                                            <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
                                        </div>
                                    </form>
	                                            </div>
	                                        </div>
	                                    </div>
                                </div>
                                <?php
                                $activeLogbooks = array_filter($logbooks, static fn(array $lb): bool => ($lb['status'] ?? '') === 'active' || ($lb['status'] ?? '') === 'pending');
                                $previousLogbooks = array_filter($logbooks, static fn(array $lb): bool => ($lb['status'] ?? '') === 'expired');
                                ?>
                                <button class="btn btn-sm btn-outline-secondary mt-3" type="button" data-bs-toggle="collapse" data-bs-target="#accountLogbookHistory" aria-expanded="false" aria-controls="accountLogbookHistory" data-account-history-toggle data-show-label="Show logbook details" data-hide-label="Hide logbook details">Show logbook details</button>
                                <div class="collapse" id="accountLogbookHistory">
                                <div class="card-soft p-4 mt-2" id="horse-logbooks">
                                    <div class="d-flex justify-content-between align-items-center mb-3">
                                        <div class="fw-bold">Logbooks</div>
                                    </div>
                                    <?php if (!$logbooks): ?>
                                        <div class="text-muted small">No logbooks yet.</div>
                                    <?php else: ?>
                                        <div class="mb-3">
                                            <div class="fw-bold mb-2">Active</div>
                                            <?php if (!$activeLogbooks): ?>
                                                <div class="text-muted small">No active logbooks.</div>
                                            <?php else: ?>
                                                <div class="table-responsive">
                                                    <table class="table table-sm align-middle account-horse-logbooks-table">
                                                        <thead class="table-light">
                                                            <tr>
                                                                <th>Horse</th>
                                                                <th>Logbook</th>
                                                                <th>Status</th>
                                                                <th>Year</th>
                                                                <th class="horse-logbook-purchased-column">Purchased</th>
                                                                <th class="text-end">Amount</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            <?php foreach ($activeLogbooks as $lb): ?>
                                                                <tr>
                                                                    <td class="small fw-semibold"><?php echo h($lb['horse_name'] ?? ''); ?></td>
                                                                    <td class="small"><?php echo h($lb['logbook_name'] ?? 'Logbook'); ?></td>
                                                                    <td class="small text-capitalize"><?php echo h($lb['status'] ?? 'active'); ?></td>
                                                                    <td class="small"><?php echo h($lb['valid_year'] ?? '—'); ?></td>
                                                                    <td class="text-muted small horse-logbook-purchased-column"><?php echo h(format_display_date($lb['purchased_at'] ?? null, '—')); ?></td>
                                                                    <td class="text-end small fw-semibold"><?php echo '£' . number_format((float)($lb['amount'] ?? 0), 2); ?></td>
                                                                </tr>
                                                            <?php endforeach; ?>
                                                        </tbody>
                                                    </table>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                        <div class="divider"></div>
                                        <div>
                                            <div class="fw-bold mb-2">Previous</div>
                                            <?php if (!$previousLogbooks): ?>
                                                <div class="text-muted small">No previous logbooks.</div>
                                            <?php else: ?>
                                                <div class="table-responsive">
                                                    <table class="table table-sm align-middle account-horse-logbooks-table">
                                                        <thead class="table-light">
                                                            <tr>
                                                                <th>Horse</th>
                                                                <th>Logbook</th>
                                                                <th>Status</th>
                                                                <th>Year</th>
                                                                <th class="horse-logbook-purchased-column">Purchased</th>
                                                                <th class="text-end">Amount</th>
                                                            </tr>
                                                        </thead>
                                                        <tbody>
                                                            <?php foreach ($previousLogbooks as $lb): ?>
                                                                <tr class="text-muted">
                                                                    <td class="small fw-semibold"><?php echo h($lb['horse_name'] ?? ''); ?></td>
                                                                    <td class="small"><?php echo h($lb['logbook_name'] ?? 'Logbook'); ?></td>
                                                                    <td class="small text-capitalize"><?php echo h($lb['status'] ?? 'expired'); ?></td>
                                                                    <td class="small"><?php echo h($lb['valid_year'] ?? '—'); ?></td>
                                                                    <td class="text-muted small horse-logbook-purchased-column"><?php echo h(format_display_date($lb['purchased_at'] ?? null, '—')); ?></td>
                                                                    <td class="text-end small fw-semibold"><?php echo '£' . number_format((float)($lb['amount'] ?? 0), 2); ?></td>
                                                                </tr>
                                                            <?php endforeach; ?>
                                                        </tbody>
                                                    </table>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    <?php endif; ?>
                                </div>
                                </div>
	                            <?php endif; ?>
                            <?php if ($accountView === 'people'): ?>
                            <div class="card-soft p-4 mt-4" id="recent-purchases">
	                            <div class="d-flex justify-content-between align-items-center mb-3">
	                                <div class="fw-bold">Recent Purchases</div>
	                                <a class="btn btn-sm btn-outline-success" href="<?php echo h($basePath); ?>/bookings">View all Purchases</a>
	                            </div>

	                            <?php if (!$recentBookings): ?>
	                                <div class="text-muted small">No purchases yet. Start by exploring upcoming events.</div>
	                            <?php else: ?>
	                                <div class="table-responsive">
	                                    <table class="table table-sm align-middle account-bookings-table mb-0">
	                                        <thead class="table-light">
	                                            <tr>
	                                                <th class="booking-reference-column">Booking Ref</th>
	                                                <th><span class="d-none d-sm-inline">Items</span><span class="d-sm-none">#</span></th>
	                                                <th class="booking-item-column">Item</th>
	                                                <th>Total</th>
	                                                <th>Placed</th>
	                                                <th class="booking-actions-column text-end">Actions</th>
	                                            </tr>
	                                        </thead>
	                                        <tbody>
	                                            <?php foreach ($recentBookings as $booking): ?>
	                                                <?php
	                                                $bookingRef = $booking['booking_ref'] ?? $booking['id'] ?? '';
	                                                $placedAt = trim((string)($booking['created_at'] ?? ''));
	                                                $placedTimestamp = $placedAt !== '' ? strtotime($placedAt) : false;
	                                                $placedPhone = $placedTimestamp !== false ? date('d M y', $placedTimestamp) : '—';
	                                                $purchaseLabels = [];
	                                                $purchaseDetailLabels = [];
	                                                foreach ($booking['items'] ?? [] as $bookingItem) {
	                                                    $bookingType = strtolower((string)($bookingItem['booking_type'] ?? 'ride'));
	                                                    $bookingMeta = is_array($bookingItem['metadata'] ?? null) ? $bookingItem['metadata'] : [];
	                                                    if ($bookingType === 'horse_logbook') {
	                                                        $purchaseLabel = 'Logbook';
	                                                    } elseif ($bookingType === 'membership') {
	                                                        $memberName = trim((string)($bookingMeta['member_name'] ?? $bookingItem['member_name'] ?? ''));
	                                                        $purchaseLabel = $memberName !== '' ? 'Membership: ' . $memberName : 'Membership';
	                                                    } else {
	                                                        $purchaseLabel = trim((string)($bookingItem['event_title'] ?? $bookingItem['event_name'] ?? ''));
	                                                        if ($purchaseLabel === '') $purchaseLabel = 'Event entry';
	                                                    }
	                                                    $purchaseLabel = booking_entry_description($bookingItem, $purchaseLabel);
	                                                    $purchaseLabels[] = $purchaseLabel;
	                                                    $purchaseDetailLabel = $purchaseLabel;
	                                                    if (isset($bookingItem['price'])) $purchaseDetailLabel .= ' — £' . number_format((float)$bookingItem['price'], 2);
	                                                    $purchaseDetailLabels[] = $purchaseDetailLabel;
	                                                }
	                                                $bookingDetails = [
	                                                    ['label' => 'Booking reference', 'value' => $bookingRef !== '' ? '#' . $bookingRef : '—'],
	                                                    ['label' => 'Items', 'value' => $purchaseDetailLabels ? implode("\n", $purchaseDetailLabels) : '—'],
	                                                    ['label' => 'Item count', 'value' => (string)count($booking['items'] ?? [])],
	                                                    ['label' => 'Total', 'value' => isset($booking['total']) ? '£' . number_format((float)$booking['total'], 2) : '—'],
	                                                    ['label' => 'Placed', 'value' => format_display_date($booking['created_at'] ?? null, '—')],
	                                                    ['label' => 'Contact', 'value' => trim((string)($booking['contact_name'] ?? '')) ?: '—'],
	                                                    ['label' => 'Email', 'value' => trim((string)($booking['contact_email'] ?? '')) ?: '—'],
	                                                    ['label' => 'Phone', 'value' => trim((string)($booking['contact_phone'] ?? '')) ?: '—'],
	                                                ];
	                                                $bookingDetailsJson = json_encode($bookingDetails, JSON_HEX_APOS | JSON_HEX_QUOT);
	                                                ?>
	                                                <tr class="js-account-detail-row" data-account-detail-title="Purchase details" data-account-detail-items="<?php echo h((string)$bookingDetailsJson); ?>">
	                                                    <td class="booking-reference-column small fw-semibold"><?php echo $bookingRef !== '' ? '#' . h($bookingRef) : '<span class="text-muted">—</span>'; ?></td>
	                                                    <td><?php echo count($booking['items'] ?? []); ?></td>
	                                                    <td class="booking-item-column small text-muted">
	                                                        <?php if ($purchaseLabels): ?>
	                                                            <?php foreach ($purchaseLabels as $purchaseLabel): ?><div><?php echo h($purchaseLabel); ?></div><?php endforeach; ?>
	                                                        <?php else: ?>—<?php endif; ?>
	                                                    </td>
	                                                    <td><?php echo isset($booking['total']) ? '£' . number_format((float)$booking['total'], 2) : '—'; ?></td>
	                                                    <td class="text-muted small"><span class="d-none d-sm-inline"><?php echo h(format_display_date($booking['created_at'] ?? null, '—')); ?></span><span class="d-sm-none"><?php echo h($placedPhone); ?></span></td>
	                                                    <td class="booking-actions-column text-end"><div class="d-flex flex-wrap justify-content-end gap-1"><button class="btn btn-sm btn-outline-secondary" type="button" data-account-detail-open>Summary</button><a class="btn btn-sm btn-outline-success" href="<?php echo h($basePath . '/bookings?booking=' . rawurlencode((string)($booking['id'] ?? $bookingRef)) . '#booking-purchase-' . rawurlencode((string)($booking['id'] ?? $bookingRef))); ?>">Manage</a></div></td>
	                                                </tr>
	                                            <?php endforeach; ?>
	                                        </tbody>
	                                    </table>
	                                </div>
	                                <div class="d-md-none small text-muted text-start mt-1">Click a row for more details</div>
	                            <?php endif; ?>
	                        </div>
                            <?php endif; ?>
	                    </div>
	                </div>
	            <?php else: ?>
	                <div class="row justify-content-center">
	                    <div class="col-lg-6">
	                        <?php if ($authView !== 'reset'): ?>
                        <div class="p-3 p-lg-4 mb-3 auth-helper">
                            <div class="fw-bold mb-1"><?= in_array($authView, ['forgot', 'reset-sent', 'reset'], true) ? 'Password recovery' : 'Save your rider and horse details, keep track of purchases and revisit your basket anytime.' ?></div>
                            <?php if (in_array($authView, ['forgot', 'reset-sent', 'reset'], true)): ?><div class="text-muted small">Use the emailed reset link to choose a new password. You do not need your old password.</div><?php endif; ?>
                        </div>
                        <?php endif; ?>
                        <?php include __DIR__ . '/views/auth_forms.php'; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </main>

    <div class="modal fade" id="accountDetailModal" tabindex="-1" aria-labelledby="accountDetailModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title fw-bold" id="accountDetailModalLabel">Details</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <dl class="account-detail-list" data-account-detail-list></dl>
                </div>
                <div class="modal-footer">
                    <a class="btn btn-success" href="#" data-account-detail-action hidden>Continue</a>
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button>
                </div>
            </div>
        </div>
    </div>

    <?php if ($promptPerson): ?>
        <div class="modal fade" id="personCompletionModal" tabindex="-1" aria-labelledby="personCompletionModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered">
                <div class="modal-content">
                    <div class="modal-header">
                        <h5 class="modal-title fw-bold" id="personCompletionModalLabel">Finish setting up your details</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <p class="text-muted small mb-3">We use this information for bookings and in case of emergency. Please complete the details for your primary rider.</p>
                        <form method="post" class="row g-3 person-form" data-address-lookup>
                            <input type="hidden" name="action" value="save_person">
                            <input type="hidden" name="person_id" value="<?php echo (int)($promptPerson['id'] ?? 0); ?>">
                            <input type="hidden" name="require_contact_details" value="1">
                            <input type="hidden" name="general_email_opt_in" value="<?php echo !empty($promptPerson['general_email_opt_in']) ? '1' : '0'; ?>">
                            <input type="hidden" name="ride_notice_opt_in" value="<?php echo !empty($promptPerson['ride_notice_opt_in']) ? '1' : '0'; ?>">
                            <input type="hidden" name="renewal_reminder_opt_in" value="<?php echo !empty($promptPerson['renewal_reminder_opt_in']) ? '1' : '0'; ?>">
                            <div class="col-12">
                                <label class="form-label fw-bold">Email (optional)</label>
                                <input type="email" class="form-control" name="email" value="<?php echo h($promptPerson['email'] ?? ''); ?>">
                            </div>
<div class="col-12 col-md-6">
                                <label class="form-label fw-bold">First name <span class="text-danger">*</span></label>
                                <input class="form-control" name="first_name" required value="<?php echo h($promptPerson['first_name'] ?? ''); ?>">
                            </div>
<div class="col-12 col-md-6">
                                <label class="form-label fw-bold">Last name <span class="text-danger">*</span></label>
                                <input class="form-control" name="last_name" required value="<?php echo h($promptPerson['last_name'] ?? ''); ?>">
                            </div>
<div class="col-12"><div class="account-person-contact"><div class="account-contact-phone">
                                <label class="form-label fw-bold">Phone <span class="text-danger">*</span></label>
                                <input class="form-control" name="phone" placeholder="+44..." value="<?php echo h($promptPerson['phone'] ?? ''); ?>" required>
                            </div><div class="account-contact-postcode">
                                <label class="form-label fw-bold">Postcode <span class="text-danger">*</span></label>
                                <input class="form-control text-uppercase" name="postcode" placeholder="BT12 3AB" value="<?php echo h($promptPerson['postcode'] ?? ''); ?>" required>
                            </div><div class="account-contact-address">
                                <label class="form-label fw-bold">Address <span class="text-danger">*</span></label>
                                <textarea class="form-control" name="address" rows="4" placeholder="House number, street, town" required><?php echo h($promptPerson['address'] ?? ''); ?></textarea>
                            </div></div></div>

<div class="col-12 col-md-6">
                                <label class="form-label fw-bold">Emergency contact name <span class="text-danger">*</span></label>
                                <input class="form-control" name="emergency_contact_name" placeholder="Who we call in an emergency" value="<?php echo h($promptPerson['emergency_contact_name'] ?? ''); ?>" required>
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label fw-bold">Emergency contact phone <span class="text-danger">*</span></label>
                                <input class="form-control" name="emergency_contact_phone" placeholder="Emergency phone" value="<?php echo h($promptPerson['emergency_contact_phone'] ?? ''); ?>" required>
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label fw-bold">Junior or Senior</label>
                                <select class="form-select" name="junior_or_senior">
                                    <option value="">Select...</option>
                                    <option value="Junior" <?php echo (isset($promptPerson['junior_or_senior']) && $promptPerson['junior_or_senior'] === 'Junior') ? 'selected' : ''; ?>>Junior</option>
                                    <option value="Senior" <?php echo (isset($promptPerson['junior_or_senior']) && $promptPerson['junior_or_senior'] === 'Senior') ? 'selected' : ''; ?>>Senior</option>
                                </select>
                            </div>
                            <div class="col-12 col-md-6">
                                <label class="form-label fw-bold">Date of birth (required for juniors)</label>
                                <?php if (!empty($personDobError)): ?><div class="text-danger small mb-1" id="promptPersonDobError"><?php echo h($personDobError); ?></div><?php endif; ?>
                                            <input type="date" class="form-control<?php echo !empty($personDobError) ? ' is-invalid' : ''; ?>" <?php if (!empty($personDobError)): ?>aria-invalid="true" aria-describedby="promptPersonDobError"<?php endif; ?> name="dob" max="<?php echo date('Y-m-d'); ?>" value="<?php echo h($promptPerson['dob'] ?? ''); ?>">
                            </div>
                            <div class="col-12 d-flex gap-2">
                                <button class="btn btn-success fw-bold" type="submit">Save Details</button>
                                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Not Now</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php foreach (['general_email' => ['id' => 'personGeneralEmailInfoModal', 'label' => 'General news and announcements'], 'ride_notice' => ['id' => 'personRideNoticeInfoModal', 'label' => 'Ride Notice emails'], 'renewal_reminder' => ['id' => 'personRenewalReminderInfoModal', 'label' => 'Renewal reminders']] as $consentKey => $consentModal): ?>
        <?php if (!empty($personConsentModals[$consentKey])): $modalContent = $personConsentModals[$consentKey]; ?>
            <div class="modal fade" id="<?php echo h($consentModal['id']); ?>" data-person-consent-info-modal tabindex="-1" aria-labelledby="<?php echo h($consentModal['id']); ?>Label" aria-hidden="true">
                <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content"><div class="modal-header"><h4 class="modal-title fw-bold" id="<?php echo h($consentModal['id']); ?>Label"><?php echo h((string)$modalContent['heading']); ?></h4><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div><div class="modal-body account-intro-content"><?php echo (string)$modalContent['body_html']; ?></div><div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div></div></div>
            </div>
        <?php endif; ?>
    <?php endforeach; ?>

    <?php if ($accountIntroModal): ?>
        <div class="modal fade" id="accountIntroModal" tabindex="-1" aria-labelledby="accountIntroModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h4 class="modal-title fw-bold" id="accountIntroModalLabel"><?php echo h((string)$accountIntroModal['heading']); ?></h4>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body account-intro-content"><?php echo (string)$accountIntroModal['body_html']; ?></div>
                    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($showOnboardingWelcome): ?>
        <div class="modal fade" id="onboardingAccountWelcomeModal" tabindex="-1" aria-labelledby="onboardingAccountWelcomeTitle" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable"><div class="modal-content">
                <div class="modal-header"><h2 class="modal-title h5" id="onboardingAccountWelcomeTitle">Account setup complete</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
                <div class="modal-body"><?php echo onboardingCopyHtml('thanks',$siteSettings); ?></div>
                <div class="modal-footer"><button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button></div>
            </div></div>
        </div>
    <?php endif; ?>

    <?php if ($horseAccountIntroModal): ?>
        <div class="modal fade" id="horseAccountIntroModal" tabindex="-1" aria-labelledby="horseAccountIntroModalLabel" aria-hidden="true">
            <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
                <div class="modal-content">
                    <div class="modal-header">
                        <h4 class="modal-title fw-bold" id="horseAccountIntroModalLabel"><?php echo h((string)$horseAccountIntroModal['heading']); ?></h4>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body account-intro-content"><?php echo (string)$horseAccountIntroModal['body_html']; ?></div>
                    <div class="modal-footer"><button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Close</button></div>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php include __DIR__ . '/views/account_email_change.php'; ?>
    <?php include __DIR__ . '/views/footer.php'; ?>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Manrope:wght@400;600;700;800&display=swap" rel="stylesheet">
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.2/dist/js/bootstrap.bundle.min.js" crossorigin="anonymous"></script>
    <script>
        document.querySelectorAll('input, select, textarea').forEach(el => {
            const original = el.getAttribute('placeholder');
            if (original) {
                el.dataset.placeholder = original;
            }
            el.addEventListener('focus', () => {
                if (el.value === '' && el.dataset.placeholder) {
                    el.setAttribute('placeholder', '');
                }
            });
            el.addEventListener('blur', () => {
                if (el.value === '' && el.dataset.placeholder) {
                    el.setAttribute('placeholder', el.dataset.placeholder);
                }
            });
        });
        document.querySelectorAll('[data-account-history-toggle]').forEach(button => {
            const panel = document.getElementById(button.getAttribute('aria-controls'));
            if (!panel) return;
            panel.addEventListener('shown.bs.collapse', () => { button.textContent = button.dataset.hideLabel; });
            panel.addEventListener('hidden.bs.collapse', () => { button.textContent = button.dataset.showLabel; });
        });
        const cutoff = new Date(new Date().getFullYear(), 0, 1);
        const calculateAgeAtCutoff = (dobStr) => {
            if (!dobStr) return null;
            const dob = new Date(dobStr + 'T00:00:00');
            if (Number.isNaN(dob.getTime())) return null;
            let age = cutoff.getFullYear() - dob.getFullYear();
            const hasHadBirthday = (cutoff.getMonth() > dob.getMonth()) || (cutoff.getMonth() === dob.getMonth() && cutoff.getDate() >= dob.getDate());
            if (!hasHadBirthday) age -= 1;
            return age;
        };
        document.querySelectorAll('.person-form').forEach(form => {
            const dobInput = form.querySelector('input[name="dob"]');
            const levelSelect = form.querySelector('select[name="junior_or_senior"]');
            if (!dobInput || !levelSelect) return;
            const syncDobJunior = () => {
                const age = calculateAgeAtCutoff(dobInput.value);
                if (age !== null && age < 18) {
                    if (levelSelect.value === 'Senior') {
                        form.dataset.juniorSeniorAutoCorrected = '1';
                    }
                    levelSelect.value = 'Junior';
                }
                dobInput.required = levelSelect.value === 'Junior';
            };
            levelSelect.addEventListener('change', syncDobJunior);
            dobInput.addEventListener('change', syncDobJunior);
            form.addEventListener('submit', () => {
                if (form.dataset.juniorSeniorAutoCorrected !== '1') return;
                const correctionField = document.createElement('input');
                correctionField.type = 'hidden';
                correctionField.name = 'junior_senior_auto_corrected';
                correctionField.value = '1';
                form.appendChild(correctionField);
            });
            syncDobJunior();
        });

        const accountDetailModalElement = document.getElementById('accountDetailModal');
        if (accountDetailModalElement) {
            const accountDetailModal = new bootstrap.Modal(accountDetailModalElement);
            const accountDetailTitle = accountDetailModalElement.querySelector('.modal-title');
            const accountDetailList = accountDetailModalElement.querySelector('[data-account-detail-list]');
            const accountDetailAction = accountDetailModalElement.querySelector('[data-account-detail-action]');
            const openAccountDetail = row => {
                if (!row || !accountDetailList) return;
                let items = [];
                try { items = JSON.parse(row.dataset.accountDetailItems || '[]'); } catch (error) { return; }
                accountDetailTitle.textContent = row.dataset.accountDetailTitle || 'Details';
                if (accountDetailAction) {
                    const actionLabel = row.dataset.accountDetailActionLabel || '';
                    const actionUrl = row.dataset.accountDetailActionUrl || '';
                    const actionDisabled = row.dataset.accountDetailActionDisabled === '1';
                    accountDetailAction.hidden = actionLabel === '';
                    accountDetailAction.textContent = actionLabel || 'Continue';
                    accountDetailAction.classList.toggle('disabled', actionDisabled);
                    accountDetailAction.classList.toggle('btn-success', !actionDisabled);
                    accountDetailAction.classList.toggle('btn-secondary', actionDisabled);
                    accountDetailAction.setAttribute('aria-disabled', actionDisabled ? 'true' : 'false');
                    if (actionUrl !== '' && !actionDisabled) accountDetailAction.href = actionUrl;
                    else accountDetailAction.removeAttribute('href');
                }
                accountDetailList.replaceChildren();
                items.forEach(item => {
                    const term = document.createElement('dt');
                    const description = document.createElement('dd');
                    term.textContent = item.label || '';
                    description.textContent = item.value || '—';
                    accountDetailList.append(term, description);
                });
                accountDetailModal.show();
            };
            document.querySelectorAll('[data-account-detail-open]').forEach(button => {
                button.addEventListener('click', event => {
                    event.stopPropagation();
                    openAccountDetail(button.closest('.js-account-detail-row'));
                });
            });
            document.querySelectorAll('.js-account-detail-row').forEach(row => {
                row.addEventListener('click', event => {
                    if (!window.matchMedia('(max-width: 767.98px)').matches) return;
                    if (event.target.closest('a, button, input, select, textarea, label')) return;
                    openAccountDetail(row);
                });
            });
        }
        <?php if ($accountView === 'people' && (!empty($editPerson) || (($action ?? '') === 'save_person' && !empty($alerts)))): ?>
        const personEditorModalEl = document.getElementById('personEditorModal');
        if (personEditorModalEl) {
            <?php if (($_GET['email_preferences'] ?? '') === 'ride_notice'): ?>
            personEditorModalEl.addEventListener('shown.bs.modal', () => {
                const preference = document.getElementById('person_ride_notice');
                if (preference) {
                    preference.scrollIntoView({block: 'center'});
                    preference.focus({preventScroll: true});
                }
            }, {once: true});
            <?php endif; ?>
            new bootstrap.Modal(personEditorModalEl).show();
            const clearPersonEditorUrl = () => {
                const peoplePageUrl = new URL(window.location.href);
                if (!peoplePageUrl.searchParams.has('person_id') && !peoplePageUrl.searchParams.has('email_preferences')) return;
                peoplePageUrl.searchParams.delete('person_id');
                peoplePageUrl.searchParams.delete('email_preferences');
                window.history.replaceState({}, '', peoplePageUrl.pathname + peoplePageUrl.search + peoplePageUrl.hash);
            };
            clearPersonEditorUrl();
            personEditorModalEl.addEventListener('hidden.bs.modal', clearPersonEditorUrl);
        }
        <?php endif; ?>
        const personEditorForConsent = document.getElementById('personEditorModal');
        document.querySelectorAll('[data-person-consent-info]').forEach(button => {
            button.addEventListener('click', () => { button.dataset.returnToPersonEditor = '1'; });
        });
        document.querySelectorAll('[data-person-consent-info-modal]').forEach(infoModalEl => {
            infoModalEl.addEventListener('hidden.bs.modal', () => {
                const openedFromInfoButton = Array.from(document.querySelectorAll('[data-person-consent-info]')).some(button => button.dataset.returnToPersonEditor === '1');
                document.querySelectorAll('[data-person-consent-info]').forEach(button => { delete button.dataset.returnToPersonEditor; });
                if (openedFromInfoButton && personEditorForConsent) bootstrap.Modal.getOrCreateInstance(personEditorForConsent).show();
            });
        });
        <?php if ($accountFocusHorses && $accountView === 'people' && empty($editHorse)): ?>
        document.getElementById('horses')?.scrollIntoView({block: 'start'});
        <?php endif; ?>
        <?php if ($accountView === 'people' && (!empty($editHorse) || ($accountFocusHorses && ($_GET['add_horse'] ?? '') === '1') || (($action ?? '') === 'save_horse' && !empty($alerts)))): ?>
        const horseEditorModalEl = document.getElementById('horseEditorModal');
        if (horseEditorModalEl) {
            new bootstrap.Modal(horseEditorModalEl).show();
        }
        <?php endif; ?>
        <?php if (!empty($emailChangePrompt)): ?>
        bootstrap.Modal.getOrCreateInstance(document.getElementById('accountEmailChangeModal')).show();
        <?php else: ?>
        <?php if ($showOnboardingWelcome): ?>
        bootstrap.Modal.getOrCreateInstance(document.getElementById('onboardingAccountWelcomeModal')).show();
        <?php if ($promptPerson) $_SESSION['prompt_person_completion'] = (int)$promptPerson['id']; ?>
        <?php endif; ?>
        <?php if (!$showOnboardingWelcome && $legacyBalanceNotifications): ?>
        new bootstrap.Modal(document.getElementById('legacyBalanceModal')).show();
        <?php if ($promptPerson) $_SESSION['prompt_person_completion'] = (int)$promptPerson['id']; ?>
        <?php endif; ?>
        <?php if (!$showOnboardingWelcome && !$legacyBalanceNotifications && $accountIntroModal && $accountIntroAutoOpen): ?>
        const accountIntroModalEl = document.getElementById('accountIntroModal');
        if (accountIntroModalEl) {
            new bootstrap.Modal(accountIntroModalEl).show();
        }
        <?php endif; ?>
        <?php if (!$showOnboardingWelcome && !$legacyBalanceNotifications && $promptPerson): ?>
        const personModalEl = document.getElementById('personCompletionModal');
        if (personModalEl) {
            const personModal = new bootstrap.Modal(personModalEl);
            personModal.show();
        }
        <?php endif; ?>
        <?php endif; ?>
    </script>
    <?php render_password_reveal_assets(); ?>
</body>
</html>
