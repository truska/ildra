<?php
declare(strict_types=1);
require_once __DIR__.'/postcodes.php';
require_once __DIR__.'/attendee_booking.php';
require_once __DIR__.'/content_archives.php';
require_once __DIR__ . '/event_archives.php';
require_once __DIR__ . '/venue_archives.php';
require_once __DIR__ . '/entry_hub_access.php';
require_once __DIR__ . "/purchasing.php";
require_once __DIR__ . "/ride_pricing.php";

require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/announcements.php';
require_once __DIR__ . '/bookings_store.php';

const NAV_GROUPS = [
    'not-on-menu' => 'Not on main menu',
    'home' => 'Home',
    'about-ildra' => 'About ILDRA',
    'about-endurance' => 'About Endurance',
    'events' => 'Events',
    'news' => 'News',
    'faqs' => 'FAQs',
    'contact' => 'Contact',
];

function defaultMembershipTypes(): array
{
    return [
        [
            'id' => 501,
            'name' => 'Adult Annual',
            'description' => 'Standard adult membership for the season.',
            'cost' => '50.00',
            'type' => 'senior',
            'allows_ride_entries' => 1,
            'allows_competitive_rides' => 1,
            'has_voting_rights' => 1,
            'status' => 'published',
        ],
        [
            'id' => 502,
            'name' => 'Junior Annual',
            'description' => 'Under 18 membership.',
            'cost' => '25.00',
            'type' => 'junior',
            'allows_ride_entries' => 1,
            'allows_competitive_rides' => 1,
            'has_voting_rights' => 0,
            'status' => 'published',
        ],
    ];
}

function defaultMemberships(): array
{
    return [
        [
            'id' => 9001,
            'user_id' => 0,
            'user_email' => 'member@example.com',
            'membership_type_id' => 501,
            'membership_name' => 'Adult Annual',
            'membership_year' => (int)date('Y'),
            'status' => 'active',
            'amount' => '50.00',
            'purchased_at' => date('Y-m-d'),
        ],
        [
            'id' => 9002,
            'user_id' => 0,
            'user_email' => 'expired@example.com',
            'membership_type_id' => 502,
            'membership_name' => 'Junior Annual',
            'status' => 'expired',
            'amount' => '25.00',
            'starts_at' => date('Y-01-15', strtotime('-1 year')),
            'ends_at' => date('Y-12-15', strtotime('-1 year')),
            'purchased_at' => date('Y-m-d', strtotime('-1 year')),
        ],
    ];
}

/** Read older settings without losing customised policy text or later footer sections. */
function separateCancellationPolicySettings(array $stored): array
{
    if (array_key_exists('cancellation_policy_html',$stored) || !array_key_exists('ride_notes_footer_html',$stored)) return $stored;
    $footer=(string)$stored['ride_notes_footer_html'];
    $stored['cancellation_policy_html']='';
    if (preg_match('~<h[1-6]\b[^>]*>\s*Cancellation Policy\s*</h[1-6]>\s*~i',$footer,$match,PREG_OFFSET_CAPTURE)) {
        $offset=$match[0][1];$bodyStart=$offset+strlen($match[0][0]);$rest=substr($footer,$bodyStart);
        $end=preg_match('~<h[1-6]\b~i',$rest,$next,PREG_OFFSET_CAPTURE)?$next[0][1]:strlen($rest);
        $stored['cancellation_policy_html']=trim(substr($rest,0,$end));
        $stored['ride_notes_footer_html']=trim(substr($footer,0,$offset).substr($rest,$end));
    }
    return $stored;
}

function defaultSiteSettings(): array
{
    return [
        ...calendar_ride_type_setting_defaults(),
        'entry_hub_enabled' => '0',
        'old_image_library_enabled' => '1',
        'campaign_live_sending_enabled' => '0',
        'campaign_default_batch_size' => '25',
        'campaign_public_base_url' => '',
        'ride_notes_email_intro_html' => '<p>Important information for your upcoming ride is now available.</p>',
        'ride_notes_email_signature_html' => '',
        'ride_notes_email_header_image_url' => '',
        'cancellation_policy_html' => <<<'HTML'
<p>All entries, Pleasure and Competitive, must be pre-paid, using the on-line system.</p>
<p>Ride entries withdrawn prior to ride closing date (usually 5 days before ride unless otherwise stated) will be refunded less administrative charge or can be credited to a future ride.</p>
<p>Notice of withdrawal must be made to <a href="mailto:webmaster@enduranceridingireland.com">webmaster@enduranceridingireland.com</a>. No refunds/credits after this time.</p>
<p>Memberships and entries are non-transferable.</p>
HTML,
        'ride_notes_footer_html' => <<<'HTML'
<h2>Cancellations, Questions and Amendments</h2>
<p>If you wish to cancel your entry please email us on <a href="mailto:webmaster@enduranceridingireland.com">webmaster@enduranceridingireland.com</a></p>
<p>For any questions or other information relating to the ride please also email on the above address.</p>
HTML,
        'hero_title' => 'Irish Long Distance Riding Association [ILDRA]',
        'hero_subtitle' => 'Recognised by Horse Sport Ireland',
        'hero_tagline' => 'Home for Endurance Riding in Ireland',
        'hero_cta_label' => 'JOIN',
        'hero_cta_url' => '/memberships',
        'hero_cta_2_label' => 'Horse Logbook',
        'hero_cta_2_url' => '/logbooks',
        'home_established_text' => 'Established in 1990',
        'home_heading_text' => 'Irish Long Distance Riding Association',
        'home_carousel_interval_seconds' => 6,
        'welcome_title' => 'Welcome to ILDRA',
        'welcome_body' => "The Irish Long Distance Riding Association (1990) runs rides across Ireland for members and newcomers. Distances range from pleasure rides through competitive trail rides for experienced horses and riders.",
        'sponsor_image_url' => 'https://placehold.co/640x140/216c22/ffffff?text=Sponsor+Banner',
        'background_image_url' => 'https://placehold.co/1600x900/eff7ec/216c22?text=Endurance+Riding+Ireland',
        'purchasing_paused_at' => '0',
        'purchasing_paused_seconds' => '0',
        'purchasing_pause_message' => 'Purchasing is temporarily unavailable for maintenance. Please try again later.',
        'basket_timeout_seconds' => 900, // default 15 minutes
        'event_default_start_time' => '09:00',
        'event_default_end_days' => 0,
        'event_default_end_time' => '13:00',
        'event_member_open_weeks' => 3,
        'event_member_open_weekday' => 5,
        'event_member_open_time' => '18:00',
        'event_non_member_open_weeks' => 2,
        'event_non_member_open_weekday' => 5,
        'event_non_member_open_time' => '18:00',
        'event_entry_close_weeks' => 0,
        'event_entry_close_weekday' => 4,
        'event_entry_close_time' => '23:59',
        'event_late_entry_reopen_hours' => 6,
        'event_late_entries_enabled' => '0',
        'event_late_entry_close_days' => 1,
        'event_late_entry_close_time' => '18:00',
        'event_late_entry_fee' => '0.00',
        'event_stripe_refund_fee' => '5.00',
        'ride_helper_coupon_value' => '0.00',
        'coupon_default_terms_html' => '',
        'membership_next_year_from' => '11-01',
        // "Remember me" login cookie duration (seconds). Used when a user ticks "Keep me signed in".
        'remember_me_ttl_seconds' => 2592000, // default 30 days
        'admin_manual_filename' => '',
        'admin_manual_asset_id' => '0',
        'auth_app_login_enabled' => '0',
        'company_name' => 'Irish Long Distance Riding Association Ltd.',
        'company_short_name' => 'ILDRA',
        'announcement_allow_hide' => '0',
        'announcement_hide_days' => '7',
        'announcement_revision' => '1',
        'announcement_enabled' => '0',
        'announcement_from' => '',
        'announcement_to' => '',
        'announcement_title' => '',
        'announcement_heading' => '',
        'announcement_subheading' => '',
        'announcement_body_html' => '',
        'announcement_asset_id' => '0',
        'announcement_image_side' => 'left',
        'announcement_bg_colour' => '#0c4522',
        'announcement_text_colour' => '#ffffff',
        'super_announcement_allow_hide' => '1',
        'super_announcement_hide_days' => '14',
        'super_announcement_enabled' => '0',
        'super_announcement_from' => '',
        'super_announcement_to' => '',
        'super_announcement_title' => 'Welcome to our New Website and Entry System',
        'super_announcement_heading' => '',
        'super_announcement_subheading' => 'A fresh start for ILDRA online',
        'super_announcement_body_html' => '<p>Welcome to our new website and entry system. Here you can explore upcoming rides, manage your account and enter events.</p><p>We will add instructions and helpful notes here before launch. Please take a moment to check your account details and familiarise yourself with the new system.</p><p>Choose Close to dismiss this notice, or use the Hide button when available to remember your choice on this browser and device.</p>',
        'super_announcement_asset_id' => '0',
        'super_announcement_image_side' => 'left',
        'super_announcement_bg_colour' => '#0c4522',
        'super_announcement_text_colour' => '#ffffff',
        'super_announcement_revision' => '1',
        'event_announcement_enabled' => '1',
        'footer_main_title' => 'Main menu',
        'footer_contact_title' => 'Contact',
        'footer_events_title' => 'Events',
        'footer_services_title' => 'Member services',
        'footer_socials_title' => 'Socials',
        'footer_service_links' => '[{"title":"Memberships","url":"/memberships","target":"_self","icon":""},{"title":"Horse Logbooks","url":"/logbooks","target":"_self","icon":""},{"title":"Bookings","url":"/bookings","target":"_self","icon":""},{"title":"Basket","url":"/basket","target":"_self","icon":""}]',
        'footer_partners_title' => 'Partners',
        'footer_partners_show_rule' => '0',
        'company_contact_email' => '',
        'company_webmaster_email' => '',
        'company_facebook_url' => 'https://www.facebook.com/EnduranceRidingIreland',
        'company_website_url' => 'https://enduranceridingireland.com',
        'company_address' => '',
        'company_postcode' => '',
    ];
}

/**
 * Ensure site_settings exists as key/value table; migrate legacy row-based structure if present.
 */
function ensureSiteSettingsTable(PDO $pdo): void
{
    $hasKv = false;
    try {
        $stmt = $pdo->prepare("
            SELECT COUNT(*) FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE()
              AND TABLE_NAME = 'site_settings'
              AND COLUMN_NAME = 'setting_key'
        ");
        $stmt->execute();
        $hasKv = ((int)$stmt->fetchColumn()) > 0;
    } catch (PDOException $e) {
        // continue
    }

    if ($hasKv) {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS site_settings (
                setting_key VARCHAR(191) PRIMARY KEY,
                setting_value TEXT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )
        ");
        return;
    }

    // Pull any legacy row data before rebuilding
    $legacy = [];
    try {
        $legacy = $pdo->query("SELECT * FROM site_settings LIMIT 1")->fetch() ?: [];
    } catch (PDOException $e) {
        // ignore
    }

    // Rebuild as key/value
    $pdo->exec("DROP TABLE IF EXISTS site_settings");
    $pdo->exec("
        CREATE TABLE site_settings (
            setting_key VARCHAR(191) PRIMARY KEY,
            setting_value TEXT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )
    ");

    $seed = array_merge(defaultSiteSettings(), $legacy);
    $insert = $pdo->prepare("REPLACE INTO site_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, NOW())");
    foreach ($seed as $k => $v) {
        $insert->execute([':k' => $k, ':v' => (string)$v]);
    }
}

function getSiteSettings(?PDO $pdo): array
{
    if (!$pdo) {
        return defaultSiteSettings();
    }

    try {
        ensureSiteSettingsTable($pdo);
        $stmt = $pdo->query("SELECT setting_key, setting_value FROM site_settings");
        $rows = $stmt ? $stmt->fetchAll() : [];
        $storedSettings=[];
        foreach ($rows as $row) if (!empty($row['setting_key'])) $storedSettings[$row['setting_key']]=$row['setting_value'];
        $settings = array_merge(defaultSiteSettings(),separateCancellationPolicySettings($storedSettings));
        $settings['basket_timeout_seconds'] = max(300, (int)($settings['basket_timeout_seconds'] ?? 900));
        $settings['remember_me_ttl_seconds'] = (int)($settings['remember_me_ttl_seconds'] ?? (30 * 86400));
        $settings['auth_app_login_enabled'] = !empty($settings['auth_app_login_enabled']) && (string)$settings['auth_app_login_enabled'] !== '0' ? '1' : '0';
        if (!preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12]\\d|3[01])$/', (string)($settings['membership_next_year_from'] ?? ''))) $settings['membership_next_year_from'] = '11-01';
        return $settings;
    } catch (PDOException $e) {
        return defaultSiteSettings();
    }
}

function saveSiteSettings(?PDO $pdo, array $data, array &$alerts): bool
{
    $data=normalise_postcode_fields($data);
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }

    // Start with current settings (or defaults) so unchanged fields persist across pages.
    $base = getSiteSettings($pdo);
    $settings = array_merge(defaultSiteSettings(), $base);
    foreach (array_keys(defaultSiteSettings()) as $key) {
        if (array_key_exists($key, $data)) {
            $settings[$key] = trim((string)$data[$key]);
        }
    }
    // normalise basket timeout to integer seconds (minimum 5 minutes to avoid instant expiry)
    $settings['basket_timeout_seconds'] = max(300, (int)$settings['basket_timeout_seconds']);
    // normalise remember-me TTL: allow disabling by setting to 0; otherwise clamp 1 hour..1 year
    $rememberTtl = (int)($settings['remember_me_ttl_seconds'] ?? (30 * 86400));
    if ($rememberTtl !== 0) {
        $rememberTtl = max(3600, min(31536000, $rememberTtl));
    }
    $settings['remember_me_ttl_seconds'] = $rememberTtl;
    $settings['auth_app_login_enabled'] = !empty($settings['auth_app_login_enabled']) && (string)$settings['auth_app_login_enabled'] !== '0' ? '1' : '0';
    if (!preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12]\\d|3[01])$/', (string)($settings['membership_next_year_from'] ?? ''))) $settings['membership_next_year_from'] = '11-01';

    foreach (['event_default_end_days', 'event_late_entry_close_days'] as $dayKey) {
        $settings[$dayKey] = max(0, min(365, (int)($settings[$dayKey] ?? 0)));
    }
    foreach (['event_member_open_weeks', 'event_non_member_open_weeks', 'event_entry_close_weeks'] as $weekKey) {
        $settings[$weekKey] = max(0, min(52, (int)($settings[$weekKey] ?? 0)));
    }
    foreach (['event_member_open_weekday', 'event_non_member_open_weekday', 'event_entry_close_weekday'] as $weekdayKey) {
        $settings[$weekdayKey] = max(0, min(6, (int)($settings[$weekdayKey] ?? 0)));
    }
    foreach (['event_default_start_time', 'event_default_end_time', 'event_member_open_time', 'event_non_member_open_time', 'event_entry_close_time', 'event_late_entry_close_time'] as $timeKey) {
        if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', (string)($settings[$timeKey] ?? ''))) {
            $settings[$timeKey] = (string)defaultSiteSettings()[$timeKey];
        }
    }
    $settings['event_late_entry_reopen_hours'] = max(1, min(8760, (int)($settings['event_late_entry_reopen_hours'] ?? 6)));
    $settings['event_late_entries_enabled'] = !empty($settings['event_late_entries_enabled']) && (string)$settings['event_late_entries_enabled'] !== '0' ? '1' : '0';
    $settings['event_late_entry_fee'] = number_format(max(0, price_to_number($settings['event_late_entry_fee'] ?? 0)), 2, '.', '');

    try {
        ensureSiteSettingsTable($pdo);
        $stmt = $pdo->prepare("REPLACE INTO site_settings (setting_key, setting_value, updated_at) VALUES (:k, :v, NOW())");
        foreach ($settings as $key => $value) {
            if (in_array($key, ['purchasing_paused_at', 'purchasing_paused_seconds', 'purchasing_pause_message'], true)) continue;
            $stmt->execute([':k' => $key, ':v' => (string)$value]);
        }
        return true;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save site settings.'];
        return false;
    }
}

function ensureCompanySocialsTable(?PDO $pdo): void
{
    if (!$pdo) {
        return;
    }

    $existed = false;
    try {
        $check = $pdo->query("SHOW TABLES LIKE 'company_socials'");
        $existed = (bool)($check && $check->fetchColumn());
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS company_socials (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                platform VARCHAR(50) NOT NULL DEFAULT 'website',
                label VARCHAR(120) NOT NULL DEFAULT '',
                url VARCHAR(500) NOT NULL,
                display_order INT NOT NULL DEFAULT 0,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_company_socials_display (is_active, display_order, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");

        if (!$existed) {
            $settings = getSiteSettings($pdo);
            $facebookUrl = trim((string)($settings['company_facebook_url'] ?? ''));
            if ($facebookUrl !== '') {
                $seed = $pdo->prepare("INSERT INTO company_socials (platform, label, url, display_order, is_active) VALUES ('facebook', :label, :url, 10, 1)");
                $seed->execute([':label' => 'Irish Long Distance Riding Association', ':url' => $facebookUrl]);
            }
        }
    } catch (PDOException $e) {
        // Callers handle an unavailable table as an empty social list.
    }
}

function fetchCompanySocials(?PDO $pdo, bool $activeOnly = false): array
{
    if (!$pdo) {
        return [];
    }
    try {
        ensureCompanySocialsTable($pdo);
        $sql = "SELECT id, platform, label, url, display_order, is_active FROM company_socials";
        if ($activeOnly) {
            $sql .= " WHERE is_active = 1 AND url <> ''";
        }
        $sql .= " ORDER BY display_order ASC, id ASC";
        $stmt = $pdo->query($sql);
        return $stmt ? $stmt->fetchAll() : [];
    } catch (PDOException $e) {
        return [];
    }
}

function saveCompanySocials(?PDO $pdo, array $rows, array &$alerts): bool
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }

    $cleanRows = [];
    foreach ($rows as $index => $row) {
        $url = trim((string)($row['url'] ?? ''));
        if ($url === '') {
            continue;
        }
        if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            $alerts[] = ['type' => 'danger', 'message' => 'Social link ' . ($index + 1) . ' needs a valid http or https URL.'];
            return false;
        }
        $cleanRows[] = [
            'platform' => strtolower(trim((string)($row['platform'] ?? 'website'))) ?: 'website',
            'label' => trim((string)($row['label'] ?? '')),
            'url' => $url,
            'display_order' => (int)($row['display_order'] ?? 0),
            'is_active' => !empty($row['is_active']) ? 1 : 0,
        ];
    }

    try {
        ensureCompanySocialsTable($pdo);
        $pdo->beginTransaction();
        $pdo->exec("DELETE FROM company_socials");
        $insert = $pdo->prepare("INSERT INTO company_socials (platform, label, url, display_order, is_active) VALUES (:platform, :label, :url, :display_order, :is_active)");
        foreach ($cleanRows as $row) {
            $insert->execute([
                ':platform' => $row['platform'], ':label' => $row['label'], ':url' => $row['url'],
                ':display_order' => $row['display_order'], ':is_active' => $row['is_active'],
            ]);
        }
        $pdo->commit();
        return true;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save social links.'];
        return false;
    }
}

function ensureCompanyAffiliatesTable(?PDO $pdo): void
{
    if (!$pdo) return;
    try {
        $check = $pdo->query("SHOW TABLES LIKE 'company_affiliates'");
        $existed = (bool)($check && $check->fetchColumn());
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS company_affiliates (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(160) NOT NULL DEFAULT '',
                asset_id INT UNSIGNED DEFAULT NULL,
                logo_url VARCHAR(500) NOT NULL,
                website_url VARCHAR(500) NOT NULL,
                display_order INT NOT NULL DEFAULT 0,
                is_active TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_company_affiliates_display (is_active, display_order, id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
        $assetColumn = $pdo->query("SHOW COLUMNS FROM company_affiliates LIKE 'asset_id'");
        if (!$assetColumn || !$assetColumn->fetch()) {
            $pdo->exec("ALTER TABLE company_affiliates ADD COLUMN asset_id INT UNSIGNED DEFAULT NULL AFTER name");
        }
        if (!$existed) {
            $seed = $pdo->prepare("INSERT INTO company_affiliates (name, logo_url, website_url, display_order, is_active) VALUES (:name, :logo, :website, 10, 1)");
            $seed->execute([
                ':name' => "St. Patrick's Coast Endurance Ride",
                ':logo' => '/filestore/images/affiliate-placeholder.svg',
                ':website' => 'https://stpatrickscoast.com/',
            ]);
        }
        $replaceRemoteLogo = $pdo->prepare("UPDATE company_affiliates SET logo_url = :placeholder WHERE logo_url = :remote_logo");
        $replaceRemoteLogo->execute([
            ':placeholder' => '/filestore/images/affiliate-placeholder.svg',
            ':remote_logo' => 'https://stpatrickscoast.com/filestore/images/logos/StPatricksCoast-logo.png',
        ]);
    } catch (PDOException $e) {
        // Callers handle an unavailable table as an empty affiliate list.
    }
}

function fetchCompanyAffiliates(?PDO $pdo, bool $activeOnly = false): array
{
    if (!$pdo) return [];
    try {
        ensureCompanyAffiliatesTable($pdo);
        $sql = "SELECT id, name, asset_id, logo_url, website_url, display_order, is_active FROM company_affiliates";
        if ($activeOnly) $sql .= " WHERE is_active = 1 AND logo_url <> '' AND website_url <> ''";
        $sql .= " ORDER BY display_order ASC, id ASC";
        $stmt = $pdo->query($sql);
        return $stmt ? $stmt->fetchAll() : [];
    } catch (PDOException $e) {
        return [];
    }
}

function saveCompanyAffiliates(?PDO $pdo, array $rows, array &$alerts): bool
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }
    $cleanRows = [];
    foreach ($rows as $index => $row) {
        $assetId = max(0, (int)($row['asset_id'] ?? 0));
        $websiteUrl = trim((string)($row['website_url'] ?? ''));
        if ($assetId === 0 && $websiteUrl === '' && trim((string)($row['name'] ?? '')) === '') continue;
        if ($assetId > 0) {
            $asset = fetchAssetLibraryById($pdo, $assetId);
            if (!$asset || ($asset['asset_type'] ?? '') !== 'image' || !empty($asset['archived'])) {
                $alerts[] = ['type' => 'danger', 'message' => 'Affiliate ' . ($index + 1) . ' has an unavailable library image.'];
                return false;
            }
        }
        if (!filter_var($websiteUrl, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($websiteUrl, PHP_URL_SCHEME)), ['http', 'https'], true)) {
            $alerts[] = ['type' => 'danger', 'message' => 'Affiliate ' . ($index + 1) . ' needs a valid http or https website URL.'];
            return false;
        }
        $cleanRows[] = [
            'name' => trim((string)($row['name'] ?? '')),
            'asset_id' => $assetId ?: null,
            'logo_url' => '/filestore/images/affiliate-placeholder.svg',
            'website_url' => $websiteUrl,
            'display_order' => (int)($row['display_order'] ?? 0),
            'is_active' => !empty($row['is_active']) ? 1 : 0,
        ];
    }
    try {
        ensureCompanyAffiliatesTable($pdo);
        $pdo->beginTransaction();
        $pdo->exec("DELETE FROM company_affiliates");
        $insert = $pdo->prepare("INSERT INTO company_affiliates (name, asset_id, logo_url, website_url, display_order, is_active) VALUES (:name, :asset_id, :logo_url, :website_url, :display_order, :is_active)");
        foreach ($cleanRows as $row) {
            $insert->execute([':name' => $row['name'], ':asset_id' => $row['asset_id'], ':logo_url' => $row['logo_url'], ':website_url' => $row['website_url'], ':display_order' => $row['display_order'], ':is_active' => $row['is_active']]);
        }
        $pdo->commit();
        return true;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save affiliate links.'];
        return false;
    }
}

function defaultPages(): array
{
    return [
        ['id' => 0, 'title' => 'Who are we?', 'slug' => 'who-we-are', 'nav_group' => 'about-ildra', 'excerpt' => 'Meet the team and our mission.', 'body_html' => 'ILDRA (Irish Long Distance Riding Association - 1990) organises pleasure, training and endurance rides across Ireland.', 'is_published' => 1, 'display_order' => 1],
        ['id' => 0, 'title' => 'Membership', 'slug' => 'membership', 'nav_group' => 'about-ildra', 'excerpt' => 'Member benefits and how to join.', 'body_html' => 'Members enjoy access to organised rides, training days and discounts with our partners.', 'is_published' => 1, 'display_order' => 2],
        ['id' => 0, 'title' => 'Committees', 'slug' => 'committees', 'nav_group' => 'about-ildra', 'excerpt' => 'Our volunteer leadership.', 'body_html' => 'Regional and discipline committees keep the sport welcoming and safe.', 'is_published' => 1, 'display_order' => 3],
        ['id' => 0, 'title' => 'Rules', 'slug' => 'rules', 'nav_group' => 'about-ildra', 'excerpt' => 'Ride and welfare rules.', 'body_html' => 'We follow Horse Sport Ireland and FEI-aligned rules to protect horses and riders.', 'is_published' => 1, 'display_order' => 4],
        ['id' => 0, 'title' => 'Policies', 'slug' => 'policies', 'nav_group' => 'not-on-menu', 'excerpt' => 'Welfare, safeguarding and sport integrity.', 'body_html' => 'ILDRA follows Horse Sport Ireland guidance on safeguarding, welfare and safe sport.', 'is_published' => 1, 'show_in_footer' => 1, 'display_order' => 5],
        ['id' => 0, 'title' => 'Awards & Recognition', 'slug' => 'awards', 'nav_group' => 'about-ildra', 'excerpt' => 'Annual awards and milestones.', 'body_html' => 'From Shamrock Awards to the 100 Mile High Club, we celebrate riders and volunteers.', 'is_published' => 1, 'display_order' => 6],
        ['id' => 0, 'title' => 'ILDRA Clothing', 'slug' => 'ildra-clothing', 'nav_group' => 'about-ildra', 'excerpt' => 'Club kit and merchandise.', 'body_html' => 'Order branded clothing and merchandise to represent ILDRA at events.', 'is_published' => 1, 'display_order' => 7],
        ['id' => 0, 'title' => 'What is endurance riding?', 'slug' => 'what-is-endurance', 'nav_group' => 'about-endurance', 'excerpt' => 'How the sport works.', 'body_html' => 'Endurance riding tests horse fitness and rider planning over marked distances with veterinary checks.', 'is_published' => 1, 'display_order' => 1],
        ['id' => 0, 'title' => 'Training rides', 'slug' => 'training-rides', 'nav_group' => 'about-endurance', 'excerpt' => 'Introductory CTRs and ERs.', 'body_html' => 'CTR distances start around 20 miles with higher levels for experienced partnerships.', 'is_published' => 1, 'display_order' => 2],
        ['id' => 0, 'title' => 'Horse welfare', 'slug' => 'horse-welfare', 'nav_group' => 'about-endurance', 'excerpt' => 'Vet checks and welfare standards.', 'body_html' => 'Every ride includes vet inspections and heart-rate thresholds to protect horses.', 'is_published' => 1, 'display_order' => 3],
        ['id' => 0, 'title' => 'Ride calendar', 'slug' => 'ride-calendar', 'nav_group' => 'events', 'excerpt' => 'Planned CTRs and ERs for the season.', 'body_html' => 'The ILDRA calendar lists provincial and national rides with entry details.', 'is_published' => 1, 'display_order' => 1],
        ['id' => 0, 'title' => 'How to enter', 'slug' => 'how-to-enter', 'nav_group' => 'events', 'excerpt' => 'Entry steps for riders and crews.', 'body_html' => 'Create an account, submit your entry form, and review ride rules before attending.', 'is_published' => 1, 'display_order' => 2],
        ['id' => 0, 'title' => 'News & updates', 'slug' => 'news-updates', 'nav_group' => 'news', 'excerpt' => 'Club notices, press and stories.', 'body_html' => 'Catch up on ride reports, committee notices, and partner announcements.', 'is_published' => 1, 'display_order' => 1],
        ['id' => 0, 'title' => 'Press & media', 'slug' => 'press-media', 'nav_group' => 'news', 'excerpt' => 'Logos and media contact.', 'body_html' => 'Media requests and brand assets for covering ILDRA events.', 'is_published' => 1, 'display_order' => 2],
        ['id' => 0, 'title' => 'Contact ILDRA', 'slug' => 'contact-ildra', 'nav_group' => 'contact', 'excerpt' => 'Get in touch with the team.', 'body_html' => 'Reach the committee for membership, events, safeguarding or volunteering queries.', 'is_published' => 1, 'display_order' => 1],
        ['id' => 0, 'title' => 'Partner with us', 'slug' => 'partner-with-us', 'nav_group' => 'contact', 'excerpt' => 'Sponsorship and partnerships.', 'body_html' => 'Talk to us about sponsoring rides, awards, or youth development.', 'is_published' => 1, 'display_order' => 2],
    ];
}

function ensurePageButtonColumns(PDO $pdo): void
{
    $columns = [
        'button_name' => "ALTER TABLE pages ADD COLUMN button_name VARCHAR(150) DEFAULT NULL AFTER body_html",
        'button_title' => "ALTER TABLE pages ADD COLUMN button_title VARCHAR(255) DEFAULT NULL AFTER button_name",
        'button_url' => "ALTER TABLE pages ADD COLUMN button_url VARCHAR(1000) DEFAULT NULL AFTER button_title",
        'button_asset_id' => "ALTER TABLE pages ADD COLUMN button_asset_id INT UNSIGNED DEFAULT NULL AFTER button_url",
        'button_target' => "ALTER TABLE pages ADD COLUMN button_target VARCHAR(16) NOT NULL DEFAULT '_self' AFTER button_asset_id",
        'show_in_footer' => "ALTER TABLE pages ADD COLUMN show_in_footer TINYINT(1) NOT NULL DEFAULT 0 AFTER is_published",
        'menu_divider_below' => "ALTER TABLE pages ADD COLUMN menu_divider_below TINYINT(1) NOT NULL DEFAULT 0 AFTER show_in_footer",
    ];
    foreach ($columns as $column => $sql) {
        if (!table_column_exists($pdo, 'pages', $column)) {
            $pdo->exec($sql);
            if ($column === 'show_in_footer') {
                $pdo->exec("UPDATE pages SET show_in_footer = 1 WHERE slug = 'policies'");
            }
        }
    }
}

/** Deleted pages stay intact for a future recovery/purge tool. */
function ensurePageArchiveColumn(PDO $pdo): void
{
    if (!table_column_exists($pdo, 'pages', 'is_archived')) {
        $pdo->exec("ALTER TABLE pages ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0");
    }
}

function fetchPages(?PDO $pdo, bool $publishedOnly = false): array
{
    if (!$pdo) {
        return defaultPages();
    }

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS pages (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL,
                slug VARCHAR(180) NOT NULL UNIQUE,
                nav_group VARCHAR(80) NOT NULL DEFAULT 'home',
                excerpt TEXT,
                body_html MEDIUMTEXT,
                is_published TINYINT(1) NOT NULL DEFAULT 0,
                display_order INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )
        ");
        ensurePageButtonColumns($pdo);
        ensurePageDestinationColumn($pdo);
        ensurePageArchiveColumn($pdo);
        $sql = "SELECT pages.*, destination.slug AS destination_slug
                FROM pages
                LEFT JOIN pages AS destination
                  ON destination.id = pages.destination_page_id
                 AND destination.is_published = 1
                 AND destination.is_archived = 0
                WHERE pages.is_archived = 0";
        $params = [];
        if ($publishedOnly) {
            $sql .= " AND pages.is_published = 1";
        }
        $sql .= " ORDER BY pages.nav_group, pages.display_order, pages.title";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $pages = $stmt->fetchAll();

        // Seed only a genuinely empty table, never an empty filtered result.
        if (!$pages && (int)$pdo->query("SELECT COUNT(*) FROM pages")->fetchColumn() === 0) {
            $defaults = defaultPages();
            $insert = $pdo->prepare("
                INSERT INTO pages (title, slug, nav_group, excerpt, body_html, is_published, display_order, created_at, updated_at)
                VALUES (:title, :slug, :nav_group, :excerpt, :body_html, :is_published, :display_order, NOW(), NOW())
                ON DUPLICATE KEY UPDATE
                    title = VALUES(title),
                    nav_group = VALUES(nav_group),
                    excerpt = VALUES(excerpt),
                    body_html = VALUES(body_html),
                    is_published = VALUES(is_published),
                    display_order = VALUES(display_order)
            ");
            foreach ($defaults as $page) {
                $insert->execute([
                    ':title' => $page['title'],
                    ':slug' => $page['slug'],
                    ':nav_group' => $page['nav_group'],
                    ':excerpt' => $page['excerpt'],
                    ':body_html' => $page['body_html'],
                    ':is_published' => $page['is_published'],
                    ':display_order' => $page['display_order'],
                ]);
            }
            // Re-run query to return DB-backed rows
            $stmt->execute($params);
            $pages = $stmt->fetchAll();
        }

        ensureHomePage($pdo);
        $stmt->execute($params);
        $pages = $stmt->fetchAll();

        return $pages;
    } catch (PDOException $e) {
        // Never substitute deleted/default content for database-backed pages.
        return [];
    }
}

/** Ensure the homepage copy has a first-class Page record without replacing an editor's content. */
function ensureHomePage(PDO $pdo): void
{
    $exists = $pdo->query("SELECT id FROM pages WHERE slug = 'home' LIMIT 1")->fetchColumn();
    if ($exists) return;

    $settings = getSiteSettings($pdo);
    $stmt = $pdo->prepare("INSERT INTO pages
        (title, slug, nav_group, excerpt, body_html, is_published, display_order, created_at, updated_at)
        VALUES (:title, 'home', 'home', '', :body, 1, 0, NOW(), NOW())");
    $stmt->execute([
        ':title' => trim((string)($settings['welcome_title'] ?? '')) ?: 'Welcome to ILDRA',
        ':body' => trim((string)($settings['welcome_body'] ?? '')),
    ]);
}

function fetchPageById(?PDO $pdo, int $id): ?array
{
    if (!$pdo || $id <= 0) {
        return null;
    }
    try {
        ensurePageArchiveColumn($pdo);
        $stmt = $pdo->prepare("SELECT * FROM pages WHERE id = :id AND is_archived = 0 LIMIT 1");
        $stmt->execute([':id' => $id]);
        return $stmt->fetch() ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

function ensurePageDestinationColumn(?PDO $pdo): void
{
    if (!$pdo || table_column_exists($pdo, 'pages', 'destination_page_id')) {
        return;
    }
    $pdo->exec("ALTER TABLE pages ADD COLUMN destination_page_id INT UNSIGNED NULL DEFAULT NULL AFTER nav_group");
    try {
        $pdo->exec("ALTER TABLE pages ADD INDEX idx_pages_destination_page_id (destination_page_id)");
    } catch (PDOException $e) {
        // The column is sufficient if an older database already has the index.
    }
}

function page_destination_slug(array $page): string
{
    $destinationSlug = trim((string)($page['destination_slug'] ?? ''));
    return $destinationSlug !== '' ? $destinationSlug : trim((string)($page['slug'] ?? ''));
}

function fetchPageBySlug(?PDO $pdo, string $slug, bool $publishedOnly = true): ?array
{
    if (!$pdo) {
        return null;
    }
    $slug = trim($slug);
    if ($slug === '') {
        return null;
    }

    try {
        ensurePageArchiveColumn($pdo);
        $sql = "SELECT * FROM pages WHERE slug = :slug AND is_archived = 0";
        $params = [':slug' => $slug];
        if ($publishedOnly) {
            $sql .= " AND is_published = 1";
        }
        $sql .= " LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch() ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

function savePage(?PDO $pdo, array $data, array &$alerts): bool
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }

    $pageId = isset($data['page_id']) ? (int)$data['page_id'] : 0;
    if ($pageId > 0 && !fetchPageById($pdo, $pageId)) {
        $alerts[] = ['type' => 'danger', 'message' => 'Page not found.'];
        return false;
    }
    $title = trim((string)($data['title'] ?? ''));
    $slug = strtolower(trim((string)($data['slug'] ?? '')));
    $navGroup = $data['nav_group'] ?? 'home';
    $destinationPageId = max(0, (int)($data['destination_page_id'] ?? 0));
    $excerpt = trim((string)($data['excerpt'] ?? ''));
    $body = sanitize_rich_html((string)($data['body_html'] ?? ''));
    $isPublished = isset($data['is_published']) ? 1 : 0;
    $showInFooter = isset($data['show_in_footer']) ? 1 : 0;
    $menuDividerBelow = isset($data['menu_divider_below']) ? 1 : 0;
    $displayOrder = (int)($data['display_order'] ?? 0);
    $buttonName = trim((string)($data['button_name'] ?? ''));
    $buttonTitle = trim((string)($data['button_title'] ?? ''));
    $buttonUrl = trim((string)($data['button_url'] ?? ''));
    $buttonAssetId = max(0, (int)($data['button_asset_id'] ?? 0));
    $buttonTarget = (string)($data['button_target'] ?? '_self');
    if (!in_array($buttonTarget, ['_self', '_blank'], true)) {
        $buttonTarget = '_self';
    }

    if ($title === '' || $slug === '') {
        $alerts[] = ['type' => 'danger', 'message' => 'Title and slug are required for pages.'];
        return false;
    }

    if (!isset(NAV_GROUPS[$navGroup])) {
        $navGroup = 'home';
    }
    if ($destinationPageId === $pageId && $pageId > 0) {
        $alerts[] = ['type' => 'danger', 'message' => 'A page cannot link to itself.'];
        return false;
    }
    if ($destinationPageId > 0) {
        $destinationPage = fetchPageById($pdo, $destinationPageId);
        if (!$destinationPage || empty($destinationPage['is_published']) || !empty($destinationPage['destination_page_id'])) {
            $alerts[] = ['type' => 'danger', 'message' => 'Choose a published content page as the destination.'];
            return false;
        }
    }
    if ($buttonUrl !== '' && $buttonAssetId > 0) {
        $alerts[] = ['type' => 'danger', 'message' => 'Choose either a library item or enter a destination URL, not both.'];
        return false;
    }
    $hasButtonDestination = $buttonUrl !== '' || $buttonAssetId > 0;
    if (($buttonName === '') !== !$hasButtonDestination) {
        $alerts[] = ['type' => 'danger', 'message' => 'The content button requires a label and either a library item or destination URL.'];
        return false;
    }
    if ($buttonAssetId > 0) {
        $asset = fetchAssetLibraryById($pdo, $buttonAssetId);
        if (!$asset || !empty($asset['archived'])) {
            $alerts[] = ['type' => 'danger', 'message' => 'The selected library item is no longer available.'];
            return false;
        }
    }
    if ($buttonUrl !== '' && preg_match('~^(?:javascript|data):~i', $buttonUrl)) {
        $alerts[] = ['type' => 'danger', 'message' => 'The content button destination is not allowed.'];
        return false;
    }

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS pages (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL,
                slug VARCHAR(180) NOT NULL UNIQUE,
                nav_group VARCHAR(80) NOT NULL DEFAULT 'home',
                excerpt TEXT,
                body_html MEDIUMTEXT,
                is_published TINYINT(1) NOT NULL DEFAULT 0,
                display_order INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )
        ");
        ensurePageButtonColumns($pdo);
        ensurePageDestinationColumn($pdo);
        ensurePageArchiveColumn($pdo);

        if ($pageId > 0) {
            $stmt = $pdo->prepare("
                UPDATE pages SET
                    title = :title,
                    slug = :slug,
                    nav_group = :nav_group,
                    destination_page_id = :destination_page_id,
                    excerpt = :excerpt,
                    body_html = :body_html,
                    button_name = :button_name,
                    button_title = :button_title,
                    button_url = :button_url,
                    button_asset_id = :button_asset_id,
                    button_target = :button_target,
                    is_published = :is_published,
                    show_in_footer = :show_in_footer,
                    menu_divider_below = :menu_divider_below,
                    display_order = :display_order,
                    updated_at = NOW()
                WHERE id = :id AND is_archived = 0
            ");
            $stmt->execute([
                ':title' => $title,
                ':slug' => $slug,
                ':nav_group' => $navGroup,
                ':destination_page_id' => $destinationPageId > 0 ? $destinationPageId : null,
                ':excerpt' => $excerpt,
                ':body_html' => $body,
                ':button_name' => $buttonName !== '' ? $buttonName : null,
                ':button_title' => $buttonTitle !== '' ? $buttonTitle : null,
                ':button_url' => $buttonUrl !== '' ? $buttonUrl : null,
                ':button_asset_id' => $buttonAssetId > 0 ? $buttonAssetId : null,
                ':button_target' => $buttonTarget,
                ':is_published' => $isPublished,
                ':show_in_footer' => $showInFooter,
                ':menu_divider_below' => $menuDividerBelow,
                ':display_order' => $displayOrder,
                ':id' => $pageId,
            ]);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO pages (title, slug, nav_group, destination_page_id, excerpt, body_html, button_name, button_title, button_url, button_asset_id, button_target, is_published, show_in_footer, menu_divider_below, display_order, created_at, updated_at)
                VALUES (:title, :slug, :nav_group, :destination_page_id, :excerpt, :body_html, :button_name, :button_title, :button_url, :button_asset_id, :button_target, :is_published, :show_in_footer, :menu_divider_below, :display_order, NOW(), NOW())
            ");
            $stmt->execute([
                ':title' => $title,
                ':slug' => $slug,
                ':nav_group' => $navGroup,
                ':destination_page_id' => $destinationPageId > 0 ? $destinationPageId : null,
                ':excerpt' => $excerpt,
                ':body_html' => $body,
                ':button_name' => $buttonName !== '' ? $buttonName : null,
                ':button_title' => $buttonTitle !== '' ? $buttonTitle : null,
                ':button_url' => $buttonUrl !== '' ? $buttonUrl : null,
                ':button_asset_id' => $buttonAssetId > 0 ? $buttonAssetId : null,
                ':button_target' => $buttonTarget,
                ':is_published' => $isPublished,
                ':show_in_footer' => $showInFooter,
                ':menu_divider_below' => $menuDividerBelow,
                ':display_order' => $displayOrder,
            ]);
        }
        return true;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save page. Slugs must be unique.'];
        return false;
    }
}

function deletePage(?PDO $pdo, int $id, array &$alerts): bool
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }

    try {
        ensurePageArchiveColumn($pdo);
        $page = fetchPageById($pdo, $id);
        if (!$page || (string)$page['slug'] === 'home') {
            $alerts[] = ['type' => 'danger', 'message' => $page ? 'The home page cannot be deleted.' : 'Page not found.'];
            return false;
        }
        // Preserve the page, its content and references for later recovery.
        $stmt = $pdo->prepare("UPDATE pages SET is_archived = 1, updated_at = NOW() WHERE id = :id AND is_archived = 0 AND slug <> 'home'");
        $stmt->execute([':id' => $id]);
        if ($stmt->rowCount() !== 1) {
            $alerts[] = ['type' => 'danger', 'message' => 'Page not found.'];
            return false;
        }
        return true;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not delete page.'];
        return false;
    }
}

function defaultEventTypes(): array
{
    return [
        ['id' => 1, 'name' => 'Ride', 'form_profile' => 'ride', 'quick_view_fields' => ['class_label', 'rider_name', 'horse_name']],
        ['id' => 2, 'name' => 'Awards', 'form_profile' => 'attendees', 'quick_view_fields' => ['class_label']],
        ['id' => 3, 'name' => 'Training', 'form_profile' => 'attendees', 'quick_view_fields' => ['class_label']],
    ];
}

function fetchEventTypes(?PDO $pdo): array
{
    if (!$pdo) {
        return defaultEventTypes();
    }

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS event_types (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(120) NOT NULL UNIQUE,
                quick_view_fields JSON NULL,
                default_pricing_scheme_id INT UNSIGNED NULL DEFAULT NULL,
                form_profile VARCHAR(32) NOT NULL DEFAULT 'ride',
                default_attendee_limit INT UNSIGNED NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )
        ");
        if (!table_column_exists($pdo, 'event_types', 'default_pricing_scheme_id')) {
            try {
                $pdo->exec("ALTER TABLE event_types ADD COLUMN default_pricing_scheme_id INT UNSIGNED NULL DEFAULT NULL");
            } catch (PDOException $e) {
                // ignore (column may already exist)
            }
        }
        if (!table_column_exists($pdo, 'event_types', 'form_profile')) $pdo->exec("ALTER TABLE event_types ADD COLUMN form_profile VARCHAR(32) NOT NULL DEFAULT 'ride'");
        if (!table_column_exists($pdo, 'event_types', 'default_attendee_limit')) $pdo->exec("ALTER TABLE event_types ADD COLUMN default_attendee_limit INT UNSIGNED NOT NULL DEFAULT 0");
        if (!table_index_on_column_exists($pdo, 'event_types', 'default_pricing_scheme_id')) {
            try {
                if (table_index_count($pdo, 'event_types') < 64) {
                    $pdo->exec("ALTER TABLE event_types ADD INDEX idx_event_types_default_scheme (default_pricing_scheme_id)");
                }
            } catch (PDOException $e) {
                // ignore
            }
        }

        foreach (defaultEventTypes() as $type) {
            $stmt = $pdo->prepare("
                INSERT IGNORE INTO event_types (id, name, quick_view_fields, form_profile, created_at, updated_at)
                VALUES (:id, :name, :qv, :profile, NOW(), NOW())
            ");
            $stmt->execute([
                ':id' => $type['id'],
                ':name' => $type['name'],
                ':qv' => json_encode($type['quick_view_fields'], JSON_UNESCAPED_UNICODE),
                ':profile' => $type['form_profile'],
            ]);
        }

        $stmt = $pdo->query("SELECT * FROM event_types ORDER BY name ASC");
        return $stmt->fetchAll() ?: defaultEventTypes();
    } catch (PDOException $e) {
        return defaultEventTypes();
    }
}

function saveEventType(?PDO $pdo, array $data, array &$alerts): int|false
{
    if (!$pdo) { $alerts[] = ['type'=>'danger','message'=>'Database unavailable.']; return false; }
    fetchEventTypes($pdo);
    $id=(int)($data['id']??0); $name=trim((string)($data['name']??''));
    $profile=in_array($data['form_profile']??'', ['ride','attendees'], true) ? $data['form_profile'] : 'ride';
    if ($name==='') { $alerts[]=['type'=>'danger','message'=>'Event Type name is required.']; return false; }
    try { if($id){$s=$pdo->prepare('UPDATE event_types SET name=:name, form_profile=:profile, updated_at=NOW() WHERE id=:id');$s->execute([':name'=>$name,':profile'=>$profile,':id'=>$id]);return $id;}
        $s=$pdo->prepare('INSERT INTO event_types (name,form_profile,quick_view_fields,created_at,updated_at) VALUES (:name,:profile,:qv,NOW(),NOW())');$s->execute([':name'=>$name,':profile'=>$profile,':qv'=>'[]']);return (int)$pdo->lastInsertId();
    } catch(PDOException $e){$alerts[]=['type'=>'danger','message'=>'Could not save Event Type. Names must be unique.'];return false;}
}

/**
 * Pricing schemes (admin-managed defaults for per-event pricing rows)
 *
 * Option A: classes live inside pricing schemes (not globally).
 * Events receive a copy into `event_pricing_rows` so editing an event does not change the scheme.
 */
function ensurePricingSchemeTables(?PDO $pdo): void
{
    if (!$pdo) {
        return;
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS pricing_schemes (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(190) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )
        ");
    } catch (PDOException $e) {
        // MySQL doesn't support CREATE INDEX IF NOT EXISTS in some versions; ignore.
    }
    if (!table_index_exists($pdo, 'pricing_schemes', 'idx_pricing_schemes_name')) {
        try {
            if (table_index_count($pdo, 'pricing_schemes') < 64) {
                $pdo->exec("CREATE INDEX idx_pricing_schemes_name ON pricing_schemes (name)");
            }
        } catch (PDOException $e) {
            // ignore (index may already exist)
        }
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS pricing_scheme_event_types (
                scheme_id INT UNSIGNED NOT NULL,
                event_type_id INT UNSIGNED NOT NULL,
                PRIMARY KEY (scheme_id, event_type_id),
                INDEX (event_type_id)
            )
        ");
    } catch (PDOException $e) {
        // ignore
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS pricing_scheme_rows (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                scheme_id INT UNSIGNED NOT NULL,
                sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                class_name VARCHAR(190) NOT NULL,
                class_code VARCHAR(32) NULL DEFAULT NULL,
                class_group VARCHAR(32) NULL DEFAULT NULL,
                price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                foreign_recognition_price DECIMAL(10,2) NULL DEFAULT NULL,
                is_member_price TINYINT(1) NOT NULL DEFAULT 0,
                is_junior_ride TINYINT(1) NOT NULL DEFAULT 0,
                rider_eligibility VARCHAR(20) NOT NULL DEFAULT 'all',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX (scheme_id),
                INDEX (sort_order)
            )
        ");
    } catch (PDOException $e) {
        // ignore
    }
    if (!table_column_exists($pdo, 'pricing_scheme_rows', 'is_junior_ride')) {
        try {
            $pdo->exec("ALTER TABLE pricing_scheme_rows ADD COLUMN is_junior_ride TINYINT(1) NOT NULL DEFAULT 0 AFTER is_member_price");
        } catch (PDOException $e) {
            // ignore
        }
    }
    if (!table_column_exists($pdo, 'pricing_scheme_rows', 'rider_eligibility')) {
        try {
            $pdo->exec("ALTER TABLE pricing_scheme_rows ADD COLUMN rider_eligibility VARCHAR(20) NULL AFTER is_junior_ride");
            $pdo->exec("UPDATE pricing_scheme_rows SET rider_eligibility = CASE WHEN is_junior_ride = 1 THEN 'junior' ELSE 'senior' END WHERE rider_eligibility IS NULL");
            $pdo->exec("ALTER TABLE pricing_scheme_rows MODIFY rider_eligibility VARCHAR(20) NOT NULL DEFAULT 'all'");
        } catch (PDOException $e) { /* best effort */ }
    }
    if (!table_column_exists($pdo, 'pricing_scheme_rows', 'class_group')) {
        try {
            $pdo->exec("ALTER TABLE pricing_scheme_rows ADD COLUMN class_group VARCHAR(32) NULL DEFAULT NULL AFTER class_code");
        } catch (PDOException $e) {
            // ignore
        }
    }
    if (!table_column_exists($pdo, 'pricing_scheme_rows', 'foreign_recognition_price')) {
        try {
            $pdo->exec("ALTER TABLE pricing_scheme_rows ADD COLUMN foreign_recognition_price DECIMAL(10,2) NULL DEFAULT NULL AFTER price");
        } catch (PDOException $e) {
            // ignore
        }
    }
}

function ensureEventPricingTables(?PDO $pdo): void
{
    if (!$pdo) {
        return;
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS event_pricing_rows (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                event_id INT UNSIGNED NOT NULL,
                sort_order INT UNSIGNED NOT NULL DEFAULT 0,
                class_name VARCHAR(190) NOT NULL,
                class_code VARCHAR(32) NULL DEFAULT NULL,
                class_group VARCHAR(32) NULL DEFAULT NULL,
                price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                foreign_recognition_price DECIMAL(10,2) NULL DEFAULT NULL,
                is_member_price TINYINT(1) NOT NULL DEFAULT 0,
                is_junior_ride TINYINT(1) NOT NULL DEFAULT 0,
                rider_eligibility VARCHAR(20) NOT NULL DEFAULT 'all',
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX (event_id),
                INDEX (sort_order)
            )
        ");
    } catch (PDOException $e) {
        // ignore
    }
    if (!table_column_exists($pdo, 'event_pricing_rows', 'is_junior_ride')) {
        try {
            $pdo->exec("ALTER TABLE event_pricing_rows ADD COLUMN is_junior_ride TINYINT(1) NOT NULL DEFAULT 0 AFTER is_member_price");
        } catch (PDOException $e) {
            // ignore
        }
    }
    if (!table_column_exists($pdo, 'event_pricing_rows', 'rider_eligibility')) {
        try {
            $pdo->exec("ALTER TABLE event_pricing_rows ADD COLUMN rider_eligibility VARCHAR(20) NULL AFTER is_junior_ride");
            $pdo->exec("UPDATE event_pricing_rows SET rider_eligibility = CASE WHEN is_junior_ride = 1 THEN 'junior' ELSE 'senior' END WHERE rider_eligibility IS NULL");
            $pdo->exec("ALTER TABLE event_pricing_rows MODIFY rider_eligibility VARCHAR(20) NOT NULL DEFAULT 'all'");
        } catch (PDOException $e) { /* best effort */ }
    }
    if (!table_column_exists($pdo, 'event_pricing_rows', 'class_group')) {
        try {
            $pdo->exec("ALTER TABLE event_pricing_rows ADD COLUMN class_group VARCHAR(32) NULL DEFAULT NULL AFTER class_code");
        } catch (PDOException $e) {
            // ignore
        }
    }
    if (!table_column_exists($pdo, 'event_pricing_rows', 'foreign_recognition_price')) {
        try {
            $pdo->exec("ALTER TABLE event_pricing_rows ADD COLUMN foreign_recognition_price DECIMAL(10,2) NULL DEFAULT NULL AFTER price");
        } catch (PDOException $e) {
            // ignore
        }
    }
}

function pricing_class_group(array $row): string
{
    $group = strtoupper(trim((string)($row['class_group'] ?? '')));
    if ($group !== '') return $group;
    $source = strtoupper(trim((string)($row['class_code'] ?? '') . ' ' . (string)($row['class_name'] ?? '')));
    foreach (['VPR', 'CTR', 'ER', 'PR'] as $knownGroup) {
        if (preg_match('/^' . preg_quote($knownGroup, '/') . '\\b/', $source)) return $knownGroup;
    }
    return 'OTHER';
}

/**
 * Seed a minimal set of pricing schemes if none exist yet and ensure each event type
 * has exactly one default scheme assigned (stored on event_types.default_pricing_scheme_id).
 *
 * This is intentionally conservative:
 * - Only seeds when there are zero schemes.
 * - Only sets defaults where none are set yet.
 */
function ensureDefaultPricingSchemes(?PDO $pdo): void
{
    if (!$pdo) {
        return;
    }
    ensurePricingSchemeTables($pdo);

    try {
        $count = (int)($pdo->query("SELECT COUNT(*) FROM pricing_schemes")->fetchColumn() ?: 0);
    } catch (PDOException $e) {
        return;
    }

    if ($count === 0) {
        try {
            $pdo->beginTransaction();

            $insertScheme = $pdo->prepare("INSERT INTO pricing_schemes (name, created_at, updated_at) VALUES (:name, NOW(), NOW())");
            $insertMap = $pdo->prepare("INSERT IGNORE INTO pricing_scheme_event_types (scheme_id, event_type_id) VALUES (:sid, :tid)");
            $insertRow = $pdo->prepare("
                INSERT INTO pricing_scheme_rows (scheme_id, sort_order, class_name, class_code, price, is_member_price, created_at, updated_at)
                VALUES (:sid, :sort_order, :class_name, :class_code, :price, :is_member_price, NOW(), NOW())
            ");

            // Ride defaults (mirrors the historical hard-coded PR/CTR/ER)
            $insertScheme->execute([':name' => 'Default Ride Pricing']);
            $rideSchemeId = (int)$pdo->lastInsertId();
            $insertMap->execute([':sid' => $rideSchemeId, ':tid' => 1]);
            $rideRows = [
                ['sort' => 10, 'name' => 'Pleasure Ride', 'code' => 'PR', 'price' => 12.00, 'member' => 0],
                ['sort' => 11, 'name' => 'Pleasure Ride', 'code' => 'PR', 'price' => 12.00, 'member' => 1],
                ['sort' => 20, 'name' => 'CTR', 'code' => 'CTR', 'price' => 15.00, 'member' => 0],
                ['sort' => 21, 'name' => 'CTR', 'code' => 'CTR', 'price' => 15.00, 'member' => 1],
                ['sort' => 30, 'name' => 'ER', 'code' => 'ER', 'price' => 25.00, 'member' => 0],
                ['sort' => 31, 'name' => 'ER', 'code' => 'ER', 'price' => 25.00, 'member' => 1],
            ];
            foreach ($rideRows as $r) {
                $insertRow->execute([
                    ':sid' => $rideSchemeId,
                    ':sort_order' => (int)$r['sort'],
                    ':class_name' => (string)$r['name'],
                    ':class_code' => (string)$r['code'],
                    ':price' => (float)$r['price'],
                    ':is_member_price' => (int)$r['member'],
                ]);
            }

            // Awards defaults
            $insertScheme->execute([':name' => 'Default Awards Pricing']);
            $awardsSchemeId = (int)$pdo->lastInsertId();
            $insertMap->execute([':sid' => $awardsSchemeId, ':tid' => 2]);
            $insertRow->execute([
                ':sid' => $awardsSchemeId,
                ':sort_order' => 10,
                ':class_name' => 'Awards',
                ':class_code' => 'Awards',
                ':price' => 0.00,
                ':is_member_price' => 0,
            ]);

            // Training defaults (single generic class)
            $insertScheme->execute([':name' => 'Default Training Pricing']);
            $trainingSchemeId = (int)$pdo->lastInsertId();
            $insertMap->execute([':sid' => $trainingSchemeId, ':tid' => 3]);
            $insertRow->execute([
                ':sid' => $trainingSchemeId,
                ':sort_order' => 10,
                ':class_name' => 'Training',
                ':class_code' => 'Training',
                ':price' => 0.00,
                ':is_member_price' => 0,
            ]);

            // Set defaults (only when missing).
            $setDefault = $pdo->prepare("UPDATE event_types SET default_pricing_scheme_id = :sid WHERE id = :tid AND (default_pricing_scheme_id IS NULL OR default_pricing_scheme_id = 0)");
            $setDefault->execute([':sid' => $rideSchemeId, ':tid' => 1]);
            $setDefault->execute([':sid' => $awardsSchemeId, ':tid' => 2]);
            $setDefault->execute([':sid' => $trainingSchemeId, ':tid' => 3]);

            $pdo->commit();
        } catch (PDOException $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        }
    }

    // Ensure each type has *some* default if still unset (fallback to first applicable scheme).
    try {
        $types = $pdo->query("SELECT id, default_pricing_scheme_id FROM event_types")->fetchAll() ?: [];
        foreach ($types as $t) {
            $tid = (int)($t['id'] ?? 0);
            $defaultId = (int)($t['default_pricing_scheme_id'] ?? 0);
            if ($tid <= 0 || $defaultId > 0) {
                continue;
            }
            $stmt = $pdo->prepare("
                SELECT scheme_id
                FROM pricing_scheme_event_types
                WHERE event_type_id = :tid
                ORDER BY scheme_id ASC
                LIMIT 1
            ");
            $stmt->execute([':tid' => $tid]);
            $sid = (int)($stmt->fetchColumn() ?: 0);
            if ($sid > 0) {
                $upd = $pdo->prepare("UPDATE event_types SET default_pricing_scheme_id = :sid WHERE id = :tid");
                $upd->execute([':sid' => $sid, ':tid' => $tid]);
            }
        }
    } catch (PDOException $e) {
        // ignore
    }
}

function fetchDefaultPricingSchemeIdForEventType(?PDO $pdo, int $eventTypeId): int
{
    if (!$pdo || $eventTypeId <= 0) {
        return 0;
    }
    ensurePricingSchemeTables($pdo);
    try {
        $stmt = $pdo->prepare("SELECT default_pricing_scheme_id FROM event_types WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $eventTypeId]);
        return (int)($stmt->fetchColumn() ?: 0);
    } catch (PDOException $e) {
        return 0;
    }
}

function fetchPricingSchemes(?PDO $pdo): array
{
    if (!$pdo) {
        return [];
    }
    ensurePricingSchemeTables($pdo);
    try {
        $schemes = $pdo->query("SELECT * FROM pricing_schemes ORDER BY name ASC")->fetchAll() ?: [];
        if (!$schemes) {
            return [];
        }

        $map = [];
        $stmt = $pdo->query("
            SELECT ps.scheme_id, et.id AS event_type_id, et.name AS event_type_name, et.default_pricing_scheme_id
            FROM pricing_scheme_event_types ps
            JOIN event_types et ON et.id = ps.event_type_id
            ORDER BY et.name ASC
        ");
        foreach ($stmt->fetchAll() as $row) {
            $sid = (int)($row['scheme_id'] ?? 0);
            if ($sid <= 0) {
                continue;
            }
            $map[$sid][] = [
                'id' => (int)($row['event_type_id'] ?? 0),
                'name' => (string)($row['event_type_name'] ?? ''),
                'is_default' => (int)($row['default_pricing_scheme_id'] ?? 0) === $sid,
            ];
        }

        foreach ($schemes as &$scheme) {
            $sid = (int)($scheme['id'] ?? 0);
            $scheme['event_types'] = $map[$sid] ?? [];
        }
        unset($scheme);

        return $schemes;
    } catch (PDOException $e) {
        return [];
    }
}

function fetchPricingSchemeById(?PDO $pdo, int $schemeId): ?array
{
    if (!$pdo || $schemeId <= 0) {
        return null;
    }
    ensurePricingSchemeTables($pdo);
    try {
        $stmt = $pdo->prepare("SELECT * FROM pricing_schemes WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $schemeId]);
        $scheme = $stmt->fetch();
        return $scheme ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

function fetchPricingSchemeEventTypeIds(?PDO $pdo, int $schemeId): array
{
    if (!$pdo || $schemeId <= 0) {
        return [];
    }
    ensurePricingSchemeTables($pdo);
    try {
        $stmt = $pdo->prepare("SELECT event_type_id FROM pricing_scheme_event_types WHERE scheme_id = :sid ORDER BY event_type_id ASC");
        $stmt->execute([':sid' => $schemeId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    } catch (PDOException $e) {
        return [];
    }
}

function fetchPricingSchemeRows(?PDO $pdo, int $schemeId): array
{
    if (!$pdo || $schemeId <= 0) {
        return [];
    }
    ensurePricingSchemeTables($pdo);
    if (isMasterRideScheme($pdo, $schemeId)) return fetchMasterSchemeRows($pdo, $schemeId);
    try {
        $stmt = $pdo->prepare("SELECT * FROM pricing_scheme_rows WHERE scheme_id = :sid ORDER BY sort_order ASC, id ASC");
        $stmt->execute([':sid' => $schemeId]);
        return $stmt->fetchAll() ?: [];
    } catch (PDOException $e) {
        return [];
    }
}

/**
 * Save a pricing scheme and its rows/event-type assignments.
 *
 * Notes:
 * - One default scheme per event type is stored on event_types.default_pricing_scheme_id.
 * - Rows are replaced (delete missing ids) to keep the UI simple.
 */
function savePricingScheme(?PDO $pdo, array $data, array &$alerts, ?int $schemeId = null): ?int
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return null;
    }
    ensurePricingSchemeTables($pdo);
    $schemeId = $schemeId && $schemeId > 0 ? $schemeId : null;

    if (ridePricingReady($pdo)) {
        $postedTypes = array_map('intval', (array)($data['event_type_ids'] ?? []));
        if (($schemeId && isMasterRideScheme($pdo, $schemeId)) || array_intersect($postedTypes, rideTypeIds($pdo))) {
            return saveMasterRideScheme($pdo, $data, $alerts, $schemeId);
        }
    }

    $name = trim((string)($data['name'] ?? ''));
    if ($name === '') {
        $alerts[] = ['type' => 'danger', 'message' => 'Scheme name is required.'];
        return null;
    }

    $eventTypeIds = $data['event_type_ids'] ?? [];
    if (!is_array($eventTypeIds)) {
        $eventTypeIds = [];
    }
    $eventTypeIds = array_values(array_unique(array_filter(array_map('intval', $eventTypeIds), fn($v) => $v > 0)));
    if (!$eventTypeIds) {
        $alerts[] = ['type' => 'danger', 'message' => 'Select one or more event types for this scheme.'];
        return null;
    }

    $defaultForTypeIds = $data['default_for_type_ids'] ?? [];
    if (!is_array($defaultForTypeIds)) {
        $defaultForTypeIds = [];
    }
    $defaultForTypeIds = array_values(array_unique(array_filter(array_map('intval', $defaultForTypeIds), fn($v) => $v > 0)));

    $rowIds = $data['row_id'] ?? [];
    $rowSort = $data['row_sort'] ?? [];
    $rowNames = $data['row_class_name'] ?? [];
    $rowCodes = $data['row_class_code'] ?? [];
    $rowGroups = $data['row_class_group'] ?? [];
    $rowPrices = $data['row_price'] ?? [];
    $rowForeignPrices = $data['row_foreign_recognition_price'] ?? [];
    $rowMember = $data['row_is_member_price'] ?? [];
    $rowJunior = $data['row_is_junior_ride'] ?? [];
    $rowEligibility = $data['row_rider_eligibility'] ?? [];

    $rows = [];
    if (!is_array($rowIds)) $rowIds = [];
    if (!is_array($rowSort)) $rowSort = [];
    if (!is_array($rowNames)) $rowNames = [];
    if (!is_array($rowCodes)) $rowCodes = [];
    if (!is_array($rowGroups)) $rowGroups = [];
    if (!is_array($rowPrices)) $rowPrices = [];
    if (!is_array($rowForeignPrices)) $rowForeignPrices = [];
    if (!is_array($rowMember)) $rowMember = [];
    if (!is_array($rowJunior)) $rowJunior = [];

    $keys = array_keys($rowNames);
    sort($keys);
    foreach ($keys as $i) {
        $className = trim((string)($rowNames[$i] ?? ''));
        if ($className === '') {
            continue;
        }
        $classCode = trim((string)($rowCodes[$i] ?? ''));
        if ($classCode === '') {
            $classCode = null;
        } elseif (mb_strlen($classCode) > 32) {
            $classCode = mb_substr($classCode, 0, 32);
        }
        $price = price_to_number((string)($rowPrices[$i] ?? '0'));
        $foreignPriceRaw = trim((string)($rowForeignPrices[$i] ?? ''));
        $foreignRecognitionPrice = $foreignPriceRaw === '' ? null : price_to_number($foreignPriceRaw);
        $classGroup = strtoupper(trim((string)($rowGroups[$i] ?? '')));
        if (mb_strlen($classGroup) > 32) $classGroup = mb_substr($classGroup, 0, 32);
        $sortOrder = (int)($rowSort[$i] ?? (($i + 1) * 10));
        $isMemberPrice = !empty($rowMember[$i]) ? 1 : 0;
        $isJuniorRide = !empty($rowJunior[$i]) ? 1 : 0;
        $riderEligibility = (string)($rowEligibility[$i] ?? ($isJuniorRide ? 'junior' : 'senior'));
        if (!in_array($riderEligibility, ['all', 'junior', 'senior'], true)) $riderEligibility = 'senior';
        $id = (int)($rowIds[$i] ?? 0);
        $rows[] = [
            'id' => $id > 0 ? $id : null,
            'sort_order' => $sortOrder,
            'class_name' => $className,
            'class_code' => $classCode,
            'class_group' => $classGroup !== '' ? $classGroup : null,
            'price' => $price,
            'foreign_recognition_price' => $isMemberPrice ? $foreignRecognitionPrice : null,
            'is_member_price' => $isMemberPrice,
            'is_junior_ride' => $isJuniorRide,
            'rider_eligibility' => $riderEligibility,
        ];
    }
    if (!$rows) {
        $alerts[] = ['type' => 'danger', 'message' => 'Add at least one pricing row.'];
        return null;
    }

    try {
        $pdo->beginTransaction();

        if ($schemeId) {
            $stmt = $pdo->prepare("UPDATE pricing_schemes SET name = :name, updated_at = NOW() WHERE id = :id");
            $stmt->execute([':name' => $name, ':id' => $schemeId]);
        } else {
            $stmt = $pdo->prepare("INSERT INTO pricing_schemes (name, created_at, updated_at) VALUES (:name, NOW(), NOW())");
            $stmt->execute([':name' => $name]);
            $schemeId = (int)$pdo->lastInsertId();
        }

        // Event types mapping
        $pdo->prepare("DELETE FROM pricing_scheme_event_types WHERE scheme_id = :sid")->execute([':sid' => $schemeId]);
        $ins = $pdo->prepare("INSERT INTO pricing_scheme_event_types (scheme_id, event_type_id) VALUES (:sid, :tid)");
        foreach ($eventTypeIds as $tid) {
            $ins->execute([':sid' => $schemeId, ':tid' => $tid]);
        }

        // Defaults per event type (enforced by single column)
        if ($defaultForTypeIds) {
            $upd = $pdo->prepare("UPDATE event_types SET default_pricing_scheme_id = :sid WHERE id = :tid");
            foreach ($defaultForTypeIds as $tid) {
                $upd->execute([':sid' => $schemeId, ':tid' => $tid]);
            }
        }

        // Rows: upsert current, delete removed
        $existingIds = [];
        $stmt = $pdo->prepare("SELECT id FROM pricing_scheme_rows WHERE scheme_id = :sid");
        $stmt->execute([':sid' => $schemeId]);
        $existingIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        $keepIds = [];

        $updateRow = $pdo->prepare("
            UPDATE pricing_scheme_rows
            SET sort_order = :sort_order,
                class_name = :class_name,
                class_code = :class_code,
                class_group = :class_group,
                price = :price,
                foreign_recognition_price = :foreign_recognition_price,
                is_member_price = :is_member_price,
                is_junior_ride = :is_junior_ride,
                rider_eligibility = :rider_eligibility,
                updated_at = NOW()
            WHERE id = :id AND scheme_id = :sid
        ");
        $insertRow = $pdo->prepare("
            INSERT INTO pricing_scheme_rows (scheme_id, sort_order, class_name, class_code, class_group, price, foreign_recognition_price, is_member_price, is_junior_ride, rider_eligibility, created_at, updated_at)
            VALUES (:sid, :sort_order, :class_name, :class_code, :class_group, :price, :foreign_recognition_price, :is_member_price, :is_junior_ride, :rider_eligibility, NOW(), NOW())
        ");
        foreach ($rows as $row) {
            if ($row['id']) {
                $updateRow->execute([
                    ':sort_order' => $row['sort_order'],
                    ':class_name' => $row['class_name'],
                    ':class_code' => $row['class_code'],
                    ':class_group' => $row['class_group'],
                    ':price' => $row['price'],
                    ':foreign_recognition_price' => $row['foreign_recognition_price'],
                    ':is_member_price' => $row['is_member_price'],
                    ':is_junior_ride' => $row['is_junior_ride'],
                    ':rider_eligibility' => $row['rider_eligibility'],
                    ':id' => $row['id'],
                    ':sid' => $schemeId,
                ]);
                $keepIds[] = (int)$row['id'];
            } else {
                $insertRow->execute([
                    ':sid' => $schemeId,
                    ':sort_order' => $row['sort_order'],
                    ':class_name' => $row['class_name'],
                    ':class_code' => $row['class_code'],
                    ':class_group' => $row['class_group'],
                    ':price' => $row['price'],
                    ':foreign_recognition_price' => $row['foreign_recognition_price'],
                    ':is_member_price' => $row['is_member_price'],
                    ':is_junior_ride' => $row['is_junior_ride'],
                    ':rider_eligibility' => $row['rider_eligibility'],
                ]);
                $keepIds[] = (int)$pdo->lastInsertId();
            }
        }

        $toDelete = array_diff($existingIds, $keepIds);
        if ($toDelete) {
            $in = implode(',', array_fill(0, count($toDelete), '?'));
            $del = $pdo->prepare("DELETE FROM pricing_scheme_rows WHERE scheme_id = ? AND id IN ($in)");
            $del->execute(array_merge([$schemeId], array_values($toDelete)));
        }

        $pdo->commit();
        return $schemeId;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save pricing scheme.'];
        return null;
    }
}

function copyPricingScheme(?PDO $pdo, int $sourceId, array &$alerts): ?int
{
    if (!$pdo || $sourceId <= 0) {
        $alerts[] = ['type'=>'danger', 'message'=>'Select an existing pricing scheme to copy.'];
        return null;
    }
    ensurePricingSchemeTables($pdo);
    try {
        $pdo->beginTransaction();
        $source = $pdo->prepare('SELECT name FROM pricing_schemes WHERE id=:id');
        $source->execute([':id'=>$sourceId]);
        $name = $source->fetchColumn();
        if ($name === false) {
            $pdo->rollBack();
            $alerts[] = ['type'=>'danger', 'message'=>'The pricing scheme to copy was not found.'];
            return null;
        }
        $insert = $pdo->prepare('INSERT INTO pricing_schemes(name,created_at,updated_at) VALUES(:name,NOW(),NOW())');
        $insert->execute([':name'=>mb_substr((string)$name, 0, 183).' (Copy)']);
        $newId = (int)$pdo->lastInsertId();
        $rows = $pdo->prepare('INSERT INTO pricing_scheme_rows
            (scheme_id,sort_order,class_name,class_code,class_group,price,foreign_recognition_price,is_member_price,is_junior_ride,rider_eligibility,created_at,updated_at)
            SELECT :new_id,sort_order,class_name,class_code,class_group,price,foreign_recognition_price,is_member_price,is_junior_ride,rider_eligibility,NOW(),NOW()
            FROM pricing_scheme_rows WHERE scheme_id=:source_id ORDER BY sort_order,id');
        $rows->execute([':new_id'=>$newId, ':source_id'=>$sourceId]);
        $types = $pdo->prepare('INSERT INTO pricing_scheme_event_types(scheme_id,event_type_id)
            SELECT :new_id,event_type_id FROM pricing_scheme_event_types WHERE scheme_id=:source_id');
        $types->execute([':new_id'=>$newId, ':source_id'=>$sourceId]);
        if (ridePricingReady($pdo)) {
            $copy = $pdo->prepare('INSERT INTO ride_scheme_classes(scheme_id,class_id,sort_order) SELECT :new_id,class_id,sort_order FROM ride_scheme_classes WHERE scheme_id=:source_id');
            $copy->execute([':new_id'=>$newId, ':source_id'=>$sourceId]);
        }
        // Existing event-type defaults and event prices must remain unchanged.
        $pdo->commit();
        return $newId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $alerts[] = ['type'=>'danger', 'message'=>'Could not copy pricing scheme.'];
        return null;
    }
}

function deletePricingScheme(?PDO $pdo, int $schemeId, array &$alerts): bool
{
    if (!$pdo || $schemeId <= 0) {
        return false;
    }
    ensurePricingSchemeTables($pdo);
    try {
        $pdo->beginTransaction();
        if (ridePricingReady($pdo)) $pdo->prepare('DELETE FROM ride_scheme_classes WHERE scheme_id=:id')->execute([':id'=>$schemeId]);
        $pdo->prepare("DELETE FROM pricing_scheme_rows WHERE scheme_id = :sid")->execute([':sid' => $schemeId]);
        $pdo->prepare("DELETE FROM pricing_scheme_event_types WHERE scheme_id = :sid")->execute([':sid' => $schemeId]);
        $pdo->prepare("UPDATE event_types SET default_pricing_scheme_id = NULL WHERE default_pricing_scheme_id = :sid")->execute([':sid' => $schemeId]);
        $pdo->prepare("DELETE FROM pricing_schemes WHERE id = :sid")->execute([':sid' => $schemeId]);
        $pdo->commit();
        return true;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $alerts[] = ['type' => 'danger', 'message' => 'Could not delete pricing scheme.'];
        return false;
    }
}

function fetchEventPricingRows(?PDO $pdo, int $eventId): array
{
    if (!$pdo || $eventId <= 0) {
        return [];
    }
    ensureEventPricingTables($pdo);
    try {
        $stmt = $pdo->prepare("SELECT * FROM event_pricing_rows WHERE event_id = :eid ORDER BY sort_order ASC, id ASC");
        $stmt->execute([':eid' => $eventId]);
        return $stmt->fetchAll() ?: [];
    } catch (PDOException $e) {
        return [];
    }
}

/** Update the future catalogue in place; omitted rows are withdrawn, never deleted. */
function replaceEventPricingRows(?PDO $pdo, int $eventId, array $rows, bool $initialPricing = false): bool
{
    if (!$pdo || $eventId<=0 || ($initialPricing&&!$rows)) return false;
    ensureEventPricingTables($pdo);
    try {
        $pdo->beginTransaction();
        $lock=$pdo->prepare('SELECT id,classes_offered FROM events WHERE id=? FOR UPDATE');$lock->execute([$eventId]);$eventSnapshot=$lock->fetch(PDO::FETCH_ASSOC);
        if(!$eventSnapshot){$pdo->rollBack();return false;}
        $stmt=$pdo->prepare('SELECT * FROM event_pricing_rows WHERE event_id=? ORDER BY sort_order,id');$stmt->execute([$eventId]);$existing=$stmt->fetchAll(PDO::FETCH_ASSOC);
        if($initialPricing&&($existing||eventPricingHasEntries($pdo,$eventId))){$pdo->rollBack();return false;}
        $byId=[];foreach($existing as $saved)$byId[(int)$saved['id']]=$saved;
        $kept=[];
        foreach($rows as $row){
            $id=(int)($row['id']??0);
            if($id>0&&!isset($byId[$id]))throw new RuntimeException('Pricing row belongs to another event.');
            if(!$id){
                // Template rows have no event IDs: reuse a uniquely matching ticket/class.
                $key=mb_strtolower(trim((string)($row['class_code']??'')))?:mb_strtolower(trim((string)($row['class_name']??'')));
                $matches=array_filter($existing,static function($old)use($key,$row,$kept){
                    if(isset($kept[(int)$old['id']]))return false;
                    $oldKey=mb_strtolower(trim((string)($old['class_code']??'')))?:mb_strtolower(trim((string)($old['class_name']??'')));
                    return $oldKey===$key&&!empty($old['is_member_price'])===!empty($row['is_member_price']);
                });
                if(count($matches)>1)$matches=array_filter($matches,static fn($old)=>!empty($old['is_junior_ride'])===!empty($row['is_junior_ride'])&&($old['rider_eligibility']??'senior')===($row['rider_eligibility']??'senior')&&($old['class_group']??'')===($row['class_group']??''));
                if(count($matches)>1)throw new RuntimeException('Ambiguous template class; edit its existing row instead.');
                if($matches)$id=(int)reset($matches)['id'];
            }
            if($id&&isset($kept[$id]))throw new RuntimeException('Duplicate pricing row.');
            $name=trim((string)($row['class_name']??''));$price=(float)($row['price']??0);
            $foreign=($row['foreign_recognition_price']??'')===''?null:(float)$row['foreign_recognition_price'];
            if($name===''||mb_strlen($name)>190||!is_finite($price)||$price<0||$price>99999999.99||($foreign!==null&&(!is_finite($foreign)||$foreign<0||$foreign>99999999.99)))throw new RuntimeException('Invalid pricing row.');
            $params=['event_id'=>$eventId,'sort_order'=>max(0,(int)($row['sort_order']??0)),'class_name'=>$name,
                'class_code'=>trim((string)($row['class_code']??''))?:null,'class_group'=>strtoupper(trim((string)($row['class_group']??'')))?:null,
                'price'=>number_format($price,2,'.',''),'foreign_recognition_price'=>$foreign===null?null:number_format($foreign,2,'.',''),
                'is_member_price'=>!empty($row['is_member_price'])?1:0,'is_junior_ride'=>!empty($row['is_junior_ride'])?1:0,
                'rider_eligibility'=>in_array($row['rider_eligibility']??'',['all','junior','senior'],true)?$row['rider_eligibility']:(!empty($row['is_junior_ride'])?'junior':'senior'),'enabled'=>!empty($row['enabled'])?1:0];
            if($id){
                if(eventPricingComparableRows([$byId[$id]])!==eventPricingComparableRows([$params])){
                    $assignments=implode(',',array_map(static fn($field)=>"`$field`=:$field",array_keys($params)));
                    $pdo->prepare('UPDATE event_pricing_rows SET '.$assignments.',updated_at=NOW() WHERE id=:id AND event_id=:owner_event')->execute($params+['id'=>$id,'owner_event'=>$eventId]);
                }
            }else{
                $columns=implode(',',array_keys($params));$values=implode(',',array_map(static fn($field)=>':'.$field,array_keys($params)));
                $pdo->prepare('INSERT INTO event_pricing_rows('.$columns.',created_at,updated_at) VALUES('.$values.',NOW(),NOW())')->execute($params);$id=(int)$pdo->lastInsertId();
            }
            $kept[$id]=true;
        }
        foreach($existing as $old)if(!isset($kept[(int)$old['id']])&&!empty($old['enabled']))$pdo->prepare('UPDATE event_pricing_rows SET enabled=0,updated_at=NOW() WHERE id=? AND event_id=?')->execute([$old['id'],$eventId]);
        // Keep the legacy fallback in the same transaction, so withdrawal cannot leave stale sales options.
        $stmt=$pdo->prepare('SELECT * FROM event_pricing_rows WHERE event_id=? AND enabled=1 ORDER BY sort_order,id');$stmt->execute([$eventId]);$classes=[];
        foreach($stmt->fetchAll(PDO::FETCH_ASSOC) as $current)if(empty($current['is_member_price']))$classes[]=['code'=>trim((string)($current['class_code']??''))?:$current['class_name'],'label'=>$current['class_name'],'price'=>format_price($current['price'])];
        if(json_decode((string)($eventSnapshot['classes_offered']??''),true)!==$classes)$pdo->prepare('UPDATE events SET classes_offered=?,updated_at=NOW() WHERE id=?')->execute([json_encode($classes,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$eventId]);
        $pdo->commit();return true;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();return false;}
}

function copyPricingSchemeToEvent(?PDO $pdo, int $schemeId, int $eventId): bool
{
    if (!$pdo || $schemeId <= 0 || $eventId <= 0) {
        return false;
    }
    ensurePricingSchemeTables($pdo);
    ensureEventPricingTables($pdo);
    try {
        $sourceRows = fetchPricingSchemeRows($pdo, $schemeId);
        if (!$sourceRows) return false;
        $rows = [];
        foreach ($sourceRows as $r) {
            $rows[] = [
                'sort_order' => (int)($r['sort_order'] ?? 0),
                'class_name' => (string)($r['class_name'] ?? ''),
                'class_code' => $r['class_code'] ?? null,
                'class_group' => $r['class_group'] ?? null,
                'price' => (float)($r['price'] ?? 0),
                'foreign_recognition_price' => $r['foreign_recognition_price'] !== null ? (float)$r['foreign_recognition_price'] : null,
                'is_member_price' => (int)($r['is_member_price'] ?? 0),
                'is_junior_ride' => (int)($r['is_junior_ride'] ?? 0),
                'rider_eligibility' => (string)($r['rider_eligibility'] ?? (!empty($r['is_junior_ride']) ? 'junior' : 'senior')),
                'enabled' => 1,
            ];
        }
        return replaceEventPricingRows($pdo, $eventId, $rows);
    } catch (PDOException $e) {
        return false;
    }
}

function migrateEventClassesOfferedToPricingRows(?PDO $pdo, int $eventId, ?string $classesOfferedJson = null): bool
{
    if (!$pdo || $eventId <= 0) {
        return false;
    }
    ensureEventPricingTables($pdo);
    $classesOfferedJson = $classesOfferedJson !== null ? $classesOfferedJson : null;
    if ($classesOfferedJson === null) {
        try {
            $stmt = $pdo->prepare("SELECT classes_offered FROM events WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $eventId]);
            $classesOfferedJson = (string)($stmt->fetchColumn() ?: '');
        } catch (PDOException $e) {
            $classesOfferedJson = '';
        }
    }
    $decoded = json_decode((string)$classesOfferedJson, true);
    if (!is_array($decoded) || !$decoded) {
        return false;
    }
    $rows = [];
    $i = 0;
    foreach ($decoded as $cls) {
        if (!is_array($cls)) {
            continue;
        }
        $code = trim((string)($cls['code'] ?? ''));
        $label = trim((string)($cls['label'] ?? $code));
        $priceRaw = (string)($cls['price'] ?? '0');
        $price = price_to_number($priceRaw);
        $classCode = $code !== '' ? $code : null;
        if ($classCode !== null && mb_strlen($classCode) > 32) {
            $classCode = mb_substr($classCode, 0, 32);
        }
        $rows[] = [
            'sort_order' => (++$i) * 10,
            'class_name' => $label !== '' ? $label : ($code !== '' ? $code : 'Class'),
            'class_code' => $classCode,
            'price' => $price,
            'is_member_price' => 0,
            'enabled' => 1,
        ];
    }
    if (!$rows) {
        return false;
    }
    return replaceEventPricingRows($pdo, $eventId, $rows);
}

/**
 * Sync legacy events.classes_offered from event_pricing_rows (non-member, enabled rows only)
 * so existing front-end entry forms continue to work.
 */
function syncEventClassesOfferedFromPricingRows(?PDO $pdo, int $eventId): bool
{
    if (!$pdo || $eventId <= 0) {
        return false;
    }
    ensureEventPricingTables($pdo);
    $rows = fetchEventPricingRows($pdo, $eventId);
    $classes = [];
    foreach ($rows as $row) {
        if (!empty($row['is_member_price'])) {
            continue;
        }
        if (empty($row['enabled'])) {
            continue;
        }
        $code = trim((string)($row['class_code'] ?? ''));
        $label = trim((string)($row['class_name'] ?? ''));
        $price = format_price((float)($row['price'] ?? 0));
        $classes[] = [
            'code' => $code !== '' ? $code : ($label !== '' ? $label : 'Class'),
            'label' => $label !== '' ? $label : ($code !== '' ? $code : 'Class'),
            'price' => $price,
        ];
    }
    try {
        $stmt = $pdo->prepare("UPDATE events SET classes_offered = :c, updated_at = NOW() WHERE id = :id");
        $stmt->execute([
            ':c' => json_encode($classes, JSON_UNESCAPED_UNICODE),
            ':id' => $eventId,
        ]);
        return true;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Parse posted pricing rows from the event edit form.
 *
 * UX notes:
 * - Each row is a distinct price option (member/non-member).
 * - We still require at least one enabled non-member row for legacy entry forms until
 *   member-pricing selection is fully implemented on the public entry form.
 */
function parseEventPricingRowsFromPost(array $data, array &$alerts): array
{
    $rowSort = $data['event_row_sort'] ?? [];
    $rowNames = $data['event_row_class_name'] ?? [];
    $rowCodes = $data['event_row_class_code'] ?? [];
    $rowGroups = $data['event_row_class_group'] ?? [];
    $rowPrices = $data['event_row_price'] ?? [];
    $rowForeignPrices = $data['event_row_foreign_recognition_price'] ?? [];
    $rowMember = $data['event_row_is_member_price'] ?? [];
    $rowJunior = $data['event_row_is_junior_ride'] ?? [];
    $rowEligibility = $data['event_row_rider_eligibility'] ?? [];
    $rowEnabled = $data['event_row_enabled'] ?? [];

    if (!is_array($rowNames) || !is_array($rowPrices)) {
        return [];
    }
    $rows = [];

    // Use row keys rather than positional indexes so the UI can safely add/remove rows
    // and checkbox fields (which are omitted when unchecked) don't shift alignment.
    foreach (array_keys($rowNames) as $key) {
        $className = trim((string)($rowNames[$key] ?? ''));
        if ($className === '') {
            continue;
        }
        $classCode = trim((string)($rowCodes[$key] ?? ''));
        if ($classCode === '') {
            $classCode = null;
        } elseif (mb_strlen($classCode) > 32) {
            $classCode = mb_substr($classCode, 0, 32);
        }
        $sortOrder = (int)($rowSort[$key] ?? 0);
        if ($sortOrder <= 0) {
            $sortOrder = (count($rows) + 1) * 10;
        }

        $isMember = !empty($rowMember[$key]) ? 1 : 0;
        $isJuniorRide = !empty($rowJunior[$key]) ? 1 : 0;
        $riderEligibility = (string)($rowEligibility[$key] ?? ($isJuniorRide ? 'junior' : 'senior'));
        if (!in_array($riderEligibility, ['all', 'junior', 'senior'], true)) $riderEligibility = 'senior';
        $enabled = !empty($rowEnabled[$key]) ? 1 : 0;
        $priceRaw=is_scalar($rowPrices[$key]??null)?trim((string)$rowPrices[$key]):'';
        $foreignPriceRaw=is_scalar($rowForeignPrices[$key]??null)?trim((string)$rowForeignPrices[$key]):'';
        if(mb_strlen($className)>190||!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D',$priceRaw)||($foreignPriceRaw!==''&&!preg_match('/^\d{1,8}(?:\.\d{1,2})?$/D',$foreignPriceRaw))){
            $alerts[]=['type'=>'danger','message'=>'Pricing rows need a name of up to 190 characters and non-negative prices with up to two decimal places.'];return [];
        }
        $price = price_to_number($priceRaw);
        $foreignRecognitionPrice = $foreignPriceRaw === '' ? null : price_to_number($foreignPriceRaw);
        $classGroup = strtoupper(trim((string)($rowGroups[$key] ?? '')));
        if (mb_strlen($classGroup) > 32) $classGroup = mb_substr($classGroup, 0, 32);
        $rows[] = [
            'id' => preg_match('/^id(\d+)$/D',(string)$key,$idMatch)?(int)$idMatch[1]:0,
            'sort_order' => $sortOrder,
            'class_name' => $className,
            'class_code' => $classCode,
            'class_group' => $classGroup !== '' ? $classGroup : null,
            'price' => $price,
            'foreign_recognition_price' => $isMember ? $foreignRecognitionPrice : null,
            'is_member_price' => $isMember,
            'is_junior_ride' => $isJuniorRide,
            'rider_eligibility' => $riderEligibility,
            'enabled' => $enabled,
        ];
    }

    if (!$rows) {
        $alerts[] = ['type' => 'danger', 'message' => 'Add at least one pricing row.'];
        return [];
    }
    return $rows;
}

function findEventType(array $eventTypes, int $id = 0, string $name = ''): array
{
    $nameLower = strtolower(trim($name));
    foreach ($eventTypes as $type) {
        if ($id > 0 && (int)($type['id'] ?? 0) === $id) {
            return $type;
        }
        if ($nameLower !== '' && strtolower((string)($type['name'] ?? '')) === $nameLower) {
            return $type;
        }
    }
    return $eventTypes[0] ?? ['id' => 0, 'name' => $name ?: 'Ride', 'quick_view_fields' => []];
}

function hydrateEventTypeForRow(array $row, array $eventTypes): array
{
    $typeId = (int)($row['event_type_id'] ?? 0);
    $typeName = (string)($row['event_type_name'] ?? $row['event_type'] ?? '');
    $type = findEventType($eventTypes, $typeId, $typeName);
    $row['event_type_id'] = (int)($type['id'] ?? 0);
    $row['event_type_name'] = $type['name'] ?? ($typeName ?: 'Ride');
    return $row;
}

function defaultEvents(): array
{
    $types = defaultEventTypes();
    $typeMap = [];
    foreach ($types as $type) {
        $typeMap[strtolower((string)$type['name'])] = $type;
    }
    $rideType = $typeMap['ride'] ?? ['id' => 0, 'name' => 'Ride'];
    $awardsType = $typeMap['awards'] ?? ['id' => 0, 'name' => 'Awards'];
    $rideDate = '2026-01-18';
    $awardsDate = '2026-02-06';
    return [
        [
            'id' => 101,
            'title' => "Shane's Castle New Year Ride",
            'event_date' => $rideDate,
            'end_date' => $rideDate,
            'start_time' => '09:00',
            'end_time' => '13:00',
            'venue' => "Shane's Castle",
            'venue_id' => 0,
            'organiser' => 'Ulster Branch Committee',
            'classes_offered' => json_encode([
                ['code' => 'PR', 'label' => 'Pleasure Ride', 'price' => '£12'],
                ['code' => 'CTR', 'label' => 'CTR', 'price' => '£15'],
            ], JSON_UNESCAPED_UNICODE),
            'entry_open_at' => date('Y-m-d H:i:s', strtotime($rideDate . ' -1 month')),
            'entry_close_at' => date('Y-m-d H:i:s', strtotime($rideDate . ' -1 week')),
            'status' => 'published',
            'description' => 'Pleasure ride only',
            'event_type_id' => $rideType['id'],
            'event_type_name' => $rideType['name'],
        ],
        [
            'id' => 102,
            'title' => 'ILDRA Dinner, Awards and AGM',
            'event_date' => $awardsDate,
            'end_date' => $awardsDate,
            'start_time' => '09:00',
            'end_time' => '13:00',
            'venue' => 'TBC',
            'venue_id' => 0,
            'organiser' => 'Ulster Branch Committee',
            'classes_offered' => json_encode([
                ['code' => 'Awards', 'label' => 'Awards', 'price' => '—'],
            ], JSON_UNESCAPED_UNICODE),
            'entry_open_at' => date('Y-m-d H:i:s', strtotime($awardsDate . ' -1 month')),
            'entry_close_at' => date('Y-m-d H:i:s', strtotime($awardsDate . ' -1 week')),
            'status' => 'published',
            'description' => 'Applications close on 1st December.',
            'event_type_id' => $awardsType['id'],
            'event_type_name' => $awardsType['name'],
        ],
    ];
}

function ensureAdvertisingTable(?PDO $pdo): void
{
    if (!$pdo) return;
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS advertising (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            title VARCHAR(255) DEFAULT NULL,
            image VARCHAR(255) DEFAULT NULL,
            url VARCHAR(1000) DEFAULT NULL,
            link_target VARCHAR(16) NOT NULL DEFAULT '_blank',
            start_date DATE DEFAULT NULL,
            finish_date DATE DEFAULT NULL,
            display_order INT NOT NULL DEFAULT 100,
            show_on_web TINYINT(1) NOT NULL DEFAULT 1,
            archived TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_advertising_web (show_on_web, archived, start_date, finish_date, display_order)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    ");
    if (!table_column_exists($pdo, 'advertising', 'link_target')) {
        $pdo->exec("ALTER TABLE advertising ADD COLUMN link_target VARCHAR(16) NOT NULL DEFAULT '_blank' AFTER url");
    }
}

function fetchAdvertising(?PDO $pdo, bool $webOnly = false, bool $includeArchived = true): array
{
    if (!$pdo) return [];
    ensureAdvertisingTable($pdo);
    $sql = 'SELECT * FROM advertising';
    if ($webOnly) {
        $sql .= " WHERE show_on_web = 1 AND archived = 0
                  AND (start_date IS NULL OR start_date <= CURDATE())
                  AND (finish_date IS NULL OR finish_date >= CURDATE())";
    }
    if (!$webOnly && !$includeArchived) $sql .= ' WHERE archived=0';
    $sql .= ' ORDER BY display_order ASC, name ASC, id ASC';
    return $pdo->query($sql)->fetchAll() ?: [];
}

function fetchAdvertisingById(?PDO $pdo, int $id): ?array
{
    if (!$pdo || $id <= 0) return null;
    ensureAdvertisingTable($pdo);
    $stmt = $pdo->prepare('SELECT * FROM advertising WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    return $stmt->fetch() ?: null;
}

function ensureAssetLibraryTable(?PDO $pdo): void
{
    if (!$pdo) return;
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS asset_library (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(150) NOT NULL,
            title VARCHAR(255) DEFAULT NULL,
            description TEXT DEFAULT NULL,
            asset_type ENUM('pdf','image') NOT NULL,
            category VARCHAR(100) DEFAULT NULL,
            filename VARCHAR(255) NOT NULL,
            original_filename VARCHAR(255) DEFAULT NULL,
            mime_type VARCHAR(100) DEFAULT NULL,
            file_size BIGINT UNSIGNED DEFAULT NULL,
            width_lg INT UNSIGNED DEFAULT 1200,
            width_md INT UNSIGNED DEFAULT 600,
            width_sm INT UNSIGNED DEFAULT 300,
            width_xs INT UNSIGNED DEFAULT 150,
            available_sizes VARCHAR(100) DEFAULT NULL,
            show_in_selectors TINYINT(1) NOT NULL DEFAULT 1,
            display_order INT NOT NULL DEFAULT 100,
            archived TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_asset_library_selector (show_in_selectors, archived, asset_type, display_order),
            INDEX idx_asset_library_category (category)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    ");
}

function fetchAssetLibrary(?PDO $pdo, bool $selectorOnly = false, bool $includeArchived = true): array
{
    if (!$pdo) return [];
    ensureAssetLibraryTable($pdo);
    $sql = 'SELECT * FROM asset_library';
    if ($selectorOnly) $sql .= ' WHERE show_in_selectors = 1 AND archived = 0';
    elseif (!$includeArchived) $sql .= ' WHERE archived=0';
    $sql .= ' ORDER BY display_order ASC, name ASC, id ASC';
    return $pdo->query($sql)->fetchAll() ?: [];
}

function fetchAssetLibraryById(?PDO $pdo, int $id): ?array
{
    if (!$pdo || $id <= 0) return null;
    ensureAssetLibraryTable($pdo);
    $stmt = $pdo->prepare('SELECT * FROM asset_library WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    return $stmt->fetch() ?: null;
}

function assetLibraryPublicUrl(array $asset, string $preferredSize = 'original'): string
{
    $filename = rawurlencode(basename((string)($asset['filename'] ?? '')));
    if ($filename === '') return '';
    if (($asset['asset_type'] ?? '') === 'pdf') return '/filestore/files/library/' . $filename;
    $sizes = array_values(array_filter(explode(',', (string)($asset['available_sizes'] ?? ''))));
    $size = in_array($preferredSize, $sizes, true) ? $preferredSize : (in_array('original', $sizes, true) ? 'original' : ($sizes[0] ?? 'original'));
    return '/filestore/images/library/' . image_upload_slug($size) . '/' . $filename;
}

function ensurePageContentElementsTable(?PDO $pdo): void
{
    if (!$pdo) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS page_content_elements (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        page_id INT UNSIGNED NOT NULL,
        name VARCHAR(150) NOT NULL,
        heading VARCHAR(255) DEFAULT NULL,
        anchor_slug VARCHAR(180) DEFAULT NULL,
        body_html MEDIUMTEXT DEFAULT NULL,
        content_type VARCHAR(50) NOT NULL DEFAULT 'rich_text',
        layout ENUM('auto','image_left','image_right','text_only') NOT NULL DEFAULT 'auto',
        display_order INT NOT NULL DEFAULT 100,
        show_on_web TINYINT(1) NOT NULL DEFAULT 1,
        archived TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_page_elements (page_id, archived, show_on_web, display_order)
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    if (!table_column_exists($pdo, 'page_content_elements', 'anchor_slug')) {
        $pdo->exec("ALTER TABLE page_content_elements ADD COLUMN anchor_slug VARCHAR(180) DEFAULT NULL AFTER heading");
    }
    if (!table_column_exists($pdo, 'page_content_elements', 'content_type')) {
        $pdo->exec("ALTER TABLE page_content_elements ADD COLUMN content_type VARCHAR(50) NOT NULL DEFAULT 'rich_text' AFTER body_html");
    }
}

function fetchPageContentElements(?PDO $pdo, int $pageId, bool $webOnly = false): array
{
    if (!$pdo || $pageId <= 0) return [];
    ensurePageContentElementsTable($pdo);
    $sql='SELECT * FROM page_content_elements WHERE page_id=:page_id';
    if($webOnly)$sql.=' AND show_on_web=1 AND archived=0';
    $sql.=' ORDER BY display_order,id';
    $stmt=$pdo->prepare($sql);$stmt->execute([':page_id'=>$pageId]);return $stmt->fetchAll()?:[];
}

function fetchPageContentElement(?PDO $pdo, int $id): ?array
{
    if(!$pdo||$id<=0)return null; ensurePageContentElementsTable($pdo);
    $stmt=$pdo->prepare('SELECT * FROM page_content_elements WHERE id=:id LIMIT 1');$stmt->execute([':id'=>$id]);return $stmt->fetch()?:null;
}

function ensureNewsTables(?PDO $pdo): void
{
    if (!$pdo) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS news_articles (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        article_type VARCHAR(30) NOT NULL DEFAULT 'news',
        event_id INT UNSIGNED NULL DEFAULT NULL,
        headline VARCHAR(255) NOT NULL,
        slug VARCHAR(180) NOT NULL UNIQUE,
        subheading TEXT DEFAULT NULL,
        body_html MEDIUMTEXT DEFAULT NULL,
        results_html MEDIUMTEXT DEFAULT NULL,
        facebook_gallery_url VARCHAR(1000) DEFAULT NULL,
        is_published TINYINT(1) NOT NULL DEFAULT 0,
        published_at DATETIME DEFAULT NULL,
        created_by_user_id INT UNSIGNED DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_news_published (is_published, published_at),
        UNIQUE KEY uniq_ride_report_event (event_id, article_type)
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    ensureContentArchiveColumn($pdo, 'news');
    if (!table_column_exists($pdo, 'news_articles', 'article_type')) {
        $pdo->exec("ALTER TABLE news_articles ADD COLUMN article_type VARCHAR(30) NOT NULL DEFAULT 'news' AFTER id");
    }
    if (!table_column_exists($pdo, 'news_articles', 'event_id')) {
        $pdo->exec("ALTER TABLE news_articles ADD COLUMN event_id INT UNSIGNED NULL DEFAULT NULL AFTER article_type, ADD INDEX idx_news_event (event_id, article_type)");
    }
    if (!table_column_exists($pdo, 'news_articles', 'results_html')) {
        $pdo->exec("ALTER TABLE news_articles ADD COLUMN results_html MEDIUMTEXT DEFAULT NULL AFTER body_html");
    }
    if (!table_column_exists($pdo, 'news_articles', 'facebook_gallery_url')) {
        $pdo->exec("ALTER TABLE news_articles ADD COLUMN facebook_gallery_url VARCHAR(1000) DEFAULT NULL AFTER results_html");
    }
    if (!table_column_exists($pdo, 'news_articles', 'created_by_user_id')) {
        $pdo->exec("ALTER TABLE news_articles ADD COLUMN created_by_user_id INT UNSIGNED DEFAULT NULL AFTER published_at");
    }
    if (!table_index_on_column_exists($pdo, 'news_articles', 'created_by_user_id')) {
        $pdo->exec("ALTER TABLE news_articles ADD INDEX idx_news_creator (created_by_user_id)");
    }
    if (!table_index_exists($pdo, 'news_articles', 'uniq_ride_report_event')) {
        try {
            $pdo->exec("ALTER TABLE news_articles ADD UNIQUE INDEX uniq_ride_report_event (event_id, article_type)");
        } catch (PDOException $e) {
            // Existing duplicate draft reports need resolving before adding the constraint.
        }
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS news_content_sections (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        news_id INT UNSIGNED NOT NULL,
        subheading VARCHAR(255) DEFAULT NULL,
        body_html MEDIUMTEXT DEFAULT NULL,
        layout ENUM('auto','image_left','image_right','text_only') NOT NULL DEFAULT 'auto',
        display_order INT NOT NULL DEFAULT 100,
        show_on_web TINYINT(1) NOT NULL DEFAULT 1,
        archived TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_news_sections (news_id, archived, show_on_web, display_order)
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
}

function fetchNewsArticles(?PDO $pdo, bool $publishedOnly = false, bool $useRideDates = false, bool $includeArchived = false): array
{
    if (!$pdo) return [];
    ensureNewsTables($pdo);
    // Use the same date for the overview card and its chronological position.
    $listingDateSelect = $useRideDates
        ? "CASE WHEN n.article_type='ride_report' THEN e.event_date ELSE COALESCE(n.published_at,n.created_at) END AS listing_date,"
        : '';
    $sql = 'SELECT n.*,' . $listingDateSelect . 'NULLIF(TRIM(CONCAT_WS(\' \',u.first_name,u.last_name)),\'\') AS creator_name,u.email AS creator_email FROM news_articles n LEFT JOIN users u ON u.id=n.created_by_user_id';
    if ($useRideDates) $sql .= ' LEFT JOIN events e ON e.id=n.event_id';
    if ($publishedOnly) {
        ensureEventArchiveColumn($pdo);
        $sql .= " WHERE n.is_archived=0 AND is_published=1 AND (published_at IS NULL OR published_at<=NOW()) AND NOT EXISTS (SELECT 1 FROM events ae WHERE ae.id=n.event_id AND ae.archive_state<>'active')";
    }
    if (!$publishedOnly && !$includeArchived) $sql .= ' WHERE n.is_archived=0';
    $sql .= $useRideDates
        ? ' ORDER BY listing_date DESC,n.id DESC'
        : ' ORDER BY COALESCE(n.published_at,n.created_at) DESC,n.id DESC';
    return $pdo->query($sql)->fetchAll() ?: [];
}

function ride_report_has_content(?PDO $pdo, array $report): bool
{
    if (rich_html_has_content((string)($report['body_html'] ?? ''))
        || rich_html_has_content((string)($report['results_html'] ?? ''))
        || trim((string)($report['facebook_gallery_url'] ?? '')) !== '') return true;
    $batch = mediaBatchFind($pdo, 'news_images', 'news_article', (int)$report['id']);
    return $batch && mediaBatchImages($pdo, (int)$batch['id']);
}

function fetchNewsArticle(?PDO $pdo, int $id): ?array
{
    if (!$pdo || $id <= 0) return null;
    ensureNewsTables($pdo);
    $stmt=$pdo->prepare('SELECT * FROM news_articles WHERE id=:id LIMIT 1');$stmt->execute([':id'=>$id]);return $stmt->fetch()?:null;
}

function fetchRideReportByEvent(?PDO $pdo, int $eventId, bool $publishedOnly = true): ?array
{
    if (!$pdo || $eventId <= 0) return null;
    if ($publishedOnly && eventIsArchived($pdo, $eventId)) return null;
    ensureNewsTables($pdo);
    $sql = "SELECT * FROM news_articles WHERE event_id=:event_id AND article_type='ride_report'";
    if ($publishedOnly) $sql .= ' AND is_archived=0 AND is_published=1 AND (published_at IS NULL OR published_at<=NOW())';
    $sql .= ' ORDER BY id DESC LIMIT 1';
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':event_id' => $eventId]);
    return $stmt->fetch() ?: null;
}

function fetchNewsSections(?PDO $pdo, int $newsId, bool $webOnly=false): array
{
    if (!$pdo || $newsId <= 0) return [];
    ensureNewsTables($pdo);
    $sql='SELECT * FROM news_content_sections WHERE news_id=:news';
    if($webOnly)$sql.=' AND show_on_web=1 AND archived=0';
    $sql.=' ORDER BY display_order,id';$stmt=$pdo->prepare($sql);$stmt->execute([':news'=>$newsId]);return $stmt->fetchAll()?:[];
}

function fetchNewsSection(?PDO $pdo, int $id): ?array
{
    if(!$pdo||$id<=0)return null;ensureNewsTables($pdo);$stmt=$pdo->prepare('SELECT * FROM news_content_sections WHERE id=:id LIMIT 1');$stmt->execute([':id'=>$id]);return $stmt->fetch()?:null;
}

function ensureVenuesTable(?PDO $pdo): void
{
    if (!$pdo) {
        return;
    }
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS venues (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(64) NOT NULL,
                address VARCHAR(500) DEFAULT NULL,
                postcode VARCHAR(8) DEFAULT NULL,
                google_url VARCHAR(128) DEFAULT NULL,
                what3words VARCHAR(255) DEFAULT NULL,
                directions LONGTEXT NULL,
                notes LONGTEXT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_venues_name (name)
            )
        ");
        $addressColumn = $pdo->query("SHOW COLUMNS FROM venues LIKE 'address'")->fetch();
        if ($addressColumn && preg_match('/^varchar\((\d+)\)$/i', (string)$addressColumn['Type'], $addressLength) && (int)$addressLength[1] < 500) {
            $pdo->exec("ALTER TABLE venues MODIFY COLUMN address VARCHAR(500) DEFAULT NULL");
        }
        if (!table_column_exists($pdo, 'venues', 'what3words')) {
            $pdo->exec("ALTER TABLE venues ADD COLUMN what3words VARCHAR(255) DEFAULT NULL AFTER google_url");
        }
        if (!table_column_exists($pdo, 'venues', 'google_url')) {
            $pdo->exec("ALTER TABLE venues ADD COLUMN google_url VARCHAR(128) DEFAULT NULL");
        }
        if (!table_column_exists($pdo, 'venues', 'directions')) {
            $pdo->exec("ALTER TABLE venues ADD COLUMN directions LONGTEXT NULL");
        }
        if (!table_column_exists($pdo, 'venues', 'notes')) {
            $pdo->exec("ALTER TABLE venues ADD COLUMN notes LONGTEXT NULL");
        }
        if (!table_column_exists($pdo, 'venues', 'internal_notes_html')) {
            $pdo->exec("ALTER TABLE venues ADD COLUMN internal_notes_html LONGTEXT NULL AFTER notes");
        }
    } catch (PDOException $e) {
        // ignore; callers will handle errors
    }
}

function fetchVenues(?PDO $pdo, bool $includeArchived = false): array
{
    if (!$pdo) {
        return [];
    }
    ensureVenueArchiveColumns($pdo);
    $where = $includeArchived ? '' : "WHERE archive_state='active' AND is_draft=0";
    try {
        $stmt = $pdo->query("
            SELECT id, name, address, postcode, google_url, what3words, directions, notes, created_at, updated_at, archive_state, is_draft
            FROM venues
            {$where}
            ORDER BY name ASC
        ");
        return $stmt->fetchAll() ?: [];
    } catch (PDOException $e) {
        return [];
    }
}

function fetchVenueById(?PDO $pdo, int $id): ?array
{
    if (!$pdo || $id <= 0) {
        return null;
    }
    ensureVenuesTable($pdo);
    try {
        $stmt = $pdo->prepare("SELECT * FROM venues WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

/**
 * @return int|false
 */
function saveVenue(?PDO $pdo, array $data, array &$alerts)
{
    $data=normalise_postcode_fields($data);
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }
    ensureVenueArchiveColumns($pdo);

    $id = isset($data['id']) ? (int)$data['id'] : 0;
    if ($id > 0) {
        $existingVenue = fetchVenueById($pdo, $id);
        if (!$existingVenue || ($existingVenue['archive_state'] ?? 'active') !== 'active') {
            $alerts[] = ['type'=>'danger', 'message'=>'Restore this venue before editing it.'];
            return false;
        }
    }
    $name = trim((string)($data['name'] ?? ''));
    $address = trim((string)($data['address'] ?? ''));
    $postcode = trim((string)($data['postcode'] ?? ''));
    $googleUrl = trim((string)($data['google_url'] ?? ''));
    $what3words = trim((string)($data['what3words'] ?? ''));
    $what3words = preg_replace('~^https?://(?:www\.)?what3words\.com/~i', '', $what3words) ?? $what3words;
    $what3words = trim($what3words, '/');
    if ($what3words !== '' && (!preg_match('/^[\p{L}\p{M}-]+\.[\p{L}\p{M}-]+\.[\p{L}\p{M}-]+$/u', $what3words) || mb_strlen($what3words) > 255)) {
        $alerts[] = ['type' => 'danger', 'message' => 'Enter a What3Words address as word.word.word, ///word.word.word or its what3words.com link.'];
        return false;
    }
    if (mb_strlen($address) > 500) {
        $alerts[] = ['type' => 'danger', 'message' => 'Venue address must be 500 characters or fewer.'];
        return false;
    }

    $directions = trim((string)($data['directions'] ?? ''));
    $notes = trim((string)($data['notes'] ?? ''));
    $internalNotes = trim((string)($data['internal_notes_html'] ?? ''));

    if ($name === '') {
        $alerts[] = ['type' => 'danger', 'message' => 'Venue name is required.'];
        return false;
    }

    // Soft length guards to avoid truncation errors if a DB already exists with shorter limits.
    $name = mb_substr($name, 0, 64);
    $address = $address !== '' ? mb_substr($address, 0, 500) : null;
    $postcode = $postcode !== '' ? mb_substr($postcode, 0, 8) : null;
    $googleUrl = $googleUrl !== '' ? mb_substr($googleUrl, 0, 128) : null;
    $directions = $directions !== '' ? $directions : null;
    $notes = $notes !== '' ? $notes : null;
    $internalNotes = $internalNotes !== '' ? $internalNotes : null;

    try {
        if ($id > 0) {
            $stmt = $pdo->prepare("
                UPDATE venues
                SET name = :name, address = :address, postcode = :postcode, google_url = :google_url, what3words = :what3words,
                    directions = :directions, notes = :notes, internal_notes_html = :internal_notes, is_draft=0, updated_at = NOW()
                WHERE id = :id
            ");
            $stmt->execute([
                ':name' => $name,
                ':address' => $address,
                ':postcode' => $postcode,
                ':google_url' => $googleUrl,
                ':what3words' => $what3words !== '' ? $what3words : null,
                ':directions' => $directions,
                ':notes' => $notes,
                ':internal_notes' => $internalNotes,
                ':id' => $id,
            ]);
            return $id;
        }

        $stmt = $pdo->prepare("
            INSERT INTO venues (name, address, postcode, google_url, what3words, directions, notes, internal_notes_html, created_at, updated_at)
            VALUES (:name, :address, :postcode, :google_url, :what3words, :directions, :notes, :internal_notes, NOW(), NOW())
        ");
        $stmt->execute([
            ':name' => $name,
            ':address' => $address,
            ':postcode' => $postcode,
            ':google_url' => $googleUrl,
                ':what3words' => $what3words !== '' ? $what3words : null,
            ':directions' => $directions,
            ':notes' => $notes,
            ':internal_notes' => $internalNotes,
        ]);
        return (int)$pdo->lastInsertId();
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save venue.'];
        return false;
    }
}

function deleteVenue(?PDO $pdo, int $id, array &$alerts): bool
{
    if (!$pdo || $id <= 0) {
        return false;
    }
    ensureVenuesTable($pdo);
    try {
        $stmt = $pdo->prepare("DELETE FROM venues WHERE id = :id");
        $stmt->execute([':id' => $id]);
        return true;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not delete venue.'];
        return false;
    }
}

function hydrateVenueForRow(array $row): array
{
    $row['venue_id'] = (int)($row['venue_id'] ?? 0);
    if (empty($row['venue']) && !empty($row['venue_name'])) {
        $row['venue'] = $row['venue_name'];
    }
    return $row;
}

function ensureThirdPartyEventColumn(?PDO $pdo): void
{
    if ($pdo && !table_column_exists($pdo, 'events', 'external_entry_url')) {
        $pdo->exec('ALTER TABLE events ADD COLUMN external_entry_url VARCHAR(2048) NULL DEFAULT NULL');
    }
}

function isThirdPartyEvent(array $event): bool
{
    return trim((string)($event['external_entry_url'] ?? '')) !== '';
}

function saveThirdPartyEvent(?PDO $pdo, array $data, array &$alerts, int $eventId = 0): ?int
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return null;
    }
    ensureThirdPartyEventColumn($pdo);
    $title = trim((string)($data['title'] ?? ''));
    $date = trim((string)($data['event_date'] ?? ''));
    $location = trim((string)($data['venue'] ?? ''));
    $text = trim((string)($data['description'] ?? ''));
    $url = trim((string)($data['external_entry_url'] ?? ''));
    $status = ($data['status'] ?? '') === 'published' ? 'published' : 'draft';
    foreach (['Heading' => $title, 'Location' => $location, 'Text' => rich_html_plain_text($text)] as $label => $value) {
        if ($value === '') $alerts[] = ['type' => 'danger', 'message' => $label . ' is required.'];
    }
    if (mb_strlen($title) > 255 || mb_strlen($location) > 255) {
        $alerts[] = ['type' => 'danger', 'message' => 'Heading and location must be no longer than 255 characters.'];
    }
    $parsedDate = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsedDate || $parsedDate->format('Y-m-d') !== $date) {
        $alerts[] = ['type' => 'danger', 'message' => 'Enter a valid event date.'];
    }
    if (mb_strlen($url) > 2048 || !filter_var($url, FILTER_VALIDATE_URL)
        || !in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http', 'https'], true)) {
        $alerts[] = ['type' => 'danger', 'message' => 'Enter a valid entry link URL starting with https:// or http://.'];
    }
    if ($eventId > 0) {
        $stmt = $pdo->prepare('SELECT external_entry_url FROM events WHERE id = ?');
        $stmt->execute([$eventId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$existing || !isThirdPartyEvent($existing)) {
            $alerts[] = ['type' => 'danger', 'message' => 'Third-party event not found.'];
        }
    }
    if ($alerts) return null;
    try {
        $params = [':title' => $title, ':date' => $date, ':venue' => $location,
            ':text' => $text, ':url' => $url, ':status' => $status];
        if ($eventId > 0) {
            $params[':id'] = $eventId;
            $stmt = $pdo->prepare('UPDATE events SET title=:title,event_date=:date,venue=:venue,description=:text,external_entry_url=:url,status=:status,updated_at=NOW() WHERE id=:id');
        } else {
            $types = fetchEventTypes($pdo);
            $params[':type'] = (int)($types[0]['id'] ?? 0);
            $stmt = $pdo->prepare('INSERT INTO events (title,event_date,venue,description,external_entry_url,status,event_type_id,classes_offered,capacity_enabled,send_reminder_emails) VALUES (:title,:date,:venue,:text,:url,:status,:type,\'[]\',0,0)');
        }
        $stmt->execute($params);
        return $eventId > 0 ? $eventId : (int)$pdo->lastInsertId();
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save the third-party event.'];
        return null;
    }
}

function fetchEvents(?PDO $pdo, bool $upcomingOnly = false, bool $includeArchived = false): array
{
    ensureThirdPartyEventColumn($pdo);
    ensureEventArchiveColumn($pdo);
    $eventTypes = fetchEventTypes($pdo);

    if (!$pdo) {
        return array_map(fn($row) => hydrateVenueForRow(hydrateEventTypeForRow($row, $eventTypes)), defaultEvents());
    }

    $venueColumns = [];
    $venueJoin = '';
    try {
        // Preferred query includes entry_count (excluding withdrawn entries).
        // If booking_items schema is not yet migrated, fall back to a simpler query rather than default fixtures.
        ensure_bookings_tables($pdo);
        ensureVenuesTable($pdo);
        ensureEventVenueColumns($pdo);
        if (table_column_exists($pdo, 'events', 'venue_id')) {
            $venueColumns = [
                'v.name AS venue_name',
                'v.address AS venue_address',
                'v.postcode AS venue_postcode',
                'v.google_url AS venue_google_url',
                'v.directions AS venue_directions',
                'v.notes AS venue_notes',
            ];
            $venueJoin = "LEFT JOIN venues v ON v.id = e.venue_id";
        }
        $columns = array_merge(
            ['e.*', 'et.name AS event_type_name', 'et.quick_view_fields', 'et.form_profile', 'et.default_attendee_limit'],
            $venueColumns,
            [
                "(SELECT COUNT(*) FROM booking_items bi WHERE bi.event_id = e.id AND COALESCE(bi.is_withdrawn, 0) = 0) AS entry_count",
            ]
        );
        $sql = "
            SELECT " . implode(",\n                ", $columns) . "
            FROM events e
            LEFT JOIN event_types et ON e.event_type_id = et.id
            {$venueJoin}
        ";
        $params = [];
        if ($upcomingOnly) {
            $sql .= " WHERE e.event_date >= CURDATE()";
        }
        if (!$includeArchived) $sql .= ($upcomingOnly ? " AND" : " WHERE") . " e.archive_state='active'";
        $sql .= " ORDER BY e.event_date ASC";
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        return array_map(fn($row) => hydrateVenueForRow(hydrateEventTypeForRow($row, $eventTypes)), $rows ?: []);
    } catch (PDOException $e) {
        // Fall back to events without entry_count instead of returning default fixtures (which masks real DB issues).
        try {
            $columns = array_merge(['e.*', 'et.name AS event_type_name', 'et.quick_view_fields'], $venueColumns);
            $sql = "
                SELECT " . implode(",\n                       ", $columns) . "
                FROM events e
                LEFT JOIN event_types et ON e.event_type_id = et.id
                {$venueJoin}
            ";
            $params = [];
            if ($upcomingOnly) {
                $sql .= " WHERE e.event_date >= CURDATE()";
            }
            if (!$includeArchived) $sql .= ($upcomingOnly ? " AND" : " WHERE") . " e.archive_state='active'";
            $sql .= " ORDER BY e.event_date ASC";
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll();
            return array_map(fn($row) => hydrateVenueForRow(hydrateEventTypeForRow($row, $eventTypes)), $rows ?: []);
        } catch (PDOException $e2) {
            return array_map(fn($row) => hydrateVenueForRow(hydrateEventTypeForRow($row, $eventTypes)), defaultEvents());
        }
    }
}

function fetchEventById(?PDO $pdo, int $id): ?array
{
    ensureThirdPartyEventColumn($pdo);
    ensureEventEmergencyColumns($pdo);
    if ($id <= 0) {
        return null;
    }
    // When no database connection exists, fall back to static fixtures
    if (!$pdo) {
        $eventTypes = defaultEventTypes();
        foreach (defaultEvents() as $event) {
            if ((int)($event['id'] ?? 0) === $id) {
                return hydrateVenueForRow(hydrateEventTypeForRow($event, $eventTypes));
            }
        }
        return null;
    }
    $venueColumns = [];
    $venueJoin = '';
    try {
        // Preferred query includes entry_count (excluding withdrawn entries).
        // If booking_items schema is not yet migrated, fall back to a simpler query rather than returning null.
        ensure_bookings_tables($pdo);
        ensureVenuesTable($pdo);
        ensureEventVenueColumns($pdo);
        ensureEventOrganiserUserColumn($pdo);
        $venueColumns = [];
        $venueJoin = '';
        if (table_column_exists($pdo, 'events', 'venue_id')) {
            $venueColumns = [
                'v.name AS venue_name',
                'v.address AS venue_address',
                'v.postcode AS venue_postcode',
                'v.google_url AS venue_google_url',
                'v.directions AS venue_directions',
                'v.notes AS venue_notes',
            ];
            $venueJoin = "LEFT JOIN venues v ON v.id = e.venue_id";
        }
        $columns = array_merge(
            ['e.*', 'et.name AS event_type_name', 'et.quick_view_fields', 'et.form_profile', 'et.default_attendee_limit', 'ou.email AS organiser_email', 'ou.first_name AS organiser_first_name', 'ou.last_name AS organiser_last_name'],
            $venueColumns,
            [
                "(SELECT COUNT(*) FROM booking_items bi WHERE bi.event_id = e.id AND COALESCE(bi.is_withdrawn, 0) = 0) AS entry_count",
            ]
        );
        $sql = "
            SELECT " . implode(",\n                ", $columns) . "
            FROM events e
            LEFT JOIN event_types et ON e.event_type_id = et.id
            LEFT JOIN users ou ON ou.id = e.organiser_user_id
            {$venueJoin}
            WHERE e.id = :id
            LIMIT 1
        ";
        $stmt = $pdo->prepare($sql);
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $eventTypes = fetchEventTypes($pdo);
        return hydrateVenueForRow(hydrateEventTypeForRow($row, $eventTypes));
    } catch (PDOException $e) {
        try {
            $columns = array_merge(['e.*', 'et.name AS event_type_name', 'et.quick_view_fields', 'et.form_profile', 'et.default_attendee_limit'], $venueColumns ?? []);
            $sql = "
                SELECT " . implode(",\n                    ", $columns) . "
                FROM events e
                LEFT JOIN event_types et ON e.event_type_id = et.id
                {$venueJoin}
                WHERE e.id = :id
                LIMIT 1
            ";
            $stmt = $pdo->prepare($sql);
            $stmt->execute([':id' => $id]);
            $row = $stmt->fetch();
            if (!$row) {
                return null;
            }
            $eventTypes = fetchEventTypes($pdo);
            return hydrateVenueForRow(hydrateEventTypeForRow($row, $eventTypes));
        } catch (PDOException $e2) {
            return null;
        }
    }
}

function fetchMembershipTypes(?PDO $pdo, bool $publishedOnly = false): array
{
    if (!$pdo) {
        return defaultMembershipTypes();
    }

    try {
        ensureMembershipTypesTable($pdo);
        $sql = "SELECT * FROM membership_types";
        if ($publishedOnly) {
            $sql .= " WHERE status = 'published'";
        }
        $sql .= " ORDER BY display_order ASC, name ASC, id ASC";
        $stmt = $pdo->query($sql);
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        return defaultMembershipTypes();
    }
}

function membershipIsAdminAllocated(array $membership): bool
{
    return !empty($membership['admin_allocation_only'])
        || preg_match('/\b(?:honorary|honourary)\b/i', (string)($membership['name'] ?? '')) === 1;
}

function fetchPublicMembershipTypes(?PDO $pdo): array
{
    return array_values(array_filter(
        fetchMembershipTypes($pdo, true),
        static fn(array $membership): bool => !membershipIsAdminAllocated($membership)
    ));
}

function fetchMembershipTypeById(?PDO $pdo, int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    if (!$pdo) {
        foreach (defaultMembershipTypes() as $row) {
            if ((int)$row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }
    try {
        $stmt = $pdo->prepare("SELECT * FROM membership_types WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        return $stmt->fetch() ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

function saveMembershipType(?PDO $pdo, array $data, array &$alerts): bool
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }

    $id = isset($data['membership_type_id']) ? (int)$data['membership_type_id'] : 0;
    $name = trim((string)($data['name'] ?? ''));
    $description = trim((string)($data['description'] ?? ''));
    $displayOrder = filter_var($data['display_order'] ?? 100, FILTER_VALIDATE_INT, ['options'=>['min_range'=>0,'max_range'=>999999]]);
    if ($displayOrder === false) {
        $alerts[] = ['type'=>'danger','message'=>'Display order must be a whole number from 0 to 999999.'];
        return false;
    }
    $cost = trim((string)($data['cost'] ?? '0'));
    $type = trim((string)($data['type'] ?? 'senior'));
    $membershipCode = strtoupper(trim((string)($data['membership_code'] ?? '')));
    $status = $data['status'] ?? 'draft';
    $allowsCompetitiveRides = !empty($data['allows_competitive_rides']) ? 1 : 0;
    $allowsRideEntries = !empty($data['allows_ride_entries']) ? 1 : 0;
    $hasVotingRights = !empty($data['has_voting_rights']) ? 1 : 0;
    $adminAllocationOnly = !empty($data['admin_allocation_only']) ? 1 : 0;
    if ($allowsCompetitiveRides) $allowsRideEntries = 1;

    if ($name === '' || $cost === '') {
        $alerts[] = ['type' => 'danger', 'message' => 'Name and cost are required.'];
        return false;
    }
    if (!preg_match('/^[A-Z0-9]{3}$/', $membershipCode)) {
        $alerts[] = ['type' => 'danger', 'message' => 'Membership code must be three letters or numbers.'];
        return false;
    }
    if (!in_array($status, ['draft', 'published'], true)) {
        $status = 'draft';
    }

    if (!in_array($type, ['junior', 'senior'], true)) {
        $type = 'senior';
    }

    try {
        ensureMembershipTypesTable($pdo);

        if ($id > 0) {
            $stmt = $pdo->prepare("
                UPDATE membership_types SET
                    name = :name,
                    display_order = :display_order,
                    description = :description,
                    cost = :cost,
                    type = :type,
                    membership_code = :membership_code,
                    allows_ride_entries = :allows_ride_entries,
                    allows_competitive_rides = :allows_competitive_rides,
                    has_voting_rights = :has_voting_rights,
                    admin_allocation_only = :admin_allocation_only,
                    status = :status,
                    updated_at = NOW()
                WHERE id = :id
            ");
            $stmt->execute([
                ':name' => $name,
                ':display_order' => $displayOrder,
                ':description' => $description,
                ':cost' => $cost,
                ':type' => $type ?: 'standard', ':membership_code' => $membershipCode,
                ':allows_ride_entries' => $allowsRideEntries,
                ':allows_competitive_rides' => $allowsCompetitiveRides,
                ':has_voting_rights' => $hasVotingRights,
                ':status' => $status, ':admin_allocation_only' => $adminAllocationOnly,
                ':id' => $id,
            ]);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO membership_types (name, display_order, description, membership_year, cost, type, membership_code, allows_ride_entries, allows_competitive_rides, has_voting_rights, admin_allocation_only, status, created_at, updated_at)
                VALUES (:name, :display_order, :description, 0, :cost, :type, :membership_code, :allows_ride_entries, :allows_competitive_rides, :has_voting_rights, :admin_allocation_only, :status, NOW(), NOW())
            ");
            $stmt->execute([
                ':name' => $name,
                ':display_order' => $displayOrder,
                ':description' => $description,
                ':cost' => $cost,
                ':type' => $type ?: 'standard', ':membership_code' => $membershipCode,
                ':allows_ride_entries' => $allowsRideEntries,
                ':allows_competitive_rides' => $allowsCompetitiveRides,
                ':has_voting_rights' => $hasVotingRights,
                ':status' => $status, ':admin_allocation_only' => $adminAllocationOnly,
            ]);
        }
        return true;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save membership type.'];
        return false;
    }
}

function ensureMembershipTypesTable(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS membership_types (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(180) NOT NULL,
            description TEXT,
            sale_starts DATE DEFAULT NULL,
            sale_ends DATE DEFAULT NULL,
            membership_year SMALLINT UNSIGNED NOT NULL,
            cost DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                type VARCHAR(80) NOT NULL DEFAULT 'senior',
            membership_code CHAR(3) NOT NULL DEFAULT 'SNR',
            allows_ride_entries TINYINT(1) NOT NULL DEFAULT 0,
            allows_competitive_rides TINYINT(1) NOT NULL DEFAULT 0,
            has_voting_rights TINYINT(1) NOT NULL DEFAULT 0,
            admin_allocation_only TINYINT(1) NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'draft',
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )
    ");
    if (!table_column_exists($pdo, 'membership_types', 'display_order')) {
        $pdo->exec("ALTER TABLE membership_types ADD COLUMN display_order INT UNSIGNED NOT NULL DEFAULT 100");
        $pdo->exec("UPDATE membership_types SET display_order = CASE
            WHEN name = 'Adult Membership' THEN 10
            WHEN name = 'Adult 66+ Membership' THEN 20
            WHEN name LIKE 'Youth %' THEN 30
            WHEN name = 'Child Member' THEN 40
            WHEN name = 'Supporter' THEN 50
            ELSE 100 END");
    }
    if (!table_index_on_column_exists($pdo, 'membership_types', 'membership_year') && table_index_count($pdo, 'membership_types') < 64) {
        $pdo->exec("ALTER TABLE membership_types ADD INDEX idx_membership_types_year (membership_year)");
    }
    if (!table_column_exists($pdo, 'membership_types', 'allows_competitive_rides')) {
        $pdo->exec("ALTER TABLE membership_types ADD COLUMN allows_competitive_rides TINYINT(1) NOT NULL DEFAULT 0");
    }
    if (!table_column_exists($pdo, 'membership_types', 'allows_ride_entries')) {
        $pdo->exec("ALTER TABLE membership_types ADD COLUMN allows_ride_entries TINYINT(1) NOT NULL DEFAULT 0");
    }
    if (!table_column_exists($pdo, 'membership_types', 'has_voting_rights')) {
        $pdo->exec("ALTER TABLE membership_types ADD COLUMN has_voting_rights TINYINT(1) NOT NULL DEFAULT 0");
    }
    if (!table_column_exists($pdo, 'membership_types', 'admin_allocation_only')) {
        $pdo->exec("ALTER TABLE membership_types ADD COLUMN admin_allocation_only TINYINT(1) NOT NULL DEFAULT 0 AFTER has_voting_rights");
    }
    if (!table_column_exists($pdo, 'membership_types', 'membership_code')) {
        $pdo->exec("ALTER TABLE membership_types ADD COLUMN membership_code CHAR(3) NULL AFTER type");
        $pdo->exec("UPDATE membership_types SET membership_code = CASE WHEN type = 'junior' THEN 'JNR' ELSE 'SNR' END WHERE membership_code IS NULL OR membership_code = ''");
        $pdo->exec("ALTER TABLE membership_types MODIFY membership_code CHAR(3) NOT NULL DEFAULT 'SNR'");
    }
    $pdo->exec("ALTER TABLE membership_types MODIFY membership_code CHAR(3) NOT NULL DEFAULT 'SNR'");
    $pdo->exec("UPDATE membership_types SET membership_code = CASE membership_code WHEN 'JM' THEN 'JNR' WHEN 'AM' THEN 'ADT' WHEN 'SM' THEN 'SNR' ELSE membership_code END");
}

function deleteMembershipType(?PDO $pdo, int $id, array &$alerts): bool
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }
    try {
        $stmt = $pdo->prepare("DELETE FROM membership_types WHERE id = :id");
        $stmt->execute([':id' => $id]);
        return true;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not delete membership type.'];
        return false;
    }
}

function fetchMemberships(?PDO $pdo): array
{
    if (!$pdo) {
        return defaultMemberships();
    }
    try {
        ensureMembershipTables($pdo);
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS membership_purchases (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                purchased_by_user_id INT UNSIGNED DEFAULT NULL,
                member_id INT UNSIGNED DEFAULT NULL,
                membership_type_id INT UNSIGNED NOT NULL,
                amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                membership_year SMALLINT UNSIGNED NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'active',
                purchased_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX (membership_type_id),
                INDEX (purchased_by_user_id),
                INDEX (member_id)
            )
        ");
        $sql = "
            SELECT
                mp.*,
                mt.name AS membership_name,
                mt.type AS membership_type_key,
                mt.admin_allocation_only,
                mt.membership_code,
                COALESCE(mp.allows_ride_entries_snapshot, mt.allows_ride_entries, 0) AS allows_ride_entries,
                COALESCE(mp.allows_competitive_rides_snapshot, mt.allows_competitive_rides, 0) AS allows_competitive_rides,
                COALESCE(mp.has_voting_rights_snapshot, mt.has_voting_rights, 0) AS has_voting_rights,
                u.email AS user_email,
                TRIM(CONCAT(COALESCE(u.first_name, ''), ' ', COALESCE(u.last_name, ''))) AS user_name,
                m.member_number AS member_number,
                TRIM(CONCAT(COALESCE(m.first_name, ''), ' ', COALESCE(m.last_name, ''))) AS member_name,
                m.dob AS member_dob,
                m.email AS member_email, m.address AS member_address, m.postcode AS member_postcode
            FROM membership_purchases mp
            LEFT JOIN membership_types mt ON mp.membership_type_id = mt.id
            LEFT JOIN users u ON mp.purchased_by_user_id = u.id
            LEFT JOIN people m ON mp.member_id = m.id
            ORDER BY mp.purchased_at DESC
        ";
        $stmt = $pdo->query($sql);
        $rows = $stmt->fetchAll();
        $membershipSettings = getSiteSettings($pdo);
        foreach ($rows as &$row) {
            $row['status'] = membership_status_for_row($row, $membershipSettings);
        }
        return $rows;
    } catch (PDOException $e) {
        return defaultMemberships();
    }
}

function membership_rollover_month_day(array $settings = []): string
{
    $value = (string)($settings['membership_next_year_from'] ?? '11-01');
    return preg_match('/^(0[1-9]|1[0-2])-(0[1-9]|[12]\d|3[01])$/', $value) ? $value : '11-01';
}

function membership_purchase_year(array $settings = [], ?DateTimeInterface $date = null): int
{
    $date = $date ?? new DateTimeImmutable('today');
    return (int)$date->format('Y') + ($date->format('m-d') >= membership_rollover_month_day($settings) ? 1 : 0);
}

/**
 * Annual renewals bought after rollover start giving benefits immediately.
 * A pre-existing early purchase remains dormant until the configured rollover.
 */
function annual_product_effective_from(int $productYear, array $purchase, array $settings = []): DateTimeImmutable
{
    $rollover = new DateTimeImmutable(($productYear - 1) . '-' . membership_rollover_month_day($settings));
    $purchasedAt = trim((string)($purchase['purchased_at'] ?? ''));
    try {
        $purchaseDate = $purchasedAt !== '' ? new DateTimeImmutable($purchasedAt) : $rollover;
    } catch (Throwable $e) {
        $purchaseDate = $rollover;
    }
    return $purchaseDate > $rollover ? $purchaseDate : $rollover;
}

/**
 * Shared eligibility rule for membership and horse-logbook annual products.
 * Default to the current instant; explicit evaluation dates retain their time.
 */
function annual_product_covers_year(array $purchase, string $yearField, int $coveredYear, array $settings = [], ?DateTimeInterface $date = null): bool
{
    if (!in_array(strtolower((string)($purchase['status'] ?? 'active')), ['active', 'pending'], true)) return false;
    $productYear = (int)($purchase[$yearField] ?? 0);
    if ($productYear < 2000 || $coveredYear < 2000) return false;
    $date = $date ?? new DateTimeImmutable('now');
    $effectiveFrom = annual_product_effective_from($productYear, $purchase, $settings);
    if ($date < $effectiveFrom) return false;
    if ($coveredYear === $productYear) return (int)$date->format('Y') <= $productYear;
    return $coveredYear === $productYear - 1 && (int)$date->format('Y') === $coveredYear;
}

function membership_purchase_is_current(array $purchase, array $settings = [], ?DateTimeInterface $date = null): bool
{
    if (!in_array(strtolower((string)($purchase['status'] ?? 'active')), ['active', 'pending'], true)) return false;
    $date = $date ?? new DateTimeImmutable('now');
    return annual_product_covers_year($purchase, 'membership_year', (int)$date->format('Y'), $settings, $date);
}

function membership_status_for_row(array $row, array $settings = []): string
{
    $membershipYear = (int)($row['membership_year'] ?? 0);
    $statusRaw = strtolower(trim((string)($row['status'] ?? '')));
    $statusRaw = in_array($statusRaw, ['active', 'pending', 'expired'], true) ? $statusRaw : 'active';
    if ($membershipYear > 0) {
        if ($statusRaw === 'expired') return 'expired';
        $date = new DateTimeImmutable('now');
        $currentYear = (int)$date->format('Y');
        if (annual_product_covers_year($row, 'membership_year', $currentYear, $settings, $date)) return 'active';
        return $membershipYear > $currentYear ? 'pending' : 'expired';
    }
    return $statusRaw;
}

/** Shared state for annual products that renew from 1 December. */
function annual_renewal_state(int $latestYear, string $itemLabel, string $buyLabel, string $renewLabel, ?DateTimeImmutable $today = null, string $currentLabel = ''): array
{
    $today = $today ?? new DateTimeImmutable('today');
    $currentYear = (int)$today->format('Y');
    $renewalOpens = new DateTimeImmutable($currentYear . '-12-01');
    $renewalIsOpen = $today >= $renewalOpens;
    $requiredYear = $renewalIsOpen ? $currentYear + 1 : $currentYear;

    if ($latestYear <= 0) {
        return ['class'=>'text-danger','icon'=>'fa-solid fa-circle-xmark','label'=>'No ' . strtolower($itemLabel),'title'=>'No ' . strtolower($itemLabel) . ' has been purchased','action_label'=>$buyLabel,'action_enabled'=>true,'action_title'=>$buyLabel];
    }

    $status = $latestYear < $requiredYear
        ? ['class'=>'text-warning','icon'=>'fa-solid fa-triangle-exclamation','label'=>'Renewal due','title'=>$itemLabel . ' renewal is due for ' . $requiredYear]
        : ['class'=>'text-success','icon'=>'fa-solid fa-circle-check','label'=>'Valid','title'=>$itemLabel . ' valid for ' . $latestYear];
    $actionEnabled = $latestYear < $currentYear || ($latestYear === $currentYear && $renewalIsOpen);
    $status['action_label'] = $actionEnabled ? $renewLabel : ($currentLabel !== '' ? $currentLabel : $renewLabel);
    $status['action_enabled'] = $actionEnabled;
    $status['action_title'] = $actionEnabled ? $renewLabel : 'Already valid for ' . $latestYear . '. Renewal opens on 1 December.';
    return $status;
}

/** Only an available existing category can be preselected; never guess a replacement. */
function membership_renewal_type(array $purchase, array $availableTypes): ?array
{
    $id = (int)($purchase['membership_type_id'] ?? 0);
    if ($id <= 0) return null;
    foreach ($availableTypes as $type) {
        if ((int)($type['id'] ?? 0) === $id
            && ($type['status'] ?? '') === 'published'
            && !membershipIsAdminAllocated($type)) return $type;
    }
    return null;
}

function membership_renewal_state(int $latestYear, array $settings = [], ?DateTimeImmutable $today = null): array
{
    $today = $today ?? new DateTimeImmutable('today');
    $requiredYear = membership_purchase_year($settings, $today);
    if ($latestYear <= 0) return ['class'=>'text-danger','icon'=>'fa-solid fa-circle-xmark','label'=>'No membership','title'=>'No membership has been purchased','action_label'=>'Buy Membership','action_enabled'=>true,'action_title'=>'Buy Membership'];
    $valid = $latestYear >= $requiredYear;
    return [
        'class'=>$valid ? 'text-success' : 'text-warning',
        'icon'=>$valid ? 'fa-solid fa-circle-check' : 'fa-solid fa-triangle-exclamation',
        'label'=>$valid ? '[' . $latestYear . ']' : 'Renewal due',
        'title'=>$valid ? 'Membership valid for ' . $latestYear : 'Membership renewal is due for ' . $requiredYear,
        'action_label'=>$valid ? 'Current Member' : 'Renew',
        'action_enabled'=>!$valid,
        'action_title'=>$valid ? 'Already valid for ' . $latestYear . '.' : 'Renew membership',
    ];
}

function saveMembershipPurchase(?PDO $pdo, array $data, array &$alerts): bool
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }

    $typeId = (int)($data['membership_type_id'] ?? 0);
    $purchasedByUserId = isset($data['purchased_by_user_id']) ? (int)$data['purchased_by_user_id'] : null;
    $memberId = isset($data['member_id']) ? (int)$data['member_id'] : null;
    $amount = trim((string)($data['amount'] ?? '0'));
    $membershipYear = (int)($data['membership_year'] ?? 0);
    $status = $data['status'] ?? 'active';

    if ($typeId <= 0 || $membershipYear < 2000 || $membershipYear > 2100) {
        $alerts[] = ['type' => 'danger', 'message' => 'Membership type and year are required.'];
        return false;
    }
    if (!in_array($status, ['active', 'expired', 'pending'], true)) {
        $status = 'active';
    }

    try {
        ensureMembershipTables($pdo);
        $membershipType = fetchMembershipTypeById($pdo, $typeId);
        if (!$membershipType) {
            $alerts[] = ['type' => 'danger', 'message' => 'Membership type not found.'];
            return false;
        }
        if ($memberId && $memberId > 0) {
            $duplicate = $pdo->prepare("SELECT 1 FROM membership_purchases WHERE member_id = :member_id AND membership_year = :membership_year LIMIT 1");
            $duplicate->execute([":member_id" => $memberId, ":membership_year" => $membershipYear]);
            if ($duplicate->fetchColumn()) {
                $alerts[] = ["type" => "warning", "message" => "That member already has a membership for this year."];
                return false;
            }
        }
        if ($memberId && $memberId > 0) {
            // Assign membership number only once a membership purchase exists for this person.
            $assigned = assignMemberNumberIfNeeded($pdo, (int)$memberId, $alerts);
            if (!$assigned && $alerts) {
                return false;
            }
        }
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS membership_purchases (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                purchased_by_user_id INT UNSIGNED DEFAULT NULL,
                member_id INT UNSIGNED DEFAULT NULL,
                membership_type_id INT UNSIGNED NOT NULL,
                amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
                membership_year SMALLINT UNSIGNED NOT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'active',
                purchased_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX (membership_type_id),
                INDEX (purchased_by_user_id),
                INDEX (member_id)
            )
        ");
        $stmt = $pdo->prepare("
            INSERT INTO membership_purchases (purchased_by_user_id, member_id, membership_type_id, membership_year, amount, status, allows_ride_entries_snapshot, allows_competitive_rides_snapshot, has_voting_rights_snapshot, purchased_at, created_at, updated_at)
            VALUES (:purchased_by_user_id, :member_id, :membership_type_id, :membership_year, :amount, :status, :allows_ride_entries_snapshot, :allows_competitive_rides_snapshot, :has_voting_rights_snapshot, NOW(), NOW(), NOW())
        ");
        $stmt->execute([
            ':purchased_by_user_id' => $purchasedByUserId ?: null,
            ':member_id' => $memberId ?: null,
            ':membership_type_id' => $typeId,
            ':membership_year' => $membershipYear,
            ':amount' => $amount,
            ':status' => $status,
            ':allows_ride_entries_snapshot' => !empty($membershipType['allows_ride_entries']) ? 1 : 0,
            ':allows_competitive_rides_snapshot' => !empty($membershipType['allows_competitive_rides']) ? 1 : 0,
            ':has_voting_rights_snapshot' => !empty($membershipType['has_voting_rights']) ? 1 : 0,
        ]);
        return true;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save membership purchase.'];
        return false;
    }
}

function ensureMembershipTables(PDO $pdo): void
{
    ensureSiteSettingsTable($pdo);
    ensureMembershipTypesTable($pdo);
    // People (previously called "members").
    // A person can exist without a membership number; numbers are assigned only once a membership exists.
    // Option B: rename table from `members` → `people` (with best-effort automatic migration).
    try {
        $hasPeople = (bool)($pdo->query("SHOW TABLES LIKE 'people'")->fetchColumn());
        $hasMembers = (bool)($pdo->query("SHOW TABLES LIKE 'members'")->fetchColumn());
        if (!$hasPeople && $hasMembers) {
            // Preferred migration: rename the existing table so IDs remain stable (membership_purchases.member_id stays valid).
            $pdo->exec("RENAME TABLE members TO people");
            $hasPeople = true;
        }
    } catch (PDOException $e) {
        // ignore and fall back to creating `people`.
    }

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS people (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            owner_user_id INT UNSIGNED NOT NULL,
            member_number INT UNSIGNED NULL,
            first_name VARCHAR(120) NOT NULL,
            last_name VARCHAR(120) NOT NULL,
            dob DATE NULL,
            email VARCHAR(255) NULL,
            phone VARCHAR(60) NULL,
            address TEXT NULL,
            postcode VARCHAR(40) NULL,
            junior_or_senior VARCHAR(20) NULL,
            qualification_id INT UNSIGNED NULL,
            emergency_contact_name VARCHAR(255) NULL,
            emergency_contact_phone VARCHAR(60) NULL,
            is_archived TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_member_number (member_number),
            INDEX (owner_user_id),
            INDEX (is_archived)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    ");

    // Normalise schema for upgraded installs (best-effort; safe if already applied).
    try {
        $pdo->exec("ALTER TABLE people MODIFY member_number INT UNSIGNED NULL");
    } catch (PDOException $e) {
        // ignore
    }
    $maybeAddCols = [
        "ALTER TABLE people ADD COLUMN email VARCHAR(255) NULL",
        "ALTER TABLE people ADD COLUMN phone VARCHAR(60) NULL",
        "ALTER TABLE people ADD COLUMN address TEXT NULL",
        "ALTER TABLE people ADD COLUMN postcode VARCHAR(40) NULL",
        "ALTER TABLE people ADD COLUMN junior_or_senior VARCHAR(20) NULL",
        "ALTER TABLE people ADD COLUMN qualification_id INT UNSIGNED NULL",
        "ALTER TABLE people ADD COLUMN emergency_contact_name VARCHAR(255) NULL",
        "ALTER TABLE people ADD COLUMN emergency_contact_phone VARCHAR(60) NULL",
        "ALTER TABLE people ADD COLUMN is_archived TINYINT(1) NOT NULL DEFAULT 0",
    ];
    foreach ($maybeAddCols as $sql) {
        try {
            if (preg_match('/ADD COLUMN ([a-z_]+)/i', $sql, $m)) {
                $col = strtolower($m[1]);
                if ($col !== '' && table_column_exists($pdo, 'people', $col)) {
                    continue;
                }
            }
            $pdo->exec($sql);
        } catch (PDOException $e) {
            // ignore
        }
    }
    // Migrate legacy emergency_contact column into the new named column if present, then drop the old column.
    if (table_column_exists($pdo, 'people', 'emergency_contact')) {
        try {
            if (table_column_exists($pdo, 'people', 'emergency_contact_name')) {
                $pdo->exec("
                    UPDATE people
                    SET emergency_contact_name = COALESCE(emergency_contact_name, emergency_contact)
                    WHERE emergency_contact IS NOT NULL AND emergency_contact_name IS NULL
                ");
            }
            $pdo->exec("ALTER TABLE people DROP COLUMN emergency_contact");
        } catch (PDOException $e) {
            // ignore
        }
    }
    try {
        $pdo->exec("ALTER TABLE people MODIFY dob DATE NULL");
    } catch (PDOException $e) {
        // ignore
    }
    if (!table_index_on_column_exists($pdo, 'people', 'is_archived')) {
        try {
            if (table_index_count($pdo, 'people') < 64) {
                $pdo->exec("ALTER TABLE people ADD INDEX idx_people_is_archived (is_archived)");
            }
        } catch (PDOException $e) {
            // ignore
        }
    }

    // If both tables exist (or rename failed), keep them in sync once to preserve data.
    // This only runs when `people` is empty to avoid overwriting manual changes.
    try {
        $hasMembers = (bool)($pdo->query("SHOW TABLES LIKE 'members'")->fetchColumn());
        if ($hasMembers) {
            $peopleCount = (int)($pdo->query("SELECT COUNT(*) FROM people")->fetchColumn() ?: 0);
            if ($peopleCount === 0) {
                $pdo->exec("
                    INSERT INTO people (id, owner_user_id, member_number, first_name, last_name, dob, created_at, updated_at)
                    SELECT id, owner_user_id, member_number, first_name, last_name, dob, created_at, updated_at
                    FROM members
                ");
            }
        }
    } catch (PDOException $e) {
        // ignore
    }

    // Seed global membership number counter (burned forever). Range: 1000–3000.
    $stmt = $pdo->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'next_member_number' LIMIT 1");
    $stmt->execute();
    $val = $stmt->fetchColumn();
    if ($val === false) {
        $seed = $pdo->prepare("INSERT INTO site_settings (setting_key, setting_value, updated_at) VALUES ('next_member_number', '1000', NOW())");
        $seed->execute();
    }

    // Backwards-compat: migrate membership_purchases.user_id → purchased_by_user_id if needed.
    if (!table_column_exists($pdo, 'membership_purchases', 'purchased_by_user_id')) {
        try {
            $pdo->exec("ALTER TABLE membership_purchases ADD COLUMN purchased_by_user_id INT UNSIGNED DEFAULT NULL");
        } catch (PDOException $e) {
            // ignore
        }
    }
    if (!table_column_exists($pdo, 'membership_purchases', 'member_id')) {
        try {
            $pdo->exec("ALTER TABLE membership_purchases ADD COLUMN member_id INT UNSIGNED DEFAULT NULL");
        } catch (PDOException $e) {
            // ignore
        }
    }
    if ((bool)($pdo->query("SHOW TABLES LIKE 'membership_purchases'")->fetchColumn())) {
        if (!table_index_on_column_exists($pdo, 'membership_purchases', 'membership_year') && table_index_count($pdo, 'membership_purchases') < 64) {
            $pdo->exec("ALTER TABLE membership_purchases ADD INDEX idx_membership_purchases_year (membership_year)");
        }
    }
    if (!table_column_exists($pdo, 'membership_purchases', 'allows_competitive_rides_snapshot')) {
        $pdo->exec("ALTER TABLE membership_purchases ADD COLUMN allows_competitive_rides_snapshot TINYINT(1) NULL DEFAULT NULL");
    }
    if (!table_column_exists($pdo, 'membership_purchases', 'allows_ride_entries_snapshot')) {
        $pdo->exec("ALTER TABLE membership_purchases ADD COLUMN allows_ride_entries_snapshot TINYINT(1) NULL DEFAULT NULL");
    }
    if (!table_column_exists($pdo, 'membership_purchases', 'has_voting_rights_snapshot')) {
        $pdo->exec("ALTER TABLE membership_purchases ADD COLUMN has_voting_rights_snapshot TINYINT(1) NULL DEFAULT NULL");
    }
    if (!table_index_on_column_exists($pdo, 'membership_purchases', 'purchased_by_user_id')) {
        try {
            if (table_index_count($pdo, 'membership_purchases') < 64) {
                $pdo->exec("ALTER TABLE membership_purchases ADD INDEX idx_membership_purchases_purchaser (purchased_by_user_id)");
            }
        } catch (PDOException $e) {
            // ignore
        }
    }
    if (!table_index_on_column_exists($pdo, 'membership_purchases', 'member_id')) {
        try {
            if (table_index_count($pdo, 'membership_purchases') < 64) {
                $pdo->exec("ALTER TABLE membership_purchases ADD INDEX idx_membership_purchases_member (member_id)");
            }
        } catch (PDOException $e) {
            // ignore
        }
    }
    if (table_column_exists($pdo, 'membership_purchases', 'user_id')) {
        try {
            $pdo->exec("UPDATE membership_purchases SET purchased_by_user_id = COALESCE(purchased_by_user_id, user_id) WHERE purchased_by_user_id IS NULL");
        } catch (PDOException $e) {
            // ignore
        }
    }
}

function ensureHorsesTables(?PDO $pdo): void
{
    if (!$pdo) {
        return;
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS horses (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            owner_user_id INT UNSIGNED NOT NULL,
            name VARCHAR(255) NOT NULL,
            logbook_number INT UNSIGNED NULL UNIQUE,
            owner_name VARCHAR(255) NULL,
            dob DATE NULL,
            year_of_birth VARCHAR(10) NULL,
            breed VARCHAR(120) NULL,
            colour VARCHAR(120) NULL,
            qualification_id INT UNSIGNED NULL,
            passport_issuer VARCHAR(32) NULL,
            passport_number VARCHAR(32) NULL,
            sex VARCHAR(20) NULL,
            height_cm INT UNSIGNED NULL,
            flu_vac_date DATE NULL,
            is_archived TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX (owner_user_id),
            INDEX (is_archived)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    ");
    $pdo->exec("INSERT IGNORE INTO site_settings (setting_key, setting_value, updated_at) VALUES ('next_horse_logbook_number', '1001', NOW())");
    // Qualification lookup
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS horse_qualifications (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(120) NOT NULL,
            UNIQUE KEY uniq_name (name)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    ");
    try {
        $seed = $pdo->prepare("INSERT IGNORE INTO horse_qualifications (name) VALUES ('Bronze'), ('Silver'), ('Gold'), ('Platinum'), ('Diamond'), ('None'), ('Other')");
        $seed->execute();
    } catch (PDOException $e) {
        // ignore
    }
    // Backfill columns if missing on upgraded installs.
    $maybeAddCols = [
        "ALTER TABLE horses ADD COLUMN logbook_number INT UNSIGNED NULL UNIQUE",
        "ALTER TABLE horses ADD COLUMN owner_name VARCHAR(255) NULL",
        "ALTER TABLE horses ADD COLUMN qualification_id INT UNSIGNED NULL",
        "ALTER TABLE horses ADD COLUMN passport_issuer VARCHAR(32) NULL",
        "ALTER TABLE horses ADD COLUMN passport_number VARCHAR(32) NULL",
        "ALTER TABLE horses ADD COLUMN sex VARCHAR(20) NULL",
        "ALTER TABLE horses ADD COLUMN height_cm INT UNSIGNED NULL",
        "ALTER TABLE horses ADD COLUMN flu_vac_date DATE NULL",
    ];
    foreach ($maybeAddCols as $sql) {
        try {
            if (preg_match('/ADD COLUMN ([a-z_]+)/i', $sql, $m)) {
                $col = strtolower($m[1]);
                if ($col !== '' && table_column_exists($pdo, 'horses', $col)) {
                    continue;
                }
            }
            $pdo->exec($sql);
        } catch (PDOException $e) {
            // ignore
        }
    }
}

function ensureShareTables(?PDO $pdo): void
{
    if (!$pdo) {
        return;
    }
    ensureMembershipTables($pdo);
    ensureHorsesTables($pdo);

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS share_requests (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            entity_type VARCHAR(20) NOT NULL,
            entity_id INT UNSIGNED NOT NULL,
            created_by_user_id INT UNSIGNED NOT NULL,
            target_user_id INT UNSIGNED NULL,
            target_email VARCHAR(255) NULL,
            code VARCHAR(40) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            expires_at DATETIME NULL,
            accepted_at DATETIME NULL,
            accepted_by_user_id INT UNSIGNED NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_share_code (code),
            INDEX idx_share_entity (entity_type, entity_id),
            INDEX idx_share_creator (created_by_user_id),
            INDEX idx_share_target (target_user_id),
            INDEX idx_share_status (status)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_person_links (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            person_id INT UNSIGNED NOT NULL,
            permission VARCHAR(40) NOT NULL DEFAULT 'select_only',
            status VARCHAR(20) NOT NULL DEFAULT 'approved',
            created_from_request_id INT UNSIGNED NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            revoked_at DATETIME NULL,
            revoked_by_user_id INT UNSIGNED NULL,
            UNIQUE KEY uniq_user_person (user_id, person_id),
            INDEX idx_person_link (person_id),
            INDEX idx_person_link_status (status)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    ");

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS user_horse_links (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            user_id INT UNSIGNED NOT NULL,
            horse_id INT UNSIGNED NOT NULL,
            permission VARCHAR(40) NOT NULL DEFAULT 'select_only',
            status VARCHAR(20) NOT NULL DEFAULT 'approved',
            created_from_request_id INT UNSIGNED NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            revoked_at DATETIME NULL,
            revoked_by_user_id INT UNSIGNED NULL,
            UNIQUE KEY uniq_user_horse (user_id, horse_id),
            INDEX idx_horse_link (horse_id),
            INDEX idx_horse_link_status (status)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    ");
}

function fetchMembersForUser(?PDO $pdo, int $ownerUserId, bool $includeArchived = false): array
{
    if (!$pdo || $ownerUserId <= 0) {
        return [];
    }
    ensureShareTables($pdo);
    // Hide archived people from standard user pickers by default.
    $ownedWhere = $includeArchived ? '' : ' AND is_archived = 0';
    $stmt = $pdo->prepare("
        SELECT
            id,
            owner_user_id,
            member_number,
            first_name,
            last_name,
            dob,
            email,
            phone,
            address,
            postcode,
            junior_or_senior,
            qualification_id,
            emergency_contact_name,
            emergency_contact_phone,
            is_archived,
            0 AS is_linked,
            'owner' AS link_permission
        FROM people
        WHERE owner_user_id = :uid{$ownedWhere}
        ORDER BY last_name ASC, first_name ASC, id ASC
    ");
    $stmt->execute([':uid' => $ownerUserId]);
    $rows = $stmt->fetchAll() ?: [];

    $linkedWhere = $includeArchived ? '' : ' AND p.is_archived = 0';
    $stmt = $pdo->prepare("
        SELECT
            p.id,
            p.owner_user_id,
            p.member_number,
            p.first_name,
            p.last_name,
            NULL AS dob,
            p.email,
            NULL AS phone,
            NULL AS address,
            NULL AS postcode,
            p.junior_or_senior,
            p.qualification_id,
            NULL AS emergency_contact_name,
            NULL AS emergency_contact_phone,
            p.is_archived,
            1 AS is_linked,
            upl.permission AS link_permission
        FROM user_person_links upl
        JOIN people p ON p.id = upl.person_id
        WHERE upl.user_id = :uid
          AND upl.status = 'approved'
          AND upl.revoked_at IS NULL
          AND p.owner_user_id <> :uid
          {$linkedWhere}
        ORDER BY p.last_name ASC, p.first_name ASC, p.id ASC
    ");
    $stmt->execute([':uid' => $ownerUserId]);
    foreach (($stmt->fetchAll() ?: []) as $row) {
        $rows[] = $row;
    }
    return $rows;
}

function fetchHorsesForUser(?PDO $pdo, int $ownerUserId, bool $includeArchived = false): array
{
    if (!$pdo || $ownerUserId <= 0) {
        return [];
    }
    ensureShareTables($pdo);
    $where = $includeArchived ? '' : ' AND is_archived = 0';
    $stmt = $pdo->prepare("
        SELECT id, owner_user_id, logbook_number, name, owner_name, dob, year_of_birth, breed, colour, qualification_id, passport_issuer, passport_number, sex, height_cm, flu_vac_date, is_archived, 0 AS is_linked, 'owner' AS link_permission
        FROM horses
        WHERE owner_user_id = :uid
          AND id <> 1{$where}
        ORDER BY name ASC, id ASC
    ");
    $stmt->execute([':uid' => $ownerUserId]);
    $rows = $stmt->fetchAll() ?: [];

    $linkedWhere = $includeArchived ? '' : ' AND h.is_archived = 0';
    $stmt = $pdo->prepare("
        SELECT
            h.id,
            h.owner_user_id,
            h.name,
            h.logbook_number,
            NULL AS dob,
            NULL AS year_of_birth,
            NULL AS breed,
            NULL AS colour,
            h.qualification_id,
            NULL AS passport_issuer,
            NULL AS passport_number,
            NULL AS sex,
            NULL AS height_cm,
            NULL AS flu_vac_date,
            h.is_archived,
            1 AS is_linked,
            uhl.permission AS link_permission
        FROM user_horse_links uhl
        JOIN horses h ON h.id = uhl.horse_id
        WHERE uhl.user_id = :uid
          AND uhl.status = 'approved'
          AND uhl.revoked_at IS NULL
          AND h.owner_user_id <> :uid
          AND h.id <> 1
          {$linkedWhere}
        ORDER BY h.name ASC, h.id ASC
    ");
    $stmt->execute([':uid' => $ownerUserId]);
    foreach (($stmt->fetchAll() ?: []) as $row) {
        $rows[] = $row;
    }
    return $rows;
}

function fetchPersonForUserById(?PDO $pdo, int $ownerUserId, int $personId): ?array
{
    if (!$pdo || $ownerUserId <= 0 || $personId <= 0) {
        return null;
    }
    ensureShareTables($pdo);
    $stmt = $pdo->prepare("
        SELECT
            id,
            owner_user_id,
            member_number,
            first_name,
            last_name,
            dob,
            email,
            general_email_opt_in,
            ride_notice_opt_in,
            renewal_reminder_opt_in,
            phone,
            address,
            postcode,
            junior_or_senior,
            qualification_id,
            emergency_contact_name,
            emergency_contact_phone,
            is_archived,
            0 AS is_linked,
            'owner' AS link_permission
        FROM people
        WHERE id = :id AND owner_user_id = :uid
        LIMIT 1
    ");
    $stmt->execute([':id' => $personId, ':uid' => $ownerUserId]);
    $row = $stmt->fetch();
    if ($row) {
        return $row;
    }
    $stmt = $pdo->prepare("
        SELECT
            p.id,
            p.owner_user_id,
            p.member_number,
            p.first_name,
            p.last_name,
            NULL AS dob,
            p.email,
            NULL AS phone,
            NULL AS address,
            NULL AS postcode,
            p.junior_or_senior,
            p.qualification_id,
            NULL AS emergency_contact_name,
            NULL AS emergency_contact_phone,
            p.is_archived,
            1 AS is_linked,
            upl.permission AS link_permission
        FROM user_person_links upl
        JOIN people p ON p.id = upl.person_id
        WHERE upl.user_id = :uid
          AND upl.person_id = :id
          AND upl.status = 'approved'
          AND upl.revoked_at IS NULL
        LIMIT 1
    ");
    $stmt->execute([':id' => $personId, ':uid' => $ownerUserId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function fetchHorseForUserById(?PDO $pdo, int $ownerUserId, int $horseId): ?array
{
    if (!$pdo || $ownerUserId <= 0 || $horseId <= 0) {
        return null;
    }
    ensureShareTables($pdo);
    $stmt = $pdo->prepare("
        SELECT id, owner_user_id, name, owner_name, dob, year_of_birth, breed, colour, qualification_id, passport_issuer, passport_number, sex, height_cm, flu_vac_date, is_archived, 0 AS is_linked, 'owner' AS link_permission
        FROM horses
        WHERE id = :id AND owner_user_id = :uid
        LIMIT 1
    ");
    $stmt->execute([':id' => $horseId, ':uid' => $ownerUserId]);
    $row = $stmt->fetch();
    if ($row) {
        return $row;
    }
    $stmt = $pdo->prepare("
        SELECT
            h.id,
            h.owner_user_id,
            h.name,
            NULL AS dob,
            NULL AS year_of_birth,
            NULL AS breed,
            NULL AS colour,
            h.qualification_id,
            NULL AS passport_issuer,
            NULL AS passport_number,
            NULL AS sex,
            NULL AS height_cm,
            NULL AS flu_vac_date,
            h.is_archived,
            1 AS is_linked,
            uhl.permission AS link_permission
        FROM user_horse_links uhl
        JOIN horses h ON h.id = uhl.horse_id
        WHERE uhl.user_id = :uid
          AND uhl.horse_id = :id
          AND uhl.status = 'approved'
          AND uhl.revoked_at IS NULL
        LIMIT 1
    ");
    $stmt->execute([':id' => $horseId, ':uid' => $ownerUserId]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function savePersonForUser(?PDO $pdo, int $ownerUserId, array $data, array &$alerts, ?int $personId = null, bool $schemaPrepared = false): ?int
{
    $data=normalise_postcode_fields($data);
    if (!$pdo || $ownerUserId <= 0) {
        $alerts[] = ['type' => 'danger', 'message' => 'Login required.'];
        return null;
    }
    if (!$schemaPrepared) {
        ensureMembershipTables($pdo);
        if (function_exists('ensureEmailCampaignTables')) ensureEmailCampaignTables($pdo);
    }

    $firstName = trim((string)($data['first_name'] ?? ''));
    $lastName = trim((string)($data['last_name'] ?? ''));
    $dob = trim((string)($data['dob'] ?? ''));
    $email = trim((string)($data['email'] ?? ''));
    $generalOptIn = !empty($data['ride_notice_opt_in']) ? 1 : 0;
    $rideNoticeOptIn = !empty($data['ride_notice_opt_in']) ? 1 : 0;
    $renewalReminderOptIn = !empty($data['ride_notice_opt_in']) ? 1 : 0;
    $phone = trim((string)($data['phone'] ?? ''));
    $address = trim((string)($data['address'] ?? ''));
    $postcode = trim((string)($data['postcode'] ?? ''));
    $juniorSenior = trim((string)($data['junior_or_senior'] ?? ''));
    $qualificationId = isset($data['qualification_id']) ? (int)$data['qualification_id'] : null;
    $emergencyName = trim((string)($data['emergency_contact_name'] ?? ''));
    $emergencyPhone = trim((string)($data['emergency_contact_phone'] ?? ''));
    if (!in_array($juniorSenior, ['Junior', 'Senior'], true)) {
        $juniorSenior = '';
    }
    $requireContactDetails = !empty($data['require_contact_details']);

    if ($firstName === '' || $lastName === '') {
        $alerts[] = ['type' => 'danger', 'message' => 'First name and last name are required.'];
        return null;
    }
    $dobValue = null;
    $dobDate = null;
    if ($dob !== '') {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $dob);
        if ($dobError = rider_birth_date_error($dob)) {
            $alerts[] = ['type' => 'danger', 'field' => 'dob', 'message' => $dobError];
            return null;
        }
        $dobValue = $dt->format('Y-m-d');
        $dobDate = $dt;
    }
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $alerts[] = ['type' => 'danger', 'message' => 'Email must be a valid address.'];
        return null;
    }
    if ($requireContactDetails) {
        if ($address === '' || $postcode === '') {
            $alerts[] = ['type' => 'danger', 'message' => 'Address and postcode are required.'];
            return null;
        }
        if ($phone === '') {
            $alerts[] = ['type' => 'danger', 'message' => 'Phone number is required.'];
            return null;
        }
        if ($emergencyName === '' || $emergencyPhone === '') {
            $alerts[] = ['type' => 'danger', 'message' => 'Emergency contact name and phone are required.'];
            return null;
        }
    }
    if ($juniorSenior === 'Junior' && $dobValue === null) {
        $alerts[] = ['type' => 'danger', 'message' => 'Date of birth is required for juniors.'];
        return null;
    }
    if ($dobDate) {
        $cutoff = new DateTimeImmutable(date('Y') . '-01-01');
        $age = $dobDate->diff($cutoff)->y;
        if ($age < 18) {
            $wasChangedToJunior = $juniorSenior === 'Senior' || !empty($data['junior_senior_auto_corrected']);
            $juniorSenior = 'Junior';
            if ($wasChangedToJunior) {
                $alerts[] = ['type' => 'danger', 'non_blocking' => true, 'message' => 'This person has been saved as Junior because their date of birth makes them under 18 on 1 January ' . $cutoff->format('Y') . '.'];
            }
        }
    }

    try {
        if ($personId && $personId > 0) {
            $stmt = $pdo->prepare("
                UPDATE people
                SET first_name = :first_name,
                    last_name = :last_name,
                    dob = :dob,
                    email = :email,
                    general_email_opt_in = :general_opt_in,
                    ride_notice_opt_in = :ride_notice_opt_in,
                    renewal_reminder_opt_in = :renewal_opt_in,
                    phone = :phone,
                    address = :address,
                    postcode = :postcode,
                    junior_or_senior = :junior_senior,
                    qualification_id = :qualification_id,
                    emergency_contact_name = :emergency_name,
                    emergency_contact_phone = :emergency_phone,
                    updated_at = NOW()
                WHERE id = :id AND owner_user_id = :uid
                LIMIT 1
            ");
            $stmt->execute([
                ':first_name' => $firstName,
                ':last_name' => $lastName,
                ':dob' => $dobValue,
                ':email' => $email !== '' ? $email : null,
                ':general_opt_in' => $generalOptIn,
                ':ride_notice_opt_in' => $rideNoticeOptIn,
                ':renewal_opt_in' => $renewalReminderOptIn,
                ':phone' => $phone !== '' ? $phone : null,
                ':address' => $address !== '' ? $address : null,
                ':postcode' => $postcode !== '' ? $postcode : null,
                ':junior_senior' => $juniorSenior !== '' ? $juniorSenior : null,
                ':qualification_id' => $qualificationId ?: null,
                ':emergency_name' => $emergencyName !== '' ? $emergencyName : null,
                ':emergency_phone' => $emergencyPhone !== '' ? $emergencyPhone : null,
                ':id' => $personId,
                ':uid' => $ownerUserId,
            ]);
            return $personId;
        }

        $stmt = $pdo->prepare("
            INSERT INTO people (owner_user_id, member_number, first_name, last_name, dob, email, general_email_opt_in, ride_notice_opt_in, renewal_reminder_opt_in, phone, address, postcode, junior_or_senior, qualification_id, emergency_contact_name, emergency_contact_phone, is_archived, created_at, updated_at)
            VALUES (:uid, NULL, :first_name, :last_name, :dob, :email, :general_opt_in, :ride_notice_opt_in, :renewal_opt_in, :phone, :address, :postcode, :junior_senior, :qualification_id, :emergency_name, :emergency_phone, 0, NOW(), NOW())
        ");
        $stmt->execute([
            ':uid' => $ownerUserId,
            ':first_name' => $firstName,
            ':last_name' => $lastName,
            ':dob' => $dobValue,
            ':email' => $email !== '' ? $email : null,
            ':general_opt_in' => $generalOptIn,
            ':ride_notice_opt_in' => $rideNoticeOptIn,
            ':renewal_opt_in' => $renewalReminderOptIn,
            ':phone' => $phone !== '' ? $phone : null,
            ':address' => $address !== '' ? $address : null,
            ':postcode' => $postcode !== '' ? $postcode : null,
            ':junior_senior' => $juniorSenior !== '' ? $juniorSenior : null,
            ':qualification_id' => $qualificationId ?: null,
            ':emergency_name' => $emergencyName !== '' ? $emergencyName : null,
            ':emergency_phone' => $emergencyPhone !== '' ? $emergencyPhone : null,
        ]);
        return (int)$pdo->lastInsertId();
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save person.'];
        return null;
    }
}

function archivePersonForUser(?PDO $pdo, int $ownerUserId, int $personId, array &$alerts): bool
{
    if (!$pdo || $ownerUserId <= 0 || $personId <= 0) {
        return false;
    }
    ensureMembershipTables($pdo);
    try {
        $stmt = $pdo->prepare("UPDATE people SET is_archived = 1, updated_at = NOW() WHERE id = :id AND owner_user_id = :uid LIMIT 1");
        $stmt->execute([':id' => $personId, ':uid' => $ownerUserId]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not archive person.'];
        return false;
    }
}

/** Field-level errors for the owned horse logbook registration/renewal form. */
function horseLogbookFormErrors(array $data, array $qualifications, bool $qualificationOnly = false): array
{
    $fields = ['name'=>'Horse name', 'breed'=>'Breed', 'colour'=>'Colour', 'sex'=>'Sex',
        'height_cm'=>'Height', 'qualification_id'=>'Qualification', 'year_of_birth'=>'Year of birth',
        'passport_number'=>'Passport number', 'owner_name'=>'Owner name'];
    if ($qualificationOnly) $fields = ['qualification_id'=>'Qualification'];
    $errors = [];
    foreach ($fields as $field=>$label) if (trim((string)($data[$field] ?? '')) === '') $errors[$field] = $label . ' is required.';
    $ids = array_map(static fn(array $row): int => (int)$row['id'], array_filter($qualifications,
        static fn(array $row): bool => !in_array(strtolower(trim((string)$row['name'])), ['platinum','diamond'], true)));
    if (!isset($errors['qualification_id']) && !in_array((int)($data['qualification_id'] ?? 0), $ids, true)) $errors['qualification_id'] = 'Select a valid qualification.';
    if (!$qualificationOnly) {
        foreach (['name'=>255, 'owner_name'=>255, 'breed'=>120, 'colour'=>120, 'passport_number'=>32] as $field=>$limit) {
            if (mb_strlen((string)($data[$field] ?? '')) > $limit) $errors[$field] = $fields[$field] . ' must be ' . $limit . ' characters or fewer.';
        }
        if (!isset($errors['sex']) && !in_array($data['sex'], ['Mare','Gelding','Stallion'], true)) $errors['sex'] = 'Select Mare, Gelding or Stallion.';
        if (!isset($errors['height_cm']) && (!ctype_digit((string)$data['height_cm']) || (int)$data['height_cm'] <= 0)) $errors['height_cm'] = 'Select a valid height.';
        if (!isset($errors['year_of_birth']) && (!birth_year_is_valid((string)$data['year_of_birth']) || (int)$data['year_of_birth'] < 1980)) $errors['year_of_birth'] = 'Enter a birth year from 1980 to the current year.';
    }
    return $errors;
}

function horseLogbookDetailsAreValid(?PDO $pdo, array $data, array &$alerts): bool
{
    $fields = ['name' => 'Horse name', 'owner_name' => 'Owner name', 'breed' => 'Breed',
        'colour' => 'Colour', 'sex' => 'Sex', 'height_cm' => 'Height',
        'qualification_id' => 'Qualification', 'year_of_birth' => 'Year of birth',
        'passport_number' => 'Passport number'];
    foreach ($fields as $field => $label) {
        if (trim((string)($data[$field] ?? '')) === '') {
            $alerts[] = ['type' => 'danger', 'message' => $label . ' is required.'];
        }
    }
    $qualificationIds = array_map(static fn(array $row): int => (int)$row['id'], fetchHorseQualifications($pdo));
    if (!in_array((int)($data['qualification_id'] ?? 0), $qualificationIds, true)) {
        $alerts[] = ['type' => 'danger', 'message' => 'Select a valid qualification.'];
    }
    foreach (['name' => 255, 'owner_name' => 255, 'breed' => 120, 'colour' => 120, 'passport_number' => 32] as $field => $limit) {
        if (mb_strlen((string)($data[$field] ?? '')) > $limit) {
            $alerts[] = ['type' => 'danger', 'message' => $fields[$field] . ' is too long.'];
        }
    }
    return !$alerts;
}

function saveHorseForUser(?PDO $pdo, int $ownerUserId, array $data, array &$alerts, ?int $horseId = null): ?int
{
    if (!$pdo || $ownerUserId <= 0) {
        $alerts[] = ['type' => 'danger', 'message' => 'Login required.'];
        return null;
    }
    ensureHorsesTables($pdo);

    $name = trim((string)($data['name'] ?? ''));
    $ownerName = trim((string)($data['owner_name'] ?? ''));
    $dob = trim((string)($data['dob'] ?? ''));
    $yearOfBirth = trim((string)($data['year_of_birth'] ?? ''));
    $breed = trim((string)($data['breed'] ?? ''));
    $colour = trim((string)($data['colour'] ?? ''));
    $qualificationId = isset($data['qualification_id']) ? (int)$data['qualification_id'] : null;
    $passportIssuer = trim((string)($data['passport_issuer'] ?? ''));
    $passportNumber = trim((string)($data['passport_number'] ?? ''));
    $sex = trim((string)($data['sex'] ?? ''));
    $height = trim((string)($data['height_cm'] ?? ''));
    $fluVacDate = trim((string)($data['flu_vac_date'] ?? ''));

    if ($name === '') {
        $alerts[] = ['type' => 'danger', 'message' => 'Horse name is required.'];
        return null;
    }
    if ($yearOfBirth !== '' && !birth_year_is_valid($yearOfBirth)) {
        $alerts[] = ['type' => 'danger', 'message' => 'Horse year of birth must be a valid year and cannot be in the future.'];
        return null;
    }
    $dobValue = null;
    if ($dob !== '') {
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $dob);
        if (!$dt || !birth_date_is_valid($dob)) {
            $alerts[] = ['type' => 'danger', 'message' => 'Horse date of birth must be a valid date and cannot be in the future.'];
            return null;
        }
        $dobValue = $dt->format('Y-m-d');
    }

    $allowedSexes = ['Mare', 'Gelding', 'Stallion'];
    if ($sex !== '' && !in_array($sex, $allowedSexes, true)) {
        $alerts[] = ['type' => 'danger', 'message' => 'Sex must be Mare, Gelding, or Stallion.'];
        return null;
    }
    $heightValue = null;
    if ($height !== '') {
        $heightValue = (int)$height;
        if ($heightValue <= 0) {
            $alerts[] = ['type' => 'danger', 'message' => 'Height must be a positive number (cm).'];
            return null;
        }
    }
    $fluVacValue = null;
    if ($fluVacDate !== '') {
        $dt = DateTimeImmutable::createFromFormat('Y-m-d', $fluVacDate);
        if (!$dt) {
            $alerts[] = ['type' => 'danger', 'message' => 'Flu vaccination date must be in YYYY-MM-DD format.'];
            return null;
        }
        $fluVacValue = $dt->format('Y-m-d');
    }

    try {
        if ($horseId && $horseId > 0) {
            $stmt = $pdo->prepare("
                UPDATE horses
                SET name = :name,
                    owner_name = :owner_name,
                    dob = :dob,
                    year_of_birth = :yob,
                    breed = :breed,
                    colour = :colour,
                    qualification_id = :qualification_id,
                    passport_issuer = :passport_issuer,
                    passport_number = :passport_number,
                    sex = :sex,
                    height_cm = :height_cm,
                    flu_vac_date = :flu_vac_date,
                    updated_at = NOW()
                WHERE id = :id AND owner_user_id = :uid
                LIMIT 1
            ");
            $stmt->execute([
                ':name' => $name,
                ':owner_name' => $ownerName !== '' ? $ownerName : null,
                ':dob' => $dobValue,
                ':yob' => $yearOfBirth !== '' ? $yearOfBirth : null,
                ':breed' => $breed !== '' ? $breed : null,
                ':colour' => $colour !== '' ? $colour : null,
                ':qualification_id' => $qualificationId ?: null,
                ':passport_issuer' => $passportIssuer !== '' ? $passportIssuer : null,
                ':passport_number' => $passportNumber !== '' ? $passportNumber : null,
                ':sex' => $sex !== '' ? $sex : null,
                ':height_cm' => $heightValue,
                ':flu_vac_date' => $fluVacValue,
                ':id' => $horseId,
                ':uid' => $ownerUserId,
            ]);
            return $horseId;
        }

        $stmt = $pdo->prepare("
            INSERT INTO horses (owner_user_id, name, owner_name, dob, year_of_birth, breed, colour, qualification_id, passport_issuer, passport_number, sex, height_cm, flu_vac_date, is_archived, created_at, updated_at)
            VALUES (:uid, :name, :owner_name, :dob, :yob, :breed, :colour, :qualification_id, :passport_issuer, :passport_number, :sex, :height_cm, :flu_vac_date, 0, NOW(), NOW())
        ");
        $stmt->execute([
            ':uid' => $ownerUserId,
            ':name' => $name,
                ':owner_name' => $ownerName !== '' ? $ownerName : null,
            ':dob' => $dobValue,
            ':yob' => $yearOfBirth !== '' ? $yearOfBirth : null,
            ':breed' => $breed !== '' ? $breed : null,
            ':colour' => $colour !== '' ? $colour : null,
            ':qualification_id' => $qualificationId ?: null,
            ':passport_issuer' => $passportIssuer !== '' ? $passportIssuer : null,
            ':passport_number' => $passportNumber !== '' ? $passportNumber : null,
            ':sex' => $sex !== '' ? $sex : null,
            ':height_cm' => $heightValue,
            ':flu_vac_date' => $fluVacValue,
        ]);
        return (int)$pdo->lastInsertId();
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save horse.'];
        return null;
    }
}

function archiveHorseForUser(?PDO $pdo, int $ownerUserId, int $horseId, array &$alerts): bool
{
    if (!$pdo || $ownerUserId <= 0 || $horseId <= 0) {
        return false;
    }
    ensureHorsesTables($pdo);
    try {
        $stmt = $pdo->prepare("UPDATE horses SET is_archived = 1, updated_at = NOW() WHERE id = :id AND owner_user_id = :uid LIMIT 1");
        $stmt->execute([':id' => $horseId, ':uid' => $ownerUserId]);
        return $stmt->rowCount() > 0;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not archive horse.'];
        return false;
    }
}

function shareEntityLabel(?PDO $pdo, string $entityType, int $entityId): string
{
    if (!$pdo || $entityId <= 0) {
        return ucfirst($entityType);
    }
    if ($entityType === 'person') {
        $stmt = $pdo->prepare("SELECT first_name, last_name FROM people WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $entityId]);
        $row = $stmt->fetch();
        $label = $row ? trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? '')) : '';
        return $label !== '' ? $label : 'Person #' . $entityId;
    }
    if ($entityType === 'horse') {
        $stmt = $pdo->prepare("SELECT name FROM horses WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $entityId]);
        $name = trim((string)($stmt->fetchColumn() ?: ''));
        return $name !== '' ? $name : 'Horse #' . $entityId;
    }
    return ucfirst($entityType) . ' #' . $entityId;
}

function userDisplayName(array $user): string
{
    $name = trim((string)($user['first_name'] ?? '') . ' ' . (string)($user['last_name'] ?? ''));
    return $name !== '' ? $name : (string)($user['email'] ?? 'A user');
}

function personRecordType(array $person, array $currentUser = []): string
{
    if (!empty($person['is_linked'])) {
        return 'linked';
    }
    $personEmail = strtolower(trim((string)($person['email'] ?? '')));
    $userEmail = strtolower(trim((string)($currentUser['email'] ?? '')));
    if ($personEmail !== '' && $userEmail !== '' && $personEmail === $userEmail) {
        return 'user';
    }
    return 'person';
}

function personRecordTypeIcon(string $type): string
{
    if ($type === 'linked') {
        return 'fa-solid fa-link';
    }
    if ($type === 'user') {
        return 'fa-solid fa-user';
    }
    return 'fa-solid fa-user-plus';
}

function personRecordTypeMarker(string $type): string
{
    if ($type === 'linked') {
        return '[Linked]';
    }
    if ($type === 'user') {
        return '[You]';
    }
    return '[Person]';
}

function findShareTargetUser(?PDO $pdo, string $identifier): ?array
{
    if (!$pdo) {
        return null;
    }
    $identifier = trim($identifier);
    if ($identifier === '') {
        return null;
    }
    if (filter_var($identifier, FILTER_VALIDATE_EMAIL)) {
        $stmt = $pdo->prepare("SELECT id, email, first_name, last_name FROM users WHERE LOWER(email) = LOWER(:email) LIMIT 1");
        $stmt->execute([':email' => $identifier]);
        $row = $stmt->fetch();
        return $row ?: null;
    }
    if (ctype_digit($identifier)) {
        $stmt = $pdo->prepare("
            SELECT u.id, u.email, u.first_name, u.last_name
            FROM people p
            JOIN users u ON u.id = p.owner_user_id
            WHERE p.member_number = :member_number
            LIMIT 1
        ");
        $stmt->execute([':member_number' => (int)$identifier]);
        $row = $stmt->fetch();
        return $row ?: null;
    }
    return null;
}

function generateShareCode(PDO $pdo): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    do {
        $code = '';
        for ($i = 0; $i < 10; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $stmt = $pdo->prepare("SELECT id FROM share_requests WHERE code = :code LIMIT 1");
        $stmt->execute([':code' => $code]);
    } while ($stmt->fetchColumn());
    return $code;
}

function userCanShareEntity(?PDO $pdo, int $userId, string $entityType, int $entityId): bool
{
    if (!$pdo || $userId <= 0 || $entityId <= 0) {
        return false;
    }
    if ($entityType === 'person') {
        $stmt = $pdo->prepare("SELECT id FROM people WHERE id = :id AND owner_user_id = :uid AND is_archived = 0 LIMIT 1");
    } elseif ($entityType === 'horse') {
        $stmt = $pdo->prepare("SELECT id FROM horses WHERE id = :id AND owner_user_id = :uid AND is_archived = 0 LIMIT 1");
    } else {
        return false;
    }
    $stmt->execute([':id' => $entityId, ':uid' => $userId]);
    return (bool)$stmt->fetchColumn();
}

function createExternalShareCode(?PDO $pdo, int $userId, string $entityType, int $entityId, array &$alerts): ?array
{
    if (!$pdo || $userId <= 0) {
        $alerts[] = ['type' => 'danger', 'message' => 'Login required.'];
        return null;
    }
    ensureShareTables($pdo);
    if (!in_array($entityType, ['person', 'horse'], true) || !userCanShareEntity($pdo, $userId, $entityType, $entityId)) {
        $alerts[] = ['type' => 'danger', 'message' => 'You can only share records you manage.'];
        return null;
    }
    $expiresAt = (new DateTimeImmutable('+14 days'))->format('Y-m-d H:i:s');
    try {
        $stmt = $pdo->prepare("
            INSERT INTO share_requests (entity_type, entity_id, created_by_user_id, target_user_id, target_email, code, status, expires_at, created_at, updated_at)
            VALUES (:entity_type, :entity_id, :created_by, NULL, NULL, :code, 'pending', :expires_at, NOW(), NOW())
        ");
        $stmt->execute([
            ':entity_type' => $entityType,
            ':entity_id' => $entityId,
            ':created_by' => $userId,
            ':code' => generateShareCode($pdo),
            ':expires_at' => $expiresAt,
        ]);
        return fetchShareRequestById($pdo, (int)$pdo->lastInsertId());
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not create share code.'];
        return null;
    }
}

function createShareRequest(?PDO $pdo, int $userId, string $entityType, int $entityId, string $recipient, array &$alerts): ?array
{
    if (!$pdo || $userId <= 0) {
        $alerts[] = ['type' => 'danger', 'message' => 'Login required.'];
        return null;
    }
    ensureShareTables($pdo);
    if (!in_array($entityType, ['person', 'horse'], true) || !userCanShareEntity($pdo, $userId, $entityType, $entityId)) {
        $alerts[] = ['type' => 'danger', 'message' => 'You can only share records you manage.'];
        return null;
    }
    $recipient = trim($recipient);
    if ($recipient === '') {
        $alerts[] = ['type' => 'danger', 'message' => 'Enter a recipient email address or member number.'];
        return null;
    }

    $targetUser = findShareTargetUser($pdo, $recipient);
    if ($targetUser && (int)$targetUser['id'] === $userId) {
        $alerts[] = ['type' => 'warning', 'message' => 'That record is already on your account.'];
        return null;
    }
    if ($targetUser) {
        $targetUserId = (int)$targetUser['id'];
        if ($entityType === 'person') {
            $stmt = $pdo->prepare("SELECT id FROM user_person_links WHERE user_id = :uid AND person_id = :entity_id AND status = 'approved' AND revoked_at IS NULL LIMIT 1");
        } else {
            $stmt = $pdo->prepare("SELECT id FROM user_horse_links WHERE user_id = :uid AND horse_id = :entity_id AND status = 'approved' AND revoked_at IS NULL LIMIT 1");
        }
        $stmt->execute([':uid' => $targetUserId, ':entity_id' => $entityId]);
        if ($stmt->fetchColumn()) {
            $alerts[] = ['type' => 'warning', 'message' => 'That user already has access.'];
            return null;
        }
        $stmt = $pdo->prepare("
            SELECT id
            FROM share_requests
            WHERE entity_type = :entity_type
              AND entity_id = :entity_id
              AND target_user_id = :target_user_id
              AND status = 'pending'
              AND (expires_at IS NULL OR expires_at >= NOW())
            LIMIT 1
        ");
        $stmt->execute([
            ':entity_type' => $entityType,
            ':entity_id' => $entityId,
            ':target_user_id' => $targetUserId,
        ]);
        if ($stmt->fetchColumn()) {
            $alerts[] = ['type' => 'warning', 'message' => 'That user already has a pending share request.'];
            return null;
        }
    }

    $expiresAt = (new DateTimeImmutable('+14 days'))->format('Y-m-d H:i:s');
    $targetEmail = filter_var($recipient, FILTER_VALIDATE_EMAIL) ? strtolower($recipient) : null;
    $code = $targetUser ? null : generateShareCode($pdo);

    try {
        $stmt = $pdo->prepare("
            INSERT INTO share_requests (entity_type, entity_id, created_by_user_id, target_user_id, target_email, code, status, expires_at, created_at, updated_at)
            VALUES (:entity_type, :entity_id, :created_by, :target_user, :target_email, :code, 'pending', :expires_at, NOW(), NOW())
        ");
        $stmt->execute([
            ':entity_type' => $entityType,
            ':entity_id' => $entityId,
            ':created_by' => $userId,
            ':target_user' => $targetUser ? (int)$targetUser['id'] : null,
            ':target_email' => $targetEmail,
            ':code' => $code,
            ':expires_at' => $expiresAt,
        ]);
        $id = (int)$pdo->lastInsertId();
        $request = fetchShareRequestById($pdo, $id);
        if ($request && $targetEmail && $code) {
            sendShareCodeEmail($pdo, $request);
        }
        return $request;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not create share request.'];
        return null;
    }
}

function fetchShareRequestById(?PDO $pdo, int $requestId): ?array
{
    if (!$pdo || $requestId <= 0) {
        return null;
    }
    ensureShareTables($pdo);
    $stmt = $pdo->prepare("
        SELECT sr.*, u.email AS creator_email, u.first_name AS creator_first_name, u.last_name AS creator_last_name
        FROM share_requests sr
        LEFT JOIN users u ON u.id = sr.created_by_user_id
        WHERE sr.id = :id
        LIMIT 1
    ");
    $stmt->execute([':id' => $requestId]);
    $row = $stmt->fetch();
    if (!$row) {
        return null;
    }
    $row['entity_label'] = shareEntityLabel($pdo, (string)$row['entity_type'], (int)$row['entity_id']);
    return $row;
}

function sendShareCodeEmail(?PDO $pdo, array $request): bool
{
    if (!$pdo || !function_exists('send_logged_email')) {
        return false;
    }
    $to = trim((string)($request['target_email'] ?? ''));
    $code = trim((string)($request['code'] ?? ''));
    if ($to === '' || $code === '') {
        return false;
    }
    $entityType = (string)($request['entity_type'] ?? 'record');
    $entityLabel = (string)($request['entity_label'] ?? shareEntityLabel($pdo, $entityType, (int)($request['entity_id'] ?? 0)));
    $creator = trim((string)($request['creator_first_name'] ?? '') . ' ' . (string)($request['creator_last_name'] ?? ''));
    if ($creator === '') {
        $creator = (string)($request['creator_email'] ?? 'Someone');
    }
    $subject = 'Shared ' . ($entityType === 'horse' ? 'horse' : 'rider') . ' for entries';
    $html = '<p>' . h($creator) . ' has shared ' . h($entityLabel) . ' with you for event entries.</p>'
        . '<p>Log in to your account and enter this share code:</p>'
        . '<p style="font-size:20px;font-weight:700;letter-spacing:2px;">' . h($code) . '</p>'
        . '<p>This code expires on ' . h(format_display_date($request['expires_at'] ?? null, 'the expiry date')) . '.</p>';
    $text = $creator . " has shared " . $entityLabel . " with you for event entries.\n\n"
        . "Log in and enter this share code: " . $code . "\n"
        . "Expires: " . (string)($request['expires_at'] ?? '') . "\n";
    $siteSettings = getSiteSettings($pdo);
    $emailSettings = getEmailSettings($pdo);
    $html = wrap_user_email_html($siteSettings, $emailSettings, $html);
    $text = wrap_user_email_text($siteSettings, $emailSettings, $text);
    return send_logged_email($pdo, $to, $subject, $html, $text, ['kind' => 'share_request', 'share_request_id' => (int)($request['id'] ?? 0)]);
}

function fetchIncomingShareRequests(?PDO $pdo, int $userId): array
{
    if (!$pdo || $userId <= 0) {
        return [];
    }
    ensureShareTables($pdo);
    $stmt = $pdo->prepare("
        SELECT sr.*, u.email AS creator_email, u.first_name AS creator_first_name, u.last_name AS creator_last_name
        FROM share_requests sr
        LEFT JOIN users u ON u.id = sr.created_by_user_id
        WHERE sr.target_user_id = :uid
          AND sr.status = 'pending'
          AND (sr.expires_at IS NULL OR sr.expires_at >= NOW())
        ORDER BY sr.created_at DESC
    ");
    $stmt->execute([':uid' => $userId]);
    $rows = $stmt->fetchAll() ?: [];
    foreach ($rows as &$row) {
        $row['entity_label'] = shareEntityLabel($pdo, (string)$row['entity_type'], (int)$row['entity_id']);
    }
    unset($row);
    return $rows;
}

function fetchOutgoingSharesForUser(?PDO $pdo, int $userId, ?string $entityType = null, ?int $entityId = null): array
{
    if (!$pdo || $userId <= 0) {
        return [];
    }
    ensureShareTables($pdo);
    $filters = "WHERE sr.created_by_user_id = :uid";
    $params = [':uid' => $userId];
    if ($entityType && $entityId) {
        $filters .= " AND sr.entity_type = :entity_type AND sr.entity_id = :entity_id";
        $params[':entity_type'] = $entityType;
        $params[':entity_id'] = $entityId;
    }
    $stmt = $pdo->prepare("
        SELECT sr.*, tu.email AS target_user_email, tu.first_name AS target_first_name, tu.last_name AS target_last_name
        FROM share_requests sr
        LEFT JOIN users tu ON tu.id = sr.target_user_id
        {$filters}
        ORDER BY sr.created_at DESC
        LIMIT 100
    ");
    $stmt->execute($params);
    $rows = $stmt->fetchAll() ?: [];
    foreach ($rows as &$row) {
        $row['entity_label'] = shareEntityLabel($pdo, (string)$row['entity_type'], (int)$row['entity_id']);
    }
    unset($row);
    return $rows;
}

function acceptShareRequest(?PDO $pdo, int $userId, int $requestId, array &$alerts): bool
{
    if (!$pdo || $userId <= 0 || $requestId <= 0) {
        return false;
    }
    ensureShareTables($pdo);
    $request = fetchShareRequestById($pdo, $requestId);
    if (!$request || (int)($request['target_user_id'] ?? 0) !== $userId || (string)$request['status'] !== 'pending') {
        $alerts[] = ['type' => 'danger', 'message' => 'Share request not found.'];
        return false;
    }
    if (!empty($request['expires_at']) && strtotime((string)$request['expires_at']) < time()) {
        markShareRequestExpired($pdo, $requestId);
        $alerts[] = ['type' => 'warning', 'message' => 'That share request has expired.'];
        return false;
    }
    return createShareLinkFromRequest($pdo, $userId, $request, $alerts);
}

function acceptShareCode(?PDO $pdo, int $userId, string $code, array &$alerts): bool
{
    if (!$pdo || $userId <= 0) {
        return false;
    }
    ensureShareTables($pdo);
    $code = strtoupper(trim($code));
    if ($code === '') {
        $alerts[] = ['type' => 'danger', 'message' => 'Enter a share code.'];
        return false;
    }
    $stmt = $pdo->prepare("SELECT id FROM share_requests WHERE code = :code LIMIT 1");
    $stmt->execute([':code' => $code]);
    $requestId = (int)($stmt->fetchColumn() ?: 0);
    $request = $requestId > 0 ? fetchShareRequestById($pdo, $requestId) : null;
    if (!$request || (string)$request['status'] !== 'pending') {
        $alerts[] = ['type' => 'danger', 'message' => 'Share code not found or already used.'];
        return false;
    }
    if (!empty($request['expires_at']) && strtotime((string)$request['expires_at']) < time()) {
        markShareRequestExpired($pdo, (int)$request['id']);
        $alerts[] = ['type' => 'warning', 'message' => 'That share code has expired.'];
        return false;
    }
    if ((int)$request['created_by_user_id'] === $userId) {
        $alerts[] = ['type' => 'warning', 'message' => 'You cannot accept your own share code.'];
        return false;
    }
    return createShareLinkFromRequest($pdo, $userId, $request, $alerts);
}

function createShareLinkFromRequest(PDO $pdo, int $userId, array $request, array &$alerts): bool
{
    $entityType = (string)($request['entity_type'] ?? '');
    $entityId = (int)($request['entity_id'] ?? 0);
    if (!in_array($entityType, ['person', 'horse'], true) || $entityId <= 0) {
        $alerts[] = ['type' => 'danger', 'message' => 'Share request is invalid.'];
        return false;
    }
    try {
        $pdo->beginTransaction();
        if ($entityType === 'person') {
            $stmt = $pdo->prepare("
                INSERT INTO user_person_links (user_id, person_id, permission, status, created_from_request_id, created_at, revoked_at, revoked_by_user_id)
                VALUES (:uid, :entity_id, 'select_only', 'approved', :request_id, NOW(), NULL, NULL)
                ON DUPLICATE KEY UPDATE status = 'approved', permission = 'select_only', revoked_at = NULL, revoked_by_user_id = NULL
            ");
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO user_horse_links (user_id, horse_id, permission, status, created_from_request_id, created_at, revoked_at, revoked_by_user_id)
                VALUES (:uid, :entity_id, 'select_only', 'approved', :request_id, NOW(), NULL, NULL)
                ON DUPLICATE KEY UPDATE status = 'approved', permission = 'select_only', revoked_at = NULL, revoked_by_user_id = NULL
            ");
        }
        $stmt->execute([
            ':uid' => $userId,
            ':entity_id' => $entityId,
            ':request_id' => (int)$request['id'],
        ]);
        $upd = $pdo->prepare("
            UPDATE share_requests
            SET status = 'accepted', accepted_at = NOW(), accepted_by_user_id = :uid, updated_at = NOW()
            WHERE id = :id
        ");
        $upd->execute([':uid' => $userId, ':id' => (int)$request['id']]);
        $pdo->commit();
        return true;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $alerts[] = ['type' => 'danger', 'message' => 'Could not accept share.'];
        return false;
    }
}

function declineShareRequest(?PDO $pdo, int $userId, int $requestId, array &$alerts): bool
{
    if (!$pdo || $userId <= 0 || $requestId <= 0) {
        return false;
    }
    ensureShareTables($pdo);
    $stmt = $pdo->prepare("UPDATE share_requests SET status = 'declined', updated_at = NOW() WHERE id = :id AND target_user_id = :uid AND status = 'pending' LIMIT 1");
    $stmt->execute([':id' => $requestId, ':uid' => $userId]);
    return $stmt->rowCount() > 0;
}

function cancelShareRequest(?PDO $pdo, int $userId, int $requestId, array &$alerts): bool
{
    if (!$pdo || $userId <= 0 || $requestId <= 0) {
        return false;
    }
    ensureShareTables($pdo);
    $stmt = $pdo->prepare("UPDATE share_requests SET status = 'cancelled', updated_at = NOW() WHERE id = :id AND created_by_user_id = :uid AND status = 'pending' LIMIT 1");
    $stmt->execute([':id' => $requestId, ':uid' => $userId]);
    return $stmt->rowCount() > 0;
}

function markShareRequestExpired(PDO $pdo, int $requestId): void
{
    $stmt = $pdo->prepare("UPDATE share_requests SET status = 'expired', updated_at = NOW() WHERE id = :id AND status = 'pending' LIMIT 1");
    $stmt->execute([':id' => $requestId]);
}

function fetchLinkedAccessForOwner(?PDO $pdo, int $ownerUserId, string $entityType, int $entityId): array
{
    if (!$pdo || $ownerUserId <= 0 || $entityId <= 0 || !in_array($entityType, ['person', 'horse'], true)) {
        return [];
    }
    ensureShareTables($pdo);
    if (!userCanShareEntity($pdo, $ownerUserId, $entityType, $entityId)) {
        return [];
    }
    if ($entityType === 'person') {
        $stmt = $pdo->prepare("
            SELECT upl.*, u.email, u.first_name, u.last_name
            FROM user_person_links upl
            JOIN users u ON u.id = upl.user_id
            WHERE upl.person_id = :entity_id AND upl.status = 'approved' AND upl.revoked_at IS NULL
            ORDER BY upl.created_at DESC
        ");
    } else {
        $stmt = $pdo->prepare("
            SELECT uhl.*, u.email, u.first_name, u.last_name
            FROM user_horse_links uhl
            JOIN users u ON u.id = uhl.user_id
            WHERE uhl.horse_id = :entity_id AND uhl.status = 'approved' AND uhl.revoked_at IS NULL
            ORDER BY uhl.created_at DESC
        ");
    }
    $stmt->execute([':entity_id' => $entityId]);
    return $stmt->fetchAll() ?: [];
}

function revokeSharedAccess(?PDO $pdo, int $ownerUserId, string $entityType, int $linkId, array &$alerts): bool
{
    if (!$pdo || $ownerUserId <= 0 || $linkId <= 0) {
        return false;
    }
    ensureShareTables($pdo);
    if ($entityType === 'person') {
        $stmt = $pdo->prepare("
            UPDATE user_person_links upl
            JOIN people p ON p.id = upl.person_id
            SET upl.status = 'revoked', upl.revoked_at = NOW(), upl.revoked_by_user_id = :uid
            WHERE upl.id = :link_id AND p.owner_user_id = :uid AND upl.status = 'approved'
            LIMIT 1
        ");
    } elseif ($entityType === 'horse') {
        $stmt = $pdo->prepare("
            UPDATE user_horse_links uhl
            JOIN horses h ON h.id = uhl.horse_id
            SET uhl.status = 'revoked', uhl.revoked_at = NOW(), uhl.revoked_by_user_id = :uid
            WHERE uhl.id = :link_id AND h.owner_user_id = :uid AND uhl.status = 'approved'
            LIMIT 1
        ");
    } else {
        return false;
    }
    $stmt->execute([':uid' => $ownerUserId, ':link_id' => $linkId]);
    return $stmt->rowCount() > 0;
}

function unlinkSharedRecord(?PDO $pdo, int $userId, string $entityType, int $entityId, array &$alerts): bool
{
    if (!$pdo || $userId <= 0 || $entityId <= 0) {
        return false;
    }
    ensureShareTables($pdo);
    if ($entityType === 'person') {
        $stmt = $pdo->prepare("UPDATE user_person_links SET status = 'revoked', revoked_at = NOW(), revoked_by_user_id = :uid WHERE user_id = :uid AND person_id = :entity_id AND status = 'approved' LIMIT 1");
    } elseif ($entityType === 'horse') {
        $stmt = $pdo->prepare("UPDATE user_horse_links SET status = 'revoked', revoked_at = NOW(), revoked_by_user_id = :uid WHERE user_id = :uid AND horse_id = :entity_id AND status = 'approved' LIMIT 1");
    } else {
        return false;
    }
    $stmt->execute([':uid' => $userId, ':entity_id' => $entityId]);
    return $stmt->rowCount() > 0;
}

function createMemberForUser(?PDO $pdo, int $ownerUserId, string $firstName, string $lastName, string $dob, array &$alerts): ?array
{
    if (!$pdo || $ownerUserId <= 0) {
        $alerts[] = ['type' => 'danger', 'message' => 'Login required to add a member.'];
        return null;
    }
    ensureMembershipTables($pdo);
    $firstName = trim($firstName);
    $lastName = trim($lastName);
    $dob = trim($dob);
    if ($firstName === '' || $lastName === '' || $dob === '') {
        $alerts[] = ['type' => 'danger', 'message' => 'Member first name, last name, and date of birth are required.'];
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $dob);
    if ($dobError = rider_birth_date_error($dob)) {
        $alerts[] = ['type' => 'danger', 'field' => 'dob', 'message' => $dobError];
        return null;
    }

    try {
        $insert = $pdo->prepare("
            INSERT INTO people (owner_user_id, member_number, first_name, last_name, dob, created_at, updated_at)
            VALUES (:uid, NULL, :first_name, :last_name, :dob, NOW(), NOW())
        ");
        $insert->execute([
            ':uid' => $ownerUserId,
            ':first_name' => $firstName,
            ':last_name' => $lastName,
            ':dob' => $dt->format('Y-m-d'),
        ]);
        $memberId = (int)$pdo->lastInsertId();
        return [
            'id' => $memberId,
            'member_number' => null,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'dob' => $dt->format('Y-m-d'),
        ];
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not create member.'];
        return null;
    }
}

function assignMemberNumberIfNeeded(?PDO $pdo, int $personId, array &$alerts): ?int
{
    if (!$pdo || $personId <= 0) {
        return null;
    }
    ensureMembershipTables($pdo);

    try {
        $stmt = $pdo->prepare("SELECT member_number FROM people WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $personId]);
        $existing = $stmt->fetchColumn();
        if ($existing !== false && $existing !== null && (int)$existing > 0) {
            return (int)$existing;
        }
    } catch (PDOException $e) {
        // ignore and proceed to attempt assignment
    }

    try {
        $pdo->beginTransaction();
        $lock = $pdo->prepare("SELECT setting_value FROM site_settings WHERE setting_key = 'next_member_number' FOR UPDATE");
        $lock->execute();
        $next = (int)($lock->fetchColumn() ?: 1000);
        $next = max(1000, $next);

        // Find the next available number (burned forever: we only ever move forward).
        // This self-heals if `next_member_number` was manually set backwards.
        $exists = $pdo->prepare("SELECT 1 FROM people WHERE member_number = :num LIMIT 1");
        while ($next <= 3000) {
            $exists->execute([':num' => $next]);
            if ($exists->fetchColumn() === false) {
                break;
            }
            $next++;
        }
        if ($next > 3000) {
            $pdo->rollBack();
            $alerts[] = ['type' => 'danger', 'message' => 'No membership numbers available (range exhausted).'];
            return null;
        }

        $updPerson = $pdo->prepare("UPDATE people SET member_number = :num, updated_at = NOW() WHERE id = :id AND member_number IS NULL");
        $updPerson->execute([':num' => $next, ':id' => $personId]);
        if ($updPerson->rowCount() === 0) {
            // Someone else may have assigned it; read current value.
            $stmt = $pdo->prepare("SELECT member_number FROM people WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $personId]);
            $cur = $stmt->fetchColumn();
            $pdo->commit();
            return $cur !== false && $cur !== null ? (int)$cur : null;
        }

        $upd = $pdo->prepare("UPDATE site_settings SET setting_value = :v, updated_at = NOW() WHERE setting_key = 'next_member_number'");
        $upd->execute([':v' => (string)($next + 1)]);

        $pdo->commit();
        return $next;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $alerts[] = ['type' => 'danger', 'message' => 'Could not assign membership number.'];
        return null;
    }
}

function ensureEntryComponentsTables(?PDO $pdo): void
{
    if (!$pdo) {
        return;
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS entry_components (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            type VARCHAR(50) NOT NULL DEFAULT 'product', -- product | question
            input_kind VARCHAR(50) NOT NULL DEFAULT 'checkbox',
            price DECIMAL(10,2) DEFAULT 0.00,
            allowed_event_type_ids TEXT DEFAULT NULL,
            description TEXT DEFAULT NULL,
            is_required TINYINT(1) NOT NULL DEFAULT 0,
            component_scope VARCHAR(20) NOT NULL DEFAULT 'booking',
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        )
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS event_entry_components (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            event_id INT UNSIGNED NOT NULL,
            component_id INT UNSIGNED NOT NULL,
            label_override VARCHAR(255) DEFAULT NULL,
            price_override DECIMAL(10,2) DEFAULT NULL,
            is_enabled TINYINT(1) NOT NULL DEFAULT 1,
            is_required TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_event_component (event_id, component_id),
            INDEX (event_id),
            INDEX (component_id)
        )
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS entry_component_options (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            component_id INT UNSIGNED NOT NULL,
            label VARCHAR(255) NOT NULL,
            note TEXT DEFAULT NULL,
            price_adjustment DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            display_order INT UNSIGNED NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_component_options (component_id, is_active, display_order)
        )
    ");
    // Backfill required column if missing
    if (!table_column_exists($pdo, 'entry_components', 'is_required')) {
        try {
            $pdo->exec("ALTER TABLE entry_components ADD COLUMN is_required TINYINT(1) NOT NULL DEFAULT 0");
        } catch (PDOException $e) {
            // ignore
        }
    }
    if (!table_column_exists($pdo, 'entry_components', 'description')) {
        try {
            $pdo->exec("ALTER TABLE entry_components ADD COLUMN description TEXT DEFAULT NULL");
        } catch (PDOException $e) {
            // ignore
        }
    }
    if (!table_column_exists($pdo, 'entry_components', 'component_scope')) $pdo->exec("ALTER TABLE entry_components ADD COLUMN component_scope VARCHAR(20) NOT NULL DEFAULT 'booking'");
    if (!table_column_exists($pdo, 'events', 'capacity_enabled')) {
        try {
            $pdo->exec("ALTER TABLE events ADD COLUMN capacity_enabled TINYINT(1) NOT NULL DEFAULT 0");
        } catch (PDOException $e) {
            // ignore
        }
    }
    if (!table_column_exists($pdo, 'events', 'capacity_limit')) {
        try {
            $pdo->exec("ALTER TABLE events ADD COLUMN capacity_limit INT UNSIGNED NOT NULL DEFAULT 50");
        } catch (PDOException $e) {
            // ignore
        }
    }
    if (!table_column_exists($pdo, 'events', 'entry_form')) {
        try {
            $pdo->exec("ALTER TABLE events ADD COLUMN entry_form MEDIUMTEXT DEFAULT NULL");
        } catch (PDOException $e) {
            // ignore
        }
    }
    if (!table_column_exists($pdo, 'events', 'attendee_limit')) $pdo->exec("ALTER TABLE events ADD COLUMN attendee_limit INT UNSIGNED NOT NULL DEFAULT 0");
    if (!table_column_exists($pdo, 'event_entry_components', 'is_required')) {
        try {
            $pdo->exec("ALTER TABLE event_entry_components ADD COLUMN is_required TINYINT(1) NOT NULL DEFAULT 0");
        } catch (PDOException $e) {
            // ignore
        }
    }
    // Basket store
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS baskets (
            session_id VARCHAR(128) PRIMARY KEY,
            user_id INT UNSIGNED DEFAULT NULL,
            basket_json MEDIUMTEXT,
            last_added_at DATETIME DEFAULT NULL,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX (user_id)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    ");
}

// Backwards compatibility helper for capacity migrations
function ensureEventCapacityColumns(PDO $pdo): void
{
    ensureEntryComponentsTables($pdo);
}

// Horse logbook types and purchases (per calendar year).
function ensureHorseLogbookTables(?PDO $pdo): void
{
    if (!$pdo) {
        return;
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS horse_logbook_types (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            name VARCHAR(255) NOT NULL,
            description TEXT NULL,
            cost DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            status VARCHAR(20) NOT NULL DEFAULT 'published',
            valid_year INT NOT NULL,
            sale_starts DATE NULL,
            sale_ends DATE NULL,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX (status),
            INDEX (valid_year)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS horse_logbook_purchases (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            purchased_by_user_id INT UNSIGNED DEFAULT NULL,
            horse_id INT UNSIGNED NOT NULL,
            logbook_type_id INT UNSIGNED NOT NULL,
            valid_year SMALLINT UNSIGNED NOT NULL,
            purchase_kind VARCHAR(10) DEFAULT NULL,
            amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
            status VARCHAR(20) NOT NULL DEFAULT 'active',
            purchased_at DATETIME DEFAULT CURRENT_TIMESTAMP,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX (purchased_by_user_id),
            INDEX (horse_id),
            INDEX (logbook_type_id),
            INDEX (valid_year),
            INDEX (status),
            UNIQUE KEY uniq_horse_logbook_year (horse_id, valid_year)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    ");
    if (!$pdo->query("SHOW COLUMNS FROM horse_logbook_purchases LIKE 'purchase_kind'")->fetch()) {
        $pdo->exec("ALTER TABLE horse_logbook_purchases ADD COLUMN IF NOT EXISTS purchase_kind VARCHAR(10) DEFAULT NULL AFTER valid_year");
    }
    // Seed a default logbook type if none exists.
    try {
        $count = (int)$pdo->query("SELECT COUNT(*) FROM horse_logbook_types")->fetchColumn();
        if ($count === 0) {
            $year = (int)date('Y');
            $seed = $pdo->prepare("INSERT INTO horse_logbook_types (name, description, cost, status, valid_year) VALUES ('Horse Logbook', 'Annual logbook', 7.50, 'published', :yr)");
            $seed->execute([':yr' => $year]);
        }
    } catch (PDOException $e) {
        // ignore
    }
}

function fetchHorseLogbookTypes(?PDO $pdo, bool $publishedOnly = false): array
{
    if (!$pdo) {
        return [];
    }
    ensureHorseLogbookTables($pdo);
    try {
        $sql = "SELECT * FROM horse_logbook_types";
        if ($publishedOnly) {
            $sql .= " WHERE status = 'published'";
        }
        $sql .= " ORDER BY id ASC";
        $stmt = $pdo->query($sql);
        return $stmt->fetchAll() ?: [];
    } catch (PDOException $e) {
        return [];
    }
}

/** Horse logbooks renew on the same configured rollover date as memberships. */
function horse_logbook_purchase_year(array $settings = [], ?DateTimeInterface $date = null): int
{
    return membership_purchase_year($settings, $date);
}

/** Reuse the published product; the renewal year belongs to each purchase. */
function fetchPurchasableHorseLogbookType(?PDO $pdo, array $settings = [], ?DateTimeInterface $date = null): ?array
{
    if (!$pdo) return null;
    ensureHorseLogbookTables($pdo);
    $year = horse_logbook_purchase_year($settings, $date);
    $stmt = $pdo->query("SELECT * FROM horse_logbook_types WHERE status = 'published' ORDER BY id ASC LIMIT 1");
    $type = $stmt->fetch();
    if (!$type) return null;
    // Keep the public product shape compatible with existing basket/display
    // callers. The stored legacy product year no longer controls availability.
    $type['valid_year'] = $year;
    return $type;
}

function fetchHorseLogbookTypeById(?PDO $pdo, int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    if (!$pdo) {
        return null;
    }
    ensureHorseLogbookTables($pdo);
    try {
        $stmt = $pdo->prepare("SELECT * FROM horse_logbook_types WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        return $stmt->fetch() ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

function calc_logbook_status(array $row, array $settings = [], ?DateTimeInterface $date = null): string
{
    $status = strtolower((string)($row['status'] ?? 'active'));
    $status = in_array($status, ['active', 'pending', 'expired'], true) ? $status : 'active';
    $validYear = (int)($row['valid_year'] ?? 0);
    if ($validYear > 0) {
        $date = $date ?? new DateTimeImmutable('now');
        if ($status === 'expired') return 'expired';
        if (annual_product_covers_year($row, 'valid_year', (int)$date->format('Y'), $settings, $date)) return 'active';
        return $validYear > (int)$date->format('Y') ? 'pending' : 'expired';
    }
    return $status;
}

function horse_logbook_renewal_state(array $logbooks, array $settings = [], ?DateTimeInterface $date = null): array
{
    $requiredYear = horse_logbook_purchase_year($settings, $date);
    $actionLabel = $logbooks ? 'Renew Logbook' : 'Buy Logbook';
    $hasCurrent = false;
    $futureYear = 0;
    foreach ($logbooks as $logbook) {
        $year = (int)($logbook['valid_year'] ?? 0);
        $status = strtolower((string)($logbook['status'] ?? ''));
        if ($year === $requiredYear && in_array($status, ['active', 'pending'], true)) $hasCurrent = true;
        if ($year > $requiredYear && ($futureYear === 0 || $year < $futureYear)) $futureYear = $year;
    }
    if ($hasCurrent) return ['class'=>'text-success','icon'=>'fa-solid fa-circle-check','label'=>'[' . $requiredYear . ']','title'=>'Logbook valid for ' . $requiredYear,'action_label'=>'Current Logbook','action_enabled'=>false,'action_title'=>'Already valid for ' . $requiredYear . '.'];
    if ($futureYear > 0) return ['class'=>'text-warning','icon'=>'fa-solid fa-clock','label'=>$futureYear . ' renewal purchased','title'=>'A future logbook has been purchased, but a ' . $requiredYear . ' logbook is still required.','action_label'=>$actionLabel,'action_enabled'=>true,'action_title'=>'Buy the ' . $requiredYear . ' logbook.'];
    if ($logbooks) return ['class'=>'text-warning','icon'=>'fa-solid fa-triangle-exclamation','label'=>'Renewal due','title'=>'Logbook renewal is due for ' . $requiredYear,'action_label'=>$actionLabel,'action_enabled'=>true,'action_title'=>'Renew logbook for ' . $requiredYear];
    return ['class'=>'text-danger','icon'=>'fa-solid fa-circle-xmark','label'=>'No logbook','title'=>'No logbook has been purchased for ' . $requiredYear . '.','action_label'=>$actionLabel,'action_enabled'=>true,'action_title'=>'Buy the ' . $requiredYear . ' logbook.'];
}

/** Call while holding the horse lock, before inserting the annual purchase. */
function horseLogbookPurchaseKind(PDO $pdo, int $horseId, int $validYear): string
{
    $previous = $pdo->prepare('SELECT id FROM horse_logbook_purchases WHERE horse_id=? AND valid_year<? LIMIT 1 FOR UPDATE');
    $previous->execute([$horseId, $validYear]);
    return $previous->fetchColumn() !== false ? 'renewal' : 'new';
}

function saveHorseLogbookPurchase(?PDO $pdo, array $data, array &$alerts): bool
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }
    $purchasedByUserId = isset($data['purchased_by_user_id']) ? (int)$data['purchased_by_user_id'] : null;
    $horseId = isset($data['horse_id']) ? (int)$data['horse_id'] : 0;
    $typeId = isset($data['logbook_type_id']) ? (int)$data['logbook_type_id'] : 0;
    $validYear = (int)($data['valid_year'] ?? 0);
    $amount = trim((string)($data['amount'] ?? '0'));
    $status = $data['status'] ?? 'active';

    if ($horseId <= 0 || $typeId <= 0 || $validYear < 2000 || $validYear > 2100) {
        $alerts[] = ['type' => 'danger', 'message' => 'Horse, logbook type and year are required.'];
        return false;
    }
    // Schema helpers issue DDL; keep them outside an existing checkout transaction.
    if ($pdo->inTransaction()) {
        $stored = $pdo->query("SELECT setting_key,setting_value FROM site_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
        $settings = array_merge(defaultSiteSettings(), $stored);
        $type = $pdo->query("SELECT * FROM horse_logbook_types WHERE status='published' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    } else {
        $settings = getSiteSettings($pdo);
        $type = fetchPurchasableHorseLogbookType($pdo, $settings);
    }
    $requiredYear = horse_logbook_purchase_year($settings);
    if (!$type || (int)$type['id'] !== $typeId || $validYear !== $requiredYear) {
        $alerts[] = ['type' => 'danger', 'message' => 'This horse logbook is not available for the current renewal year.'];
        return false;
    }
    if (!in_array($status, ['active', 'expired', 'pending'], true)) {
        $status = 'active';
    }

    $ownTransaction = !$pdo->inTransaction();
    try {
        if ($ownTransaction) {
            ensureHorsesTables($pdo);
            ensureHorseLogbookTables($pdo);
            $pdo->beginTransaction();
        } else {
            $pdo->exec("SAVEPOINT horse_logbook_purchase");
        }
        // One counter lock serializes allocation across concurrent purchases.
        $counter = $pdo->query("SELECT setting_value FROM site_settings WHERE setting_key='next_horse_logbook_number' FOR UPDATE")->fetchColumn();
        if ($counter === false) throw new PDOException("Missing horse logbook counter");
        $horse = $pdo->prepare("SELECT logbook_number FROM horses WHERE id=? AND id<>1 FOR UPDATE");
        $horse->execute([$horseId]);
        $record = $horse->fetch(PDO::FETCH_ASSOC);
        if (!$record) throw new PDOException("Horse unavailable");
        $duplicate = $pdo->prepare("SELECT 1 FROM horse_logbook_purchases WHERE horse_id = :horse_id AND valid_year = :valid_year LIMIT 1");
        $duplicate->execute([':horse_id' => $horseId, ':valid_year' => $validYear]);
        if ($duplicate->fetchColumn()) {
            if ($ownTransaction) $pdo->rollBack();
            else $pdo->exec("ROLLBACK TO SAVEPOINT horse_logbook_purchase");
            $alerts[] = ['type' => 'warning', 'message' => 'That horse already has a logbook for this year.'];
            return false;
        }
        $purchaseKind = horseLogbookPurchaseKind($pdo, $horseId, $validYear);
        $stmt = $pdo->prepare("
            INSERT INTO horse_logbook_purchases (purchased_by_user_id, horse_id, logbook_type_id, valid_year, purchase_kind, amount, status, purchased_at, created_at, updated_at)
            VALUES (:puid, :hid, :tid, :valid_year, :purchase_kind, :amount, :status, NOW(), NOW(), NOW())
        ");
        $stmt->execute([
            ':puid' => $purchasedByUserId ?: null,
            ':hid' => $horseId,
            ':tid' => $typeId,
            ':valid_year' => $validYear,
            ':purchase_kind' => $purchaseKind,
            ':amount' => $amount,
            ':status' => $status,
        ]);
        if (empty($record['logbook_number'])) {
            $maximum = (int)$pdo->query("SELECT COALESCE(MAX(logbook_number),1000) FROM horses")->fetchColumn();
            $number = max(1001, (int)$counter, $maximum + 1);
            $pdo->prepare("UPDATE horses SET logbook_number=? WHERE id=? AND logbook_number IS NULL")->execute([$number, $horseId]);
            $pdo->prepare("UPDATE site_settings SET setting_value=?, updated_at=NOW() WHERE setting_key='next_horse_logbook_number'")->execute([$number + 1]);
        }
        if ($ownTransaction) $pdo->commit();
        else $pdo->exec("RELEASE SAVEPOINT horse_logbook_purchase");
        return true;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            if ($ownTransaction) $pdo->rollBack();
            else $pdo->exec("ROLLBACK TO SAVEPOINT horse_logbook_purchase");
        }
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save logbook purchase.'];
        return false;
    }
}

function fetchHorseLogbooksForUser(?PDO $pdo, int $ownerUserId): array
{
    if (!$pdo || $ownerUserId <= 0) {
        return [];
    }
    ensureHorseLogbookTables($pdo);
    $stmt = $pdo->prepare("
        SELECT hlp.*, h.name AS horse_name, h.owner_user_id, h.is_archived,
               hlt.name AS logbook_name
        FROM horse_logbook_purchases hlp
        JOIN horses h ON h.id = hlp.horse_id
        LEFT JOIN horse_logbook_types hlt ON hlt.id = hlp.logbook_type_id
        WHERE h.owner_user_id = :uid
        ORDER BY hlp.purchased_at DESC, hlp.id DESC
    ");
    $stmt->execute([':uid' => $ownerUserId]);
    $rows = $stmt->fetchAll() ?: [];
    $settings = getSiteSettings($pdo);
    foreach ($rows as &$row) {
        $row['status'] = calc_logbook_status($row, $settings);
    }
    return $rows;
}

function horse_has_logbook_for_year(?PDO $pdo, int $horseId, int $year): bool
{
    if (!$pdo || $horseId <= 0 || $year <= 0) {
        return false;
    }
    ensureHorseLogbookTables($pdo);
    $stmt = $pdo->prepare("
        SELECT 1
        FROM horse_logbook_purchases
        WHERE horse_id = :hid
          AND valid_year = :yr
        LIMIT 1
    ");
    $stmt->execute([':hid' => $horseId, ':yr' => $year]);
    return (bool)$stmt->fetchColumn();
}

function fetchHorseQualifications(?PDO $pdo): array
{
    if (!$pdo) {
        return [];
    }
    ensureHorsesTables($pdo);
    try {
        $stmt = $pdo->query("SELECT id, name FROM horse_qualifications ORDER BY FIELD(name, 'None', 'Bronze', 'Silver', 'Gold', 'Platinum', 'Diamond', 'Other'), name ASC");
        return $stmt->fetchAll() ?: [];
    } catch (PDOException $e) {
        return [];
    }
}

function tidyExpiredBaskets(?PDO $pdo, int $timeoutSeconds): int
{
    if (!$pdo || $timeoutSeconds <= 0) {
        return 0;
    }
    $maintenance = getSiteSettings($pdo);
    if (purchasingPaused($maintenance)) return 0;
    $clock = purchasingBasketClock($maintenance);
    // Expire old holds and also drop empty baskets
    $stmt = $pdo->prepare("
        DELETE FROM baskets
        WHERE
            basket_json IS NULL
            OR basket_json = '[]'
            OR (last_added_at IS NOT NULL AND last_added_at <= FROM_UNIXTIME(:cutoff))
    ");
    $stmt->execute([':cutoff' => $clock - $timeoutSeconds]);
    return $stmt->rowCount();
}

function loadBasketForSession(?PDO $pdo, string $sessionId): array
{
    if (!$pdo || $sessionId === '') {
        return [null, null, null];
    }
    $stmt = $pdo->prepare("SELECT basket_json, UNIX_TIMESTAMP(last_added_at) AS last_added_ts, user_id FROM baskets WHERE session_id = :sid LIMIT 1");
    $stmt->execute([':sid' => $sessionId]);
    $row = $stmt->fetch();
    if (!$row) {
        return [null, null, null];
    }
    $basket = json_decode((string)$row['basket_json'], true);
    if (!is_array($basket)) {
        $basket = [];
    }
    $lastAdded = !empty($row['last_added_ts']) ? (int)$row['last_added_ts'] : null;
    $userId = $row['user_id'] ?? null;
    return [$basket, $lastAdded, $userId];
}

function saveBasketForSession(?PDO $pdo, string $sessionId, array $basket, ?int $userId, ?int $lastAddedTs): void
{
    if (!$pdo || $sessionId === '') {
        return;
    }
    ensureEntryComponentsTables($pdo);
    // If basket is empty, remove the row to avoid stale empties
    if (empty($basket)) {
        $del = $pdo->prepare("DELETE FROM baskets WHERE session_id = :sid");
        $del->execute([':sid' => $sessionId]);
        return;
    }
    $stmt = $pdo->prepare("
        REPLACE INTO baskets (session_id, user_id, basket_json, last_added_at, updated_at)
        VALUES (:sid, :uid, :basket_json, FROM_UNIXTIME(:last_added_ts), NOW())
    ");
    $stmt->execute([
        ':sid' => $sessionId,
        ':uid' => $userId ?: null,
        ':basket_json' => json_encode($basket, JSON_UNESCAPED_UNICODE),
        ':last_added_ts' => $lastAddedTs ?: null,
    ]);
}

function parseAllowedEventTypeIds($raw): array
{
    if (is_array($raw)) {
        return array_values(array_filter(array_map('intval', $raw)));
    }
    $decoded = json_decode((string)$raw, true);
    if (is_array($decoded)) {
        return array_values(array_filter(array_map('intval', $decoded)));
    }
    return [];
}

function componentAllowedForType(array $component, int $eventTypeId): bool
{
    $allowed = parseAllowedEventTypeIds($component['allowed_event_type_ids'] ?? []);
    if (!$allowed) {
        // No allowed types defined means this component should not be shown anywhere
        return false;
    }
    return in_array($eventTypeId, $allowed, true);
}

function defaultEntryComponents(): array
{
    return [
        [
            'id' => 1,
            'name' => 'Rosette',
            'type' => 'product',
            'input_kind' => 'checkbox',
            'price' => 3.00,
            'allowed_event_type_ids' => [],
            'is_required' => 0,
            'is_active' => 1,
        ],
        [
            'id' => 2,
            'name' => 'Allow photography',
            'type' => 'question',
            'input_kind' => 'checkbox',
            'price' => 0.00,
            'allowed_event_type_ids' => [],
            'is_required' => 0,
            'is_active' => 1,
        ],
    ];
}

function build_default_entry_form(array $event, array $eventComponents): array
{
    if (($event['form_profile'] ?? '') === 'attendees') {
        $blocks = [
            ['type' => 'contact', 'label' => 'Booking contact', 'enabled' => true],
            ['type' => 'attendee_list', 'label' => 'Attendees', 'enabled' => true],
        ];
        foreach ($eventComponents as $comp) {
            if (($comp['component_scope'] ?? 'booking') !== 'booking') continue;
            $blocks[] = ['type'=>'component','component_id'=>(int)$comp['id'],'label'=>$comp['name']??'Component','enabled'=>true];
        }
        return $blocks;
    }
    $blocks = [
        ['type' => 'classes', 'label' => 'Classes', 'enabled' => true],
        ['type' => 'rider_details', 'label' => 'Rider details', 'enabled' => true],
        ['type' => 'horse_details', 'label' => 'Horse details', 'enabled' => true],
        ['type' => 'contact', 'label' => 'Contact information', 'enabled' => true],
    ];
    foreach ($eventComponents as $comp) {
        $compId = (int)($comp['id'] ?? 0);
        if ($compId <= 0) {
            continue;
        }
        $blocks[] = [
            'type' => 'component',
            'component_id' => $compId,
            'label' => $comp['name'] ?? 'Component',
            'enabled' => true,
        ];
    }
    return array_values($blocks);
}

function normalize_entry_form(array $raw, array $eventComponents, bool $requiresClasses = true): array
{
    $allowedTypes = ['classes', 'rider_details', 'horse_details', 'contact', 'attendee_list', 'component'];
    $componentMap = [];
    foreach ($eventComponents as $c) {
        $componentMap[(int)($c['id'] ?? 0)] = $c;
    }
    $out = [];
    foreach ($raw as $block) {
        if (!is_array($block)) {
            continue;
        }
        $type = $block['type'] ?? '';
        if (!in_array($type, $allowedTypes, true)) {
            continue;
        }
        if ($type === 'component') {
            $cid = (int)($block['component_id'] ?? 0);
            if ($cid <= 0 || !isset($componentMap[$cid])) {
                continue;
            }
        }
        $out[] = [
            'type' => $type,
            'component_id' => isset($block['component_id']) ? (int)$block['component_id'] : null,
            'label' => $block['label'] ?? null,
            'enabled' => ($requiresClasses && $type === 'classes') ? true : (isset($block['enabled']) ? (bool)$block['enabled'] : true),
            ...(!$requiresClasses && $type === 'component' && array_key_exists('ticket_keys', $block) ? ['ticket_keys'=>attendee_ticket_keys($block['ticket_keys'])] : []),
        ];
    }
    // Ride forms always need a class; attendee forms deliberately do not.
    $hasClasses = false;
    foreach ($out as $b) {
        if ($b['type'] === 'classes') {
            $hasClasses = true;
            break;
        }
    }
    if ($requiresClasses && !$hasClasses) {
        array_unshift($out, ['type' => 'classes', 'label' => 'Classes', 'enabled' => true]);
    }
    return array_values($out);
}

function event_entry_form(array $event, array $eventComponents): array
{
    $raw = [];
    if (!empty($event['entry_form'])) {
        $decoded = json_decode((string)$event['entry_form'], true);
        if (is_array($decoded)) {
            $raw = $decoded;
        }
    }
    if (!$raw) {
        return build_default_entry_form($event, $eventComponents);
    }
    return normalize_entry_form($raw, $eventComponents, ($event['form_profile'] ?? 'ride') === 'ride');
}

function fetchEntryComponents(?PDO $pdo, ?int $eventTypeId = null, bool $activeOnly = true): array
{
    if (!$pdo) {
        $components = defaultEntryComponents();
        if ($eventTypeId !== null) {
            $components = array_values(array_filter($components, fn($c) => componentAllowedForType($c, $eventTypeId)));
        }
        return $components;
    }
    ensureEntryComponentsTables($pdo);
    $sql = "SELECT * FROM entry_components";
    $stmt = $pdo->prepare($sql);
    $stmt->execute();
    $rows = $stmt->fetchAll() ?: [];
    if (!$rows) {
        // Seed a couple of defaults for convenience
        $allTypeIds = array_map('intval', array_column(fetchEventTypes($pdo), 'id'));
        foreach (defaultEntryComponents() as $component) {
            $seedStmt = $pdo->prepare("
                INSERT INTO entry_components (name, type, input_kind, price, allowed_event_type_ids, is_active, created_at, updated_at)
                VALUES (:name, :type, :input_kind, :price, :allowed_event_type_ids, 1, NOW(), NOW())
            ");
            $seedStmt->execute([
                ':name' => $component['name'],
                ':type' => $component['type'],
                ':input_kind' => $component['input_kind'],
                ':price' => $component['price'],
                ':allowed_event_type_ids' => json_encode($component['allowed_event_type_ids'] ?: $allTypeIds),
            ]);
        }
        $stmt->execute();
        $rows = $stmt->fetchAll() ?: [];
    }
    if ($eventTypeId !== null) {
        $rows = array_values(array_filter($rows, fn($c) => componentAllowedForType($c, $eventTypeId)));
    }
    foreach ($rows as &$row) $row['options'] = fetchEntryComponentOptions($pdo, (int)($row['id'] ?? 0));
    unset($row);
    return $rows;
}

function fetchEntryComponentOptions(?PDO $pdo, int $componentId, bool $activeOnly = true): array
{
    if (!$pdo || $componentId <= 0) return [];
    ensureEntryComponentsTables($pdo);
    $sql = 'SELECT * FROM entry_component_options WHERE component_id=:component_id';
    if ($activeOnly) $sql .= ' AND is_active=1';
    $sql .= ' ORDER BY display_order ASC, id ASC';
    $stmt = $pdo->prepare($sql); $stmt->execute([':component_id' => $componentId]);
    return $stmt->fetchAll() ?: [];
}

function fetchEventEntryComponents(?PDO $pdo, int $eventId, ?int $eventTypeId = null): array
{
    if ($eventId <= 0) {
        return [];
    }
    if (!$pdo) {
        return [];
    }
    ensureEntryComponentsTables($pdo);
    $sql = "
        SELECT c.*, eec.label_override, eec.price_override, eec.is_enabled
        FROM event_entry_components eec
        INNER JOIN entry_components c ON c.id = eec.component_id
        WHERE eec.event_id = :event_id
    ";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([':event_id' => $eventId]);
    $rows = $stmt->fetchAll() ?: [];
    if ($eventTypeId !== null) {
        $rows = array_values(array_filter($rows, fn($c) => componentAllowedForType($c, $eventTypeId)));
    }
    // Only return enabled rows
    $rows = array_values(array_filter($rows, fn($row) => (int)($row['is_enabled'] ?? 0) === 1));
    foreach ($rows as &$row) $row['options'] = fetchEntryComponentOptions($pdo, (int)($row['id'] ?? 0));
    unset($row);
    return $rows;
}

function saveEventEntryComponents(?PDO $pdo, int $eventId, array $data, array &$alerts): bool
{
    if (!$pdo || $eventId <= 0) {
        return false;
    }
    ensureEntryComponentsTables($pdo);

    $enabled = $data['component_enabled'] ?? [];
    $labels = $data['component_label'] ?? [];
    $prices = $data['component_price'] ?? [];

    try {
        $pdo->prepare("DELETE FROM event_entry_components WHERE event_id = :event_id")->execute([':event_id' => $eventId]);

        foreach ($enabled as $componentId => $flag) {
            if (!$flag) {
                continue;
            }
            $componentId = (int)$componentId;
            if ($componentId <= 0) {
                continue;
            }
            $label = trim((string)($labels[$componentId] ?? ''));
            $priceRaw = (string)($prices[$componentId] ?? '');
            $priceOverride = $priceRaw === '' ? null : price_to_number($priceRaw);

            $stmt = $pdo->prepare("
                INSERT INTO event_entry_components (event_id, component_id, label_override, price_override, is_enabled, created_at, updated_at)
                VALUES (:event_id, :component_id, :label_override, :price_override, 1, NOW(), NOW())
            ");
            $stmt->execute([
                ':event_id' => $eventId,
                ':component_id' => $componentId,
                ':label_override' => $label !== '' ? $label : null,
                ':price_override' => $priceOverride,
            ]);
        }
        return true;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save entry form options.'];
        return false;
    }
}

function fetchEntryComponentById(?PDO $pdo, int $id): ?array
{
    if ($id <= 0) {
        return null;
    }
    if (!$pdo) {
        foreach (defaultEntryComponents() as $comp) {
            if ((int)($comp['id'] ?? 0) === $id) {
                return $comp;
            }
        }
        return null;
    }
    ensureEntryComponentsTables($pdo);
    $stmt = $pdo->prepare("SELECT * FROM entry_components WHERE id = :id LIMIT 1");
    $stmt->execute([':id' => $id]);
    $component = $stmt->fetch() ?: null;
    if ($component) $component['options'] = fetchEntryComponentOptions($pdo, $id, false);
    return $component;
}

/**
 * @return int|false
 */
function saveEntryComponent(?PDO $pdo, array $data, array &$alerts)
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }
    ensureEntryComponentsTables($pdo);
    $id = isset($data['id']) ? (int)$data['id'] : 0;
    $name = trim((string)($data['name'] ?? ''));
    $type = in_array(($data['type'] ?? 'product'), ['product', 'question'], true) ? $data['type'] : 'product';
    $inputKind = trim((string)($data['input_kind'] ?? 'checkbox')) ?: 'checkbox';
    if (!in_array($inputKind, ['checkbox', 'text', 'textarea', 'quantity', 'none', 'choice_single', 'choice_multiple'], true)) {
        $inputKind = 'checkbox';
    }
    $hasCost = isset($data['has_cost']) && (int)$data['has_cost'] === 1;
    $price = ($type === 'product' && $hasCost) ? price_to_number($data['price'] ?? 0) : 0.0;
    $allowed = parseAllowedEventTypeIds($data['allowed_event_type_ids'] ?? []);
    $canRequire = in_array($inputKind, ['checkbox', 'choice_single', 'choice_multiple'], true);
    $isRequired = $canRequire && (!empty($data['is_required']) || !empty($data['choice_required']));
    $isActive = 1; // deprecated flag; always treated as active
    $description = trim((string)($data['description'] ?? ''));
    $scope = in_array($data['component_scope'] ?? '', ['booking', 'attendee'], true) ? $data['component_scope'] : 'booking';

    if ($name === '') {
        $alerts[] = ['type' => 'danger', 'message' => 'Name is required.'];
        return false;
    }
    if (!$allowed) {
        $alerts[] = ['type' => 'danger', 'message' => 'Select at least one allowed event type.'];
        return false;
    }

    $optionLabels = (array)($data['option_label'] ?? []);
    $optionNotes = (array)($data['option_note'] ?? []);
    $optionPrices = (array)($data['option_price_adjustment'] ?? []);
    $optionOrders = (array)($data['option_order'] ?? []);
    try {
        $pdo->beginTransaction();
        if ($id > 0) {
            $stmt = $pdo->prepare("
                UPDATE entry_components
                SET name = :name, type = :type, input_kind = :input_kind, price = :price,
                    allowed_event_type_ids = :allowed, is_required = :is_required, description = :description, component_scope = :scope,
                    is_active = 1, updated_at = NOW()
                WHERE id = :id
            ");
            $stmt->execute([
                ':name' => $name,
                ':type' => $type,
                ':input_kind' => $inputKind,
                ':price' => $price,
                ':allowed' => json_encode($allowed),
                ':is_required' => $isRequired ? 1 : 0,
                ':description' => $description !== '' ? $description : null,
                ':scope' => $scope,
                ':id' => $id,
            ]);
            $componentId = $id;
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO entry_components (name, type, input_kind, price, allowed_event_type_ids, is_required, description, component_scope, is_active, created_at, updated_at)
                VALUES (:name, :type, :input_kind, :price, :allowed, :is_required, :description, :scope, 1, NOW(), NOW())
            ");
            $stmt->execute([
                ':name' => $name, ':type' => $type, ':input_kind' => $inputKind, ':price' => $price,
                ':allowed' => json_encode($allowed), ':is_required' => $isRequired ? 1 : 0, ':description' => $description !== '' ? $description : null,
                ':scope' => $scope,
            ]);
            $componentId = (int)$pdo->lastInsertId();
        }
        $pdo->prepare('DELETE FROM entry_component_options WHERE component_id=:component_id')->execute([':component_id' => $componentId]);
        if (in_array($inputKind, ['choice_single', 'choice_multiple'], true)) {
            $insertOption = $pdo->prepare('INSERT INTO entry_component_options (component_id,label,note,price_adjustment,display_order,is_active) VALUES (:component_id,:label,:note,:price,:display_order,1)');
            foreach ($optionLabels as $key => $optionLabel) {
                $optionLabel = trim((string)$optionLabel); if ($optionLabel === '') continue;
                $insertOption->execute([':component_id'=>$componentId, ':label'=>$optionLabel, ':note'=>trim((string)($optionNotes[$key] ?? '')) ?: null, ':price'=>price_to_number($optionPrices[$key] ?? 0), ':display_order'=>(int)($optionOrders[$key] ?? 0)]);
            }
        }
        $pdo->commit();
        return $componentId;
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save entry component.'];
        return false;
    }
}

function deleteEntryComponent(?PDO $pdo, int $id, array &$alerts): bool
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }
    if ($id <= 0) {
        return false;
    }
    ensureEntryComponentsTables($pdo);
    try {
        $pdo->prepare("DELETE FROM event_entry_components WHERE component_id = :id")->execute([':id' => $id]);
        $pdo->prepare("DELETE FROM entry_component_options WHERE component_id = :id")->execute([':id' => $id]);
        $pdo->prepare("DELETE FROM entry_components WHERE id = :id")->execute([':id' => $id]);
        return true;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not delete entry component.'];
        return false;
    }
}

function ensureEventTypeIdColumn(?PDO $pdo): void
{
    if (!$pdo) {
        return;
    }
    try {
        if (!table_column_exists($pdo, 'events', 'event_type_id')) {
            $pdo->exec("ALTER TABLE events ADD COLUMN event_type_id INT UNSIGNED NOT NULL DEFAULT 0");
        }
        if (!table_index_on_column_exists($pdo, 'events', 'event_type_id')) {
            if (table_index_count($pdo, 'events') < 64) {
                $pdo->exec("ALTER TABLE events ADD INDEX idx_events_event_type_id (event_type_id)");
            }
        }
    } catch (PDOException $e) {
        // Silently ignore; the caller will handle failures when saving.
    }
}

function ensureEventVenueColumns(?PDO $pdo): void
{
    if (!$pdo) {
        return;
    }
    try {
        if (!table_column_exists($pdo, 'events', 'venue_id')) {
            $pdo->exec("ALTER TABLE events ADD COLUMN venue_id INT UNSIGNED NULL DEFAULT NULL AFTER venue");
        }
        if (!table_index_on_column_exists($pdo, 'events', 'venue_id')) {
            if (table_index_count($pdo, 'events') < 64) {
                $pdo->exec("ALTER TABLE events ADD INDEX idx_events_venue_id (venue_id)");
            }
        }
    } catch (PDOException $e) {
        // Ignore; saveEvent will surface errors if insert/update fails.
    }
}

function ensureEntryWindowColumns(?PDO $pdo): void
{
    if (!$pdo) {
        return;
    }
    if (!table_column_exists($pdo, 'events', 'entry_open_at')) {
        try {
            $pdo->exec("ALTER TABLE events ADD COLUMN entry_open_at DATETIME NULL DEFAULT NULL");
        } catch (PDOException $e) {
            // ignore
        }
    }
    if (!table_column_exists($pdo, 'events', 'entry_close_at')) {
        try {
            $pdo->exec("ALTER TABLE events ADD COLUMN entry_close_at DATETIME NULL DEFAULT NULL");
        } catch (PDOException $e) {
            // ignore
        }
    }
    if (!table_column_exists($pdo, 'events', 'non_member_entry_open_at')) {
        try {
            $pdo->exec("ALTER TABLE events ADD COLUMN non_member_entry_open_at DATETIME NULL DEFAULT NULL AFTER entry_open_at");
        } catch (PDOException $e) {
            // ignore
        }
    }
    if (!table_column_exists($pdo, 'events', 'late_entries_enabled')) {
        try { $pdo->exec("ALTER TABLE events ADD COLUMN late_entries_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER entry_close_at"); } catch (PDOException $e) { }
    }
    if (!table_column_exists($pdo, 'events', 'late_entry_open_at')) {
        $pdo->exec("ALTER TABLE events ADD COLUMN late_entry_open_at DATETIME NULL DEFAULT NULL AFTER late_entries_enabled");
    }
    if (!table_column_exists($pdo, 'events', 'late_entry_close_at')) {
        try { $pdo->exec("ALTER TABLE events ADD COLUMN late_entry_close_at DATETIME NULL DEFAULT NULL AFTER late_entries_enabled"); } catch (PDOException $e) { }
    }
    if (!table_column_exists($pdo, 'events', 'late_entry_fee')) {
        try { $pdo->exec("ALTER TABLE events ADD COLUMN late_entry_fee DECIMAL(12,2) NOT NULL DEFAULT 0.00 AFTER late_entry_close_at"); } catch (PDOException $e) { }
    }
    if (!table_column_exists($pdo, 'events', 'send_reminder_emails')) {
        try { $pdo->exec("ALTER TABLE events ADD COLUMN send_reminder_emails TINYINT(1) NOT NULL DEFAULT 0 AFTER entry_close_at"); } catch (PDOException $e) { }
    }
}

/** Adds the rich event introduction used by non-ride events. */
function ensureEventDetailsColumn(?PDO $pdo): void
{
    if (!$pdo || table_column_exists($pdo, 'events', 'details_html')) {
        return;
    }
    try {
        $pdo->exec("ALTER TABLE events ADD COLUMN details_html MEDIUMTEXT NULL DEFAULT NULL AFTER description");
    } catch (PDOException $e) {
        // The save query will provide the useful error if this cannot be added.
    }
}

function event_date_defaults(string $eventDate, array $settings): ?array
{
    $eventDate = trim($eventDate);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $eventDate)) {
        return null;
    }

    try {
        $start = app_local_datetime($eventDate . ' 12:00:00');
    } catch (Exception $e) {
        return null;
    }

    $defaults = array_merge(defaultSiteSettings(), $settings);
    $endDays = max(0, min(365, (int)$defaults['event_default_end_days']));
    $previousWeekday = static function (DateTimeImmutable $date, int $weekday, int $weeks): DateTimeImmutable {
        $weekday = max(0, min(6, $weekday));
        $currentWeekday = (int)$date->format('w');
        $daysBack = ($currentWeekday - $weekday + 7) % 7;
        if ($daysBack === 0) {
            $daysBack = 7;
        }
        $extraWeeks = max(0, $weeks - 1);
        return $date->modify('-' . ($daysBack + ($extraWeeks * 7)) . ' days');
    };
    $end = $start->modify('+' . $endDays . ' days');
    $open = $previousWeekday($start, (int)$defaults['event_member_open_weekday'], (int)$defaults['event_member_open_weeks']);
    $nonMemberOpen = $previousWeekday($start, (int)$defaults['event_non_member_open_weekday'], (int)$defaults['event_non_member_open_weeks']);
    $close = $previousWeekday($start, (int)$defaults['event_entry_close_weekday'], (int)$defaults['event_entry_close_weeks']);
    $lateOpen = $close->setTime((int)substr((string)$defaults['event_entry_close_time'],0,2), (int)substr((string)$defaults['event_entry_close_time'],3,2));
    $lateOpen = $lateOpen->setTimestamp($lateOpen->getTimestamp() + max(1,min(8760,(int)$defaults['event_late_entry_reopen_hours'])) * 3600);
    $lateClose = $start->modify('-' . max(0, (int)$defaults['event_late_entry_close_days']) . ' days');

    return [
        'event_date' => $start->format('Y-m-d'),
        'end_date' => $end->format('Y-m-d'),
        'start_time' => (string)$defaults['event_default_start_time'],
        'end_time' => (string)$defaults['event_default_end_time'],
        'entry_open_date' => $open->format('Y-m-d'),
        'entry_open_time' => (string)$defaults['event_member_open_time'],
        'non_member_entry_open_date' => $nonMemberOpen->format('Y-m-d'),
        'non_member_entry_open_time' => (string)$defaults['event_non_member_open_time'],
        'entry_close_date' => $close->format('Y-m-d'),
        'entry_close_time' => (string)$defaults['event_entry_close_time'],
        'late_entry_open_date' => $lateOpen->format('Y-m-d'),
        'late_entry_open_time' => $lateOpen->format('H:i'),
        'late_entry_close_date' => $lateClose->format('Y-m-d'),
        'late_entry_close_time' => (string)$defaults['event_late_entry_close_time'],
    ];
}

function event_duplicate_date_defaults(string $eventDate, array $settings = []): ?array
{
    return event_date_defaults($eventDate, $settings);
}

function buildDuplicatedEventPricingRows(?PDO $pdo, array $sourceEvent): array
{
    $sourceEventId = (int)($sourceEvent['id'] ?? 0);
    $eventTypeId = (int)($sourceEvent['event_type_id'] ?? 0);
    $sourceRows = fetchEventPricingRows($pdo, $sourceEventId);
    $schemeRows = [];
    $schemeId = $eventTypeId > 0 ? fetchDefaultPricingSchemeIdForEventType($pdo, $eventTypeId) : 0;
    if ($schemeId > 0) {
        $schemeRows = fetchPricingSchemeRows($pdo, $schemeId);
    }

    if ($sourceRows) return array_map(static function($row){unset($row['id'],$row['event_id'],$row['created_at'],$row['updated_at']);return $row;},$sourceRows); // Copy local overrides with new event-owned identities.

    $buildKeys = static function (array $row): array {
        $code = mb_strtolower(trim((string)($row['class_code'] ?? '')));
        $name = mb_strtolower(trim((string)($row['class_name'] ?? '')));
        $member = !empty($row['is_member_price']) ? '1' : '0';
        $junior = !empty($row['is_junior_ride']) ? '1' : '0';
        $keys = [];
        if ($code !== '') {
            $keys[] = $code . '|' . $member . '|' . $junior;
        }
        if ($name !== '') {
            $keys[] = $name . '|' . $member . '|' . $junior;
        }
        return $keys;
    };

    $schemePrices = [];
    foreach ($schemeRows as $row) {
        foreach ($buildKeys($row) as $key) {
            if ($key === '' || array_key_exists($key, $schemePrices)) {
                continue;
            }
            $schemePrices[$key] = (float)($row['price'] ?? 0);
        }
    }

    if (!$sourceRows && $schemeRows) {
        foreach ($schemeRows as $i => $row) {
            $sourceRows[] = [
                'sort_order' => (int)($row['sort_order'] ?? (($i + 1) * 10)),
                'class_name' => (string)($row['class_name'] ?? ''),
                'class_code' => $row['class_code'] ?? null,
                'class_group' => $row['class_group'] ?? null,
                'price' => (float)($row['price'] ?? 0),
                'is_member_price' => !empty($row['is_member_price']) ? 1 : 0,
                'is_junior_ride' => !empty($row['is_junior_ride']) ? 1 : 0,
                'enabled' => 1,
            ];
        }
    }

    $rows = [];
    foreach ($sourceRows as $i => $row) {
        $matchedPrice = null;
        foreach ($buildKeys($row) as $key) {
            if (array_key_exists($key, $schemePrices)) {
                $matchedPrice = $schemePrices[$key];
                break;
            }
        }
        $rows[] = [
            'sort_order' => (int)($row['sort_order'] ?? (($i + 1) * 10)),
            'class_name' => (string)($row['class_name'] ?? ''),
            'class_code' => ($row['class_code'] ?? null) !== '' ? $row['class_code'] : null,
            'class_group' => ($row['class_group'] ?? null) !== '' ? $row['class_group'] : null,
            'price' => $matchedPrice !== null ? $matchedPrice : (float)($row['price'] ?? 0),
            'is_member_price' => !empty($row['is_member_price']) ? 1 : 0,
            'is_junior_ride' => !empty($row['is_junior_ride']) ? 1 : 0,
            'enabled' => array_key_exists('enabled', $row) ? (!empty($row['enabled']) ? 1 : 0) : 1,
        ];
    }

    return $rows;
}

/**
 * @return int|false
 */
function duplicateEventAsDraft(?PDO $pdo, int $sourceEventId, string $rideDate, array &$alerts)
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }
    if ($sourceEventId <= 0) {
        $alerts[] = ['type' => 'danger', 'message' => 'Choose an event to copy.'];
        return false;
    }

    ensureEntryWindowColumns($pdo);
    $sourceEvent = fetchEventById($pdo, $sourceEventId);
    if (!$sourceEvent) {
        $alerts[] = ['type' => 'danger', 'message' => 'The source event could not be found.'];
        return false;
    }

    $dateDefaults = event_duplicate_date_defaults($rideDate, getSiteSettings($pdo));
    if (!$dateDefaults) {
        $alerts[] = ['type' => 'danger', 'message' => 'Enter a valid ride date.'];
        return false;
    }

    ensureEventPricingTables($pdo);
    ensureEntryComponentsTables($pdo);

    $newEventData = [
        'title' => (string)($sourceEvent['title'] ?? ''),
        'event_date' => $dateDefaults['event_date'],
        'end_date' => $dateDefaults['end_date'],
        'start_time' => $dateDefaults['start_time'],
        'end_time' => $dateDefaults['end_time'],
        'venue' => (string)($sourceEvent['venue'] ?? ''),
        'venue_id' => (int)($sourceEvent['venue_id'] ?? 0),
        'organiser' => (string)($sourceEvent['organiser'] ?? ''),
        'organiser_user_id' => (int)($sourceEvent['organiser_user_id'] ?? 0),
        'entry_open_date' => $dateDefaults['entry_open_date'],
        'entry_open_time' => $dateDefaults['entry_open_time'],
        'non_member_entry_open_date' => $dateDefaults['non_member_entry_open_date'],
        'non_member_entry_open_time' => $dateDefaults['non_member_entry_open_time'],
        'entry_close_date' => $dateDefaults['entry_close_date'],
        'entry_close_time' => $dateDefaults['entry_close_time'],
        'entry_form_json' => (string)($sourceEvent['entry_form'] ?? ''),
        'status' => 'draft',
        'description' => (string)($sourceEvent['description'] ?? ''),
        'event_type_id' => (int)($sourceEvent['event_type_id'] ?? 0),
        'capacity_enabled' => !empty($sourceEvent['capacity_enabled']) ? 1 : 0,
        'capacity_limit' => (int)($sourceEvent['capacity_limit'] ?? 50),
        'classes_offered' => (string)($sourceEvent['classes_offered'] ?? ''),
    ];

    $eventTypeId = (int)($sourceEvent['event_type_id'] ?? 0);
    $componentRows = fetchEventEntryComponents($pdo, $sourceEventId, $eventTypeId);
    try {$pricingRows = buildDuplicatedEventPricingRows($pdo, $sourceEvent);}
    catch(RuntimeException $e){$alerts[]=['type'=>'danger','message'=>$e->getMessage()];return false;}

    try {
        $pdo->beginTransaction();

        $entryOpenAt = trim($newEventData['entry_open_date'] . ' ' . $newEventData['entry_open_time']);
        $nonMemberEntryOpenAt = trim($newEventData['non_member_entry_open_date'] . ' ' . $newEventData['non_member_entry_open_time']);
        $entryCloseAt = trim($newEventData['entry_close_date'] . ' ' . $newEventData['entry_close_time']);
        $insertEvent = $pdo->prepare("
            INSERT INTO events (
                title, event_date, end_date, start_time, end_time, venue, venue_id, organiser, organiser_user_id,
                classes_offered, entry_open_at, non_member_entry_open_at, entry_close_at, late_entry_open_at, entry_form, status, description, event_type_id,
                capacity_enabled, capacity_limit, created_at, updated_at
            )
            VALUES (
                :title, :event_date, :end_date, :start_time, :end_time, :venue, :venue_id, :organiser, :organiser_user_id,
                :classes_offered, :entry_open_at, :non_member_entry_open_at, :entry_close_at, :late_entry_open_at, :entry_form, :status, :description, :event_type_id,
                :capacity_enabled, :capacity_limit, NOW(), NOW()
            )
        ");
        $insertEvent->execute([
            ':title' => $newEventData['title'],
            ':event_date' => $newEventData['event_date'],
            ':end_date' => $newEventData['end_date'] ?: null,
            ':start_time' => $newEventData['start_time'] ?: null,
            ':end_time' => $newEventData['end_time'] ?: null,
            ':venue' => $newEventData['venue'] !== '' ? $newEventData['venue'] : null,
            ':venue_id' => (int)$newEventData['venue_id'] > 0 ? (int)$newEventData['venue_id'] : null,
            ':organiser' => $newEventData['organiser'] !== '' ? $newEventData['organiser'] : null,
            ':organiser_user_id' => (int)$newEventData['organiser_user_id'] > 0 ? (int)$newEventData['organiser_user_id'] : null,
            ':classes_offered' => $newEventData['classes_offered'],
            ':entry_open_at' => $entryOpenAt !== '' ? $entryOpenAt : null,
            ':non_member_entry_open_at' => $nonMemberEntryOpenAt !== '' ? $nonMemberEntryOpenAt : null,
            ':entry_close_at' => $entryCloseAt !== '' ? $entryCloseAt : null,
            ':late_entry_open_at' => $dateDefaults['late_entry_open_date'].' '.$dateDefaults['late_entry_open_time'],
            ':entry_form' => $newEventData['entry_form_json'] !== '' ? $newEventData['entry_form_json'] : null,
            ':status' => 'draft',
            ':description' => $newEventData['description'],
            ':event_type_id' => (int)$newEventData['event_type_id'],
            ':capacity_enabled' => !empty($newEventData['capacity_enabled']) ? 1 : 0,
            ':capacity_limit' => max(1, (int)($newEventData['capacity_limit'] ?? 50)),
        ]);
        $newEventId = (int)$pdo->lastInsertId();

        if ($pricingRows) {
            $insPricing = $pdo->prepare("
                INSERT INTO event_pricing_rows (event_id, sort_order, class_name, class_code, class_group, price, foreign_recognition_price, is_member_price, is_junior_ride, rider_eligibility, enabled, created_at, updated_at)
                VALUES (:event_id, :sort_order, :class_name, :class_code, :class_group, :price, :foreign_recognition_price, :is_member_price, :is_junior_ride, :rider_eligibility, :enabled, NOW(), NOW())
            ");
            foreach ($pricingRows as $row) {
                $insPricing->execute([
                    ':event_id' => $newEventId,
                    ':sort_order' => (int)($row['sort_order'] ?? 0),
                    ':class_name' => (string)($row['class_name'] ?? ''),
                    ':class_code' => ($row['class_code'] ?? null) !== '' ? $row['class_code'] : null,
                    ':class_group' => ($row['class_group'] ?? null) !== '' ? $row['class_group'] : null,
                    ':price' => (float)($row['price'] ?? 0),
                    ':foreign_recognition_price' => ($row['foreign_recognition_price'] ?? null) !== null && $row['foreign_recognition_price'] !== '' ? (float)$row['foreign_recognition_price'] : null,
                    ':is_member_price' => !empty($row['is_member_price']) ? 1 : 0,
                    ':is_junior_ride' => !empty($row['is_junior_ride']) ? 1 : 0,
                    ':rider_eligibility' => $row['rider_eligibility']??(!empty($row['is_junior_ride'])?'junior':'senior'),
                    ':enabled' => !empty($row['enabled']) ? 1 : 0,
                ]);
            }
            $classes = [];
            foreach ($pricingRows as $row) {
                if (!empty($row['is_member_price']) || empty($row['enabled'])) {
                    continue;
                }
                $code = trim((string)($row['class_code'] ?? ''));
                $label = trim((string)($row['class_name'] ?? ''));
                $classes[] = [
                    'code' => $code !== '' ? $code : ($label !== '' ? $label : 'Class'),
                    'label' => $label !== '' ? $label : ($code !== '' ? $code : 'Class'),
                    'price' => format_price((float)($row['price'] ?? 0)),
                ];
            }
            $updClasses = $pdo->prepare("UPDATE events SET classes_offered = :classes_offered, updated_at = NOW() WHERE id = :id");
            $updClasses->execute([
                ':classes_offered' => json_encode($classes, JSON_UNESCAPED_UNICODE),
                ':id' => $newEventId,
            ]);
        }

        if ($componentRows) {
            $insComponent = $pdo->prepare("
                INSERT INTO event_entry_components (event_id, component_id, label_override, price_override, is_enabled, created_at, updated_at)
                VALUES (:event_id, :component_id, :label_override, :price_override, 1, NOW(), NOW())
            ");
            foreach ($componentRows as $row) {
                $componentId = (int)($row['id'] ?? 0);
                if ($componentId <= 0) {
                    continue;
                }
                $priceOverride = $row['price_override'] ?? null;
                $insComponent->execute([
                    ':event_id' => $newEventId,
                    ':component_id' => $componentId,
                    ':label_override' => (($row['label_override'] ?? '') !== '') ? $row['label_override'] : null,
                    ':price_override' => $priceOverride !== null && $priceOverride !== '' ? (float)$priceOverride : null,
                ]);
            }
        }

        $pdo->commit();
        return $newEventId;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $alerts[] = ['type' => 'danger', 'message' => 'Could not duplicate the event.'];
        return false;
    }
}

/**
 * @return int|false
 */
function saveEvent(?PDO $pdo, array $data, array &$alerts)
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }
    ensureEntryWindowColumns($pdo);
    ensureEventDetailsColumn($pdo);
    ensureEventEmergencyColumns($pdo);

    $eventId = isset($data['event_id']) ? (int)$data['event_id'] : 0;
    $lockedEvent = $eventId>0 && eventPricingLocked($pdo,$eventId) ? fetchEventById($pdo,$eventId) : null;
    if ($lockedEvent) {
        if ((int)($data['event_type_id']??0)!==(int)$lockedEvent['event_type_id'] || array_key_exists('class_selected',$data) || array_key_exists('class_price',$data)) {
            $alerts[]=['type'=>'danger','message'=>'Pricing and event type are locked while entries are open or recorded entries exist.'];
            return false;
        }
    }
    $title = trim((string)($data['title'] ?? ''));
    $eventDate = trim((string)($data['event_date'] ?? ''));
    $endDate = trim((string)($data['end_date'] ?? ''));
    $startTime = trim((string)($data['start_time'] ?? ''));
    $endTime = trim((string)($data['end_time'] ?? ''));
    $venue = trim((string)($data['venue'] ?? ''));
    $venueId = isset($data['venue_id']) ? (int)$data['venue_id'] : 0;
    $organiser = trim((string)($data['organiser'] ?? ''));
    $organiserUserId = isset($data['organiser_user_id']) ? (int)$data['organiser_user_id'] : 0;
    $committeeOrganiser = ($data['organiser_user_id'] ?? '') === 'committee';
    $classPrices = $data['class_price'] ?? [];
    $selectedClasses = $data['class_selected'] ?? [];
    $classesOffered = null;
    $hasLegacyClassInputs = array_key_exists('class_selected', $data) || array_key_exists('class_price', $data);
    $eventTypeIdInput = (int)($data['event_type_id'] ?? 0);
    $eventTypes = fetchEventTypes($pdo);
    $selectedType = findEventType($eventTypes, $eventTypeIdInput);
    $eventTypeId = (int)($selectedType['id'] ?? 0);
    $eventTypeName = $selectedType['name'] ?? 'Ride';
    if ($venueId > 0) {
        $venueRow = fetchVenueById($pdo, $venueId);
        if ($venueRow) {
            $venue = (string)($venueRow['name'] ?? $venue);
        } else {
            $venueId = 0;
        }
    }
    if ($eventId > 0 && !array_key_exists('organiser', $data) && !array_key_exists('organiser_user_id', $data)) {
        try {
            $stmt = $pdo->prepare("SELECT organiser, organiser_user_id FROM events WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $eventId]);
            $existingRow = $stmt->fetch() ?: [];
            if ($organiserUserId <= 0) {
                $organiser = trim((string)($existingRow['organiser'] ?? $organiser));
                $organiserUserId = (int)($existingRow['organiser_user_id'] ?? $organiserUserId);
            }
        } catch (PDOException $e) {
            // ignore
        }
    }
    if ($committeeOrganiser) {
        $organiser = 'Committee';
        $organiserUserId = 0;
    } elseif (array_key_exists('organiser_user_id', $data) && $organiserUserId <= 0) {
        $organiser = '';
    }
    if ($organiserUserId > 0) {
        $organiserUser = fetchEligibleEventOrganiserById($pdo, $organiserUserId);
        if ($organiserUser) {
            $organiserName = trim((string)(($organiserUser['first_name'] ?? '') . ' ' . ($organiserUser['last_name'] ?? '')));
            $organiser = $organiserName !== '' ? $organiserName : (string)($organiserUser['email'] ?? '');
        } else {
            $organiserUserId = 0;
        }
    }
    $emergencyUseOrganiser = !empty($data['emergency_use_organiser']) ? 1 : 0;
    $emergencyPhone = trim((string)($data['emergency_phone'] ?? ''));
    if (strtolower(trim($eventTypeName)) === 'ride') {
        $effectiveEmergencyPhone = $emergencyUseOrganiser ? eventOrganiserPhone($pdo, $organiserUserId) : $emergencyPhone;
        if ($effectiveEmergencyPhone !== '' && !isUsableRideEmergencyPhone($effectiveEmergencyPhone)) {
            $alerts[] = ['type' => 'danger', 'field' => 'emergency_phone', 'message' => $emergencyUseOrganiser ? 'The organiser has no usable phone number. Untick Use organiser’s number and enter a Ride Emergency Number.' : 'Enter a valid Ride Emergency Number (up to 60 characters).'];
            return false;
        }
    }
    $emergencyPhone = $emergencyUseOrganiser ? null : ($emergencyPhone ?: null);
    $entryOpenDate = trim((string)($data['entry_open_date'] ?? ''));
    $entryOpenTime = trim((string)($data['entry_open_time'] ?? ''));
    $nonMemberEntryOpenDate = trim((string)($data['non_member_entry_open_date'] ?? ''));
    $nonMemberEntryOpenTime = trim((string)($data['non_member_entry_open_time'] ?? ''));
    $entryCloseDate = trim((string)($data['entry_close_date'] ?? ''));
    $entryCloseTime = trim((string)($data['entry_close_time'] ?? ''));
    $sendReminderEmails = !empty($data['send_reminder_emails']) ? 1 : 0;
    $lateEntriesEnabled = !empty($data['late_entries_enabled']) ? 1 : 0;
    $lateEntryOpenDate = trim((string)($data['late_entry_open_date'] ?? ''));
    $lateEntryOpenTime = trim((string)($data['late_entry_open_time'] ?? ''));
    $lateEntryCloseDate = trim((string)($data['late_entry_close_date'] ?? ''));
    $lateEntryCloseTime = trim((string)($data['late_entry_close_time'] ?? ''));
    $lateEntryFee = max(0, price_to_number($data['late_entry_fee'] ?? 0));
    $entryFormJson = trim((string)($data['entry_form_json'] ?? ''));
    $entryFormValue = $entryFormJson !== '' ? $entryFormJson : null;
    if ($hasLegacyClassInputs && is_array($selectedClasses)) {
        $classesOffered = [];
        foreach ($selectedClasses as $code) {
            $code = trim((string)$code);
            if ($code === '') {
                continue;
            }
            $price = trim((string)($classPrices[$code] ?? ''));
            $classesOffered[] = [
                'code' => $code,
                'label' => $code,
                'price' => $price,
            ];
        }
    }
    if (isset($data['classes_offered']) && is_string($data['classes_offered'])) {
        $classesOffered = $data['classes_offered'];
        $hasLegacyClassInputs = true;
    }

    // If we're saving an existing event and the admin UI did not submit legacy class inputs,
    // preserve the existing classes_offered value. This prevents event_edit.php (which now
    // uses event_pricing_rows) from accidentally clearing classes_offered before the post-save
    // sync step runs.
    if ($eventId > 0 && !$hasLegacyClassInputs) {
        try {
            $stmt = $pdo->prepare("SELECT classes_offered FROM events WHERE id = :id LIMIT 1");
            $stmt->execute([':id' => $eventId]);
            $classesOffered = (string)($stmt->fetchColumn() ?: '');
        } catch (PDOException $e) {
            $classesOffered = '';
        }
    }
    if ($classesOffered === null) {
        $classesOffered = json_encode([], JSON_UNESCAPED_UNICODE);
    }
    $status = $data['status'] ?? 'draft';
    $description = sanitize_rich_html((string)($data['description'] ?? ''));
    $eventTypes = fetchEventTypes($pdo);
    $selectedType = findEventType($eventTypes, (int)($data['event_type_id'] ?? 0), (string)($data['event_type'] ?? ''));
    $eventTypeId = (int)($selectedType['id'] ?? 0);
    $eventTypeName = trim((string)($selectedType['name'] ?? $data['event_type'] ?? 'Ride'));
    $detailsHtml = trim((string)($data['details_html'] ?? ''));
    $detailsHtml = sanitize_rich_html($detailsHtml);

    if ($title === '' || $eventDate === '') {
        $alerts[] = ['type' => 'danger', 'message' => 'Event title and start date are required.'];
        return false;
    }

    if (!in_array($status, ['draft', 'published'], true)) {
        $status = 'draft';
    }
    $dateDefaults = event_date_defaults($eventDate, getSiteSettings($pdo));
    if ($dateDefaults) {
        $endDate = $endDate !== '' ? $endDate : $dateDefaults['end_date'];
        $startTime = $startTime !== '' ? $startTime : $dateDefaults['start_time'];
        $endTime = $endTime !== '' ? $endTime : $dateDefaults['end_time'];
        $entryOpenDate = $entryOpenDate !== '' ? $entryOpenDate : $dateDefaults['entry_open_date'];
        $entryOpenTime = $entryOpenTime !== '' ? $entryOpenTime : $dateDefaults['entry_open_time'];
        $nonMemberEntryOpenDate = $nonMemberEntryOpenDate !== '' ? $nonMemberEntryOpenDate : $dateDefaults['non_member_entry_open_date'];
        $nonMemberEntryOpenTime = $nonMemberEntryOpenTime !== '' ? $nonMemberEntryOpenTime : $dateDefaults['non_member_entry_open_time'];
        $entryCloseDate = $entryCloseDate !== '' ? $entryCloseDate : $dateDefaults['entry_close_date'];
        $entryCloseTime = $entryCloseTime !== '' ? $entryCloseTime : $dateDefaults['entry_close_time'];
        $lateEntryCloseDate = $lateEntryCloseDate !== '' ? $lateEntryCloseDate : $dateDefaults['late_entry_close_date'];
        $lateEntryCloseTime = $lateEntryCloseTime !== '' ? $lateEntryCloseTime : $dateDefaults['late_entry_close_time'];
    }
    $entryOpenAt = $entryOpenDate !== '' ? trim($entryOpenDate . ' ' . $entryOpenTime) : null;
    $nonMemberEntryOpenAt = $nonMemberEntryOpenDate !== '' ? trim($nonMemberEntryOpenDate . ' ' . $nonMemberEntryOpenTime) : null;
    $entryCloseAt = $entryCloseDate !== '' ? trim($entryCloseDate . ' ' . $entryCloseTime) : null;
    $lateEntryCloseAt = $lateEntryCloseDate !== '' ? trim($lateEntryCloseDate . ' ' . $lateEntryCloseTime) : null;
    try {
        $zone = new DateTimeZone('Europe/London');
        $normalClose = new DateTimeImmutable((string)$entryCloseAt, $zone);
        if ($lateEntryOpenDate === '' && $lateEntryOpenTime === '') {
            // Preserve an existing event's snapshot when an older editor omits these inputs.
            $existingOpen = $eventId > 0 ? ($pdo->query('SELECT late_entry_open_at FROM events WHERE id='.(int)$eventId)->fetchColumn() ?: null) : null;
            $hours = max(1,min(8760,(int)(getSiteSettings($pdo)['event_late_entry_reopen_hours'] ?? 6)));
            $lateEntryOpenAt = $existingOpen ?: $normalClose->setTimestamp($normalClose->getTimestamp()+$hours*3600)->format('Y-m-d H:i:s');
        } else {
            $input = $lateEntryOpenDate . ' ' . $lateEntryOpenTime;
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $input, $zone);
            if (!$parsed || $parsed->format('Y-m-d H:i') !== $input) throw new RuntimeException('Enter a valid late-entry reopening date and time.');
            $lateEntryOpenAt = $parsed->format('Y-m-d H:i:s');
        }
        $reopen = new DateTimeImmutable($lateEntryOpenAt,$zone);
        if ($lateEntriesEnabled && ($reopen <= $normalClose || !$lateEntryCloseAt || $reopen >= new DateTimeImmutable($lateEntryCloseAt,$zone))) {
            throw new RuntimeException('Late entries must reopen after normal entries close and before late entries close.');
        }
    } catch (Exception $e) {
        $alerts[] = ['type'=>'danger','message'=>$e instanceof RuntimeException ? $e->getMessage() : 'Enter valid entry closing and reopening dates.'];
        return false;
    }

    if ($lockedEvent) {
        $classesOffered = $lockedEvent['classes_offered'];
    }
    $capacityEnabled = !empty($data['capacity_enabled']) ? 1 : 0;
    $capacityLimit = (int)($data['capacity_limit'] ?? 50);
    if ($capacityLimit < 1) {
        $capacityLimit = 50;
    }

    try {
        if ($eventId > 0) {
            $stmt = $pdo->prepare("
                UPDATE events SET
                    title = :title,
                    event_date = :event_date,
                    end_date = :end_date,
                    start_time = :start_time,
                    end_time = :end_time,
                    venue = :venue,
                    venue_id = :venue_id,
                    organiser = :organiser,
                    organiser_user_id = :organiser_user_id,
                    emergency_use_organiser = :emergency_use_organiser, emergency_phone = :emergency_phone,
                    classes_offered = :classes_offered,
                    entry_open_at = :entry_open_at,
                    non_member_entry_open_at = :non_member_entry_open_at,
                    entry_close_at = :entry_close_at,
                    send_reminder_emails = :send_reminder_emails,
                    late_entries_enabled = :late_entries_enabled,
                    late_entry_open_at = :late_entry_open_at,
                    late_entry_close_at = :late_entry_close_at,
                    late_entry_fee = :late_entry_fee,
                    entry_form = :entry_form,
                    status = :status,
                    description = :description,
                    details_html = :details_html,
                    event_type_id = :event_type_id,
                    capacity_enabled = :capacity_enabled,
                    capacity_limit = :capacity_limit,
                    updated_at = NOW()
                WHERE id = :id
            ");
            $stmt->execute([
                ':title' => $title,
                ':event_date' => $eventDate,
                ':end_date' => $endDate ?: null,
                ':start_time' => $startTime ?: null,
                ':end_time' => $endTime ?: null,
                ':venue' => $venue,
                ':venue_id' => $venueId > 0 ? $venueId : null,
                ':organiser' => $organiser ?: null,
                ':organiser_user_id' => $organiserUserId > 0 ? $organiserUserId : null,
                ':emergency_use_organiser' => $emergencyUseOrganiser,
                ':emergency_phone' => $emergencyPhone,
                ':classes_offered' => $lockedEvent ? $lockedEvent['classes_offered'] : (is_string($classesOffered) ? $classesOffered : json_encode($classesOffered, JSON_UNESCAPED_UNICODE)),
                ':entry_open_at' => $entryOpenAt ?: null,
                ':non_member_entry_open_at' => $nonMemberEntryOpenAt ?: null,
                ':entry_close_at' => $entryCloseAt ?: null,
                ':send_reminder_emails' => $sendReminderEmails,
                ':late_entries_enabled' => $lateEntriesEnabled,
                ':late_entry_open_at' => $lateEntryOpenAt,
                ':late_entry_close_at' => $lateEntryCloseAt ?: null,
                ':late_entry_fee' => $lateEntryFee,
                ':entry_form' => $entryFormValue,
                ':status' => $status,
                ':description' => $description,
                ':details_html' => $detailsHtml ?: null,
                ':event_type_id' => $eventTypeId ?: null,
                ':capacity_enabled' => $capacityEnabled,
                ':capacity_limit' => $capacityLimit,
                ':id' => $eventId,
            ]);
            if (function_exists('syncEventReminderCampaigns')) syncEventReminderCampaigns($pdo, $eventId);
            return $eventId;
        }
        $stmt = $pdo->prepare("
            INSERT INTO events (title, event_date, end_date, start_time, end_time, venue, venue_id, organiser, organiser_user_id, emergency_use_organiser, emergency_phone, classes_offered, entry_open_at, non_member_entry_open_at, entry_close_at, send_reminder_emails, late_entries_enabled, late_entry_open_at, late_entry_close_at, late_entry_fee, entry_form, status, description, details_html, event_type_id, capacity_enabled, capacity_limit, created_at, updated_at)
            VALUES (:title, :event_date, :end_date, :start_time, :end_time, :venue, :venue_id, :organiser, :organiser_user_id, :emergency_use_organiser, :emergency_phone, :classes_offered, :entry_open_at, :non_member_entry_open_at, :entry_close_at, :send_reminder_emails, :late_entries_enabled, :late_entry_open_at, :late_entry_close_at, :late_entry_fee, :entry_form, :status, :description, :details_html, :event_type_id, :capacity_enabled, :capacity_limit, NOW(), NOW())
        ");
        $stmt->execute([
            ':title' => $title,
            ':event_date' => $eventDate,
            ':end_date' => $endDate ?: null,
            ':start_time' => $startTime ?: null,
            ':end_time' => $endTime ?: null,
            ':venue' => $venue,
            ':venue_id' => $venueId > 0 ? $venueId : null,
            ':organiser' => $organiser ?: null,
            ':organiser_user_id' => $organiserUserId > 0 ? $organiserUserId : null,
                ':emergency_use_organiser' => $emergencyUseOrganiser,
                ':emergency_phone' => $emergencyPhone,
            ':classes_offered' => $lockedEvent ? $lockedEvent['classes_offered'] : (is_string($classesOffered) ? $classesOffered : json_encode($classesOffered, JSON_UNESCAPED_UNICODE)),
            ':entry_open_at' => $entryOpenAt ?: null,
            ':non_member_entry_open_at' => $nonMemberEntryOpenAt ?: null,
            ':entry_close_at' => $entryCloseAt ?: null,
            ':send_reminder_emails' => $sendReminderEmails,
            ':late_entries_enabled' => $lateEntriesEnabled,
            ':late_entry_open_at' => $lateEntryOpenAt,
            ':late_entry_close_at' => $lateEntryCloseAt ?: null,
            ':late_entry_fee' => $lateEntryFee,
            ':entry_form' => $entryFormValue,
            ':status' => $status,
            ':description' => $description,
            ':details_html' => $detailsHtml ?: null,
            ':event_type_id' => $eventTypeId ?: null,
            ':capacity_enabled' => $capacityEnabled,
            ':capacity_limit' => $capacityLimit,
        ]);
        $newEventId = (int)$pdo->lastInsertId();
        if (function_exists('syncEventReminderCampaigns')) syncEventReminderCampaigns($pdo, $newEventId);
        return $newEventId;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save event.'];
        return false;
    }
}

function ensureEventEmergencyColumns(?PDO $pdo): void
{
    if (!$pdo) return;
    if (!table_column_exists($pdo, 'events', 'emergency_use_organiser')) {
        $pdo->exec("ALTER TABLE events ADD COLUMN emergency_use_organiser TINYINT(1) NOT NULL DEFAULT 1");
    }
    if (!table_column_exists($pdo, 'events', 'emergency_phone')) {
        $pdo->exec("ALTER TABLE events ADD COLUMN emergency_phone VARCHAR(60) NULL DEFAULT NULL");
    }
}

function eventOrganiserPhone(?PDO $pdo, int $userId): string
{
    if (!$pdo || $userId <= 0) return '';
    $stmt = $pdo->prepare("SELECT p.phone FROM people p JOIN users u ON u.id = p.owner_user_id
        WHERE u.id = :id AND COALESCE(p.is_archived, 0) = 0
        AND LOWER(TRIM(p.first_name)) = LOWER(TRIM(u.first_name))
        AND LOWER(TRIM(p.last_name)) = LOWER(TRIM(u.last_name))");
    $stmt->execute([':id' => $userId]);
    $rows = $stmt->fetchAll();
    return count($rows) === 1 ? trim((string)($rows[0]['phone'] ?? '')) : '';
}

function isUsableRideEmergencyPhone(string $phone): bool
{
    return $phone !== '' && mb_strlen($phone) <= 60
        && (bool)preg_match('/^\+?[0-9 ()-]*[0-9][0-9 ()-]*$/', $phone);
}

function riderNotesNeedsEmergencyWarning(?PDO $pdo, array $event): bool
{
    return !isUsableRideEmergencyPhone(rideEmergencyPhone($pdo, $event));
}

function rideEmergencyPhone(?PDO $pdo, array $event): string
{
    return !empty($event['emergency_use_organiser'] ?? 1)
        ? eventOrganiserPhone($pdo, (int)($event['organiser_user_id'] ?? 0))
        : trim((string)($event['emergency_phone'] ?? ''));
}

function ensureEventOrganiserUserColumn(?PDO $pdo): void
{
    if (!$pdo) {
        return;
    }
    try {
        if (!table_column_exists($pdo, 'events', 'organiser_user_id')) {
            $pdo->exec("ALTER TABLE events ADD COLUMN organiser_user_id INT UNSIGNED NULL DEFAULT NULL AFTER organiser");
        }
        if (
            !table_index_exists($pdo, 'events', 'idx_events_organiser_user_id')
            && !table_index_on_column_exists($pdo, 'events', 'organiser_user_id')
            && table_index_count($pdo, 'events') < 64
        ) {
            $pdo->exec("ALTER TABLE events ADD INDEX idx_events_organiser_user_id (organiser_user_id)");
        }
    } catch (PDOException $e) {
        // ignore; callers remain resilient
    }
}

function fetchEligibleEventOrganisers(?PDO $pdo): array
{
    if (!$pdo) {
        return [];
    }
    try {
        $stmt = $pdo->query("
            SELECT u.id, u.email, u.first_name, u.last_name, r.name AS role, r.level AS level
            FROM users u
            JOIN roles r ON r.id = u.role_id
            WHERE LOWER(r.name) IN ('organiser', 'manager', 'admin', 'superadmin', 'developer')
            ORDER BY COALESCE(NULLIF(TRIM(CONCAT(u.first_name, ' ', u.last_name)), ''), u.email) ASC, u.id ASC
        ");
        return $stmt->fetchAll() ?: [];
    } catch (PDOException $e) {
        return [];
    }
}

function fetchEligibleEventOrganiserById(?PDO $pdo, int $userId): ?array
{
    if (!$pdo || $userId <= 0) {
        return null;
    }
    try {
        $stmt = $pdo->prepare("
            SELECT u.id, u.email, u.first_name, u.last_name, r.name AS role, r.level AS level
            FROM users u
            JOIN roles r ON r.id = u.role_id
            WHERE u.id = :id
              AND LOWER(r.name) IN ('organiser', 'manager', 'admin', 'superadmin', 'developer')
            LIMIT 1
        ");
        $stmt->execute([':id' => $userId]);
        $row = $stmt->fetch();
        return $row ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

function deleteEvent(?PDO $pdo, int $id, array &$alerts): bool
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }

    try {
        $stmt = $pdo->prepare("DELETE FROM events WHERE id = :id");
        $stmt->execute([':id' => $id]);
        return true;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not delete event.'];
        return false;
    }
}

function defaultFaqs(): array
{
    return [
        ['id' => 0, 'question' => 'Do I need my own horse?', 'answer' => 'Most riders bring their own horse, but pairing opportunities occasionally arise through the club.'],
        ['id' => 0, 'question' => 'What distances can I start with?', 'answer' => 'Pleasure rides often start around 8 miles with competitive trail rides from 20 miles upward.'],
    ];
}

function fetchFaqs(?PDO $pdo, bool $publishedOnly = false): array
{
    if (!$pdo) {
        return defaultFaqs();
    }

    try {
        ensureContentArchiveColumn($pdo, 'faqs');
        $stmt = $pdo->query("SELECT * FROM faqs WHERE is_archived=0" . ($publishedOnly ? " AND is_published=1" : "") . " ORDER BY display_order ASC, id DESC");
        return $stmt->fetchAll();
    } catch (PDOException $e) {
        return defaultFaqs();
    }
}

function fetchFaqById(?PDO $pdo, int $id): ?array
{
    if (!$pdo || $id <= 0) {
        return null;
    }
    try {
        $stmt = $pdo->prepare("SELECT * FROM faqs WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $id]);
        return $stmt->fetch() ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

function saveFaq(?PDO $pdo, array $data, array &$alerts): bool
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }

    $faqId = isset($data['faq_id']) ? (int)$data['faq_id'] : 0;
    $question = trim((string)($data['question'] ?? ''));
    $answer = trim((string)($data['answer'] ?? ''));
    $displayOrder = (int)($data['display_order'] ?? 0);

    if ($question === '' || $answer === '') {
        $alerts[] = ['type' => 'danger', 'message' => 'FAQ question and answer are required.'];
        return false;
    }

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS faqs (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                question TEXT NOT NULL,
                answer TEXT NOT NULL,
                display_order INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            )
        ");

        ensureContentArchiveColumn($pdo, 'faqs');
        if ($faqId > 0) {
            $stmt = $pdo->prepare("
                UPDATE faqs SET
                    question = :question,
                    answer = :answer,
                    display_order = :display_order,
                    is_published = :is_published,
                    updated_at = NOW()
                WHERE id = :id
            ");
            $stmt->execute([
                ':question' => $question,
                ':answer' => $answer,
                ':display_order' => $displayOrder,
                ':is_published' => !empty($data['is_published']) ? 1 : 0,
                ':id' => $faqId,
            ]);
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO faqs (question, answer, display_order, is_published, created_at, updated_at)
                VALUES (:question, :answer, :display_order, :is_published, NOW(), NOW())
            ");
            $stmt->execute([
                ':question' => $question,
                ':answer' => $answer,
                ':display_order' => $displayOrder,
                ':is_published' => !empty($data['is_published']) ? 1 : 0,
            ]);
        }
        return true;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not save FAQ.'];
        return false;
    }
}

function deleteFaq(?PDO $pdo, int $id, array &$alerts): bool
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return false;
    }

    try {
        $stmt = $pdo->prepare("DELETE FROM faqs WHERE id = :id");
        $stmt->execute([':id' => $id]);
        return true;
    } catch (PDOException $e) {
        $alerts[] = ['type' => 'danger', 'message' => 'Could not delete FAQ.'];
        return false;
    }
}

/**
 * Dynamic page sections mapping.
 *
 * Keep per-page dynamic integrations here so templates can stay generic.
 * Return value:
 * - before_content: renders before the main content row
 * - after_body: renders inside the main content card, after static body_html
 */
function page_dynamic_sections(?PDO $pdo, array $page, string $basePath = ''): array
{
    $sections = [
        'before_content' => '',
        'after_body' => '',
    ];

    return $sections;
}

/** The first published page is also the section's overview/banner source. */
function menu_section_banner_page(array $pages, string $group): ?array
{
    if ($group === '' || in_array($group, ['home', 'not-on-menu'], true)) return null;
    foreach ($pages as $page) {
        if (($page['nav_group'] ?? '') === $group && !empty($page['is_published'])) return $page;
    }
    return null;
}

function buildNavTree(array $pages): array
{
    $nav = [];
    foreach (NAV_GROUPS as $key => $label) {
        if ($key === 'not-on-menu') {
            continue;
        }
        $nav[$key] = ['label' => $label, 'pages' => []];
    }

    foreach ($pages as $page) {
        if ((string)($page['slug'] ?? '') === 'home') {
            continue;
        }
        $group = $page['nav_group'] ?? 'home';
        if ($group === 'not-on-menu') {
            continue;
        }
        if (!isset($nav[$group])) {
            $nav[$group] = ['label' => ucfirst(str_replace('-', ' ', $group)), 'pages' => []];
        }
        $nav[$group]['pages'][] = $page;
    }

    return $nav;
}

function contentCounts(array $pages, array $events, array $faqs): array
{
    return [
        'pages' => count($pages),
        'events' => count($events),
        'faqs' => count($faqs),
    ];
}

function ensureAwardsTables(?PDO $pdo): void
{
    if (!$pdo) return;
    $pdo->exec("CREATE TABLE IF NOT EXISTS award_catalog (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        source_award_id INT UNSIGNED DEFAULT NULL UNIQUE,
        name VARCHAR(180) NOT NULL,
        description_html MEDIUMTEXT DEFAULT NULL,
        image_asset_id INT UNSIGNED DEFAULT NULL,
        legacy_image_filename VARCHAR(255) DEFAULT NULL,
        legacy_type VARCHAR(10) DEFAULT NULL,
        legacy_branch INT DEFAULT NULL,
        display_order INT NOT NULL DEFAULT 100,
        is_published TINYINT(1) NOT NULL DEFAULT 1,
        is_archived TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_awards_display (is_archived, is_published, display_order)
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS award_winners (
        id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        award_id INT UNSIGNED NOT NULL,
        award_year INT NOT NULL,
        winner_name VARCHAR(255) NOT NULL,
        source_winner_id INT UNSIGNED DEFAULT NULL UNIQUE,
        is_published TINYINT(1) NOT NULL DEFAULT 1,
        is_archived TINYINT(1) NOT NULL DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        INDEX idx_award_winners (award_id, is_archived, is_published, award_year)
    ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
}

function fetchAwards(?PDO $pdo, bool $webOnly = false, bool $includeArchived = true): array
{
    if (!$pdo) return [];
    ensureAwardsTables($pdo);
    $sql = 'SELECT * FROM award_catalog';
    if ($webOnly) $sql .= ' WHERE is_published=1 AND is_archived=0';
    elseif (!$includeArchived) $sql .= ' WHERE is_archived=0';
    $sql .= ' ORDER BY display_order ASC, name ASC';
    return $pdo->query($sql)->fetchAll() ?: [];
}

function fetchAwardWinners(?PDO $pdo, int $awardId = 0, bool $webOnly = false): array
{
    if (!$pdo) return [];
    ensureAwardsTables($pdo);
    $sql = 'SELECT * FROM award_winners WHERE 1=1'; $params = [];
    if ($awardId > 0) { $sql .= ' AND award_id=:award_id'; $params[':award_id'] = $awardId; }
    if ($webOnly) $sql .= ' AND is_published=1 AND is_archived=0';
    $sql .= ' ORDER BY award_year DESC, winner_name ASC';
    $stmt = $pdo->prepare($sql); $stmt->execute($params); return $stmt->fetchAll() ?: [];
}
