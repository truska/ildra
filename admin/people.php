<?php
declare(strict_types=1);

require __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/table_sort.php';

$currentRole = strtolower((string)($currentUser['role'] ?? ''));
$canManagePeople = in_array($currentRole, ['developer', 'superadmin', 'admin', 'manager'], true);
if (!$canManagePeople) {
    header('Location: index.php');
    exit;
}

ensureMembershipTables($pdo);
$peopleReturnUrl = (string)($_SESSION['admin_list_returns']['people'] ?? 'people.php');
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $peopleQuery = http_build_query($_GET);
    $peopleReturnUrl = 'people.php' . ($peopleQuery !== '' ? '?' . $peopleQuery : '');
    $_SESSION['admin_list_returns']['people'] = $peopleReturnUrl;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['archive_person_id'])) {
    $personId = max(0, (int)$_POST['archive_person_id']);
    if ($personId > 0 && $pdo) {
        try {
            $archive = $pdo->prepare("UPDATE people SET is_archived = 1, updated_at = NOW() WHERE id = :id AND is_archived = 0 LIMIT 1");
            $archive->execute([':id' => $personId]);
            if ($archive->rowCount() > 0) {
                $_SESSION['flash_success'] = 'Person archived.';
                header('Location: ' . $peopleReturnUrl . '#person-' . $personId);
                exit;
            }
            $alerts[] = ['type' => 'warning', 'message' => 'Person not found or already archived.'];
        } catch (PDOException $e) {
            $alerts[] = ['type' => 'danger', 'message' => 'Could not archive this person.'];
        }
    }
}

$rows = [];
if ($pdo) {
    // A person has at most one membership purchase per year. Show the current
    // year's non-expired purchase, rather than a historical membership type.
    $membershipYear = membership_purchase_year(getSiteSettings($pdo));
    $stmt = $pdo->prepare("
        SELECT
            p.id,
            p.owner_user_id,
            p.member_number,
            p.first_name,
            p.last_name,
            p.dob,
            p.email,
            p.phone,
            p.is_archived,
            u.email AS owner_email,
            mt.name AS membership_type
        FROM people p
        LEFT JOIN users u ON u.id = p.owner_user_id
        LEFT JOIN membership_purchases mp
            ON mp.member_id = p.id
            AND mp.membership_year = :membership_year
            AND mp.status IN ('active', 'pending')
        LEFT JOIN membership_types mt ON mt.id = mp.membership_type_id
        WHERE p.is_archived = 0
        ORDER BY p.last_name ASC, p.first_name ASC, p.id ASC
    ");
    $stmt->execute([':membership_year' => $membershipYear]);
    $rows = $stmt->fetchAll() ?: [];
}

$membershipTypeOptions = [];
foreach ($rows as $row) {
    $membershipType = trim((string)($row['membership_type'] ?? ''));
    if ($membershipType !== '') $membershipTypeOptions[$membershipType] = $membershipType;
}
natcasesort($membershipTypeOptions);

$tableColumns = [
    'name'=>['label'=>'Person','sortable'=>true,'filter'=>'text','placeholder'=>'Search person','value'=>static fn(array $r):string=>trim((string)($r['last_name']??'').' '.(string)($r['first_name']??''))],
    'member_number'=>['label'=>'Member #','sortable'=>true,'filter'=>'text','placeholder'=>'Search #','compare'=>'number'],
    'dob'=>['label'=>'DOB','sortable'=>true],
    'email'=>['label'=>'Email','filter'=>'text','placeholder'=>'Search email','data_type'=>'email'],
    'phone'=>['label'=>'Phone','filter'=>'text','placeholder'=>'Search phone','data_type'=>'phone'],
    'membership_type'=>['label'=>'Membership type','sortable'=>true,'filter'=>'select','options'=>$membershipTypeOptions],
    'owner'=>['label'=>'Owner (user)','field'=>'owner_email','sortable'=>true,'filter'=>'text','placeholder'=>'Search user','data_type'=>'email'],
    'status'=>['label'=>'Status','sortable'=>true,'filter'=>'select','options'=>['active'=>'Active'],'value'=>static fn(array $r):string=>!empty($r['is_archived'])?'archived':'active'],
    'actions'=>['label'=>'Actions','sortable'=>false],
];
$table=admin_table_prepare($rows,$tableColumns,'name');$rows=$table['rows'];$filters=$table['filters'];$sortKey=$table['sort_key'];$sortDir=$table['sort_dir'];

admin_layout_start('People', 'people');
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <div>
        <div class="small text-muted">People stored per account</div>
        <h5 class="mb-0">People</h5>
    </div>
</div>

<div class="card-soft p-3"><form method="get">
    <?php echo admin_table_record_count($table,'person','people'); ?>
    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead class="table-light">
            <tr>
                <?php foreach($tableColumns as$key=>$column): ?><th><?php echo admin_table_heading($key,$column,$sortKey,$sortDir); ?></th><?php endforeach; ?>
            </tr>
            <tr class="admin-table-filter-row"><?php foreach($tableColumns as$key=>$column): ?><th><?php echo admin_table_filter($key,$column,$filters); ?></th><?php endforeach; ?></tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $row): ?>
                <?php
                $name = trim((string)($row['first_name'] ?? '') . ' ' . (string)($row['last_name'] ?? ''));
                $name = $name !== '' ? $name : '—';
                $memberNumber = $row['member_number'] !== null ? (string)$row['member_number'] : '—';
                $dob = $row['dob'] ? admin_display_date((string)$row['dob'], '—') : '—';
                $status = !empty($row['is_archived']) ? 'Archived' : 'Active';
                ?>
                <tr id="person-<?php echo (int)$row['id']; ?>">
                    <td class="fw-semibold"><?php echo h($name); ?></td>
                    <td class="text-muted small"><?php echo h($memberNumber); ?></td>
                    <td class="text-muted small"><?php echo h($dob); ?></td>
                    <td class="text-muted small"><?php echo admin_table_value($row['email'] ?? '', 'email'); ?></td>
                    <td class="text-muted small"><?php echo admin_table_value($row['phone'] ?? '', 'phone'); ?></td>
                    <td class="text-muted small"><?php echo h((string)($row['membership_type'] ?? '') ?: '—'); ?></td>
                    <td class="text-muted small"><?php echo admin_table_value($row['owner_email'] ?? '', 'email'); ?></td>
                    <td class="text-muted small"><?php echo h($status); ?></td>
                    <td class="text-end text-nowrap">
                        <a class="btn btn-sm btn-outline-secondary" href="person_edit.php?id=<?php echo (int)$row['id']; ?>">Edit</a>
                        <?php if (in_array($currentRole, ['developer', 'superadmin', 'admin'], true)): ?><a class="btn btn-sm btn-outline-success" href="person_edit.php?id=<?php echo (int)$row['id']; ?>#allocate-membership">Membership</a><?php endif; ?>
                        <?php if (empty($row['is_archived'])): ?>
                            <button class="btn btn-sm btn-outline-warning" type="submit" name="archive_person_id" value="<?php echo (int)$row['id']; ?>" formmethod="post" data-confirm-message="Archive this person?" data-confirm-style="danger">Archive</button>
                        <?php else: ?>
                            <button class="btn btn-sm btn-outline-secondary" type="button" disabled>Archived</button>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$rows): ?>
                <tr><td colspan="9" class="text-muted">No people yet.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php echo admin_table_pagination($table); ?>
    <div class="mt-2 text-end"><button class="btn btn-sm btn-outline-secondary">Filter</button> <a class="btn btn-sm btn-secondary" href="people.php">Clear All</a></div>
</form></div>

<?php
admin_layout_end();
