<?php
declare(strict_types=1);

function defaultAdminMenuItems(): array
{
    $rows = [
        ['dashboard', 'Dashboard', 'index.php', 'fa-solid fa-gauge-high'],
        ['pages', 'Pages', 'pages.php', 'fa-solid fa-file-lines'],
        ['news', 'News', 'news.php', 'fa-solid fa-newspaper'],
        ['announcements', 'Announcements', 'announcements.php', 'fa-solid fa-bullhorn'],
        ['advertising', 'Advertising', 'advertising.php', 'fa-solid fa-rectangle-ad'],
        ['asset_library', 'Document & Image Library', 'asset_library.php', 'fa-solid fa-photo-film'],
        ['events', 'Events', 'events.php', 'fa-solid fa-calendar-days'],
        ['ride_organiser', 'Ride Organiser', 'ride_organiser.php', 'fa-solid fa-clipboard-list'],
        ['event_types', 'Event Types', 'event_types.php', 'fa-solid fa-list-check'],
        ['venues', 'Venues', 'venues.php', 'fa-solid fa-location-dot'],
        ['pricing_schemes', 'Pricing Schemes', 'pricing_schemes.php', 'fa-solid fa-tags'],
        ['bookings', 'Bookings', 'bookings.php', 'fa-solid fa-ticket'],
        ['finance', 'Finance', 'finance.php', 'fa-solid fa-sterling-sign'],
        ['legacy_balances', 'Legacy Credit Import', 'legacy_balances.php', 'fa-solid fa-coins'],
        ['stripe_fulfilment', 'Stripe Fulfilment', 'stripe_fulfilment.php', 'fa-solid fa-money-bill-transfer'],
        ['coupons', 'Coupons', 'coupons.php', 'fa-solid fa-ticket'],
        ['email', 'Email', 'email.php', 'fa-solid fa-envelope'],
        ['email_campaigns', 'Email Campaigns', 'campaigns.php', 'fa-solid fa-paper-plane'],
        ['entry_components', 'Entry Components', 'entry_components.php', 'fa-solid fa-puzzle-piece'],
        ['faqs', 'FAQs', 'faqs.php', 'fa-solid fa-circle-question'],
        ['help', 'Help', 'help.php', 'fa-solid fa-life-ring'],
        ['help_accounts', 'Screen Guidance', 'account_intros.php', 'fa-solid fa-circle-info'],
        ['dev_tasks', 'Dev Tasks', 'dev_tasks.php', 'fa-solid fa-list-check'],
        ['memberships', 'Memberships', 'memberships.php', 'fa-solid fa-id-card'],
        ['members', 'Members', 'members.php', 'fa-solid fa-user-group'],
        ['external_recognition', 'External Recognition', 'external_recognition.php', 'fa-solid fa-id-card-clip'],
        ['awards', 'Awards', 'awards.php', 'fa-solid fa-trophy'],
        ['people', 'People', 'people.php', 'fa-solid fa-address-book'],
        ['horses', 'Horses', 'horses.php', 'fa-solid fa-horse'],
        ['users', 'Users', 'users.php', 'fa-solid fa-users-gear'],
        ['settings', 'Settings', 'settings.php', 'fa-solid fa-gear'],
        ['menu', 'Menu', 'menu.php', 'fa-solid fa-bars'],
        ['tech', 'Tech', 'tech.php', 'fa-solid fa-screwdriver-wrench'],
        ['tech_email', 'Live Email Settings', 'email.php?view=settings', 'fa-solid fa-server'],
        ['testing_reset', 'Reset test data', 'testing_reset.php', 'fa-solid fa-eraser'],
        ['image_folders', 'Storage Folders', 'image_folders.php', 'fa-solid fa-folder-tree'],
        ['archives', 'Archives', 'archives.php', 'fa-solid fa-box-archive'],
        ['import_workspace', 'Import workspace', 'import_workspace.php', 'fa-solid fa-database'],
        ['old_image_library', 'Manage Old Library', 'old_image_library.php', 'fa-solid fa-images'],
        ['onboarding', 'Onboarding', 'onboarding.php', 'fa-solid fa-list-check'],
        ['audit_log', 'Audit Log', 'audit_log.php', 'fa-solid fa-clock-rotate-left'],
        ['email_delivery_issues', 'Email Delivery Issues', 'email_delivery_issues.php', 'fa-solid fa-envelope-circle-check'],
        ['migration_management', 'Migration Management', 'migration_management.php', 'fa-solid fa-list-check'],
    ];
    $out = [];
    foreach ($rows as $index => $row) {
        $out[] = [
            'id' => 0,
            'menu_key' => $row[0],
            'label' => $row[1],
            'href' => $row[2],
            'icon_class' => $row[3],
            'parent_id' => null,
            'display_order' => ($index + 1) * 10,
            'is_active' => 1,
            'required_roles' => implode(',', adminMenuFixedRoles($row[0])),
            'is_system' => 1,
        ];
    }
    return $out;
}

function adminMenuFixedRoles(string $key): array
{
    if ($key === 'onboarding') return ['superadmin', 'admin', 'manager'];
    if ($key === 'old_image_library') return ['superadmin', 'admin', 'manager'];
    if ($key === 'import_workspace') return ['developer'];
    if ($key === 'menu') return ['developer', 'superadmin'];
    if (in_array($key, ['finance', 'stripe_fulfilment', 'legacy_balances', 'archives'], true)) return ['superadmin', 'admin'];
    if (in_array($key, ['tech', 'tech_email', 'testing_reset', 'image_folders', 'coupons', 'audit_log'], true)) {
        return ['superadmin'];
    }
    if (in_array($key, ['users', 'email', 'email_campaigns', 'email_delivery_issues', 'migration_management', 'pricing_schemes', 'event_types', 'people', 'horses', 'external_recognition', 'awards', 'menu', 'asset_library', 'help', 'help_accounts'], true)) {
        return ['superadmin', 'admin', 'manager'];
    }
    return ['superadmin', 'admin', 'manager', 'organiser'];
}

function ensureAdminMenuTable(?PDO $pdo): void
{
    if (!$pdo) {
        return;
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS admin_menu_items (
            id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            menu_key VARCHAR(64) NOT NULL UNIQUE,
            label VARCHAR(100) NOT NULL,
            href VARCHAR(255) DEFAULT NULL,
            icon_class VARCHAR(100) NOT NULL DEFAULT 'fa-solid fa-circle',
            parent_id INT UNSIGNED DEFAULT NULL,
            display_order INT NOT NULL DEFAULT 0,
            is_active TINYINT(1) NOT NULL DEFAULT 1,
            required_roles VARCHAR(100) NOT NULL DEFAULT 'superadmin,admin,manager,organiser',
            is_system TINYINT(1) NOT NULL DEFAULT 0,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_admin_menu_parent_order (parent_id, display_order)
        ) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci
    ");
    if (!table_column_exists($pdo, 'admin_menu_items', 'is_deleted')) {
        $pdo->exec("ALTER TABLE admin_menu_items ADD COLUMN is_deleted TINYINT(1) NOT NULL DEFAULT 0");
        // Apply the revised Finance default once; later menu edits remain intact.
        $pdo->exec("UPDATE admin_menu_items SET required_roles = 'developer,superadmin,admin' WHERE menu_key = 'finance'");
        $pdo->exec("UPDATE admin_menu_items SET required_roles = 'developer,superadmin' WHERE menu_key = 'menu'");
    }
    if (!table_column_exists($pdo, 'admin_menu_items', 'item_type')) {
        $pdo->exec("ALTER TABLE admin_menu_items ADD COLUMN item_type VARCHAR(16) NOT NULL DEFAULT 'link'");
    }
    if (!table_column_exists($pdo, 'admin_menu_items', 'icon_class')) {
        $pdo->exec("ALTER TABLE admin_menu_items ADD COLUMN icon_class VARCHAR(100) NOT NULL DEFAULT 'fa-solid fa-circle' AFTER href");
    }

    $stmt = $pdo->prepare("
        INSERT IGNORE INTO admin_menu_items
            (menu_key, label, href, icon_class, parent_id, display_order, is_active, required_roles, is_system)
        VALUES
            (:menu_key, :label, :href, :icon_class, NULL, :display_order, 1, :required_roles, 1)
    ");
    $legacyMenuCreated=false;
    foreach (defaultAdminMenuItems() as $item) {
        $stmt->execute([
            ':menu_key' => $item['menu_key'],
            ':label' => $item['label'],
            ':href' => $item['href'],
            ':icon_class' => $item['icon_class'],
            ':display_order' => $item['display_order'],
            ':required_roles' => $item['required_roles'],
        ]);
        if ($item['menu_key']==='legacy_balances' && $stmt->rowCount()>0) $legacyMenuCreated=true;
        // Set the initial location only when this built-in item is first created.
        // Later Menu edits (including moving it to the top level) must persist.
        if (in_array($item['menu_key'], ['tech_email', 'import_workspace', 'audit_log'], true) && $stmt->rowCount() > 0) {
            $pdo->exec("UPDATE admin_menu_items child
                JOIN admin_menu_items tech ON tech.menu_key = 'tech'
                SET child.parent_id = tech.id
                WHERE child.menu_key = " . $pdo->quote($item['menu_key']));
        }
        if (in_array($item['menu_key'], ['old_image_library', 'onboarding', 'email_delivery_issues', 'migration_management'], true) && $stmt->rowCount() > 0) {
            $pdo->exec("UPDATE admin_menu_items child JOIN admin_menu_items parent
                ON parent.parent_id IS NULL AND parent.is_deleted=0 AND (parent.menu_key='admin' OR LOWER(parent.label)='admin')
                SET child.parent_id=parent.id WHERE child.menu_key=" . $pdo->quote($item['menu_key']));
        }
        $iconUpdate = $pdo->prepare("UPDATE admin_menu_items SET icon_class=:icon WHERE menu_key=:menu_key AND (icon_class='' OR icon_class='fa-solid fa-circle')");
        $iconUpdate->execute([':icon'=>$item['icon_class'], ':menu_key'=>$item['menu_key']]);
    }
    placeLegacyCreditImportMenu($pdo,$legacyMenuCreated);
    $pdo->exec("UPDATE admin_menu_items SET parent_id = NULL, label = 'Screen Guidance', href = 'account_intros.php' WHERE menu_key = 'help_accounts'");
    $pdo->exec("UPDATE admin_menu_items SET is_active = 0 WHERE menu_key = 'hero'");
    $pdo->exec("
        UPDATE admin_menu_items child
        JOIN admin_menu_items tech ON tech.menu_key = 'tech'
        SET child.parent_id = tech.id
        WHERE child.menu_key IN ('testing_reset', 'image_folders')
    ");
}

/** Migrate the old default once; subsequent Menu edits to the renamed item persist. */
function placeLegacyCreditImportMenu(PDO $pdo,bool $newItem=false): void
{
    $own=!$pdo->inTransaction();
    try {
        if ($own) $pdo->beginTransaction();
        $lock=$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $rows=$pdo->query("SELECT * FROM admin_menu_items WHERE menu_key IN ('bookings','legacy_balances') ORDER BY id".$lock)->fetchAll(PDO::FETCH_ASSOC);
        $items=[];foreach($rows as $row)$items[$row['menu_key']]=$row;
        $legacy=$items['legacy_balances']??null;$bookings=$items['bookings']??null;
        if (!$legacy || !$bookings || !empty($legacy['is_deleted']) || !empty($bookings['is_deleted']) || (!$newItem && $legacy['label']!=='Legacy Opening Balances')) {
            if ($own) $pdo->commit();return;
        }
        $parent=$bookings['parent_id'];$position=min(2147483646,(int)$bookings['display_order'])+1;
        $parentWhere=$parent===null?'parent_id IS NULL':'parent_id=?';
        $parameters=$parent===null?[]:[(int)$parent];
        $check=$pdo->prepare("SELECT id FROM admin_menu_items WHERE $parentWhere AND id<>? AND display_order=?".$lock);
        $check->execute([...$parameters,(int)$legacy['id'],$position]);
        if ($check->fetchColumn()!==false) {
            $pdo->prepare("UPDATE admin_menu_items SET display_order=display_order+1 WHERE $parentWhere AND id<>? AND display_order>=?")->execute([...$parameters,(int)$legacy['id'],$position]);
        }
        $pdo->prepare("UPDATE admin_menu_items SET label='Legacy Credit Import',parent_id=?,display_order=? WHERE id=?")->execute([$parent,$position,(int)$legacy['id']]);
        if ($own) $pdo->commit();
    } catch (Throwable $e) {if($own && $pdo->inTransaction())$pdo->rollBack();throw $e;}
}

function fetchAdminMenuItems(?PDO $pdo, bool $activeOnly = true): array
{
    if (!$pdo) {
        return defaultAdminMenuItems();
    }
    try {
        ensureAdminMenuTable($pdo);
        $sql = 'SELECT * FROM admin_menu_items WHERE is_deleted = 0';
        if ($activeOnly) {
            $sql .= ' AND is_active = 1';
        }
        $sql .= ' ORDER BY display_order ASC, label ASC, id ASC';
        return $pdo->query($sql)->fetchAll() ?: [];
    } catch (PDOException $e) {
        return defaultAdminMenuItems();
    }
}

function adminMenuRoleAllowed(array $item, string $role): bool
{
    $role = strtolower(trim($role));
    if (roleIsDeveloper($role)) {
        return true;
    }
    $key = (string)($item['menu_key'] ?? '');
    // Menu permissions cannot grant access to their own editor below Superadmin.
    if ($key === 'import_workspace') return false; // Developer already returned above.
    if ($key === 'menu' && $role !== 'superadmin') return false;
    if ($key === 'archives' && !in_array($role, ['superadmin', 'admin'], true)) return false;
    $allowed = array_values(array_filter(array_map('trim', explode(',', strtolower((string)($item['required_roles'] ?? implode(',', adminMenuFixedRoles($key))))))));
    return in_array($role, $allowed ?: ['superadmin', 'admin', 'manager', 'organiser'], true);
}

function adminMenuIsDivider(array $item): bool
{
    return ($item['item_type'] ?? '') === 'divider';
}

// Apply after visibility filtering, independently within each menu level.
function trimAdminMenuDividers(array $items): array
{
    $out = [];
    foreach ($items as $item) {
        if (adminMenuIsDivider($item) && (!$out || adminMenuIsDivider($out[count($out) - 1]))) {
            continue;
        }
        $out[] = $item;
    }
    if ($out && adminMenuIsDivider($out[count($out) - 1])) {
        array_pop($out);
    }
    return $out;
}

function buildAdminMenuTree(array $items, string $role): array
{
    $allowed = [];
    foreach ($items as $index => $item) {
        if (!empty($item['is_active']) && empty($item['is_deleted']) && adminMenuRoleAllowed($item, $role)) {
            $item['children'] = [];
            $treeId = (int)($item['id'] ?? 0);
            if ($treeId <= 0) {
                $treeId = -1 - $index;
            }
            $item['_tree_id'] = $treeId;
            $allowed[$treeId] = $item;
        }
    }
    foreach ($allowed as $treeId => $item) {
        $parentId = (int)($item['parent_id'] ?? 0);
        if ($parentId > 0 && !isset($allowed[$parentId])) {
            unset($allowed[$treeId]);
        }
    }
    foreach ($allowed as $id => $item) {
        $parentId = (int)($item['parent_id'] ?? 0);
        if ($parentId > 0 && isset($allowed[$parentId])) {
            $allowed[$parentId]['children'][] = $item;
        }
    }
    $roots = [];
    foreach ($allowed as $item) {
        $parentId = (int)($item['parent_id'] ?? 0);
        if ($parentId <= 0) {
            $item['children'] = trimAdminMenuDividers($item['children']);
            $roots[] = $item;
        }
    }
    return trimAdminMenuDividers($roots);
}

function adminMenuHref(array $item, string $adminBase): string
{
    $href = trim((string)($item['href'] ?? ''));
    if ($href === '') {
        return '#';
    }
    if (str_starts_with($href, '/')) {
        return $href;
    }
    return $adminBase . '/' . ltrim($href, '/');
}

function saveAdminMenuItem(?PDO $pdo, array $data, array &$alerts): ?int
{
    if (!$pdo) {
        $alerts[] = ['type' => 'danger', 'message' => 'Database unavailable.'];
        return null;
    }
    ensureAdminMenuTable($pdo);
    $id = max(0, (int)($data['id'] ?? 0));
    $label = trim((string)($data['label'] ?? ''));
    $kind = (string)($data['kind'] ?? 'link');
    $href = $kind !== 'link' ? '' : trim((string)($data['href'] ?? ''));
    if ($kind === 'divider') {
        $label = $label ?: 'Divider';
    }
    $iconClass = trim((string)($data['icon_class'] ?? 'fa-solid fa-circle'));
    $parentId = max(0, (int)($data['parent_id'] ?? 0));
    $displayOrder = (int)($data['display_order'] ?? 0);
    $isActive = !empty($data['is_active']) ? 1 : 0;
    $roles = array_values(array_intersect(['developer', 'superadmin', 'admin', 'manager', 'organiser'], (array)($data['required_roles'] ?? [])));

    if ($label === '') {
        $alerts[] = ['type' => 'danger', 'message' => 'Menu label is required.'];
    }
    if (!in_array($kind, ['link', 'section', 'divider'], true)) {
        $alerts[] = ['type' => 'danger', 'message' => 'Choose a valid menu item type.'];
    }
    if ($kind === 'divider') $iconClass = 'fa-solid fa-circle';
    if (!preg_match('/^fa-(?:solid|regular|brands)(?: fa-[a-z0-9-]+)+$/', $iconClass)) {
        $alerts[] = ['type' => 'danger', 'message' => 'Enter a valid Font Awesome class, for example fa-solid fa-calendar-days.'];
    }
    if ($kind === 'link' && ($href === '' || str_contains($href, '://') || str_starts_with($href, '//') || preg_match('/[\x00-\x1F<>"\']/', $href))) {
        $alerts[] = ['type' => 'danger', 'message' => 'Enter a safe internal link such as events.php.'];
    }
    if (!$roles) {
        $alerts[] = ['type' => 'danger', 'message' => 'Select at least one permitted role.'];
    }
    if ($parentId === $id && $id > 0) {
        $alerts[] = ['type' => 'danger', 'message' => 'A menu item cannot be its own parent.'];
    }
    if ($parentId > 0) {
        $stmt = $pdo->prepare('SELECT parent_id, item_type FROM admin_menu_items WHERE id = :id AND is_deleted = 0 LIMIT 1');
        $stmt->execute([':id' => $parentId]);
        $parent = $stmt->fetch();
        if (!$parent || adminMenuIsDivider($parent) || (int)($parent['parent_id'] ?? 0) > 0) {
            $alerts[] = ['type' => 'danger', 'message' => 'Menu items can only be assigned to a top-level section.'];
        }
    }
    if ($kind === 'divider' && $id > 0) {
        $children = $pdo->prepare('SELECT COUNT(*) FROM admin_menu_items WHERE parent_id = :id AND is_deleted = 0');
        $children->execute([':id' => $id]);
        if ((int)$children->fetchColumn() > 0) {
            $alerts[] = ['type' => 'danger', 'message' => 'Move this section’s child items before changing it to a divider.'];
        }
    }
    if ($alerts) {
        return null;
    }

    if ($id > 0) {
        $existingStmt = $pdo->prepare('SELECT menu_key, is_system, required_roles FROM admin_menu_items WHERE id = :id LIMIT 1');
        $existingStmt->execute([':id' => $id]);
        $existing = $existingStmt->fetch();
        if (!$existing) {
            $alerts[] = ['type' => 'danger', 'message' => 'Menu item not found.'];
            return null;
        }
        $requiredRoles = implode(',', $roles);
        $stmt = $pdo->prepare("
            UPDATE admin_menu_items
            SET label = :label, href = :href, icon_class=:icon_class, item_type = :item_type, parent_id = :parent_id,
                display_order = :display_order, is_active = :is_active, required_roles = :required_roles
            WHERE id = :id
        ");
        $stmt->execute([
            ':item_type' => $kind,
            ':label' => $label,
            ':href' => $href !== '' ? $href : null,
            ':icon_class' => $iconClass,
            ':parent_id' => $parentId ?: null,
            ':display_order' => $displayOrder,
            ':is_active' => $isActive,
            ':required_roles' => $requiredRoles,
            ':id' => $id,
        ]);
        return $id;
    }

    $baseKey = trim(preg_replace('/[^a-z0-9]+/', '_', strtolower($label)), '_') ?: 'item';
    $key = $baseKey;
    $suffix = 2;
    $check = $pdo->prepare('SELECT 1 FROM admin_menu_items WHERE menu_key = :menu_key LIMIT 1');
    do {
        $check->execute([':menu_key' => $key]);
        if (!$check->fetchColumn()) {
            break;
        }
        $key = $baseKey . '_' . $suffix++;
    } while ($suffix < 1000);
    $stmt = $pdo->prepare("
        INSERT INTO admin_menu_items
            (menu_key, label, href, icon_class, item_type, parent_id, display_order, is_active, required_roles, is_system)
        VALUES
            (:menu_key, :label, :href, :icon_class, :item_type, :parent_id, :display_order, :is_active, :required_roles, 0)
    ");
    $stmt->execute([
        ':item_type' => $kind,
        ':menu_key' => $key,
        ':label' => $label,
        ':href' => $href !== '' ? $href : null,
        ':icon_class' => $iconClass,
        ':parent_id' => $parentId ?: null,
        ':display_order' => $displayOrder,
        ':is_active' => $isActive,
        ':required_roles' => implode(',', $roles),
    ]);
    return (int)$pdo->lastInsertId();
}

function deleteAdminMenuItem(?PDO $pdo, int $id, array &$alerts, string $actorRole): bool
{
    if (!roleIsDeveloper($actorRole)) {
        $alerts[] = ['type'=>'danger', 'message'=>'Only Developers can delete menu items.'];
        return false;
    }
    if (!$pdo || $id <= 0) {
        return false;
    }
    ensureAdminMenuTable($pdo);
    $stmt = $pdo->prepare('SELECT is_system, (SELECT COUNT(*) FROM admin_menu_items c WHERE c.parent_id = m.id AND c.is_deleted = 0) AS child_count FROM admin_menu_items m WHERE m.id = :id AND m.is_deleted = 0 LIMIT 1');
    $stmt->execute([':id' => $id]);
    $item = $stmt->fetch();
    if (!$item) {
        $alerts[] = ['type' => 'danger', 'message' => 'Menu item not found.'];
        return false;
    }
    if ((int)($item['child_count'] ?? 0) > 0) {
        $alerts[] = ['type' => 'danger', 'message' => 'Move or delete this section’s child items first.'];
        return false;
    }
    $delete = $pdo->prepare('UPDATE admin_menu_items SET is_deleted = 1, is_active = 0 WHERE id = :id');
    $delete->execute([':id' => $id]);
    return true;
}
