<?php

namespace App\Admin;

use App\Services\AdminRoomClosureService;
use App\Services\ImageStorageService;

class AdminPanel
{
    use RechargeAgencyPanel;
    private const STATE_OPTIONS = [
        9 => 'Active',
        0 => 'Deleted',
        1 => 'Pending',
        2 => 'Reject',
        3 => 'Hold',
    ];

    private const REPORT_STATUS_OPTIONS = [
        1 => 'Open',
        2 => 'Ignored',
        9 => 'Handled',
    ];

    private const WITHDRAWAL_STATUS_OPTIONS = [
        1 => 'Pending',
        9 => 'Approved',
        2 => 'Rejected',
    ];

    private const LEVEL_TYPES = [
        'consumption' => 'Consumption',
        'gifter' => 'Gifter',
        'charge' => 'Charge',
        'anchor' => 'Anchor',
    ];

    private const VIP_PRIVILEGE_TYPES = [
        1 => 'Broadcast',
        2 => 'Business Card',
        3 => 'Entry',
        4 => 'Emoji',
        5 => 'Entry Effect',
        6 => 'Exclusive Customer Service',
        7 => 'Follow Num',
        8 => 'Frame',
        9 => 'Gift',
        10 => 'Highlight',
        11 => 'Item Sharing',
        12 => 'Voice Wave',
        13 => 'Accelerated Upgrade',
        14 => 'Anti Black',
        15 => 'Anti Kick',
        16 => 'Send Image',
    ];

    private const GIFT_TYPES = [
        0 => 'Backpack',
        1 => 'Gift',
        2 => 'CP',
        3 => 'Country',
        4 => 'Luck',
        5 => 'Gifter Level',
        6 => 'VIP',
        7 => 'Special',
    ];

    private const ROCKET_REWARD_TYPES = [
        'coins' => 'Coins',
        'gift' => 'Gift',
        'equipment' => 'Store Item / Equipment',
        'vip' => 'VIP',
        'diamonds' => 'Diamonds',
    ];

    private const AGENCY_MEMBER_ROLES = [
        5 => 'Member',
        9 => 'Owner',
    ];

    private const INVENTORY_ITEM_TYPES = [
        'store' => 'Store item',
        'gift' => 'Gift',
    ];

    private const USER_POSITIONS = [
        0 => 'Deleted',
        1 => 'Banned',
        2 => 'Not completed',
        3 => 'User',
        4 => 'Seller',
        5 => 'Supervisor',
        6 => 'Admin',
        7 => 'Super Admin',
        8 => 'Programmer',
        9 => 'Owner',
    ];

    private const STORE_ITEM_TYPES = [
        'frame' => 'frame',
        'bubble' => 'bubble',
        'entry' => 'entry',
        'profileFrame' => 'profileFrame',
    ];

    private const TRANSACTION_TABS = [
        'recharge' => 'Withdrawal Requests',
        'payments' => 'Payment Logs',
        'wallet' => 'Wallet Logs',
        'gifts' => 'Gift Logs',
    ];

    private const BOOLEAN_FIELDS = [
        'active',
        'is_active',
        'is_all_notify',
        'is_cp',
        'is_live',
        'allow_messages',
        'allow_mic',
        'is_system',
        'is_secret',
    ];

    private array $flash = [];
    private AdminTranslator $translator;

    public function __construct(private AdminRepository $repo, private AdminAuth $auth)
    {
        $this->translator = AdminTranslator::fromRequest();
    }

    public function handle(): void
    {
        $this->handleLocaleRequest();
        $this->pullSessionFlash();
        if (!$this->repo->hasAdminSchema()) {
            $this->renderInstallNotice();
            return;
        }
        $this->ensurePostsPermissions();

        try {
            if ($_SERVER['REQUEST_METHOD'] === 'POST') {
                $this->handlePost();
                return;
            }

            $page = (string) ($_GET['page'] ?? 'dashboard');
            if ($page === 'logout') {
                $this->auth->logout();
                $this->redirect('login');
            }

            if (!$this->auth->current()) {
                $this->renderLogin();
                return;
            }

            if ($page === 'profile_image') {
                $this->renderProfileImage();
                return;
            }

            $this->renderLayout($page);
        } catch (\Throwable $e) {
            $this->flash[] = ['type' => 'danger', 'message' => $e->getMessage()];
            if (!$this->auth->current()) {
                $this->renderLogin();
                return;
            }
            $this->renderLayout((string) ($_GET['page'] ?? 'dashboard'));
        }
    }

    private function handlePost(): void
    {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'login') {
            if ($this->auth->login((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''))) {
                $this->redirect('dashboard');
            }
            $this->flash[] = ['type' => 'danger', 'message' => 'Invalid admin credentials.'];
            $this->renderLogin();
            return;
        }

        if (!$this->auth->current()) {
            $this->redirect('login');
        }
        if (($_GET['page'] ?? '') === 'profile' && !$_POST && (int) ($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
            throw new \RuntimeException('Profile image must be 2 MB or smaller.');
        }
        $this->auth->verifyCsrf();

        match ($action) {
            'recharge_agency.save' => $this->saveRechargeAgency(),
            'recharge_agency.payment' => $this->payRechargeAgency(),
            'profile.save' => $this->saveProfile(),
            'user.save' => $this->saveUser(),
            'user.state' => $this->setUserState(),
            'user.balance' => $this->adjustUserBalance(),
            'user.vip.grant' => $this->grantUserVip(),
            'user.vip.cancel' => $this->cancelUserVip(),
            'post.state' => $this->setPostState(),
            'comment.state' => $this->setPostCommentState(),
            'agency.save' => $this->saveAgency(),
            'agency.delete' => $this->deleteAgency(),
            'agency.owner' => $this->changeAgencyOwner(),
            'agency.member.add' => $this->addAgencyMember(),
            'agency.member.save' => $this->saveAgencyMember(),
            'agency.member.remove' => $this->removeAgencyMember(),
            'room.save' => $this->saveRoom(),
            'room.state' => $this->setRoomState(),
            'room.close' => $this->closeRoom(),
            'room.member' => $this->saveRoomMember(),
            'report.action' => $this->reportAction(),
            'recharge.state' => $this->rechargeState(),
            'setting.save' => $this->saveSetting(),
            'role.save' => $this->saveRole(),
            'role.permissions' => $this->saveRolePermissions(),
            'admin.save' => $this->saveAdmin(),
            'admin.roles' => $this->saveAdminRoles(),
            'admin.password' => $this->changeAdminPassword(),
            'table.save' => $this->saveManagedTable(),
            'table.delete' => $this->deleteManagedTable(),
            default => throw new \RuntimeException('Unknown action'),
        };
    }

    private function handleLocaleRequest(): void
    {
        $locale = (string) ($_POST['admin_locale'] ?? $_GET['admin_locale'] ?? '');
        if ($locale === '') {
            return;
        }

        $this->translator->setLocale($locale);
        $params = $_GET;
        unset($params['admin_locale']);
        $returnPage = (string) ($_POST['return_page'] ?? $params['page'] ?? 'dashboard');
        if ($returnPage !== '') {
            $params['page'] = $returnPage;
        }
        header('Location: ?' . http_build_query($params));
        exit;
    }

    private function ensurePostsPermissions(): void
    {
        $permissions = [
            ['posts', 'view', 'posts.view', 'View posts', 'View and search user posts and post comments.'],
            ['posts', 'manage', 'posts.manage', 'Manage posts', 'Disable user posts and post comments.'],
            ['agencies', 'view', 'agencies.view', 'View agencies', 'View and search agencies.'],
            ['agencies', 'edit', 'agencies.edit', 'Edit agencies', 'Create and edit agency profile data.'],
            ['agencies', 'delete', 'agencies.delete', 'Delete agencies', 'Soft delete agencies when safe.'],
            ['agencies', 'members.view', 'agencies.members.view', 'View agency members', 'View and search agency members.'],
            ['agencies', 'members.add', 'agencies.members.add', 'Add agency members', 'Add users to agencies.'],
            ['agencies', 'members.edit', 'agencies.members.edit', 'Edit agency members', 'Change agency member role and state.'],
            ['agencies', 'members.remove', 'agencies.members.remove', 'Remove agency members', 'Remove users from agencies.'],
            ['agencies', 'owner', 'agencies.owner', 'Change agency owner', 'Change the owner of an agency.'],
        ];
        foreach ($permissions as [$module, $action, $slug, $name, $description]) {
            $this->repo->insert('INSERT IGNORE INTO admin_permissions (module, action, slug, name, description, created_at) VALUES (:module, :action, :slug, :name, :description, :created_at)', [
                ':module' => $module,
                ':action' => $action,
                ':slug' => $slug,
                ':name' => $name,
                ':description' => $description,
                ':created_at' => $this->repo->utcNow(),
            ]);
        }
        $this->repo->insert('INSERT IGNORE INTO admin_role_permissions (role_id, permission_id)
            SELECT r.id, p.id
            FROM admin_roles r
            INNER JOIN admin_permissions p ON p.slug IN ("posts.view", "posts.manage", "agencies.view", "agencies.edit", "agencies.delete", "agencies.members.view", "agencies.members.add", "agencies.members.edit", "agencies.members.remove", "agencies.owner")
            WHERE r.slug IN ("super_admin", "admin")');
    }

    private function renderLayout(string $page): void
    {
        $admin = $this->auth->current();
        $title = $this->translator->t($this->pageTitle($page));
        $body = $this->pageBody($page);
        // Profile templates translate labels explicitly, leaving account data intact.
        if ($page !== 'profile') $body = $this->translator->html($body);
        $nav = $this->navItems();
        $translator = $this->translator;
        $locale = $translator->locale();
        $dir = $translator->dir();
        $locales = $translator->languageNames();
        require __DIR__ . '/../../resources/admin/layout.php';
    }

    private function pageBody(string $page): string
    {
        return match ($page) {
            'profile' => $this->renderProfile(),
            'users' => $this->renderUsers(),
            'user' => $this->renderUserDetail((int) ($_GET['id'] ?? 0)),
            'agencies' => $this->renderAgencies(),
            'recharge_agencies' => $this->renderRechargeAgencies(),
            'agency_members' => $this->renderAgencyMembers((int) ($_GET['agency_id'] ?? 0)),
            'posts' => $this->renderPosts(),
            'post_comments' => $this->renderPostComments((int) ($_GET['post_id'] ?? 0)),
            'rooms' => $this->renderRooms(),
            'room' => $this->renderRoomDetail((int) ($_GET['id'] ?? 0)),
            'vip' => $this->renderManagedTables('vip.view', [
                'vip_packages' => 'VIP Packages',
                'vip_privileges' => 'VIP Privileges',
                'user_vips' => 'User VIP Subscriptions',
            ]),
            'store' => $this->renderManagedTables('store.view', [
                'store_items' => 'Store Items',
                'gifts' => 'Gifts',
                'user_inventory' => 'User Inventory',
            ], true),
            'transactions' => $this->renderTransactions(),
            'reports' => $this->renderReports(),
            'settings' => $this->renderSettings(),
            'content' => $this->renderManagedTables('content.view', [
                'banners' => 'Banners',
                'rooms_background' => 'Rooms Background',
                'emojis' => 'Emojis',
                'games' => 'Games',
                'levels' => 'Levels',
                'medals' => 'Medals',
                'recharge_packages' => 'Recharge Packages',
                'rocket_levels' => 'Rocket Levels',
                'rocket_rewards' => 'Rocket Rewards',
            ]),
            'roles' => $this->renderRoles(),
            'audit' => $this->renderAudit(),
            default => $this->renderDashboard(),
        };
    }

    private function renderDashboard(): string
    {
        $this->auth->require('dashboard.view');
        $cards = [
            'Total users' => $this->repo->count('SELECT COUNT(*) c FROM users WHERE state != 0'),
            'Total rooms' => $this->repo->count('SELECT COUNT(*) c FROM rooms WHERE state != 0'),
            'Active rooms' => $this->repo->count('SELECT COUNT(*) c FROM rooms WHERE state != 0 AND is_live = 1'),
            'VIP users' => $this->repo->count('SELECT COUNT(DISTINCT uid) c FROM user_vips WHERE state = 9 AND expires_at > UTC_TIMESTAMP()'),
            'Store items' => $this->repo->count('SELECT COUNT(*) c FROM store_items WHERE state != 0'),
            'Open reports' => $this->repo->count('SELECT COUNT(*) c FROM reports WHERE status = 1'),
        ];
        $recentReports = $this->repo->fetchAll('SELECT r.*, u.name AS reporter_name FROM reports r LEFT JOIN users u ON u.id = r.uid ORDER BY r.id DESC LIMIT 8');
        $recentTransactions = $this->repo->fetchAll('SELECT * FROM wallet_transactions ORDER BY id DESC LIMIT 8');

        ob_start();
        echo '<section class="stats-grid">';
        foreach ($cards as $label => $value) {
            echo '<article class="stat-card"><span>' . $this->h($label) . '</span><strong>' . number_format((float) $value) . '</strong></article>';
        }
        echo '</section><section class="grid-two">';
        echo '<div class="panel"><h2>Recent Reports</h2>' . $this->simpleTable($recentReports, ['id', 'reporter_name', 'target_type', 'target_id', 'reason', 'status', 'created_at']) . '</div>';
        echo '<div class="panel"><h2>Recent Wallet Logs</h2>' . $this->simpleTable($recentTransactions, ['id', 'uid', 'target_uid', 'currency', 'amount', 'type', 'status', 'created_at']) . '</div>';
        echo '</section>';
        return (string) ob_get_clean();
    }

    private function renderUsers(): string
    {
        $this->auth->require('users.view');
        [$page, $limit, $offset] = $this->repo->paginateParams();
        $q = trim((string) ($_GET['q'] ?? ''));
        $state = $this->stateFilterValue($_GET['state'] ?? '');
        $live = $this->booleanFilterValue($_GET['is_live'] ?? '');
        $params = [];
        $where = '1=1';
        if ($q !== '') {
            $where .= ' AND (id LIKE :q OR name LIKE :q OR username LIKE :q OR email LIKE :q)';
            $params[':q'] = "%$q%";
        }
        if ($state !== '') {
            $where .= ' AND state = :state';
            $params[':state'] = (int) $state;
        }
        if ($live !== '') {
            $where .= $live === '1' ? ' AND online_rid > 0' : ' AND online_rid = 0';
        }
        $rows = $this->repo->fetchAll("SELECT id, username, name, email, state, coins, diamond, total_points, online_rid, created_at FROM users WHERE $where ORDER BY id DESC LIMIT $limit OFFSET $offset", $params);
        ob_start();
        echo $this->filterForm('users', ['q' => 'Search', 'state' => 'State', 'is_live' => 'Live']);
        echo '<div class="panel"><h2>Users</h2><table><thead><tr><th>ID</th><th>Name</th><th>Email</th><th>State</th><th>Coins</th><th>Diamond</th><th>Online room</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            echo '<tr><td>' . (int) $r['id'] . '</td><td>' . $this->h($r['name']) . '<small>' . $this->h($r['username']) . '</small></td><td>' . $this->h($r['email']) . '</td><td>' . $this->stateBadge((int) $r['state']) . '</td><td>' . number_format((int) $r['coins']) . '</td><td>' . number_format((int) $r['diamond']) . '</td><td>' . (int) $r['online_rid'] . '</td><td><a class="button small" href="?page=user&id=' . (int) $r['id'] . '">Open</a></td></tr>';
        }
        echo '</tbody></table></div>' . $this->pager('users', $page, $limit, ['q' => $q, 'state' => $state, 'is_live' => $live]);
        return (string) ob_get_clean();
    }

    private function renderUserDetail(int $id): string
    {
        $this->auth->require('users.view');
        $user = $this->repo->fetchOne('SELECT * FROM users WHERE id = :id LIMIT 1', [':id' => $id]);
        if (!$user) {
            return '<div class="panel">User not found.</div>';
        }
        $vips = $this->repo->fetchAll('SELECT uv.*, vp.num, vp.price FROM user_vips uv INNER JOIN vip_packages vp ON vp.id = uv.vip_id WHERE uv.uid = :uid ORDER BY uv.id DESC LIMIT 20', [':uid' => $id]);
        $wallet = $this->repo->fetchAll('SELECT * FROM wallet_transactions WHERE uid = :uid OR target_uid = :uid ORDER BY id DESC LIMIT 20', [':uid' => $id]);
        $gifts = $this->repo->fetchAll('SELECT * FROM gift_transactions WHERE uid = :uid OR to_uid = :uid ORDER BY id DESC LIMIT 20', [':uid' => $id]);
        $vipPlans = $this->repo->fetchAll('SELECT id, num, price, days FROM vip_packages WHERE state != 0 ORDER BY num ASC');
        ob_start();
        echo '<p><a class="button" href="?page=users">Back to Users</a></p>';
        echo '<section class="grid-two">';
        echo '<div class="panel"><h2>User Details</h2><form method="post" class="form-grid">' . $this->csrf() . '<input type="hidden" name="action" value="user.save"><input type="hidden" name="id" value="' . $id . '">';
        foreach (['name', 'username', 'email', 'country', 'birthday', 'comment', 'avatar'] as $field) {
            echo $this->input($field, ucfirst(str_replace('_', ' ', $field)), (string) ($user[$field] ?? ''));
        }
        echo $this->input('type', 'Gender/type', (string) $user['type'], 'number');
        echo '<label>Position' . $this->userPositionSelect('pos', (int) $user['pos']) . '</label>';
        echo '<label>State' . $this->stateSelect('state', (string) $user['state']) . '</label>';
        if ($this->auth->can('users.edit')) echo '<button>Save user</button>';
        echo '</form></div>';
        echo '<div class="panel"><h2>Controls</h2>';
        if ($this->auth->can('users.ban')) {
            echo '<form method="post" class="inline-actions">' . $this->csrf() . '<input type="hidden" name="action" value="user.state"><input type="hidden" name="id" value="' . $id . '"><button name="state" value="0">Ban</button><button name="state" value="9">Unban</button><button name="state" value="3">Hold</button></form>';
        }
        if ($this->auth->can('users.balance')) {
            echo '<form method="post" class="form-grid compact">' . $this->csrf() . '<input type="hidden" name="action" value="user.balance"><input type="hidden" name="id" value="' . $id . '">' . $this->input('coins_delta', 'Coins delta', '0', 'number') . $this->input('diamond_delta', 'Diamond delta', '0', 'number') . $this->input('note', 'Note', 'admin adjustment') . '<button>Adjust balance</button></form>';
        }
        if ($this->auth->can('users.vip')) {
            echo '<form method="post" class="form-grid compact">' . $this->csrf() . '<input type="hidden" name="action" value="user.vip.grant"><input type="hidden" name="uid" value="' . $id . '"><label>VIP plan<select name="vip_id">';
            foreach ($vipPlans as $plan) echo '<option value="' . (int) $plan['id'] . '">VIP ' . (int) $plan['num'] . ' - ' . (int) $plan['days'] . ' days</option>';
            echo '</select></label>' . $this->input('days', 'Days override', '', 'number') . '<button>Grant VIP</button></form>';
            echo '<form method="post" class="inline-actions">' . $this->csrf() . '<input type="hidden" name="action" value="user.vip.cancel"><input type="hidden" name="uid" value="' . $id . '"><button>Cancel active VIP</button></form>';
        }
        echo '</div></section>';
        echo '<section class="grid-two"><div class="panel"><h2>VIP History</h2>' . $this->simpleTable($vips, ['id', 'vip_id', 'num', 'active', 'state', 'starts_at', 'expires_at']) . '</div><div class="panel"><h2>Wallet Activity</h2>' . $this->simpleTable($wallet, ['id', 'uid', 'target_uid', 'currency', 'amount', 'type', 'status', 'created_at']) . '</div></section>';
        echo '<div class="panel"><h2>Gift Activity</h2>' . $this->simpleTable($gifts, ['id', 'rid', 'uid', 'to_uid', 'gift_id', 'count', 'coins', 'cashback', 'created_at']) . '</div>';
        return (string) ob_get_clean();
    }

    private function renderAgencies(): string
    {
        $this->auth->require('agencies.view');
        [$page, $limit, $offset] = $this->repo->paginateParams();
        $q = trim((string) ($_GET['q'] ?? ''));
        $state = $this->stateFilterValue($_GET['state'] ?? '');
        $params = [];
        $where = '1=1';
        if ($q !== '') {
            $where .= ' AND (a.id LIKE :q OR a.name LIKE :q OR a.notice LIKE :q OR a.description LIKE :q OR a.uid LIKE :q OR u.name LIKE :q OR u.username LIKE :q)';
            $params[':q'] = "%$q%";
        }
        if ($state !== '') {
            $where .= ' AND a.state = :state';
            $params[':state'] = (int) $state;
        }
        $rows = $this->repo->fetchAll("SELECT a.*, u.name AS owner_name, u.username AS owner_username, (SELECT COUNT(*) FROM agency_members am WHERE am.agency_id = a.id AND am.state = 9) AS members_count FROM agencies a LEFT JOIN users u ON u.id = a.uid WHERE $where ORDER BY a.id DESC LIMIT $limit OFFSET $offset", $params);

        ob_start();
        if ($this->auth->can('agencies.edit')) {
            echo '<div class="panel"><h2>Create Agency</h2><form method="post" enctype="multipart/form-data" class="form-grid">' . $this->csrf() . '<input type="hidden" name="action" value="agency.save">';
            echo $this->input('uid', 'Owner user ID', '', 'number');
            echo $this->input('name', 'Agency name');
            echo $this->input('percentage', 'Percentage', '0');
            echo $this->input('level', 'Level', '0', 'number');
            foreach (['icon' => 'Icon URL', 'badge' => 'Badge URL'] as $field => $label) {
                echo '<div class="form-field">' . $this->labelWithHelp($field, 'agencies', $label) . $this->managedInput($field, '', 'agencies') . '</div>';
            }
            echo $this->input('notice', 'Notice');
            echo $this->input('description', 'Description');
            echo '<label>State' . $this->stateSelect('state', 9) . '</label><button>Add agency</button></form></div>';
        }
        echo $this->filterForm('agencies', ['q' => 'Search', 'state' => 'State']);
        echo '<div class="panel"><h2>Agencies</h2><table><thead><tr><th>ID</th><th>Agency</th><th>Owner</th><th>Percentage</th><th>Members</th><th>Balance</th><th>Income</th><th>State</th><th>Created</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $owner = trim((string) ($r['owner_name'] ?? '')) !== '' ? (string) $r['owner_name'] : (string) ($r['owner_username'] ?? '');
            echo '<tr>';
            echo '<td>' . (int) $r['id'] . '</td>';
            echo '<td>' . $this->h((string) $r['name']) . '<small>' . $this->h((string) ($r['notice'] ?? '')) . '</small></td>';
            echo '<td>' . $this->h($owner) . '<small>#' . (int) $r['uid'] . '</small></td>';
            echo '<td>' . number_format((float) $r['percentage'], 2) . '%</td>';
            echo '<td>' . number_format((int) $r['members_count']) . '</td>';
            echo '<td>' . number_format((int) $r['balance']) . '</td>';
            echo '<td>' . number_format((int) $r['income']) . '</td>';
            echo '<td>' . $this->stateBadge((int) $r['state']) . '</td>';
            echo '<td>' . $this->h((string) ($r['created_at'] ?? '')) . '</td>';
            echo '<td class="inline-actions"><a class="button" href="?page=agency_members&agency_id=' . (int) $r['id'] . '">Members</a>';
            if ($this->auth->can('agencies.delete') && (int) $r['state'] !== 0) {
                echo '<form method="post" onsubmit="return confirm(\'Delete this agency?\')">' . $this->csrf() . '<input type="hidden" name="action" value="agency.delete"><input type="hidden" name="id" value="' . (int) $r['id'] . '"><button>Delete</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>' . $this->pager('agencies', $page, $limit, ['q' => $q, 'state' => $state]);
        return (string) ob_get_clean();
    }

    private function renderAgencyMembers(int $agencyId): string
    {
        $this->auth->require('agencies.members.view');
        if ($agencyId <= 0) {
            return '<div class="panel">Agency not found.</div>';
        }
        $agency = $this->repo->fetchOne('SELECT a.*, u.name AS owner_name, u.username AS owner_username FROM agencies a LEFT JOIN users u ON u.id = a.uid WHERE a.id = :id LIMIT 1', [':id' => $agencyId]);
        if (!$agency) {
            return '<div class="panel">Agency not found.</div>';
        }
        [$page, $limit, $offset] = $this->repo->paginateParams();
        $q = trim((string) ($_GET['q'] ?? ''));
        $state = $this->stateFilterValue($_GET['state'] ?? '');
        $params = [':agency_id' => $agencyId];
        $where = 'am.agency_id = :agency_id';
        if ($q !== '') {
            $where .= ' AND (am.id LIKE :q OR am.uid LIKE :q OR am.role LIKE :q OR u.name LIKE :q OR u.username LIKE :q OR u.email LIKE :q)';
            $params[':q'] = "%$q%";
        }
        if ($state !== '') {
            $where .= ' AND am.state = :state';
            $params[':state'] = (int) $state;
        }
        $members = $this->repo->fetchAll("SELECT am.*, u.name, u.username, u.email, u.avatar FROM agency_members am INNER JOIN users u ON u.id = am.uid WHERE $where ORDER BY am.state DESC, am.id DESC LIMIT $limit OFFSET $offset", $params);
        $activeMembers = $this->repo->fetchAll('SELECT am.uid, u.name, u.username FROM agency_members am INNER JOIN users u ON u.id = am.uid WHERE am.agency_id = :agency_id AND am.state = 9 ORDER BY am.role DESC, am.id DESC LIMIT 200', [':agency_id' => $agencyId]);
        $owner = trim((string) ($agency['owner_name'] ?? '')) !== '' ? (string) $agency['owner_name'] : (string) ($agency['owner_username'] ?? '');

        ob_start();
        echo '<p><a class="button" href="?page=agencies">Back to Agencies</a></p>';
        echo '<div class="panel"><h2>Agency #' . (int) $agency['id'] . '</h2><p class="muted">' . $this->h($owner) . ' #' . (int) $agency['uid'] . ' - ' . $this->h((string) ($agency['created_at'] ?? '')) . '</p><p>' . $this->textPreview((string) ($agency['description'] ?? $agency['notice'] ?? ''), 180) . '</p></div>';
        echo '<section class="grid-two">';
        echo '<div class="panel"><h2>Agency Details</h2><form method="post" enctype="multipart/form-data" class="form-grid">' . $this->csrf() . '<input type="hidden" name="action" value="agency.save"><input type="hidden" name="id" value="' . $agencyId . '">';
        foreach (['name', 'percentage', 'level', 'icon', 'badge', 'notice', 'description'] as $field) {
            if (in_array($field, ['icon', 'badge'], true)) {
                echo '<div class="form-field">' . $this->labelWithHelp($field, 'agencies') . $this->managedInput($field, (string) ($agency[$field] ?? ''), 'agencies') . '</div>';
                continue;
            }
            $type = $field === 'level' ? 'number' : 'text';
            echo $this->input($field, ucfirst(str_replace('_', ' ', $field)), (string) ($agency[$field] ?? ''), $type);
        }
        echo '<label>State' . $this->stateSelect('state', (string) $agency['state']) . '</label>';
        if ($this->auth->can('agencies.edit')) echo '<button>Save agency</button>';
        echo '</form></div>';
        echo '<div class="panel"><h2>Owner</h2>';
        if ($this->auth->can('agencies.owner')) {
            echo '<form method="post" class="form-grid compact">' . $this->csrf() . '<input type="hidden" name="action" value="agency.owner"><input type="hidden" name="agency_id" value="' . $agencyId . '">' . $this->input('uid', 'New owner user ID', (string) $agency['uid'], 'number') . '<button>Change owner</button></form>';
            if ($activeMembers) {
                echo '<p class="muted">Active members:</p><div class="inline-actions">';
                foreach ($activeMembers as $member) {
                    $label = trim((string) ($member['name'] ?? '')) !== '' ? (string) $member['name'] : (string) ($member['username'] ?? '');
                    echo '<span class="badge">' . $this->h($label) . ' #' . (int) $member['uid'] . '</span>';
                }
                echo '</div>';
            }
        } else {
            echo '<p class="muted">Owner changes require permission.</p>';
        }
        echo '</div></section>';

        if ($this->auth->can('agencies.members.add')) {
            echo '<div class="panel"><h2>Add Member</h2><form method="post" class="form-grid">' . $this->csrf() . '<input type="hidden" name="action" value="agency.member.add"><input type="hidden" name="agency_id" value="' . $agencyId . '">' . $this->input('uid', 'User ID', '', 'number') . '<label>Role' . $this->agencyRoleSelect('role', 5) . '</label><label>State' . $this->stateSelect('state', 9) . '</label><button>Add member</button></form></div>';
        }
        echo $this->filterForm('agency_members', ['q' => 'Search', 'state' => 'State'], ['agency_id' => $agencyId]);
        echo '<div class="panel"><h2>Members</h2><table><thead><tr><th>ID</th><th>User</th><th>Avatar</th><th>Role</th><th>State</th><th>Joined</th><th></th></tr></thead><tbody>';
        foreach ($members as $m) {
            $userName = trim((string) ($m['name'] ?? '')) !== '' ? (string) $m['name'] : (string) ($m['username'] ?? '');
            echo '<tr><td>' . (int) $m['id'] . '</td><td>' . $this->h($userName) . '<small>#' . (int) $m['uid'] . ' ' . $this->h((string) ($m['email'] ?? '')) . '</small></td><td>' . $this->mediaPreview((string) ($m['avatar'] ?? '')) . '</td><td>' . $this->agencyRoleLabel((int) $m['role']) . '</td><td>' . $this->stateBadge((int) $m['state']) . '</td><td>' . $this->h((string) ($m['joined_at'] ?? '')) . '</td><td class="inline-actions">';
            if ($this->auth->can('agencies.members.edit')) {
                echo '<form method="post" class="inline-actions">' . $this->csrf() . '<input type="hidden" name="action" value="agency.member.save"><input type="hidden" name="agency_id" value="' . $agencyId . '"><input type="hidden" name="id" value="' . (int) $m['id'] . '">' . $this->agencyRoleSelect('role', (int) $m['role']) . $this->stateSelect('state', (string) $m['state']) . '<button>Save</button></form>';
            }
            if ($this->auth->can('agencies.members.remove') && (int) $m['state'] !== 0) {
                echo '<form method="post" onsubmit="return confirm(\'Remove this member?\')">' . $this->csrf() . '<input type="hidden" name="action" value="agency.member.remove"><input type="hidden" name="agency_id" value="' . $agencyId . '"><input type="hidden" name="id" value="' . (int) $m['id'] . '"><button>Remove</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>' . $this->pager('agency_members', $page, $limit, ['agency_id' => $agencyId, 'q' => $q, 'state' => $state]);
        return (string) ob_get_clean();
    }

    private function renderPosts(): string
    {
        $this->auth->require('posts.view');
        [$page, $limit, $offset] = $this->repo->paginateParams();
        $q = trim((string) ($_GET['q'] ?? ''));
        $state = $this->stateFilterValue($_GET['state'] ?? '');
        $params = [];
        $where = '1=1';
        if ($q !== '') {
            $where .= ' AND (p.id LIKE :q OR p.title LIKE :q OR p.description LIKE :q OR p.url LIKE :q OR u.name LIKE :q OR u.username LIKE :q)';
            $params[':q'] = "%$q%";
        }
        if ($state !== '') {
            $where .= ' AND p.state = :state';
            $params[':state'] = (int) $state;
        }
        $rows = $this->repo->fetchAll("SELECT p.*, u.name AS owner_name, u.username AS owner_username FROM posts p LEFT JOIN users u ON u.id = p.uid WHERE $where ORDER BY p.id DESC LIMIT $limit OFFSET $offset", $params);

        ob_start();
        echo $this->filterForm('posts', ['q' => 'Search', 'state' => 'State']);
        echo '<div class="panel"><h2>Posts</h2><table><thead><tr><th>ID</th><th>Owner</th><th>Content</th><th>Media</th><th>Comments</th><th>State</th><th>Created</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $owner = trim((string) ($r['owner_name'] ?? '')) !== '' ? (string) $r['owner_name'] : (string) ($r['owner_username'] ?? '');
            echo '<tr>';
            echo '<td>' . (int) $r['id'] . '</td>';
            echo '<td>' . $this->h($owner) . '<small>#' . (int) $r['uid'] . '</small></td>';
            echo '<td>' . $this->postTextPreview($r) . '</td>';
            echo '<td>' . $this->mediaPreview((string) ($r['url'] ?? '')) . '</td>';
            echo '<td>' . number_format((int) ($r['comment_count'] ?? 0)) . '</td>';
            echo '<td>' . $this->stateBadge((int) $r['state']) . '</td>';
            echo '<td>' . $this->h((string) ($r['created_at'] ?? '')) . '</td>';
            echo '<td class="inline-actions"><a class="button" href="?page=post_comments&post_id=' . (int) $r['id'] . '">Comments</a>';
            if ($this->auth->can('posts.manage') && (int) $r['state'] === 9) {
                echo '<form method="post" onsubmit="return confirm(\'Deactivate this post?\')">' . $this->csrf() . '<input type="hidden" name="action" value="post.state"><input type="hidden" name="id" value="' . (int) $r['id'] . '"><button class="small" name="state" value="0">Deactivate</button></form>';
            }
            else if ($this->auth->can('posts.manage')) {
                echo '<form method="post" onsubmit="return confirm(\'Activate this post?\')">' . $this->csrf() . '<input type="hidden" name="action" value="post.state"><input type="hidden" name="id" value="' . (int) $r['id'] . '"><button class="small" name="state" value="9">Activate</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>' . $this->pager('posts', $page, $limit, ['q' => $q, 'state' => $state]);
        return (string) ob_get_clean();
    }

    private function renderPostComments(int $postId): string
    {
        $this->auth->require('posts.view');
        if ($postId <= 0) {
            return '<div class="panel">Post not found.</div>';
        }
        $post = $this->repo->fetchOne('SELECT p.*, u.name AS owner_name, u.username AS owner_username FROM posts p LEFT JOIN users u ON u.id = p.uid WHERE p.id = :id LIMIT 1', [':id' => $postId]);
        if (!$post) {
            return '<div class="panel">Post not found.</div>';
        }
        [$page, $limit, $offset] = $this->repo->paginateParams();
        $q = trim((string) ($_GET['q'] ?? ''));
        $state = $this->stateFilterValue($_GET['state'] ?? '');
        $params = [':post_id' => $postId];
        $where = 'c.post_id = :post_id';
        if ($q !== '') {
            $where .= ' AND (c.id LIKE :q OR c.content LIKE :q OR u.name LIKE :q OR u.username LIKE :q)';
            $params[':q'] = "%$q%";
        }
        if ($state !== '') {
            $where .= ' AND c.state = :state';
            $params[':state'] = (int) $state;
        }
        $rows = $this->repo->fetchAll("SELECT c.*, u.name AS commenter_name, u.username AS commenter_username FROM comments c LEFT JOIN users u ON u.id = c.uid WHERE $where ORDER BY c.id DESC LIMIT $limit OFFSET $offset", $params);

        ob_start();
        echo '<p><a class="button" href="?page=posts">Back to Posts</a></p>';
        echo '<div class="panel"><h2>Post #' . (int) $post['id'] . '</h2><p class="muted">' . $this->h((string) ($post['owner_name'] ?: $post['owner_username'])) . ' #' . (int) $post['uid'] . ' - ' . $this->h((string) ($post['created_at'] ?? '')) . '</p>' . $this->postTextPreview($post) . '</div>';
        echo $this->filterForm('post_comments', ['q' => 'Search', 'state' => 'State'], ['post_id' => $postId]);
        echo '<div class="panel"><h2>Comments</h2><table><thead><tr><th>ID</th><th>User</th><th>Comment</th><th>Likes</th><th>State</th><th>Created</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $user = trim((string) ($r['commenter_name'] ?? '')) !== '' ? (string) $r['commenter_name'] : (string) ($r['commenter_username'] ?? '');
            echo '<tr>';
            echo '<td>' . (int) $r['id'] . '</td>';
            echo '<td>' . $this->h($user) . '<small>#' . (int) $r['uid'] . '</small></td>';
            echo '<td>' . $this->textPreview((string) ($r['content'] ?? ''), 180) . '</td>';
            echo '<td>' . number_format((int) ($r['like_count'] ?? 0)) . '</td>';
            echo '<td>' . $this->stateBadge((int) $r['state']) . '</td>';
            echo '<td>' . $this->h((string) ($r['created_at'] ?? '')) . '</td>';
            echo '<td>';
            if ($this->auth->can('posts.manage') && (int) $r['state'] === 9) {
                echo '<form method="post" class="inline-actions" onsubmit="return confirm(\'Deactivate this comment?\')">' . $this->csrf() . '<input type="hidden" name="action" value="comment.state"><input type="hidden" name="post_id" value="' . $postId . '"><input type="hidden" name="id" value="' . (int) $r['id'] . '"><button class="small" name="state" value="0">Deactivate</button></form>';
            }
            else if ($this->auth->can('posts.manage')) {
                echo '<form method="post" class="inline-actions" onsubmit="return confirm(\'Activate this comment?\')">' . $this->csrf() . '<input type="hidden" name="action" value="comment.state"><input type="hidden" name="post_id" value="' . $postId . '"><input type="hidden" name="id" value="' . (int) $r['id'] . '"><button class="small" name="state" value="9">Activate</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>' . $this->pager('post_comments', $page, $limit, ['post_id' => $postId, 'q' => $q, 'state' => $state]);
        return (string) ob_get_clean();
    }

    private function renderRooms(): string
    {
        $this->auth->require('rooms.view');
        [$page, $limit, $offset] = $this->repo->paginateParams();
        $q = trim((string) ($_GET['q'] ?? ''));
        $state = $this->stateFilterValue($_GET['state'] ?? '');
        $live = $this->booleanFilterValue($_GET['is_live'] ?? '');
        $params = [];
        $where = '1=1';
        if ($q !== '') {
            $where .= ' AND (r.id LIKE :q OR r.title LIKE :q OR u.name LIKE :q)';
            $params[':q'] = "%$q%";
        }
        if ($state !== '') {
            $where .= ' AND r.state = :state';
            $params[':state'] = (int) $state;
        }
        if ($live !== '') {
            $where .= ' AND r.is_live = :live';
            $params[':live'] = (int) $live;
        }
        $rows = $this->repo->fetchAll("SELECT r.*, u.name AS owner_name FROM rooms r LEFT JOIN users u ON u.id = r.uid WHERE $where ORDER BY r.is_live DESC, r.updated_at DESC LIMIT $limit OFFSET $offset", $params);
        ob_start();
        echo $this->filterForm('rooms', ['q' => 'Search', 'state' => 'State', 'is_live' => 'Live']);
        echo '<div class="panel"><h2>Voice Rooms</h2><table><thead><tr><th>ID</th><th>Room</th><th>Owner</th><th>Live</th><th>State</th><th>Seats</th><th>Coins</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $rid = (int) $r['id'];
            echo '<tr><td>' . $rid . '</td><td>' . $this->h($r['title']) . '</td><td>' . $this->h($r['owner_name']) . ' #' . (int) $r['uid'] . '</td><td>' . ((int) $r['is_live'] ? 'Yes' : 'No') . '</td><td>' . $this->stateBadge((int) $r['state']) . '</td><td>' . (int) $r['seat_count'] . '</td><td>' . number_format((int) $r['coin_number']) . '</td><td class="inline-actions"><a class="button small" href="?page=room&id=' . $rid . '">Open</a>';
            if ($this->auth->can('rooms.disable') && (int) $r['state'] === 9) {
                echo '<form method="post" class="inline-actions" onsubmit="return confirm(\'Close this room permanently and notify users inside it?\')">' . $this->csrf() . '<input type="hidden" name="action" value="room.close"><input type="hidden" name="id" value="' . $rid . '"><button class="small danger" type="submit">Close Room</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>' . $this->pager('rooms', $page, $limit, ['q' => $q, 'state' => $state, 'is_live' => $live]);
        return (string) ob_get_clean();
    }

    private function renderRoomDetail(int $id): string
    {
        $this->auth->require('rooms.view');
        $room = $this->repo->fetchOne('SELECT r.*, u.name AS owner_name FROM rooms r LEFT JOIN users u ON u.id = r.uid WHERE r.id = :id LIMIT 1', [':id' => $id]);
        if (!$room) {
            return '<div class="panel">Room not found.</div>';
        }
        $members = $this->repo->fetchAll('SELECT rm.*, u.name FROM room_members rm LEFT JOIN users u ON u.id = rm.uid WHERE rm.rid = :rid ORDER BY rm.online DESC, rm.id DESC LIMIT 100', [':rid' => $id]);
        $reports = $this->repo->fetchAll('SELECT * FROM reports WHERE target_type = "room" AND target_id = :id ORDER BY id DESC LIMIT 50', [':id' => $id]);
        ob_start();
        echo '<p><a class="button" href="?page=rooms">Back to Rooms</a></p>';
        echo '<section class="grid-two"><div class="panel"><h2>Room Details</h2><form method="post" class="form-grid">' . $this->csrf() . '<input type="hidden" name="action" value="room.save"><input type="hidden" name="id" value="' . $id . '">';
        foreach (['title', 'type', 'icon', 'bg', 'password', 'seat_count', 'allow_messages', 'allow_mic', 'carizma', 'is_live', 'state'] as $field) {
            if ($field === 'state') {
                echo '<label>State' . $this->stateSelect('state', (string) ($room[$field] ?? 9)) . '</label>';
                continue;
            }
            if ($this->isBooleanField($field)) {
                echo '<div class="form-field">' . $this->labelWithHelp($field, 'rooms') . $this->booleanInput($field, $room[$field] ?? 0) . '</div>';
                continue;
            }
            echo $this->input($field, ucfirst(str_replace('_', ' ', $field)), (string) ($room[$field] ?? ''), in_array($field, ['type', 'seat_count', 'allow_messages', 'allow_mic', 'carizma', 'is_live'], true) ? 'number' : 'text');
        }
        if ($this->auth->can('rooms.edit')) echo '<button>Save room</button>';
        echo '</form></div><div class="panel"><h2>Moderation</h2>';
        if ($this->auth->can('rooms.disable')) {
            echo '<form method="post" class="inline-actions">' . $this->csrf() . '<input type="hidden" name="action" value="room.state"><input type="hidden" name="id" value="' . $id . '"><button name="state" value="0">Disable</button><button name="state" value="9">Enable</button></form>';
            if ((int) $room['state'] === 9) {
                echo '<form method="post" class="inline-actions" onsubmit="return confirm(\'Close this room permanently and notify users inside it?\')">' . $this->csrf() . '<input type="hidden" name="action" value="room.close"><input type="hidden" name="id" value="' . $id . '"><button class="danger" type="submit">Close Room</button></form>';
            }
        }
        echo '<h3>Reports</h3>' . $this->simpleTable($reports, ['id', 'uid', 'reason', 'status', 'created_at']) . '</div></section>';
        echo '<div class="panel"><h2>Members</h2>' . $this->simpleTable($members, ['id', 'uid', 'name', 'role', 'state', 'online', 'expires_at', 'joined_at', 'left_at']) . '</div>';
        return (string) ob_get_clean();
    }

    private function renderTransactions(): string
    {
        $this->auth->require('transactions.view');
        $active = (string) ($_GET['tab'] ?? 'recharge');
        if (!isset(self::TRANSACTION_TABS[$active])) {
            $active = 'recharge';
        }
        ob_start();
        echo '<div class="tabs">';
        foreach (self::TRANSACTION_TABS as $tab => $label) {
            $params = $this->transactionQueryParams(['tab' => $tab]);
            echo '<a class="' . ($tab === $active ? 'active' : '') . '" href="?' . http_build_query($params) . '">' . $this->h($label) . '</a>';
        }
        echo '</div>';
        echo match ($active) {
            'payments' => $this->renderPaymentLogsTab(),
            'wallet' => $this->renderWalletLogsTab(),
            'gifts' => $this->renderGiftLogsTab(),
            default => $this->renderRechargeRequestsTab(),
        };
        return (string) ob_get_clean();
    }

    private function renderRechargeRequestsTab(): string
    {
        [$page, $limit, $offset] = $this->transactionPageParams('recharge');
        $q = trim((string) ($_GET['recharge_q'] ?? ''));
        $status = $this->withdrawalStatusFilterValue($_GET['recharge_status'] ?? '');
        $params = [];
        $where = '1=1';
        if ($q !== '') {
            $where .= ' AND (rr.id LIKE :q OR rr.uid LIKE :q OR u.name LIKE :q OR u.username LIKE :q OR rr.currency LIKE :q OR rr.amount LIKE :q OR rr.status LIKE :q OR rr.note LIKE :q OR ca.type LIKE :q OR ca.name LIKE :q OR ca.account LIKE :q OR rr.created_at LIKE :q OR rr.processed_at LIKE :q)';
            $params[':q'] = "%$q%";
        }
        if ($status !== '') {
            $where .= ' AND rr.status = :status';
            $params[':status'] = (int) $status;
        }
        $rows = $this->repo->fetchAll("SELECT rr.*, u.name, u.username, ca.type AS account_type, ca.name AS account_name, ca.account AS account_number, ca.id AS account_id
            FROM recharge_requests rr
            LEFT JOIN users u ON u.id = rr.uid
            LEFT JOIN cash_accounts ca ON ca.id = CAST(REPLACE(rr.note, \"account:\", \"\") AS UNSIGNED) AND ca.uid = rr.uid
            WHERE $where ORDER BY rr.id DESC LIMIT $limit OFFSET $offset", $params);

        ob_start();
        echo $this->transactionFilterForm('recharge', 'Search withdrawal requests');
        echo '<div class="panel"><h2>Withdrawal Requests</h2><p class="muted">User cash-out requests. Approving deducts the requested dollar earnings balance and completes the request; rejecting closes it without changing balance.</p><table><thead><tr><th>ID</th><th>User</th><th>Currency</th><th>Amount</th><th>Status</th><th>Method</th><th>Account Holder</th><th>Account Number</th><th>Note</th><th>Created</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $userName = trim((string) ($r['name'] ?? '')) !== '' ? (string) $r['name'] : (string) ($r['username'] ?? '');
            $method = trim((string) ($r['account_type'] ?? '')) !== '' ? (string) $r['account_type'] : 'N/A';
            $accountName = trim((string) ($r['account_name'] ?? '')) !== '' ? (string) $r['account_name'] : 'N/A';
            $accountNumber = trim((string) ($r['account_number'] ?? '')) !== '' ? (string) $r['account_number'] : 'N/A';
            $note = (string) ($r['note'] ?? '');
            if (str_starts_with($note, 'account:') && $accountNumber !== 'N/A') {
                $note = 'Selected account #' . (int) ($r['account_id'] ?? 0);
            }
            if (!empty($r['recharge_agency_id'])) {
                $note .= ' / Recharge agency #' . (int) $r['recharge_agency_id'];
            }
            echo '<tr><td>' . (int) $r['id'] . '</td><td>' . $this->h($userName) . '<small>#' . (int) $r['uid'] . '</small></td><td>' . $this->h($r['currency']) . '</td><td>' . number_format((int) $r['amount']) . '</td><td>' . $this->stateBadge((int) $r['status']) . '</td><td>' . $this->h($method) . '</td><td>' . $this->textPreview($accountName, 80) . '</td><td>' . $this->textPreview($accountNumber, 110) . '</td><td>' . $this->textPreview($note !== '' ? $note : 'N/A', 90) . '</td><td>' . $this->h((string) ($r['created_at'] ?? '')) . '</td><td>';
            if ((int) $r['status'] === 1 && $this->auth->can('transactions.manage')) {
                echo '<form method="post" class="inline-actions">' . $this->csrf() . $this->transactionReturnInputs('recharge') . '<input type="hidden" name="action" value="recharge.state"><input type="hidden" name="id" value="' . (int) $r['id'] . '"><button name="status" value="9" ' . (!empty($r['recharge_agency_id']) ? 'disabled' : '') . ' title="Agency requests must be delivered by their owner">Approve</button><button name="status" value="2" title="Reject request without balance change">Reject</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>' . $this->transactionPager('recharge', $page, $limit);
        return (string) ob_get_clean();
    }

    private function renderPaymentLogsTab(): string
    {
        [$page, $limit, $offset] = $this->transactionPageParams('payments');
        $q = trim((string) ($_GET['payments_q'] ?? ''));
        $params = [];
        $where = '1=1';
        if ($q !== '') {
            $where .= ' AND (pl.id LIKE :q OR pl.uid LIKE :q OR u.name LIKE :q OR u.username LIKE :q OR pl.provider LIKE :q OR pl.product_id LIKE :q OR pl.token LIKE :q OR pl.token_hash LIKE :q OR pl.order_id LIKE :q OR pl.amount LIKE :q OR pl.currency LIKE :q OR pl.status LIKE :q OR pl.error_text LIKE :q OR pl.created_at LIKE :q)';
            $params[':q'] = "%$q%";
        }
        $rows = $this->repo->fetchAll("SELECT pl.*, u.name, u.username FROM payment_logs pl LEFT JOIN users u ON u.id = pl.uid WHERE $where ORDER BY pl.id DESC LIMIT $limit OFFSET $offset", $params);

        ob_start();
        echo $this->transactionFilterForm('payments', 'Search payment logs');
        echo '<div class="panel"><h2>Payment Logs</h2><p class="muted">External provider verification records, such as Google Play purchase attempts, order IDs, tokens, provider errors, and credited amounts.</p><table><thead><tr><th>ID</th><th>User</th><th>Provider</th><th>Product</th><th>Order</th><th>Amount</th><th>Status</th><th>Error</th><th>Created</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $userName = trim((string) ($r['name'] ?? '')) !== '' ? (string) $r['name'] : (string) ($r['username'] ?? '');
            $amount = number_format((int) ($r['amount'] ?? 0)) . ' ' . $this->h((string) ($r['currency'] ?? ''));
            echo '<tr><td>' . (int) $r['id'] . '</td><td>' . $this->h($userName) . '<small>#' . (int) $r['uid'] . '</small></td><td>' . $this->h($r['provider']) . '</td><td>' . $this->h((string) ($r['product_id'] ?? '')) . '</td><td>' . $this->textPreview((string) ($r['order_id'] ?? ''), 70) . '</td><td>' . $amount . '</td><td>' . $this->stateBadge((int) $r['status']) . '</td><td>' . $this->textPreview((string) ($r['error_text'] ?? ''), 80) . '</td><td>' . $this->h((string) ($r['created_at'] ?? '')) . '</td></tr>';
        }
        echo '</tbody></table></div>' . $this->transactionPager('payments', $page, $limit);
        return (string) ob_get_clean();
    }

    private function renderWalletLogsTab(): string
    {
        [$page, $limit, $offset] = $this->transactionPageParams('wallet');
        $q = trim((string) ($_GET['wallet_q'] ?? ''));
        $params = [];
        $where = '1=1';
        if ($q !== '') {
            $where .= ' AND (wt.id LIKE :q OR wt.uid LIKE :q OR u.name LIKE :q OR u.username LIKE :q OR wt.target_uid LIKE :q OR tu.name LIKE :q OR tu.username LIKE :q OR wt.currency LIKE :q OR wt.amount LIKE :q OR wt.amount_decimal LIKE :q OR wt.type LIKE :q OR wt.status LIKE :q OR wt.meta LIKE :q OR wt.created_at LIKE :q)';
            $params[':q'] = "%$q%";
        }
        $rows = $this->repo->fetchAll("SELECT wt.*, u.name, u.username, tu.name AS target_name, tu.username AS target_username FROM wallet_transactions wt LEFT JOIN users u ON u.id = wt.uid LEFT JOIN users tu ON tu.id = wt.target_uid WHERE $where ORDER BY wt.id DESC LIMIT $limit OFFSET $offset", $params);

        ob_start();
        echo $this->transactionFilterForm('wallet', 'Search wallet logs');
        echo '<div class="panel"><h2>Wallet Logs</h2><p class="muted">Internal balance movement history after business logic runs, including recharge credits, gifts, adjustments, earnings, refunds, and deductions.</p><table><thead><tr><th>ID</th><th>User</th><th>Target</th><th>Currency</th><th>Amount</th><th>Type</th><th>Status</th><th>Meta</th><th>Created</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $userName = trim((string) ($r['name'] ?? '')) !== '' ? (string) $r['name'] : (string) ($r['username'] ?? '');
            $targetName = trim((string) ($r['target_name'] ?? '')) !== '' ? (string) $r['target_name'] : (string) ($r['target_username'] ?? '');
            echo '<tr><td>' . (int) $r['id'] . '</td><td>' . $this->h($userName) . '<small>#' . (int) $r['uid'] . '</small></td><td>' . $this->h($targetName) . '<small>#' . (int) ($r['target_uid'] ?? 0) . '</small></td><td>' . $this->h($r['currency']) . '</td><td>' . number_format((float) $r['amount']) . '</td><td>' . $this->h($r['type']) . '</td><td>' . $this->stateBadge((int) $r['status']) . '</td><td>' . $this->textPreview((string) ($r['meta'] ?? ''), 90) . '</td><td>' . $this->h((string) ($r['created_at'] ?? '')) . '</td></tr>';
        }
        echo '</tbody></table></div>' . $this->transactionPager('wallet', $page, $limit);
        return (string) ob_get_clean();
    }

    private function renderGiftLogsTab(): string
    {
        [$page, $limit, $offset] = $this->transactionPageParams('gifts');
        $q = trim((string) ($_GET['gifts_q'] ?? ''));
        $params = [];
        $where = '1=1';
        if ($q !== '') {
            $where .= ' AND (gt.id LIKE :q OR gt.rid LIKE :q OR r.title LIKE :q OR gt.uid LIKE :q OR su.name LIKE :q OR su.username LIKE :q OR gt.to_uid LIKE :q OR ru.name LIKE :q OR ru.username LIKE :q OR gt.gift_id LIKE :q OR g.name LIKE :q OR gt.coins LIKE :q OR gt.created_at LIKE :q)';
            $params[':q'] = "%$q%";
        }
        $rows = $this->repo->fetchAll("SELECT gt.*, su.name AS sender_name, su.username AS sender_username, ru.name AS receiver_name, ru.username AS receiver_username, g.name AS gift_name, r.title AS room_title FROM gift_transactions gt LEFT JOIN users su ON su.id = gt.uid LEFT JOIN users ru ON ru.id = gt.to_uid LEFT JOIN gifts g ON g.id = gt.gift_id LEFT JOIN rooms r ON r.id = gt.rid WHERE $where ORDER BY gt.id DESC LIMIT $limit OFFSET $offset", $params);

        ob_start();
        echo $this->transactionFilterForm('gifts', 'Search gift logs');
        echo '<div class="panel"><h2>Gift Logs</h2><table><thead><tr><th>ID</th><th>Room</th><th>Sender</th><th>Receiver</th><th>Gift</th><th>Count</th><th>Coins</th><th>Cashback</th><th>Created</th></tr></thead><tbody>';
        foreach ($rows as $r) {
            $sender = trim((string) ($r['sender_name'] ?? '')) !== '' ? (string) $r['sender_name'] : (string) ($r['sender_username'] ?? '');
            $receiver = trim((string) ($r['receiver_name'] ?? '')) !== '' ? (string) $r['receiver_name'] : (string) ($r['receiver_username'] ?? '');
            echo '<tr><td>' . (int) $r['id'] . '</td><td>' . $this->h((string) ($r['room_title'] ?? '')) . '<small>#' . (int) $r['rid'] . '</small></td><td>' . $this->h($sender) . '<small>#' . (int) $r['uid'] . '</small></td><td>' . $this->h($receiver) . '<small>#' . (int) $r['to_uid'] . '</small></td><td>' . $this->h((string) ($r['gift_name'] ?? '')) . '<small>#' . (int) $r['gift_id'] . '</small></td><td>' . number_format((int) $r['count']) . '</td><td>' . number_format((int) $r['coins']) . '</td><td>' . number_format((int) $r['cashback']) . '</td><td>' . $this->h((string) ($r['created_at'] ?? '')) . '</td></tr>';
        }
        echo '</tbody></table></div>' . $this->transactionPager('gifts', $page, $limit);
        return (string) ob_get_clean();
    }

    private function transactionPageParams(string $tab): array
    {
        $page = max(1, (int) ($_GET[$tab . '_p'] ?? 1));
        $limit = $this->repo->safeLimit((int) ($_GET[$tab . '_limit'] ?? 25));
        return [$page, $limit, ($page - 1) * $limit];
    }

    private function transactionFilterForm(string $tab, string $placeholder): string
    {
        $qKey = $tab . '_q';
        $limitKey = $tab . '_limit';
        $statusKey = $tab . '_status';
        $q = (string) ($_GET[$qKey] ?? '');
        $status = $tab === 'recharge' ? $this->withdrawalStatusFilterValue($_GET[$statusKey] ?? '') : '';
        $params = $this->transactionQueryParams(['tab' => $tab]);
        unset($params['page'], $params['tab'], $params[$qKey], $params[$tab . '_p'], $params[$limitKey], $params[$statusKey]);

        ob_start();
        echo '<form class="filters" method="get"><input type="hidden" name="page" value="transactions"><input type="hidden" name="tab" value="' . $this->h($tab) . '">';
        foreach ($params as $name => $value) {
            echo '<input type="hidden" name="' . $this->h((string) $name) . '" value="' . $this->h((string) $value) . '">';
        }
        echo '<label>Search<input name="' . $this->h($qKey) . '" value="' . $this->h($q) . '" placeholder="' . $this->h($placeholder) . '"></label>';
        if ($tab === 'recharge') {
            echo '<label>Status<select name="' . $this->h($statusKey) . '"><option value="">All</option>';
            foreach (self::WITHDRAWAL_STATUS_OPTIONS as $value => $label) {
                echo '<option value="' . $value . '"' . ($status === (string) $value ? ' selected' : '') . '>' . $this->h($label) . '</option>';
            }
            echo '</select></label>';
        }
        echo '<button>Filter</button></form>';
        return (string) ob_get_clean();
    }

    private function transactionPager(string $tab, int $current, int $limit): string
    {
        $prev = max(1, $current - 1);
        $next = $current + 1;
        $pageKey = $tab . '_p';
        $params = $this->transactionQueryParams(['tab' => $tab, $tab . '_limit' => $limit]);
        unset($params[$pageKey]);
        return '<nav class="pager"><a href="?' . http_build_query($params + [$pageKey => $prev]) . '">Previous</a><span>Page ' . $current . '</span><a href="?' . http_build_query($params + [$pageKey => $next]) . '">Next</a></nav>';
    }

    private function transactionQueryParams(array $overrides = []): array
    {
        $params = [
            'page' => 'transactions',
            'tab' => (string) ($_GET['tab'] ?? 'recharge'),
        ];
        foreach (array_keys(self::TRANSACTION_TABS) as $tab) {
            foreach (['q', 'p', 'limit'] as $suffix) {
                $key = $tab . '_' . $suffix;
                if (isset($_GET[$key]) && $_GET[$key] !== '') {
                    $params[$key] = (string) $_GET[$key];
                }
            }
            $statusKey = $tab . '_status';
            if ($tab === 'recharge' && isset($_GET[$statusKey]) && $_GET[$statusKey] !== '') {
                $status = $this->withdrawalStatusFilterValue($_GET[$statusKey]);
                if ($status !== '') {
                    $params[$statusKey] = $status;
                }
            }
        }
        foreach ($overrides as $key => $value) {
            $params[$key] = $value;
        }
        if (!isset(self::TRANSACTION_TABS[(string) $params['tab']])) {
            $params['tab'] = 'recharge';
        }
        return $params;
    }

    private function transactionReturnInputs(string $tab): string
    {
        $params = $this->transactionQueryParams(['tab' => $tab]);
        unset($params['page']);
        $html = '<input type="hidden" name="return_transactions" value="1">';
        foreach ($params as $name => $value) {
            $html .= '<input type="hidden" name="' . $this->h((string) $name) . '" value="' . $this->h((string) $value) . '">';
        }
        return $html;
    }

    private function transactionReturnParamsFromPost(): array
    {
        if ((string) ($_POST['return_transactions'] ?? '') !== '1') {
            return [];
        }
        $tab = (string) ($_POST['tab'] ?? 'recharge');
        $params = ['tab' => isset(self::TRANSACTION_TABS[$tab]) ? $tab : 'recharge'];
        foreach (array_keys(self::TRANSACTION_TABS) as $tabKey) {
            $qKey = $tabKey . '_q';
            if (isset($_POST[$qKey]) && is_scalar($_POST[$qKey]) && (string) $_POST[$qKey] !== '') {
                $params[$qKey] = (string) $_POST[$qKey];
            }
            $statusKey = $tabKey . '_status';
            if ($tabKey === 'recharge' && isset($_POST[$statusKey]) && is_scalar($_POST[$statusKey])) {
                $status = $this->withdrawalStatusFilterValue($_POST[$statusKey]);
                if ($status !== '') {
                    $params[$statusKey] = $status;
                }
            }
            foreach (['p', 'limit'] as $suffix) {
                $key = $tabKey . '_' . $suffix;
                if (isset($_POST[$key]) && is_scalar($_POST[$key]) && (int) $_POST[$key] > 0) {
                    $params[$key] = (int) $_POST[$key];
                }
            }
        }
        return $params;
    }

    private function renderReports(): string
    {
        $this->auth->require('reports.view');
        [$page, $limit, $offset] = $this->repo->paginateParams();
        $q = trim((string) ($_GET['q'] ?? ''));
        $status = $this->reportStatusFilterValue($_GET['status'] ?? '');
        $params = [];
        $where = '1=1';
        if ($q !== '') {
            $where .= ' AND (r.id LIKE :q OR u.name LIKE :q OR r.uid LIKE :q OR r.target_type LIKE :q OR r.target_id LIKE :q OR r.reason LIKE :q)';
            $params[':q'] = "%$q%";
        }
        if ($status !== '') {
            $where .= ' AND r.status = :status';
            $params[':status'] = (int) $status;
        }
        $rows = $this->repo->fetchAll("SELECT r.*, u.name AS reporter_name FROM reports r LEFT JOIN users u ON u.id = r.uid WHERE $where ORDER BY r.id DESC LIMIT $limit OFFSET $offset", $params);
        ob_start();
        echo $this->filterForm('reports', ['q' => 'Search', 'status' => 'Status']);
        echo '<div class="panel"><h2>Reports</h2><table><thead><tr><th>ID</th><th>Reporter</th><th>Target</th><th>Reason</th><th>Status</th><th>Created</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            echo '<tr><td>' . (int) $r['id'] . '</td><td>' . $this->h($r['reporter_name']) . ' #' . (int) $r['uid'] . '</td><td>' . $this->h($r['target_type']) . ' #' . (int) $r['target_id'] . '</td><td>' . $this->h($r['reason']) . '</td><td>' . $this->reportStatusBadge((int) $r['status']) . '</td><td>' . $this->h($r['created_at']) . '</td><td>';
            if ($this->auth->can('reports.manage')) {
                echo '<form method="post" class="inline-actions">' . $this->csrf() . '<input type="hidden" name="action" value="report.action"><input type="hidden" name="id" value="' . (int) $r['id'] . '"><button name="moderation" value="ignore">Ignore</button><button name="moderation" value="warn">Warn</button><button name="moderation" value="ban">Ban target</button><button name="moderation" value="disable">Disable target</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table></div>' . $this->pager('reports', $page, $limit, ['q' => $q, 'status' => $status]);
        return (string) ob_get_clean();
    }

    private function renderSettings(): string
    {
        $this->auth->require('settings.view');
        $rows = $this->repo->fetchAll('SELECT * FROM app_settings ORDER BY group_key ASC, setting_key ASC');
        // The generic table also uses saveSetting, including its owner permission and CSRF checks.
        $storageDriver = (string) ($this->repo->fetchOne('SELECT setting_value FROM app_settings WHERE setting_key = "image_storage_driver" LIMIT 1')['setting_value'] ?? 'bunny');
        ob_start();
        $profit = (string) ($this->repo->fetchOne('SELECT setting_value FROM app_settings WHERE setting_key = "html_games_platform_profit_percent"')['setting_value'] ?? '10.00');
        echo '<div class="panel"><h2>HTML games platform profit (%)</h2><p>Expected platform share of wagered coins over many rounds. Target RTP (%) = 100 - platform profit (%). For example, 10% targets a 90% long-run return to players. This is not guaranteed profit per round or an extra wallet deduction. Each game needs validated probability and payout rules; accepted rounds retain their saved percentage and rules version.</p>';
        if ($this->auth->can('settings.manage') && $this->auth->can('settings.games_profit')) {
            echo '<form method="post">' . $this->csrf() . '<input type="hidden" name="action" value="setting.save"><input type="hidden" name="setting_key" value="html_games_platform_profit_percent"><label>Platform profit (%)<input type="number" name="setting_value" min="0" max="100" step="0.01" required value="' . $this->h($profit) . '"></label><button>Save target percentage</button></form>';
        } else { echo '<p>Current target: ' . $this->h($profit) . '% (owner permission required to edit).</p>'; }
        echo '</div>';
        echo '<div class="panel"><h2>Upload Storage</h2><form method="post" class="form-grid">' . $this->csrf() . '<input type="hidden" name="action" value="setting.save"><input type="hidden" name="group_key" value="uploads"><input type="hidden" name="setting_key" value="image_storage_driver"><input type="hidden" name="is_secret" value="0"><label>Image storage<select name="setting_value">';
        foreach (['bunny' => 'Bunny CDN', 'server' => 'Current server storage'] as $value => $label) {
            echo '<option value="' . $this->h($value) . '"' . ($storageDriver === $value ? ' selected' : '') . '>' . $this->h($label) . '</option>';
        }
        echo '</select></label>';
        if ($this->auth->can('settings.manage')) echo '<button>Save storage setting</button>';
        echo '</form></div>';
        if ($this->auth->can('settings.manage')) {
            echo '<div class="panel"><h2>Create Setting</h2><form method="post" class="form-grid">' . $this->csrf() . '<input type="hidden" name="action" value="setting.save">';
            echo '<label>Group<input name="group_key" value="app"></label>';
            echo '<label>Key<input name="setting_key"></label>';
            echo '<label>Value<input name="setting_value"></label>';
            echo '<div class="form-field">' . $this->labelWithHelp('is_secret', 'app_settings') . $this->booleanInput('is_secret', 0) . '</div>';
            echo '<button>Add</button></form></div>';
        }
        echo '<div class="panel"><h2>App Settings</h2><table><thead><tr><th>Group</th><th>Key</th><th>Value</th><th>' . $this->labelWithHelp('is_secret', 'app_settings') . '</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            echo '<tr><form method="post">' . $this->csrf() . '<input type="hidden" name="action" value="setting.save"><td><input name="group_key" value="' . $this->h($r['group_key']) . '"></td><td><input name="setting_key" value="' . $this->h($r['setting_key']) . '"></td><td><input name="setting_value" value="' . $this->h($r['is_secret'] ? '********' : (string) $r['setting_value']) . '"></td><td>' . $this->booleanInput('is_secret', $r['is_secret'] ?? 0) . '</td><td>';
            if ($this->auth->can('settings.manage')) echo '<button>Save</button>';
            echo '</td></form></tr>';
        }
        echo '</tbody></table></div>';
        return (string) ob_get_clean();
    }

    private function renderManagedTables(string $viewPermission, array $tables, bool $paginate = false): string
    {
        $this->auth->require($viewPermission);
        $active = $this->normalizeManagedTableKey((string) ($_GET['table'] ?? array_key_first($tables)));
        if (!isset($tables[$active])) {
            $active = array_key_first($tables);
        }
        $config = $this->tableConfig($active);
        $actualTable = $this->managedActualTable($active, $config);
        [$whereSql, $whereParams] = $this->managedTableScope($config);
        $page = 1;
        $limit = 200;
        if ($paginate) {
            [$page, $limit, $offset] = $this->repo->paginateParams();
            $rows = $this->repo->fetchAll('SELECT * FROM `' . $actualTable . '` ' . $whereSql . ' ORDER BY id DESC LIMIT ' . $limit . ' OFFSET ' . $offset, $whereParams);
        } else {
            $rows = $this->repo->fetchAll('SELECT * FROM `' . $actualTable . '` ' . $whereSql . ' ORDER BY id DESC LIMIT 200', $whereParams);
        }
        ob_start();
        echo '<div class="tabs">';
        foreach ($tables as $table => $label) {
            $href = $paginate ? $this->managedTableUrl(['table' => $table, 'p' => 1]) : '?page=' . $this->h((string) ($_GET['page'] ?? '')) . '&table=' . $table;
            echo '<a class="' . ($table === $active ? 'active' : '') . '" href="' . $this->h($href) . '">' . $this->h($label) . '</a>';
        }
        echo '</div>';
        if ($this->auth->can($config['manage'])) {
            echo $this->managedCreatePanel($active, $config, 'Create ' . $tables[$active], $paginate ? $this->managedTableReturnQuery($active) : '');
        }
        echo '<div class="panel"><h2>' . $this->h($tables[$active]) . '</h2>' . $this->editableTable($active, $rows, $config, $paginate ? $this->managedTableReturnQuery($active) : '') . '</div>';
        if ($paginate) {
            echo $this->pager((string) ($_GET['page'] ?? 'store'), $page, $limit, $this->managedTablePagerParams($active));
        }
        return (string) ob_get_clean();
    }

    private function renderRoles(): string
    {
        $this->auth->require('roles.view');
        $roles = $this->repo->fetchAll('SELECT * FROM admin_roles ORDER BY id ASC');
        $permissions = $this->repo->fetchAll('SELECT * FROM admin_permissions ORDER BY module ASC, action ASC');
        $admins = $this->repo->fetchAll('SELECT * FROM admin_users ORDER BY id ASC');
        ob_start();
        if ($this->auth->can('roles.manage')) {
            echo $this->managedCreatePanel('admin_roles', $this->tableConfig('admin_roles'), 'Create Role');
            echo $this->adminUserCreatePanel();
        }
        echo '<div class="panel"><h2>Role Records</h2>' . $this->editableTable('admin_roles', $roles, $this->tableConfig('admin_roles')) . '</div>';
        echo '<div class="panel"><h2>Admin Users</h2>' . $this->adminUsersTable($admins, $roles) . '</div>';
        echo '<div class="panel"><h2>Role Permissions</h2><table><thead><tr><th>ID</th><th>Name</th><th>Slug</th><th>Permissions</th></tr></thead><tbody>';
        foreach ($roles as $role) {
            $assigned = array_column($this->repo->fetchAll('SELECT p.slug FROM admin_role_permissions rp INNER JOIN admin_permissions p ON p.id = rp.permission_id WHERE rp.role_id = :id', [':id' => (int) $role['id']]), 'slug');
            echo '<tr><td>' . (int) $role['id'] . '</td><td>' . $this->h($role['name']) . '</td><td>' . $this->h($role['slug']) . '</td><td><form method="post" class="permissions-grid">' . $this->csrf() . '<input type="hidden" name="action" value="role.permissions"><input type="hidden" name="role_id" value="' . (int) $role['id'] . '">';
            foreach ($permissions as $permission) {
                $checked = in_array($permission['slug'], $assigned, true) ? ' checked' : '';
                echo '<label><input type="checkbox" name="permissions[]" value="' . (int) $permission['id'] . '"' . $checked . '> ' . $this->h($permission['slug']) . '</label>';
            }
            if ($this->auth->can('roles.manage')) echo '<button>Save permissions</button>';
            echo '</form></td></tr>';
        }
        echo '</tbody></table></div>';
        return (string) ob_get_clean();
    }

    private function renderAudit(): string
    {
        $this->auth->require('audit.view');
        [$page, $limit, $offset] = $this->repo->paginateParams();
        $q = trim((string) ($_GET['q'] ?? ''));
        $params = [];
        $where = '1=1';
        if ($q !== '') {
            $where .= ' AND (au.name LIKE :q OR l.permission_slug LIKE :q OR l.action LIKE :q OR l.target_type LIKE :q OR l.target_id LIKE :q OR l.ip LIKE :q)';
            $params[':q'] = "%$q%";
        }
        $rows = $this->repo->fetchAll("SELECT l.*, au.name AS admin_name FROM admin_activity_logs l LEFT JOIN admin_users au ON au.id = l.admin_id WHERE $where ORDER BY l.id DESC LIMIT $limit OFFSET $offset", $params);
        return $this->filterForm('audit', ['q' => 'Search']) . '<div class="panel"><h2>Audit Logs</h2>' . $this->simpleTable($rows, ['id', 'admin_name', 'permission_slug', 'action', 'target_type', 'target_id', 'ip', 'created_at']) . '</div>' . $this->pager('audit', $page, $limit, ['q' => $q]);
    }

    private function saveUser(): void
    {
        $this->auth->require('users.edit');
        $id = (int) $_POST['id'];
        $fields = $_POST;
        $fields['state'] = $this->validateStateValue($fields['state'] ?? 9);
        $fields['pos'] = $this->validateUserPosition($fields['pos'] ?? 3);
        $this->repo->updateById('users', $id, $fields, ['name', 'username', 'email', 'country', 'birthday', 'comment', 'avatar', 'type', 'pos', 'state']);
        $this->repo->invalidateUserCache($id);
        $this->auth->log('user.save', 'users.edit', 'user', $id);
        $this->redirect('user', ['id' => $id]);
    }

    private function setUserState(): void
    {
        $this->auth->require('users.ban');
        $id = (int) $_POST['id'];
        $state = $this->validateStateValue($_POST['state'] ?? 0);
        $this->repo->update('UPDATE users SET state = :state, updated_at = :updated_at WHERE id = :id', [':state' => $state, ':updated_at' => $this->repo->utcNow(), ':id' => $id]);
        if ($state === 0) {
            $this->repo->update('DELETE FROM user_tokens WHERE uid = :uid', [':uid' => $id]);
        }
        $this->repo->invalidateUserCache($id);
        $this->auth->log('user.state', 'users.ban', 'user', $id, ['state' => $state]);
        $this->redirect('user', ['id' => $id]);
    }

    private function adjustUserBalance(): void
    {
        $this->auth->require('users.balance');
        $id = (int) $_POST['id'];
        $coins = (int) ($_POST['coins_delta'] ?? 0);
        $diamond = (int) ($_POST['diamond_delta'] ?? 0);
        $note = (string) ($_POST['note'] ?? 'admin adjustment');
        $this->repo->tx(function () use ($id, $coins, $diamond, $note) {
            if ($coins !== 0) {
                $this->repo->update('UPDATE users SET coins = GREATEST(0, coins + :delta), updated_at = :updated_at WHERE id = :id', [':delta' => $coins, ':updated_at' => $this->repo->utcNow(), ':id' => $id]);
                $this->repo->insert('INSERT INTO wallet_transactions (uid, currency, amount, type, status, created_at) VALUES (:uid, "coins", :amount, :type, 9, :created_at)', [':uid' => $id, ':amount' => $coins, ':type' => 'admin:' . $note, ':created_at' => $this->repo->utcNow()]);
            }
            if ($diamond !== 0) {
                $this->repo->update('UPDATE users SET diamond = GREATEST(0, diamond + :delta), updated_at = :updated_at WHERE id = :id', [':delta' => $diamond, ':updated_at' => $this->repo->utcNow(), ':id' => $id]);
                $this->repo->insert('INSERT INTO wallet_transactions (uid, currency, amount, type, status, created_at) VALUES (:uid, "diamond", :amount, :type, 9, :created_at)', [':uid' => $id, ':amount' => $diamond, ':type' => 'admin:' . $note, ':created_at' => $this->repo->utcNow()]);
            }
        });
        $this->repo->invalidateUserCache($id);
        $this->auth->log('user.balance', 'users.balance', 'user', $id, ['coins' => $coins, 'diamond' => $diamond]);
        $this->redirect('user', ['id' => $id]);
    }

    private function grantUserVip(): void
    {
        $this->auth->require('users.vip');
        $uid = (int) $_POST['uid'];
        $vipId = (int) $_POST['vip_id'];
        $vip = $this->repo->fetchOne('SELECT * FROM vip_packages WHERE id = :id', [':id' => $vipId]);
        if (!$vip) throw new \RuntimeException('VIP package not found');
        $days = (int) ($_POST['days'] ?: $vip['days']);
        $this->repo->insert('INSERT INTO user_vips (uid, vip_id, active, state, starts_at, expires_at, created_at, updated_at) VALUES (:uid, :vip_id, 1, 9, :starts_at, :expires_at, :created_at, :updated_at)', [
            ':uid' => $uid,
            ':vip_id' => $vipId,
            ':starts_at' => $this->repo->utcNow(),
            ':expires_at' => gmdate('Y-m-d H:i:s', time() + max(1, $days) * 86400),
            ':created_at' => $this->repo->utcNow(),
            ':updated_at' => $this->repo->utcNow(),
        ]);
        $this->repo->invalidateUserCache($uid);
        $this->auth->log('user.vip.grant', 'users.vip', 'user', $uid, ['vip_id' => $vipId]);
        $this->redirect('user', ['id' => $uid]);
    }

    private function cancelUserVip(): void
    {
        $this->auth->require('users.vip');
        $uid = (int) $_POST['uid'];
        $this->repo->update('UPDATE user_vips SET state = 0, active = 0, updated_at = :updated_at WHERE uid = :uid AND state = 9', [':updated_at' => $this->repo->utcNow(), ':uid' => $uid]);
        $this->repo->invalidateUserCache($uid);
        $this->auth->log('user.vip.cancel', 'users.vip', 'user', $uid);
        $this->redirect('user', ['id' => $uid]);
    }

    private function setPostState(): void
    {
        $this->auth->require('posts.manage');
        $id = (int) ($_POST['id'] ?? 0);
        $state = $this->validateStateValue($_POST['state'] ?? 0);
        $post = $this->repo->fetchOne('SELECT id FROM posts WHERE id = :id LIMIT 1', [':id' => $id]);
        if (!$post) {
            throw new \RuntimeException('Post not found');
        }
        $this->repo->update('UPDATE posts SET state = :state, updated_at = :updated_at WHERE id = :id', [
            ':state' => $state,
            ':updated_at' => $this->repo->utcNow(),
            ':id' => $id,
        ]);
        $this->auth->log('post.state', 'posts.manage', 'post', $id, ['state' => $state]);
        $this->redirect('posts');
    }

    private function setPostCommentState(): void
    {
        $this->auth->require('posts.manage');
        $id = (int) ($_POST['id'] ?? 0);
        $postId = (int) ($_POST['post_id'] ?? 0);
        $state = $this->validateStateValue($_POST['state'] ?? 0);
        $result = $this->repo->applyCommentState($id, $state);
        $postId = $postId > 0 ? $postId : (int) $result['post_id'];
        $this->auth->log('comment.state', 'posts.manage', 'comment', $id, [
            'old_state' => $result['old_state'],
            'state' => $state,
            'post_id' => $postId,
            'count_delta' => $result['count_delta'],
        ]);
        $this->redirect('post_comments', ['post_id' => $postId]);
    }

    private function saveAgency(): void
    {
        $this->auth->require('agencies.edit');
        $state = $this->validateStateValue($_POST['state'] ?? 9);
        $fields = $this->applyUploads($_POST, ['icon', 'badge']);
        $id = $this->repo->saveAgency([
            'id' => (int) ($_POST['id'] ?? 0),
            'uid' => (int) ($_POST['uid'] ?? 0),
            'name' => (string) ($_POST['name'] ?? ''),
            'icon' => trim((string) ($fields['icon'] ?? '')) ?: null,
            'badge' => trim((string) ($fields['badge'] ?? '')) ?: null,
            'notice' => trim((string) ($_POST['notice'] ?? '')) ?: null,
            'description' => trim((string) ($_POST['description'] ?? '')) ?: null,
            'percentage' => (float) ($_POST['percentage'] ?? 0),
            'level' => (int) ($_POST['level'] ?? 0),
            'state' => $state,
        ]);
        $this->auth->log('agency.save', 'agencies.edit', 'agency', $id, ['state' => $state]);
        $this->redirect((int) ($_POST['id'] ?? 0) > 0 ? 'agency_members' : 'agencies', (int) ($_POST['id'] ?? 0) > 0 ? ['agency_id' => $id] : []);
    }

    private function deleteAgency(): void
    {
        $this->auth->require('agencies.delete');
        $id = (int) ($_POST['id'] ?? 0);
        $this->repo->deleteAgency($id);
        $this->auth->log('agency.delete', 'agencies.delete', 'agency', $id);
        $this->redirect('agencies');
    }

    private function changeAgencyOwner(): void
    {
        $this->auth->require('agencies.owner');
        $agencyId = (int) ($_POST['agency_id'] ?? 0);
        $uid = (int) ($_POST['uid'] ?? 0);
        $result = $this->repo->changeAgencyOwner($agencyId, $uid);
        $this->auth->log('agency.owner', 'agencies.owner', 'agency', $agencyId, $result);
        $this->redirect('agency_members', ['agency_id' => $agencyId]);
    }

    private function addAgencyMember(): void
    {
        $this->auth->require('agencies.members.add');
        $agencyId = (int) ($_POST['agency_id'] ?? 0);
        $uid = (int) ($_POST['uid'] ?? 0);
        $role = $this->validateAgencyRoleValue($_POST['role'] ?? 5);
        $state = $this->validateStateValue($_POST['state'] ?? 9);
        $id = $this->repo->addAgencyMember($agencyId, $uid, $role, $state);
        $this->auth->log('agency.member.add', 'agencies.members.add', 'agency_member', $id, ['agency_id' => $agencyId, 'uid' => $uid, 'state' => $state]);
        $this->redirect('agency_members', ['agency_id' => $agencyId]);
    }

    private function saveAgencyMember(): void
    {
        $this->auth->require('agencies.members.edit');
        $id = (int) ($_POST['id'] ?? 0);
        $agencyId = (int) ($_POST['agency_id'] ?? 0);
        $role = $this->validateAgencyRoleValue($_POST['role'] ?? 5);
        $state = $this->validateStateValue($_POST['state'] ?? 9);
        $result = $this->repo->updateAgencyMember($id, $role, $state);
        $agencyId = $agencyId > 0 ? $agencyId : (int) $result['agency_id'];
        $this->auth->log('agency.member.save', 'agencies.members.edit', 'agency_member', $id, ['agency_id' => $agencyId, 'state' => $state, 'role' => $role]);
        $this->redirect('agency_members', ['agency_id' => $agencyId]);
    }

    private function removeAgencyMember(): void
    {
        $this->auth->require('agencies.members.remove');
        $id = (int) ($_POST['id'] ?? 0);
        $agencyId = (int) ($_POST['agency_id'] ?? 0);
        $result = $this->repo->removeAgencyMember($id);
        $agencyId = $agencyId > 0 ? $agencyId : (int) $result['agency_id'];
        $this->auth->log('agency.member.remove', 'agencies.members.remove', 'agency_member', $id, ['agency_id' => $agencyId, 'uid' => $result['uid']]);
        $this->redirect('agency_members', ['agency_id' => $agencyId]);
    }

    private function saveRoom(): void
    {
        $this->auth->require('rooms.edit');
        $id = (int) $_POST['id'];
        if (isset($_POST['password']) && $_POST['password'] === 'delete') {
            $_POST['password'] = '';
        }
        $fields = $_POST;
        $fields['state'] = $this->validateStateValue($fields['state'] ?? 9);
        $this->repo->updateById('rooms', $id, $fields, ['title', 'type', 'icon', 'bg', 'password', 'seat_count', 'allow_messages', 'allow_mic', 'carizma', 'is_live', 'state']);
        $this->auth->log('room.save', 'rooms.edit', 'room', $id);
        $this->redirect('room', ['id' => $id]);
    }

    private function setRoomState(): void
    {
        $this->auth->require('rooms.disable');
        $id = (int) $_POST['id'];
        $state = $this->validateStateValue($_POST['state'] ?? 0);
        $this->repo->update('UPDATE rooms SET state = :state, updated_at = :updated_at WHERE id = :id', [':state' => $state, ':updated_at' => $this->repo->utcNow(), ':id' => $id]);
        $this->auth->log('room.state', 'rooms.disable', 'room', $id, ['state' => $state]);
        $this->redirect('room', ['id' => $id]);
    }

    private function closeRoom(): void
    {
        $this->auth->require('rooms.disable');
        $id = (int) ($_POST['id'] ?? 0);
        if ($id <= 0) {
            $this->queueFlash('danger', 'Invalid room id.');
            $this->redirect('rooms');
        }

        try {
            $result = $this->repo->closeRoomPermanently($id);
            $this->auth->log('room.close', 'rooms.disable', 'room', $id, ['owner_uid' => $result['owner_uid'] ?? 0]);
        } catch (\Throwable $e) {
            $this->queueFlash('danger', 'Unable to close room: ' . $e->getMessage());
            $this->redirect('rooms');
        }

        try {
            $service = new AdminRoomClosureService();
            $ownerPayload = $service->ownerPayload((int) $result['owner_uid']);
            $service->cleanupRoomRedis($id, $result['user_uids'] ?? []);
            $service->publishStopRoom($id, $ownerPayload);
            $this->queueFlash('success', 'Room closed successfully.');
        } catch (\Throwable $e) {
            $this->queueFlash('warning', 'Room was closed, but realtime notification failed: ' . $e->getMessage());
        }

        $this->redirect('rooms');
    }

    private function saveRoomMember(): void
    {
        $this->auth->require('rooms.members');
        $fields = $_POST;
        $fields['state'] = $this->validateStateValue($fields['state'] ?? 9);
        $this->repo->updateById('room_members', (int) $_POST['id'], $fields, ['role', 'state', 'expires_at']);
        $this->auth->log('room.member', 'rooms.members', 'room_member', (int) $_POST['id']);
        $this->redirect('room', ['id' => (int) $_POST['rid']]);
    }

    private function reportAction(): void
    {
        $this->auth->require('reports.manage');
        $id = (int) $_POST['id'];
        $report = $this->repo->fetchOne('SELECT * FROM reports WHERE id = :id', [':id' => $id]);
        if (!$report) throw new \RuntimeException('Report not found');
        $moderation = (string) $_POST['moderation'];
        $status = $moderation === 'ignore' ? 2 : 9;
        $this->repo->update('UPDATE reports SET status = :status WHERE id = :id', [':status' => $status, ':id' => $id]);
        if ($moderation === 'warn' && (int) $report['target_id'] > 0) {
            $this->repo->insert('INSERT INTO notifications (uid, title, body, data, state, created_at) VALUES (:uid, "Warning", :body, :data, 9, :created_at)', [':uid' => (int) $report['target_id'], ':body' => (string) $report['reason'], ':data' => json_encode(['report_id' => $id]), ':created_at' => $this->repo->utcNow()]);
        }
        if ($moderation === 'ban' && $report['target_type'] === 'user') {
            $this->repo->update('UPDATE users SET state = 0, updated_at = :updated_at WHERE id = :id', [':updated_at' => $this->repo->utcNow(), ':id' => (int) $report['target_id']]);
            $this->repo->invalidateUserCache((int) $report['target_id']);
        }
        if ($moderation === 'disable') {
            $targetTable = match ((string) $report['target_type']) {
                'room' => 'rooms',
                'post' => 'posts',
                'comment' => 'comments',
                'message' => 'messages',
                default => null,
            };
            if ($targetTable) {
                $this->repo->update("UPDATE `$targetTable` SET state = 0 WHERE id = :id", [':id' => (int) $report['target_id']]);
            }
        }
        $this->auth->log('report.action', 'reports.manage', 'report', $id, ['moderation' => $moderation]);
        $this->redirect('reports');
    }

    private function rechargeState(): void
    {
        $this->auth->require('transactions.manage');
        $id = (int) $_POST['id'];
        $status = $this->validateStateValue($_POST['status'] ?? 1, 'status');
        $result = $this->repo->processWithdrawalRequest($id, $status);
        $this->auth->log('withdrawal.state', 'transactions.manage', 'withdrawal_request', $id, $result);
        $this->redirect('transactions', $this->transactionReturnParamsFromPost() ?: ['tab' => 'recharge']);
    }

    private function addRechargeLevelPoints(int $uid, int $points): void
    {
        if ($uid <= 0 || $points <= 0) {
            return;
        }
        $this->repo->update('UPDATE users SET recharge_points_total = recharge_points_total + :points WHERE id = :uid', [
            ':points' => $points,
            ':uid' => $uid,
        ]);
        $total = (int) ($this->repo->fetchOne('SELECT recharge_points_total FROM users WHERE id = :uid LIMIT 1', [':uid' => $uid])['recharge_points_total'] ?? 0);
        $payload = $this->levelPayloadForTotal('charge', $total);
        $existing = $this->repo->fetchOne('SELECT id FROM user_levels WHERE uid = :uid AND type = "charge" LIMIT 1', [':uid' => $uid]);
        $params = [
            ':uid' => $uid,
            ':type' => 'charge',
            ':lvl' => (int) ($payload['lvl'] ?? 0),
            ':points' => (int) ($payload['points'] ?? 0),
            ':next_points' => (int) ($payload['nextPoints'] ?? $payload['nextLevelUp'] ?? 0),
            ':icon' => (string) ($payload['icon'] ?? ''),
            ':updated_at' => $this->repo->utcNow(),
        ];
        if ($existing) {
            $params[':id'] = (int) $existing['id'];
            $this->repo->update('UPDATE user_levels SET lvl = :lvl, points = :points, next_points = :next_points, icon = :icon, updated_at = :updated_at WHERE id = :id', $params);
            return;
        }
        $params[':created_at'] = $this->repo->utcNow();
        $this->repo->insert('INSERT INTO user_levels (uid, type, lvl, points, next_points, icon, created_at, updated_at)
            VALUES (:uid, :type, :lvl, :points, :next_points, :icon, :created_at, :updated_at)', $params);
    }

    private function levelPayloadForTotal(string $type, int $total): array
    {
        $current = $this->repo->fetchOne('SELECT * FROM levels WHERE type = :type AND points <= :points ORDER BY points DESC, lvl DESC LIMIT 1', [
            ':type' => $type,
            ':points' => $total,
        ]);
        $first = null;
        if (!$current) {
            $first = $this->repo->fetchOne('SELECT * FROM levels WHERE type = :type ORDER BY points ASC, lvl ASC LIMIT 1', [':type' => $type]);
        }
        $level = $current ?: $first;
        $lvl = $current ? (int) $current['lvl'] : 0;
        $base = $current ? (int) $current['points'] : 0;
        $next = $this->repo->fetchOne('SELECT * FROM levels WHERE type = :type AND points > :points ORDER BY points ASC, lvl ASC LIMIT 1', [
            ':type' => $type,
            ':points' => $base,
        ]);
        if (!$current && $first) {
            $next = $first;
        }
        $nextTarget = $next ? (int) $next['points'] : $base;
        $nextDistance = max(0, $nextTarget - $base);
        return [
            'lvl' => $lvl,
            'nextLevelUp' => $nextDistance,
            'nextPoints' => $nextDistance,
            'points' => max(0, $total - $base),
            'icon' => (string) ($level['icon'] ?? ''),
        ];
    }

    private function saveSetting(): void
    {
        $this->auth->require('settings.manage');
        $value = (string) ($_POST['setting_value'] ?? '');
        if ((string) ($_POST['setting_key'] ?? '') === 'image_storage_driver' && !in_array($value, ['bunny', 'server'], true)) {
            throw new \RuntimeException('Invalid image storage driver.');
        }
        if ($value === '********') {
            $old = $this->repo->fetchOne('SELECT setting_value FROM app_settings WHERE setting_key = :key', [':key' => (string) $_POST['setting_key']]);
            $value = (string) ($old['setting_value'] ?? '');
        }
        $this->repo->insert('REPLACE INTO app_settings (setting_key, group_key, setting_value, is_secret, updated_at) VALUES (:setting_key, :group_key, :setting_value, :is_secret, :updated_at)', [
            ':setting_key' => (string) $_POST['setting_key'],
            ':group_key' => (string) ($_POST['group_key'] ?? 'app'),
            ':setting_value' => $value,
            ':is_secret' => (int) ($_POST['is_secret'] ?? 0),
            ':updated_at' => $this->repo->utcNow(),
        ]);
        $this->auth->log('setting.save', 'settings.manage', 'app_setting', null, ['key' => (string) $_POST['setting_key']]);
        $this->redirect('settings');
    }

    private function saveRole(): void
    {
        $this->auth->require('roles.manage');
        $this->saveManagedTable();
    }

    private function saveRolePermissions(): void
    {
        $this->auth->require('roles.manage');
        $roleId = (int) $_POST['role_id'];
        $permissions = array_map('intval', $_POST['permissions'] ?? []);
        $this->repo->tx(function () use ($roleId, $permissions) {
            $this->repo->update('DELETE FROM admin_role_permissions WHERE role_id = :role_id', [':role_id' => $roleId]);
            foreach ($permissions as $permissionId) {
                $this->repo->insert('INSERT IGNORE INTO admin_role_permissions (role_id, permission_id) VALUES (:role_id, :permission_id)', [':role_id' => $roleId, ':permission_id' => $permissionId]);
            }
        });
        $this->auth->log('role.permissions', 'roles.manage', 'admin_role', $roleId);
        $this->redirect('roles');
    }

    private function saveAdmin(): void
    {
        $this->auth->require('roles.manage');
        $id = (int) ($_POST['id'] ?? 0);
        if ($id > 0) {
            $fields = $_POST;
            $fields['state'] = $this->validateStateValue($fields['state'] ?? 9);
            $this->repo->updateById('admin_users', $id, $fields, ['name', 'email', 'state']);
        } else {
            $password = (string) ($_POST['password'] ?? '');
            if (strlen($password) < 10) throw new \RuntimeException('Admin password must be at least 10 characters.');
            $state = $this->validateStateValue($_POST['state'] ?? 9);
            $id = $this->repo->insert('INSERT INTO admin_users (name, email, password_hash, state, created_at, updated_at) VALUES (:name, :email, :password_hash, :state, :created_at, :updated_at)', [
                ':name' => (string) $_POST['name'],
                ':email' => trim(strtolower((string) $_POST['email'])),
                ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
                ':state' => $state,
                ':created_at' => $this->repo->utcNow(),
                ':updated_at' => $this->repo->utcNow(),
            ]);
        }
        $this->auth->log('admin.save', 'roles.manage', 'admin_user', $id);
        $this->redirect('roles');
    }

    private function renderProfile(): string
    {
        $admin = $this->auth->current();
        $translator = $this->translator;
        $imageUploadsAvailable = $this->repo->columnExists('admin_users', 'profile_image');
        $name = $admin['name'] ?? '';
        if (($_POST['action'] ?? '') === 'profile.save' && is_string($_POST['name'] ?? null)) {
            $name = $_POST['name'];
        }
        ob_start();
        require __DIR__ . '/../../resources/admin/profile.php';
        return (string) ob_get_clean();
    }

    private function saveProfile(): void
    {
        (new AdminProfile($this->repo, $this->auth))->update($_POST, $_FILES['file_profile_image'] ?? null);
        $this->queueFlash('success', 'Your profile has been updated.');
        $this->redirect('profile');
    }

    private function renderProfileImage(): void
    {
        $admin = $this->auth->current();
        $images = new AdminProfileImages();
        $reference = $admin['profile_image'] ?? null;
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-store');
        if (!$images->exists($reference)) {
            http_response_code(404);
            return;
        }
        $path = $images->path($reference);
        header('Content-Type: image/png');
        header('Content-Disposition: inline; filename="profile.png"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
    }

    private function saveAdminRoles(): void
    {
        $this->auth->require('roles.manage');
        $adminId = (int) $_POST['admin_id'];
        $roles = array_map('intval', $_POST['roles'] ?? []);
        $this->repo->tx(function () use ($adminId, $roles) {
            $this->repo->update('DELETE FROM admin_user_roles WHERE admin_id = :admin_id', [':admin_id' => $adminId]);
            foreach ($roles as $roleId) {
                $this->repo->insert('INSERT IGNORE INTO admin_user_roles (admin_id, role_id) VALUES (:admin_id, :role_id)', [':admin_id' => $adminId, ':role_id' => $roleId]);
            }
        });
        $this->auth->log('admin.roles', 'roles.manage', 'admin_user', $adminId);
        $this->redirect('roles');
    }

    private function changeAdminPassword(): void
    {
        $this->auth->require('roles.manage');
        $id = (int) $_POST['id'];
        $password = (string) ($_POST['password'] ?? '');
        if (strlen($password) < 10) throw new \RuntimeException('Admin password must be at least 10 characters.');
        $this->repo->update('UPDATE admin_users SET password_hash = :password_hash, updated_at = :updated_at WHERE id = :id', [':password_hash' => password_hash($password, PASSWORD_DEFAULT), ':updated_at' => $this->repo->utcNow(), ':id' => $id]);
        $this->auth->log('admin.password', 'roles.manage', 'admin_user', $id);
        $this->redirect('roles');
    }

    private function saveManagedTable(): void
    {
        if (isset($_POST['delete'])) {
            $this->deleteManagedTable();
            return;
        }
        $table = $this->normalizeManagedTableKey((string) ($_POST['table'] ?? ''));
        $config = $this->tableConfig($table);
        $this->auth->require($config['manage']);
        $actualTable = $this->managedActualTable($table, $config);
        if ($table === 'rocket_levels') {
            $this->repo->ensureRocketLevelColumns();
        }
        $id = (int) ($_POST['id'] ?? 0);
        $fields = [];
        foreach ($config['fields'] as $field) {
            if (array_key_exists($field, $_POST)) {
                $fields[$field] = $_POST[$field] === '' ? null : $_POST[$field];
            }
        }
        foreach (($config['forced'] ?? []) as $field => $value) {
            $fields[$field] = $value;
        }
        foreach (['state', 'status'] as $stateField) {
            if (array_key_exists($stateField, $fields) && $fields[$stateField] !== null) {
                $fields[$stateField] = $this->validateStateValue($fields[$stateField], $stateField);
            }
        }
        if ($table === 'levels' && isset($fields['type']) && !array_key_exists((string) $fields['type'], self::LEVEL_TYPES)) {
            throw new \RuntimeException('Invalid level type.');
        }
        if ($table === 'vip_privileges') {
            $fields = $this->normalizeVipPrivilegeFields($fields);
        }
        if ($table === 'gifts' && isset($fields['type']) && !array_key_exists((int) $fields['type'], self::GIFT_TYPES)) {
            throw new \RuntimeException('Invalid gift type.');
        }
        if ($table === 'user_inventory' && isset($fields['item_type'])) {
            $fields['item_type'] = $this->validateInventoryItemType($fields['item_type']);
        }
        if ($table === 'store_items' && isset($fields['type'])) {
            $fields['type'] = $this->validateStoreItemType($fields['type']);
        }
        if ($table === 'rocket_rewards') {
            $fields = $this->normalizeRocketRewardFields($fields);
        }
        if ($table === 'rocket_levels') {
            $fields = $this->normalizeRocketLevelFields($fields);
        }
        if ($table === 'recharge_packages' && array_key_exists('android_product_id', $fields)) {
            $fields['product_id'] = $fields['android_product_id'];
        }
        $fields = $this->applyUploads($fields, $config['fields']);
        $allowed = array_values(array_unique(array_merge($config['fields'], array_keys($config['forced'] ?? []))));
        if ($table === 'recharge_packages') {
            $allowed[] = 'product_id';
        }
        if ($id > 0) {
            $this->assertManagedRowInScope($actualTable, $id, $config);
            $this->repo->updateById($actualTable, $id, $fields, $allowed);
        } else {
            if ($this->repo->columnExists($actualTable, 'created_at') && !array_key_exists('created_at', $fields)) {
                $fields['created_at'] = $this->repo->utcNow();
            }
            if ($this->repo->columnExists($actualTable, 'updated_at') && !array_key_exists('updated_at', $fields)) {
                $fields['updated_at'] = $this->repo->utcNow();
            }
            $columns = array_keys($fields);
            $placeholders = array_map(fn($f) => ':' . $f, $columns);
            $params = [];
            foreach ($fields as $field => $value) $params[':' . $field] = $value;
            $id = $this->repo->insert('INSERT INTO `' . $actualTable . '` (`' . implode('`,`', $columns) . '`) VALUES (' . implode(',', $placeholders) . ')', $params);
            if ($id <= 0) {
                throw new \RuntimeException('Unable to create ' . str_replace('_', ' ', $table) . '. Please check the required fields.');
            }
        }
        $this->auth->log('table.save', $config['manage'], $table, $id);
        $this->redirectManagedTable($table);
    }

    private function deleteManagedTable(): void
    {
        $table = $this->normalizeManagedTableKey((string) ($_POST['table'] ?? ''));
        $config = $this->tableConfig($table);
        $this->auth->require($config['manage']);
        $actualTable = $this->managedActualTable($table, $config);
        $id = (int) $_POST['id'];
        $this->assertManagedRowInScope($actualTable, $id, $config);
        if ($this->repo->columnExists($actualTable, 'state')) {
            $this->repo->update("UPDATE `$actualTable` SET state = 0 WHERE id = :id", [':id' => $id]);
        } else {
            $this->repo->update("DELETE FROM `$actualTable` WHERE id = :id", [':id' => $id]);
        }
        $this->auth->log('table.delete', $config['manage'], $table, $id);
        $this->redirectManagedTable($table);
    }

    private function redirectManagedTable(string $table): void
    {
        $params = ['table' => $table];
        $returnQuery = (string) ($_POST['return_query'] ?? '');
        if ($returnQuery !== '') {
            parse_str($returnQuery, $parsed);
            foreach ($parsed as $key => $value) {
                if (is_scalar($value) && !in_array((string) $key, ['page', 'action', '_csrf'], true)) {
                    $params[(string) $key] = (string) $value;
                }
            }
            $params['table'] = $table;
        }
        $this->redirect((string) ($_POST['return_page'] ?? 'content'), $params);
    }

    private function tableConfig(string $table): array
    {
        $configs = [
            'vip_packages' => ['manage' => 'vip.manage', 'fields' => ['num', 'state', 'icon', 'profile_frame', 'bg', 'entry_effect', 'name_entry_effect', 'frame', 'bubble', 'price', 'renewal_price', 'days', 'color', 'sort_order']],
            'vip_privileges' => ['manage' => 'vip.manage', 'fields' => ['vip_id', 'shop_item', 'icon', 'state', 'type', 'name', 'sort_order']],
            'user_vips' => ['manage' => 'users.vip', 'fields' => ['uid', 'vip_id', 'active', 'state', 'starts_at', 'expires_at']],
            'store_items' => ['manage' => 'store.manage', 'fields' => ['name', 'img', 'animation', 'type', 'type_state', 'state', 'days', 'price', 'price_type', 'sort_order']],
            'gifts' => ['manage' => 'store.manage', 'fields' => ['name', 'type', 'mark', 'coins', 'icon', 'anim', 'is_all_notify', 'is_cp', 'global_notify_lvl', 'state', 'sort_order']],
            'user_inventory' => ['manage' => 'store.manage', 'fields' => ['uid', 'item_type', 'item_id', 'quantity', 'active', 'expires_at', 'state']],
            'banners' => ['manage' => 'content.manage', 'fields' => ['title', 'image', 'url', 'state', 'sort_order']],
            'rooms_background' => ['manage' => 'content.manage', 'table' => 'media_assets', 'fields' => ['name', 'url', 'state', 'sort_order'], 'forced' => ['type' => 'room_bg'], 'scope' => ['type' => 'room_bg']],
            'emojis' => ['manage' => 'content.manage', 'fields' => ['name', 'icon', 'state', 'sort_order']],
            'games' => ['manage' => 'content.manage', 'fields' => ['name', 'icon', 'url', 'token', 'state', 'sort_order']],
            'levels' => ['manage' => 'content.manage', 'fields' => ['type', 'lvl', 'points', 'icon', 'privileges']],
            'medals' => ['manage' => 'content.manage', 'fields' => ['name', 'icon', 'time', 'target', 'target_type', 'target_id', 'type', 'sort_order', 'sort', 'lvl', 'level_id', 'state']],
            'recharge_packages' => ['manage' => 'content.manage', 'fields' => ['android_product_id', 'ios_product_id', 'name', 'coins', 'diamonds', 'usd_price', 'state', 'sort_order']],
            'rocket_levels' => ['manage' => 'content.manage', 'fields' => ['lvl', 'name', 'score', 'icon', 'global', 'anim', 'icon_anim', 'state']],
            'rocket_rewards' => ['manage' => 'content.manage', 'fields' => ['level_id', 'lvl', 'title', 'reward_type', 'item_id', 'quantity', 'days', 'state']],
            'admin_roles' => ['manage' => 'roles.manage', 'fields' => ['name', 'slug', 'description', 'is_system', 'state']],
        ];
        if (!isset($configs[$table])) {
            throw new \RuntimeException('Unsupported managed table');
        }
        return $configs[$table];
    }

    private function normalizeManagedTableKey(string $table): string
    {
        return $table === 'media_assets' ? 'rooms_background' : $table;
    }

    private function managedActualTable(string $table, array $config): string
    {
        return (string) ($config['table'] ?? $table);
    }

    private function managedTableScope(array $config): array
    {
        $scope = $config['scope'] ?? [];
        if (!$scope) {
            return ['', []];
        }

        $where = [];
        $params = [];
        foreach ($scope as $field => $value) {
            $param = ':scope_' . preg_replace('/[^a-z0-9_]/i', '_', (string) $field);
            $where[] = '`' . $field . '` = ' . $param;
            $params[$param] = $value;
        }
        return ['WHERE ' . implode(' AND ', $where), $params];
    }

    private function assertManagedRowInScope(string $actualTable, int $id, array $config): void
    {
        if ($id <= 0 || empty($config['scope'])) {
            return;
        }

        [$whereSql, $params] = $this->managedTableScope($config);
        $params[':id'] = $id;
        $row = $this->repo->fetchOne('SELECT id FROM `' . $actualTable . '` ' . $whereSql . ' AND id = :id LIMIT 1', $params);
        if (!$row) {
            throw new \RuntimeException('This record is not available on this admin page.');
        }
    }

    private function editableTable(string $table, array $rows, array $config, string $returnQuery = ''): string
    {
        $fields = $config['fields'];
        $page = (string) ($_GET['page'] ?? 'content');
        $returnQueryInput = $returnQuery !== '' ? '<input type="hidden" name="return_query" value="' . $this->h($returnQuery) . '">' : '';
        ob_start();
        echo '<table class="wide"><thead><tr><th>ID</th>';
        foreach ($fields as $field) echo '<th>' . $this->labelWithHelp($field, $table) . '</th>';
        echo '<th></th></tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr><form method="post" enctype="multipart/form-data">' . $this->csrf() . '<input type="hidden" name="action" value="table.save"><input type="hidden" name="table" value="' . $table . '"><input type="hidden" name="return_page" value="' . $page . '">' . $returnQueryInput . '<input type="hidden" name="id" value="' . (int) $row['id'] . '"><td>' . (int) $row['id'] . '</td>';
            foreach ($fields as $field) echo '<td>' . $this->managedInput($field, (string) ($row[$field] ?? ''), $table) . '</td>';
            echo '<td class="inline-actions">';
            if ($this->auth->can($config['manage'])) echo '<button>Save</button><button name="delete" value="1">Disable</button>';
            echo '</td></form></tr>';
        }
        echo '</tbody></table>';
        return (string) ob_get_clean();
    }

    private function managedCreatePanel(string $table, array $config, string $title, string $returnQuery = ''): string
    {
        $page = (string) ($_GET['page'] ?? 'content');
        $returnQueryInput = $returnQuery !== '' ? '<input type="hidden" name="return_query" value="' . $this->h($returnQuery) . '">' : '';
        ob_start();
        echo '<div class="panel"><h2>' . $this->h($title) . '</h2><form method="post" enctype="multipart/form-data" class="form-grid">' . $this->csrf();
        echo '<input type="hidden" name="action" value="table.save"><input type="hidden" name="table" value="' . $this->h($table) . '"><input type="hidden" name="return_page" value="' . $this->h($page) . '">' . $returnQueryInput;
        foreach ($config['fields'] as $field) {
            echo '<div class="form-field">' . $this->labelWithHelp($field, $table) . $this->managedInput($field, '', $table) . '</div>';
        }
        echo '<button>Add</button></form></div>';
        return (string) ob_get_clean();
    }

    private function adminUsersTable(array $admins, array $roles): string
    {
        ob_start();
        echo '<table><thead><tr><th>ID</th><th>Name</th><th>Email</th><th>State</th><th>Roles</th><th>Password</th></tr></thead><tbody>';
        foreach ($admins as $admin) {
            $assigned = array_column($this->repo->fetchAll('SELECT role_id FROM admin_user_roles WHERE admin_id = :id', [':id' => (int) $admin['id']]), 'role_id');
            echo '<tr><td>' . (int) $admin['id'] . '</td><td>' . $this->h($admin['name']) . '</td><td>' . $this->h($admin['email']) . '</td><td>' . $this->stateBadge((int) $admin['state']) . '</td><td><form method="post" class="permissions-grid">' . $this->csrf() . '<input type="hidden" name="action" value="admin.roles"><input type="hidden" name="admin_id" value="' . (int) $admin['id'] . '">';
            foreach ($roles as $role) {
                $checked = in_array($role['id'], $assigned) ? ' checked' : '';
                echo '<label><input type="checkbox" name="roles[]" value="' . (int) $role['id'] . '"' . $checked . '> ' . $this->h($role['name']) . '</label>';
            }
            if ($this->auth->can('roles.manage')) echo '<button>Save roles</button>';
            echo '</form></td><td><form method="post" class="inline-actions">' . $this->csrf() . '<input type="hidden" name="action" value="admin.password"><input type="hidden" name="id" value="' . (int) $admin['id'] . '"><input name="password" type="password" placeholder="New password">';
            if ($this->auth->can('roles.manage')) echo '<button>Update</button>';
            echo '</form></td></tr>';
        }
        echo '</tbody></table>';
        return (string) ob_get_clean();
    }

    private function adminUserCreatePanel(): string
    {
        ob_start();
        echo '<div class="panel"><h2>Create Admin User</h2><form method="post" class="form-grid">' . $this->csrf() . '<input type="hidden" name="action" value="admin.save">';
        echo '<label>Name<input name="name"></label>';
        echo '<label>Email<input name="email"></label>';
        echo '<label>State' . $this->stateSelect('state', '9') . '</label>';
        echo '<label>Password<input name="password" type="password" placeholder="Initial password"></label>';
        echo '<button>Add admin</button></form></div>';
        return (string) ob_get_clean();
    }

    private function postTextPreview(array $post): string
    {
        $title = trim((string) ($post['title'] ?? ''));
        $description = trim((string) ($post['description'] ?? ''));
        $text = trim($title . ($title !== '' && $description !== '' ? "\n" : '') . $description);
        return $this->textPreview($text, 180);
    }

    private function textPreview(string $text, int $limit = 140): string
    {
        if ($text === '') {
            return '<span class="muted">No text</span>';
        }
        $plain = preg_replace('/\s+/', ' ', $text) ?? $text;
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            $preview = mb_strlen($plain) > $limit ? mb_substr($plain, 0, $limit - 1) . '...' : $plain;
        } else {
            $preview = strlen($plain) > $limit ? substr($plain, 0, $limit - 1) . '...' : $plain;
        }
        return '<span class="text-preview" title="' . $this->h($plain) . '">' . $this->h($preview) . '</span>';
    }

    private function mediaPreview(string $url): string
    {
        $url = trim($url);
        if ($url === '') {
            return '<span class="muted">None</span>';
        }
        $safeUrl = $this->h($url);
        if (preg_match('/\.(png|jpe?g|gif|webp|avif)(\?.*)?$/i', $url) === 1) {
            return '<a href="' . $safeUrl . '" target="_blank" rel="noopener"><img class="media-thumb" src="' . $safeUrl . '" alt=""></a>';
        }
        return '<a class="button" href="' . $safeUrl . '" target="_blank" rel="noopener">Open media</a>';
    }

    private function simpleTable(array $rows, array $columns): string
    {
        if (!$rows) return '<p class="muted">No records.</p>';
        ob_start();
        echo '<table><thead><tr>';
        foreach ($columns as $column) echo '<th>' . $this->labelWithHelp($column) . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($rows as $row) {
            echo '<tr>';
            foreach ($columns as $column) echo '<td>' . $this->h((string) ($row[$column] ?? '')) . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
        return (string) ob_get_clean();
    }

    private function filterForm(string $page, array $fields, array $hidden = []): string
    {
        ob_start();
        echo '<form class="filters" method="get"><input type="hidden" name="page" value="' . $page . '">';
        foreach ($hidden as $name => $value) {
            echo '<input type="hidden" name="' . $this->h((string) $name) . '" value="' . $this->h((string) $value) . '">';
        }
        foreach ($fields as $name => $label) {
            $value = (string) ($_GET[$name] ?? '');
            if ($name === 'state' || $name === 'status') {
                if ($page === 'reports' && $name === 'status') {
                    echo '<label>' . $this->h($label) . '<select name="' . $this->h($name) . '"><option value="">All</option>';
                    foreach (self::REPORT_STATUS_OPTIONS as $status => $statusLabel) {
                        echo '<option value="' . $status . '"' . ($value === (string) $status ? ' selected' : '') . '>' . $this->h($statusLabel) . '</option>';
                    }
                    echo '</select></label>';
                    continue;
                }
                echo '<label>' . $this->h($label) . '<select name="' . $this->h($name) . '"><option value="">All</option>';
                foreach (self::STATE_OPTIONS as $state => $stateLabel) {
                    echo '<option value="' . $state . '"' . ($value === (string) $state ? ' selected' : '') . '>' . $this->h($stateLabel) . '</option>';
                }
                echo '</select></label>';
                continue;
            }
            if ($this->isBooleanField($name)) {
                echo '<label>' . $this->h($label) . $this->booleanFilterSelect($name, $value) . '</label>';
                continue;
            }
            echo '<label>' . $this->h($label) . '<input name="' . $name . '" value="' . $this->h($value) . '"></label>';
        }
        echo '<button>Filter</button></form>';
        return (string) ob_get_clean();
    }

    private function pager(string $page, int $current, int $limit, array $params = []): string
    {
        $prev = max(1, $current - 1);
        $next = $current + 1;
        $base = ['page' => $page, 'limit' => $limit] + array_filter($params, fn($v) => $v !== '');
        return '<nav class="pager"><a href="?' . http_build_query($base + ['p' => $prev]) . '">Previous</a><span>Page ' . $current . '</span><a href="?' . http_build_query($base + ['p' => $next]) . '">Next</a></nav>';
    }

    private function managedTableUrl(array $overrides = []): string
    {
        $params = $_GET;
        $params['page'] = (string) ($params['page'] ?? 'store');
        foreach ($overrides as $key => $value) {
            $params[$key] = $value;
        }
        $params = array_filter($params, fn($value) => $value !== '' && $value !== null && !is_array($value));
        return '?' . http_build_query($params);
    }

    private function managedTablePagerParams(string $table): array
    {
        $params = $_GET;
        unset($params['page'], $params['p'], $params['limit']);
        $params['table'] = $table;
        return array_filter($params, fn($value) => $value !== '' && $value !== null && !is_array($value));
    }

    private function managedTableReturnQuery(string $table): string
    {
        $params = $_GET;
        unset($params['page']);
        $params['table'] = $table;
        $params = array_filter($params, fn($value) => $value !== '' && $value !== null && !is_array($value));
        return http_build_query($params);
    }

    private function pageTitle(string $page): string
    {
        if ($page === 'recharge_agencies') return 'Recharge / Withdrawal Agencies';
        if ($page === 'profile') return 'Profile settings';
        return ucwords(str_replace('_', ' ', $page === 'dashboard' ? 'Dashboard' : $page));
    }

    private function navItems(): array
    {
        return [
            ['dashboard', 'Dashboard', 'dashboard.view'],
            ['users', 'Users', 'users.view'],
            ['agencies', 'Agencies', 'agencies.view'],
            ['recharge_agencies', 'Recharge / Withdrawal Agencies', 'transactions.view'],
            ['posts', 'Posts', 'posts.view'],
            ['rooms', 'Rooms', 'rooms.view'],
            ['vip', 'VIP', 'vip.view'],
            ['store', 'Store', 'store.view'],
            ['transactions', 'Transactions', 'transactions.view'],
            ['reports', 'Reports', 'reports.view'],
            ['settings', 'Settings', 'settings.view'],
            ['content', 'Content', 'content.view'],
            ['roles', 'Roles', 'roles.view'],
            ['audit', 'Audit', 'audit.view'],
        ];
    }

    private function input(string $name, string $label, string $value = '', string $type = 'text'): string
    {
        return '<label>' . $this->labelWithHelp($name, '', $label) . '<input type="' . $type . '" name="' . $name . '" value="' . $this->h($value) . '"></label>';
    }

    private function managedInput(string $field, string $value, string $table = ''): string
    {
        if ($field === 'state' || $field === 'status') {
            return '<div class="managed-field">' . $this->stateSelect($field, $value) . '</div>';
        }
        if ($this->isBooleanField($field)) {
            return '<div class="managed-field">' . $this->booleanInput($field, $value) . '</div>';
        }
        if ($table === 'levels' && $field === 'type') {
            return '<div class="managed-field">' . $this->selectInput($field, $value, self::LEVEL_TYPES) . '</div>';
        }
        if ($table === 'vip_privileges' && $field === 'vip_id') {
            return '<div class="managed-field">' . $this->selectInput($field, $value, $this->vipPackageOptions()) . '</div>';
        }
        if ($table === 'vip_privileges' && $field === 'type') {
            return '<div class="managed-field">' . $this->selectInput($field, $value !== '' ? $value : '1', self::VIP_PRIVILEGE_TYPES) . '</div>';
        }
        if ($table === 'gifts' && $field === 'type') {
            return '<div class="managed-field">' . $this->selectInput($field, $value, self::GIFT_TYPES) . '</div>';
        }
        if ($table === 'store_items' && $field === 'type') {
            return '<div class="managed-field">' . $this->selectInput($field, $this->normalizeStoreItemType($value), self::STORE_ITEM_TYPES) . '</div>';
        }
        if ($table === 'rocket_rewards' && $field === 'reward_type') {
            return '<div class="managed-field">' . $this->selectInput($field, $value === '' ? 'coins' : $this->canonicalRocketRewardType($value), self::ROCKET_REWARD_TYPES) . '</div>';
        }
        if ($table === 'agency_members' && $field === 'role') {
            return '<div class="managed-field">' . $this->agencyRoleSelect($field, $value) . '</div>';
        }
        if ($table === 'user_inventory' && $field === 'item_type') {
            return '<div class="managed-field">' . $this->inventoryItemTypeSelect($field, $value) . '</div>';
        }
        $html = '<div class="managed-field"><input class="managed-text-input" name="' . $field . '" value="' . $this->h($value) . '">';
        if (in_array($field, $this->uploadFields(), true)) {
            static $uploadCounter = 0;
            $uploadCounter++;
            $uploadId = 'upload_' . preg_replace('/[^a-z0-9_]/i', '_', $field) . '_' . $uploadCounter;
            $html .= '<div class="admin-file-upload">';
            $html .= '<input class="custom-file-input" id="' . $uploadId . '" type="file" name="file_' . $field . '" accept="image/*,video/*,.svga">';
            $html .= '<label class="admin-button admin-file-button" for="' . $uploadId . '">Upload File</label>';
            $html .= '<span class="admin-file-name" data-empty="No file selected">No file selected</span>';
            $html .= '</div>';
        }
        return $html . '</div>';
    }

    private function applyUploads(array $fields, array $allowed): array
    {
        $storage = new ImageStorageService($this->repo->pdo());
        foreach ($this->uploadFields() as $field) {
            if (!in_array($field, $allowed, true)) {
                continue;
            }
            $fileKey = 'file_' . $field;
            if (empty($_FILES[$fileKey]) || (int) ($_FILES[$fileKey]['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                continue;
            }
            $fields[$field] = $storage->adminUpload($_FILES[$fileKey], $field);
        }
        return $fields;
    }

    private function uploadFields(): array
    {
        return ['avatar', 'icon', 'badge', 'img', 'image', 'animation', 'anim', 'bg', 'global', 'icon_anim', 'profile_frame', 'entry_effect', 'name_entry_effect', 'frame', 'bubble', 'shop_item', 'url'];
    }

    private function vipPackageOptions(): array
    {
        static $options = null;
        if ($options !== null) {
            return $options;
        }
        $options = [];
        $rows = $this->repo->fetchAll('SELECT id, num, price, days FROM vip_packages ORDER BY num ASC, id ASC');
        foreach ($rows as $row) {
            $label = 'VIP ' . (int) $row['num'];
            if (isset($row['days'])) {
                $label .= ' - ' . (int) $row['days'] . ' days';
            }
            $options[(int) $row['id']] = $label;
        }
        return $options;
    }

    private function normalizeVipPrivilegeFields(array $fields): array
    {
        $vipOptions = $this->vipPackageOptions();
        if (!$vipOptions) {
            throw new \RuntimeException('Create a VIP package before adding VIP privileges.');
        }
        $vipId = (int) ($fields['vip_id'] ?? 0);
        if (!array_key_exists($vipId, $vipOptions)) {
            throw new \RuntimeException('Select a valid VIP package.');
        }
        $type = (int) ($fields['type'] ?? 0);
        if (!array_key_exists($type, self::VIP_PRIVILEGE_TYPES)) {
            throw new \RuntimeException('Select a valid VIP privilege type.');
        }
        $name = trim((string) ($fields['name'] ?? ''));
        if ($name === '') {
            throw new \RuntimeException('VIP privilege name is required.');
        }
        $fields['vip_id'] = $vipId;
        $fields['type'] = $type;
        $fields['name'] = $name;
        $fields['state'] = $this->validateStateValue($fields['state'] ?? 9);
        $fields['sort_order'] = (int) ($fields['sort_order'] ?? 0);
        return $fields;
    }

    private function normalizeRocketRewardFields(array $fields): array
    {
        $fields['reward_type'] = $this->canonicalRocketRewardType($fields['reward_type'] ?? 'coins');
        if (!array_key_exists($fields['reward_type'], self::ROCKET_REWARD_TYPES)) {
            throw new \RuntimeException('Select a valid rocket reward type.');
        }
        $fields['level_id'] = max(0, (int) ($fields['level_id'] ?? 0));
        $fields['lvl'] = max(0, (int) ($fields['lvl'] ?? 0));
        $fields['item_id'] = ($fields['item_id'] ?? '') === '' ? null : max(0, (int) $fields['item_id']);
        $fields['quantity'] = max(1, (int) ($fields['quantity'] ?? 1));
        $fields['days'] = ($fields['days'] ?? '') === '' ? null : max(0, (int) $fields['days']);
        $fields['state'] = $this->validateStateValue($fields['state'] ?? 9);
        return $fields;
    }

    private function normalizeRocketLevelFields(array $fields): array
    {
        if (($fields['lvl'] ?? '') === '' || $fields['lvl'] === null) {
            throw new \RuntimeException('Rocket level number is required.');
        }
        if (($fields['score'] ?? '') === '' || $fields['score'] === null) {
            throw new \RuntimeException('Rocket level score is required.');
        }
        $fields['lvl'] = max(0, (int) $fields['lvl']);
        $fields['score'] = max(0, (int) $fields['score']);
        $name = trim((string) ($fields['name'] ?? ''));
        $fields['name'] = $name !== '' ? $name : 'Rocket Level ' . $fields['lvl'];
        foreach (['icon', 'global', 'anim', 'icon_anim'] as $mediaField) {
            if (array_key_exists($mediaField, $fields)) {
                $fields[$mediaField] = trim((string) ($fields[$mediaField] ?? '')) ?: null;
            }
        }
        $fields['state'] = $this->validateStateValue($fields['state'] ?? 9);
        return $fields;
    }

    private function canonicalRocketRewardType(string|int|null $type): string
    {
        if (is_numeric($type)) {
            return match ((int) $type) {
                1 => 'coins',
                2 => 'gift',
                3 => 'equipment',
                4 => 'vip',
                5 => 'diamonds',
                default => '',
            };
        }
        return match (strtolower(trim((string) $type))) {
            'coin', 'coins' => 'coins',
            'gift', 'store_gift' => 'gift',
            'equipment', 'store', 'store_item', 'store_product' => 'equipment',
            'vip' => 'vip',
            'diamond', 'diamonds' => 'diamonds',
            default => '',
        };
    }

    private function isBooleanField(string $field): bool
    {
        return in_array($field, self::BOOLEAN_FIELDS, true);
    }

    private function booleanInput(string $name, string|int|null $value): string
    {
        $checked = (int) $value === 1 ? ' checked' : '';
        return '<input type="hidden" name="' . $this->h($name) . '" value="0"><label class="switch-control"><input type="checkbox" name="' . $this->h($name) . '" value="1"' . $checked . '><span class="switch-track"></span></label>';
    }

    private function booleanFilterSelect(string $name, string|int|null $value): string
    {
        return $this->selectInput($name, (string) $value, [
            '' => 'All',
            1 => 'Yes',
            0 => 'No',
        ]);
    }

    private function booleanFilterValue(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if ((string) $value !== '0' && (string) $value !== '1') {
            throw new \RuntimeException('Invalid boolean filter value.');
        }
        return (string) $value;
    }

    private function labelWithHelp(string $field, string $table = '', ?string $label = null): string
    {
        $text = $label ?? $this->fieldLabel($field, $table);
        $help = $this->fieldHelp($field, $table);
        $html = '<span class="field-label">' . $this->h($text);
        if ($help !== '') {
            $html .= '<span class="help-icon" tabindex="0" aria-label="' . $this->h($help) . '">?</span>';
        }
        return $html . '</span>';
    }

    private function fieldLabel(string $field, string $table = ''): string
    {
        $labels = [
            'admin_name' => 'Admin',
            'android_product_id' => 'Android product code',
            'ios_product_id' => 'iOS product code',
            'allow_messages' => 'Allow messages',
            'allow_mic' => 'Allow mic',
            'global_notify_lvl' => 'Global notify level',
            'icon_anim' => 'Icon animation',
            'is_all_notify' => 'Global notify',
            'is_cp' => 'CP gift',
            'is_live' => 'Live',
            'is_secret' => 'Secret',
            'is_system' => 'System role',
            'item_type' => 'Item Type',
            'online_rid' => 'Online room',
            'permission_slug' => 'Permission',
            'product_id' => 'Product code',
            'target_id' => 'Target ID',
            'target_type' => 'Target type',
            'type_state' => 'Type state',
        ];
        return $labels[$field] ?? ucwords(str_replace('_', ' ', $field));
    }

    private function fieldHelp(string $field, string $table = ''): string
    {
        if ($table === 'recharge_agencies') {
            return [
                'uid' => 'Owner user ID (uid)',
                'country_code' => 'Country calling code (e.g. 966)',
                'phone' => 'Phone without calling code or leading local zero',
                'image' => 'Agency image URL',
                'state' => 'Hold (hidden from selection)',
                'admin_coins' => 'Credits only the agency coins balance.',
                'admin_usd' => 'Records USD already paid to the owner and deducts it from the agency USD balance.',
            ][$field] ?? '';
        }
        $helps = [
            'active' => 'Controls whether this record is currently enabled.',
            'android_product_id' => 'Android store product identifier used for purchases.',
            'ios_product_id' => 'iPhone/iOS store product identifier used for purchases.',
            'allow_messages' => 'Allows users to send messages inside this room.',
            'allow_mic' => 'Allows users to request or use microphone seats in this room.',
            'global_notify_lvl' => 'Minimum level required before this gift triggers a global notification.',
            'icon_anim' => 'Animated version of the rocket level icon.',
            'is_active' => 'Controls whether this item is enabled.',
            'is_all_notify' => 'Sends a broad notification when this gift is used.',
            'is_cp' => 'Marks the gift as a CP/couple-related gift.',
            'is_live' => 'Shows whether the room or user is currently live.',
            'is_secret' => 'Hides the setting value in the dashboard display.',
            'is_system' => 'System roles are built-in roles that should be edited carefully.',
            'item_type' => 'Inventory category used by app backpack logic: store equipment/items or backpack gifts.',
            'online_rid' => 'Room ID where the user is currently online. Zero means not live.',
            'permission_slug' => 'Permission key checked by protected dashboard actions.',
            'product_id' => 'Store product identifier used by purchase validation.',
            'target_id' => 'ID of the user, room, or record affected by the log entry.',
            'target_type' => 'Kind of record affected by the log entry.',
            'type' => $table === 'gifts' ? 'Gift category from the Flutter GiftType enum.' : ($table === 'levels' ? 'Level category used by the app level system.' : ($table === 'store_items' ? 'Store item category used by the app store display.' : '')),
            'type_state' => 'Subtype/status grouping used by the app store display.',
        ];
        return $helps[$field] ?? '';
    }

    private function stateSelect(string $name, string|int|null $value): string
    {
        $options = [];
        foreach (self::STATE_OPTIONS as $state => $label) {
            $options[$state] = $label;
        }
        return $this->selectInput($name, (string) $value, $options);
    }

    private function userPositionSelect(string $name, string|int|null $value): string
    {
        return $this->selectInput($name, (string) $value, self::USER_POSITIONS);
    }

    private function agencyRoleSelect(string $name, string|int|null $value): string
    {
        return $this->selectInput($name, (string) $this->normalizeAgencyRoleValue($value), self::AGENCY_MEMBER_ROLES);
    }

    private function agencyRoleLabel(int $role): string
    {
        $normalized = $this->normalizeAgencyRoleValue($role);
        $label = self::AGENCY_MEMBER_ROLES[$normalized];
        if ($normalized !== $role) {
            $label .= ' <small>legacy ' . $this->h((string) $role) . '</small>';
        }
        return $label;
    }

    private function inventoryItemTypeSelect(string $name, string|int|null $value): string
    {
        return $this->selectInput($name, $this->normalizeInventoryItemType($value), self::INVENTORY_ITEM_TYPES);
    }

    private function selectInput(string $name, string|int|null $value, array $options): string
    {
        $html = '<select name="' . $this->h($name) . '">';
        foreach ($options as $optionValue => $label) {
            $selected = (string) $optionValue === (string) $value ? ' selected' : '';
            $html .= '<option value="' . $this->h((string) $optionValue) . '"' . $selected . '>' . $this->h((string) $label) . '</option>';
        }
        return $html . '</select>';
    }

    private function validateInventoryItemType(mixed $value): string
    {
        $type = strtolower(trim((string) $value));
        if (!array_key_exists($type, self::INVENTORY_ITEM_TYPES)) {
            throw new \RuntimeException('Invalid inventory item type.');
        }
        return $type;
    }

    private function validateStoreItemType(mixed $value): string
    {
        $type = trim((string) $value);
        if (!array_key_exists($type, self::STORE_ITEM_TYPES)) {
            throw new \RuntimeException('Invalid store item type.');
        }
        return $type;
    }

    private function normalizeStoreItemType(string|int|null $value): string
    {
        $type = trim((string) $value);
        return array_key_exists($type, self::STORE_ITEM_TYPES) ? $type : 'frame';
    }

    private function normalizeInventoryItemType(string|int|null $value): string
    {
        $type = strtolower(trim((string) $value));
        return array_key_exists($type, self::INVENTORY_ITEM_TYPES) ? $type : 'store';
    }

    private function validateAgencyRoleValue(mixed $value): int
    {
        $role = (int) $value;
        if (!array_key_exists($role, self::AGENCY_MEMBER_ROLES)) {
            throw new \RuntimeException('Invalid agency member role.');
        }
        return $role;
    }

    private function normalizeAgencyRoleValue(string|int|null $value): int
    {
        $role = (int) $value;
        return array_key_exists($role, self::AGENCY_MEMBER_ROLES) ? $role : 5;
    }

    private function validateStateValue(mixed $value, string $field = 'state'): int
    {
        $state = (int) $value;
        if (!array_key_exists($state, self::STATE_OPTIONS)) {
            throw new \RuntimeException('Invalid ' . $field . ' value.');
        }
        return $state;
    }

    private function validateUserPosition(mixed $value): int
    {
        $position = (int) $value;
        if (!array_key_exists($position, self::USER_POSITIONS)) {
            throw new \RuntimeException('Invalid user position.');
        }
        return $position;
    }

    private function stateFilterValue(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        return (string) $this->validateStateValue($value);
    }

    private function reportStatusFilterValue(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $status = (int) $value;
        if (!array_key_exists($status, self::REPORT_STATUS_OPTIONS)) {
            throw new \RuntimeException('Invalid report status value.');
        }
        return (string) $status;
    }

    private function withdrawalStatusFilterValue(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        $status = (int) $value;
        return array_key_exists($status, self::WITHDRAWAL_STATUS_OPTIONS) ? (string) $status : '';
    }

    private function csrf(): string
    {
        return '<input type="hidden" name="_csrf" value="' . $this->h($this->auth->csrf()) . '">';
    }

    private function stateBadge(int $state): string
    {
        $label = self::STATE_OPTIONS[$state] ?? (string) $state;
        return '<span class="badge state-' . $state . '">' . $this->h($label) . '</span>';
    }

    private function reportStatusBadge(int $status): string
    {
        $label = self::REPORT_STATUS_OPTIONS[$status] ?? (string) $status;
        return '<span class="badge state-' . $status . '">' . $this->h($label) . '</span>';
    }

    private function h(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    private function pullSessionFlash(): void
    {
        $items = $_SESSION['admin_flash'] ?? [];
        if (!is_array($items)) {
            unset($_SESSION['admin_flash']);
            return;
        }
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $this->flash[] = [
                'type' => (string) ($item['type'] ?? 'danger'),
                'message' => (string) ($item['message'] ?? ''),
            ];
        }
        unset($_SESSION['admin_flash']);
    }

    private function queueFlash(string $type, string $message): void
    {
        $_SESSION['admin_flash'][] = ['type' => $type, 'message' => $message];
    }

    private function redirect(string $page, array $params = []): void
    {
        header('Location: ?' . http_build_query(['page' => $page] + $params));
        exit;
    }

    private function renderLogin(): void
    {
        $flash = $this->flash;
        $translator = $this->translator;
        $locale = $translator->locale();
        $dir = $translator->dir();
        $locales = $translator->languageNames();
        require __DIR__ . '/../../resources/admin/login.php';
    }

    private function renderInstallNotice(): void
    {
        $translator = $this->translator;
        $locale = $translator->locale();
        $dir = $translator->dir();
        $locales = $translator->languageNames();
        require __DIR__ . '/../../resources/admin/install.php';
    }
}
