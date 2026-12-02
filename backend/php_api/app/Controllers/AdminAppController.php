<?php

namespace App\Controllers;

use App\Admin\AdminAuth;
use App\Admin\AdminRepository;

class AdminAppController extends AppChatController
{
    private const STATE_VALUES = [0, 1, 2, 3, 9];
    private const LEVEL_TYPES = ['consumption', 'gifter', 'charge', 'anchor'];
    private const ROCKET_REWARD_TYPES = ['coins', 'gift', 'equipment', 'vip', 'diamonds'];
    private const INVENTORY_ITEM_TYPES = ['store', 'gift'];
    private const STORE_TABLES = ['store_items', 'gifts', 'user_inventory'];
    private const USER_POSITIONS = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9];

    private function adminRepo(): AdminRepository
    {
        return new AdminRepository();
    }

    private function adminAuth(): AdminAuth
    {
        $repo = $this->adminRepo();
        return new AdminAuth($repo);
    }

    private function requireAdmin(string $permission): AdminAuth
    {
        $repo = $this->adminRepo();
        $auth = new AdminAuth($repo);
        $auth->require($permission);
        return $auth;
    }

    public function login(bool $isPost, array $rs, array $user): array
    {
        $auth = $this->adminAuth();
        if (!$auth->login((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''))) {
            return $this->fail($rs, 'invalid_admin_credentials', 401);
        }
        $admin = $auth->current();
        return $this->ok($rs, [
            'admin' => $this->adminPayload($admin),
            'admin_token' => $_SESSION['admin_session_token'] ?? null,
        ]);
    }

    public function logout(bool $isPost, array $rs, array $user): array
    {
        $this->adminAuth()->logout();
        return $this->ok($rs, ['logout' => true]);
    }

    public function me(bool $isPost, array $rs, array $user): array
    {
        $auth = $this->requireAdmin('dashboard.view');
        return $this->ok($rs, ['admin' => $this->adminPayload($auth->current())]);
    }

    public function index(bool $isPost, array $rs, array $user): array
    {
        $this->requireAdmin('dashboard.view');
        return $this->ok($rs, [
            'users' => (int) ($this->one('SELECT COUNT(*) c FROM users WHERE state != 0')['c'] ?? 0),
            'rooms' => (int) ($this->one('SELECT COUNT(*) c FROM rooms WHERE state != 0')['c'] ?? 0),
            'active_rooms' => (int) ($this->one('SELECT COUNT(*) c FROM rooms WHERE state != 0 AND is_live = 1')['c'] ?? 0),
            'vip_users' => (int) ($this->one('SELECT COUNT(DISTINCT uid) c FROM user_vips WHERE state = 9 AND expires_at > UTC_TIMESTAMP()')['c'] ?? 0),
            'store_items' => (int) ($this->one('SELECT COUNT(*) c FROM store_items WHERE state != 0')['c'] ?? 0),
            'recent_transactions' => $this->all('SELECT * FROM wallet_transactions ORDER BY id DESC LIMIT 10'),
            'recent_reports' => $this->all('SELECT * FROM reports ORDER BY id DESC LIMIT 10'),
        ]);
    }

    public function table(bool $isPost, array $rs, array $user): array
    {
        $allowed = [
            'users' => 'users.view',
            'vip_packages' => 'vip.view',
            'vip_privileges' => 'vip.view',
            'user_vips' => 'vip.view',
            'store_items' => 'store.view',
            'user_inventory' => 'store.view',
            'medals' => 'content.view',
            'agencies' => 'agencies.view',
            'agency_members' => 'agencies.members.view',
            'agency_requests' => 'agencies.members.view',
            'conversations' => 'reports.view',
            'messages' => 'reports.view',
            'levels' => 'content.view',
            'recharge_packages' => 'content.view',
            'posts' => 'posts.view',
            'comments' => 'posts.view',
            'recharge_requests' => 'transactions.view',
            'wallet_transactions' => 'transactions.view',
            'payment_logs' => 'transactions.view',
            'gift_transactions' => 'transactions.view',
            'rooms' => 'rooms.view',
            'room_members' => 'rooms.view',
            'room_seats' => 'rooms.view',
            'gifts' => 'store.view',
            'games' => 'content.view',
            'rocket_levels' => 'content.view',
            'rocket_rewards' => 'content.view',
            'rooms_background' => 'content.view',
            'reports' => 'reports.view',
            'app_settings' => 'settings.view',
            'admin_roles' => 'roles.view',
            'admin_permissions' => 'roles.view',
            'admin_users' => 'roles.view',
            'admin_activity_logs' => 'audit.view',
        ];
        $table = (string) ($_POST['table'] ?? '');
        if (!isset($allowed[$table])) {
            return $this->fail($rs, 'invalid_table');
        }
        $this->requireAdmin($allowed[$table]);
        $page = max(1, (int) ($_POST['p'] ?? $_POST['page'] ?? 1));
        $defaultLimit = in_array($table, self::STORE_TABLES, true) ? 25 : 100;
        $limit = max(1, min(200, (int) ($_POST['limit'] ?? $defaultLimit)));
        $offset = ($page - 1) * $limit;
        $actualTable = $this->managedActualTable($table, $this->managedTableConfigs()[$table] ?? []);
        [$whereSql, $whereParams] = $this->managedTableScope($this->managedTableConfigs()[$table] ?? []);
        $list = $this->all("SELECT * FROM `$actualTable` $whereSql ORDER BY id DESC LIMIT $limit OFFSET $offset", $whereParams);
        return $this->ok($rs, [
            'list' => $list,
            'rows' => $list,
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    public function saveTable(bool $isPost, array $rs, array $user): array
    {
        $table = (string) ($_POST['table'] ?? '');
        $configs = $this->managedTableConfigs();
        if (!isset($configs[$table])) {
            return $this->fail($rs, 'invalid_table');
        }
        $config = $configs[$table];
        $actualTable = $this->managedActualTable($table, $config);
        $auth = $this->requireAdmin($config['permission']);
        if ($table === 'rocket_levels') {
            try {
                $this->adminRepo()->ensureRocketLevelColumns();
            } catch (\RuntimeException $e) {
                return $this->fail($rs, $e->getMessage());
            }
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
                $fields[$stateField] = $this->validState($fields[$stateField]);
            }
        }
        if ($table === 'levels' && isset($fields['type']) && !in_array((string) $fields['type'], self::LEVEL_TYPES, true)) {
            return $this->fail($rs, 'invalid_level_type');
        }
        if ($table === 'users' && isset($fields['pos'])) {
            $fields['pos'] = (int) $fields['pos'];
            if (!in_array($fields['pos'], self::USER_POSITIONS, true)) {
                return $this->fail($rs, 'invalid_user_position');
            }
        }
        if ($table === 'rocket_rewards') {
            $fields = $this->normalizeRocketRewardFields($fields);
            if (!in_array((string) ($fields['reward_type'] ?? ''), self::ROCKET_REWARD_TYPES, true)) {
                return $this->fail($rs, 'invalid_rocket_reward_type');
            }
        }
        if ($table === 'rocket_levels') {
            try {
                $fields = $this->normalizeRocketLevelFields($fields);
            } catch (\RuntimeException $e) {
                return $this->fail($rs, $e->getMessage());
            }
        }
        if ($table === 'user_inventory' && isset($fields['item_type'])) {
            $fields['item_type'] = strtolower(trim((string) $fields['item_type']));
            if (!in_array($fields['item_type'], self::INVENTORY_ITEM_TYPES, true)) {
                return $this->fail($rs, 'invalid_inventory_item_type');
            }
        }
        if ($table === 'recharge_packages' && array_key_exists('android_product_id', $fields)) {
            $fields['product_id'] = $fields['android_product_id'];
        }
        if (!$fields) {
            return $this->fail($rs, 'empty_payload');
        }
        if ($table === 'agencies') {
            try {
                $id = $this->adminRepo()->saveAgency(['id' => $id] + $fields);
            } catch (\RuntimeException $e) {
                return $this->fail($rs, $e->getMessage());
            }
            $auth->log('api.table.save', $config['permission'], $table, $id);
            return $this->ok($rs, ['id' => $id, 'saved' => true]);
        }
        if ($table === 'agency_members') {
            try {
                if ($id > 0) {
                    $result = $this->adminRepo()->updateAgencyMember($id, (int) ($fields['role'] ?? 5), (int) ($fields['state'] ?? 9));
                    $agencyId = (int) $result['agency_id'];
                } else {
                    $agencyId = (int) ($fields['agency_id'] ?? 0);
                    $id = $this->adminRepo()->addAgencyMember($agencyId, (int) ($fields['uid'] ?? 0), (int) ($fields['role'] ?? 5), (int) ($fields['state'] ?? 9));
                }
            } catch (\RuntimeException $e) {
                return $this->fail($rs, $e->getMessage());
            }
            $auth->log('api.table.save', $config['permission'], $table, $id, ['agency_id' => $agencyId]);
            return $this->ok($rs, ['id' => $id, 'saved' => true]);
        }
        if ($table === 'comments' && $id > 0 && array_key_exists('state', $fields)) {
            $state = (int) $fields['state'];
            unset($fields['state']);
            if ($fields) {
                $sets = [];
                $params = [':id' => $id];
                foreach ($fields as $field => $value) {
                    $sets[] = "`$field` = :$field";
                    $params[":$field"] = $value;
                }
                if ($this->adminRepo()->columnExists($table, 'updated_at')) {
                    $sets[] = 'updated_at = :updated_at';
                    $params[':updated_at'] = $this->now();
                }
                $this->updateRows("UPDATE `$table` SET " . implode(', ', $sets) . ' WHERE id = :id', $params);
            }
            $result = $this->adminRepo()->applyCommentState($id, $state);
            $auth->log('api.table.save', $config['permission'], $table, $id, [
                'old_state' => $result['old_state'],
                'state' => $state,
                'post_id' => $result['post_id'],
                'count_delta' => $result['count_delta'],
            ]);
            return $this->ok($rs, ['id' => $id, 'saved' => true]);
        }
        if ($id > 0) {
            $this->assertManagedRowInScope($actualTable, $id, $config);
            $sets = [];
            $params = [':id' => $id];
            foreach ($fields as $field => $value) {
                $sets[] = "`$field` = :$field";
                $params[":$field"] = $value;
            }
            if ($this->adminRepo()->columnExists($actualTable, 'updated_at')) {
                $sets[] = 'updated_at = :updated_at';
                $params[':updated_at'] = $this->now();
            }
            $this->updateRows("UPDATE `$actualTable` SET " . implode(', ', $sets) . ' WHERE id = :id', $params);
        } else {
            $repo = $this->adminRepo();
            if ($repo->columnExists($actualTable, 'created_at')) {
                $fields['created_at'] = $this->now();
            }
            if ($repo->columnExists($actualTable, 'updated_at')) {
                $fields['updated_at'] = $this->now();
            }
            $columns = array_keys($fields);
            $params = [];
            foreach ($fields as $field => $value) {
                $params[":$field"] = $value;
            }
            $id = $this->execute("INSERT INTO `$actualTable` (`" . implode('`,`', $columns) . '`) VALUES (' . implode(',', array_map(fn($f) => ':' . $f, $columns)) . ')', $params);
        }
        $auth->log('api.table.save', $config['permission'], $table, $id);
        return $this->ok($rs, ['id' => $id, 'saved' => true]);
    }

    public function deleteTable(bool $isPost, array $rs, array $user): array
    {
        $table = (string) ($_POST['table'] ?? '');
        $configs = $this->managedTableConfigs();
        if (!isset($configs[$table])) {
            return $this->fail($rs, 'invalid_table');
        }
        $id = (int) ($_POST['id'] ?? 0);
        if ($table === 'agencies') {
            $auth = $this->requireAdmin('agencies.delete');
            try {
                $this->adminRepo()->deleteAgency($id);
            } catch (\RuntimeException $e) {
                return $this->fail($rs, $e->getMessage());
            }
            $auth->log('api.table.delete', 'agencies.delete', $table, $id);
            return $this->ok($rs, ['deleted' => true]);
        }
        $config = $configs[$table];
        $actualTable = $this->managedActualTable($table, $config);
        $auth = $this->requireAdmin($config['permission']);
        if ($table === 'agency_members') {
            try {
                $result = $this->adminRepo()->removeAgencyMember($id);
            } catch (\RuntimeException $e) {
                return $this->fail($rs, $e->getMessage());
            }
            $auth->log('api.table.delete', $configs[$table]['permission'], $table, $id, $result);
            return $this->ok($rs, ['deleted' => true]);
        }
        if ($table === 'comments') {
            try {
                $result = $this->adminRepo()->applyCommentState($id, 0);
            } catch (\RuntimeException) {
                return $this->fail($rs, 'comment_not_found', 404);
            }
            $auth->log('api.table.delete', $configs[$table]['permission'], $table, $id, [
                'old_state' => $result['old_state'],
                'state' => 0,
                'post_id' => $result['post_id'],
                'count_delta' => $result['count_delta'],
            ]);
            return $this->ok($rs, ['deleted' => true]);
        }
        $this->assertManagedRowInScope($actualTable, $id, $config);
        if ($this->adminRepo()->columnExists($actualTable, 'state')) {
            $this->updateRows("UPDATE `$actualTable` SET state = 0 WHERE id = :id", [':id' => $id]);
        } else {
            $this->updateRows("DELETE FROM `$actualTable` WHERE id = :id", [':id' => $id]);
        }
        $auth->log('api.table.delete', $config['permission'], $table, $id);
        return $this->ok($rs, ['deleted' => true]);
    }

    public function settings(bool $isPost, array $rs, array $user): array
    {
        $this->requireAdmin('settings.view');
        return $this->ok($rs, ['list' => $this->all('SELECT * FROM app_settings ORDER BY group_key ASC, setting_key ASC')]);
    }

    public function saveSetting(bool $isPost, array $rs, array $user): array
    {
        $auth = $this->requireAdmin('settings.manage');
        $key = (string) ($_POST['setting_key'] ?? '');
        $value = (string) ($_POST['setting_value'] ?? '');
        if ($key === 'image_storage_driver' && !in_array($value, ['bunny', 'server'], true)) {
            return $this->fail($rs, 'invalid_image_storage_driver');
        }
        $this->execute('REPLACE INTO app_settings (setting_key, group_key, setting_value, is_secret, updated_at) VALUES (:setting_key, :group_key, :setting_value, :is_secret, :updated_at)', [
            ':setting_key' => $key,
            ':group_key' => (string) ($_POST['group_key'] ?? 'app'),
            ':setting_value' => $value,
            ':is_secret' => (int) ($_POST['is_secret'] ?? 0),
            ':updated_at' => $this->now(),
        ]);
        $auth->log('api.setting.save', 'settings.manage', 'app_setting', null, ['key' => $key]);
        return $this->ok($rs, ['saved' => true]);
    }

    public function rechargeState(bool $isPost, array $rs, array $user): array
    {
        $auth = $this->requireAdmin('transactions.manage');
        $id = (int) ($_POST['id'] ?? 0);
        $status = $this->validState($_POST['status'] ?? 9);
        try {
            $result = $this->adminRepo()->processWithdrawalRequest($id, $status);
        } catch (\RuntimeException $e) {
            return $this->fail($rs, $e->getMessage(), 400);
        }
        $auth->log('api.withdrawal.state', 'transactions.manage', 'withdrawal_request', $id, $result);
        return $this->ok($rs, ['updated' => true, 'request' => $result]);
    }

    private function managedTableConfigs(): array
    {
        return [
            'users' => ['permission' => 'users.edit', 'fields' => ['name', 'username', 'email', 'country', 'birthday', 'comment', 'avatar', 'type', 'pos', 'state', 'coins', 'diamond']],
            'rooms' => ['permission' => 'rooms.edit', 'fields' => ['title', 'type', 'state', 'icon', 'bg', 'password', 'seat_count', 'is_live', 'allow_messages', 'allow_mic', 'carizma']],
            'vip_packages' => ['permission' => 'vip.manage', 'fields' => ['num', 'state', 'icon', 'profile_frame', 'bg', 'entry_effect', 'name_entry_effect', 'frame', 'bubble', 'price', 'renewal_price', 'days', 'color', 'sort_order']],
            'vip_privileges' => ['permission' => 'vip.manage', 'fields' => ['vip_id', 'shop_item', 'icon', 'state', 'type', 'name', 'sort_order']],
            'store_items' => ['permission' => 'store.manage', 'fields' => ['name', 'img', 'animation', 'type', 'type_state', 'state', 'days', 'price', 'price_type', 'sort_order']],
            'gifts' => ['permission' => 'store.manage', 'fields' => ['name', 'type', 'mark', 'coins', 'icon', 'anim', 'is_all_notify', 'is_cp', 'global_notify_lvl', 'state', 'sort_order']],
            'user_inventory' => ['permission' => 'store.manage', 'fields' => ['uid', 'item_type', 'item_id', 'quantity', 'active', 'expires_at', 'state']],
            'reports' => ['permission' => 'reports.manage', 'fields' => ['status', 'reason']],
            'posts' => ['permission' => 'posts.manage', 'fields' => ['title', 'description', 'url', 'state']],
            'comments' => ['permission' => 'posts.manage', 'fields' => ['content', 'state']],
            'agencies' => ['permission' => 'agencies.edit', 'fields' => ['uid', 'name', 'icon', 'badge', 'notice', 'description', 'percentage', 'level', 'state']],
            'agency_members' => ['permission' => 'agencies.members.edit', 'fields' => ['agency_id', 'uid', 'role', 'state']],

            'banners' => ['permission' => 'content.manage', 'fields' => ['title', 'image', 'url', 'state', 'sort_order']],
            'rooms_background' => ['permission' => 'content.manage', 'table' => 'media_assets', 'fields' => ['name', 'url', 'state', 'sort_order'], 'forced' => ['type' => 'room_bg'], 'scope' => ['type' => 'room_bg']],
            'media_assets' => ['permission' => 'content.manage', 'fields' => ['type', 'name', 'url', 'state', 'sort_order']],
            'emojis' => ['permission' => 'content.manage', 'fields' => ['name', 'icon', 'state', 'sort_order']],
            'games' => ['permission' => 'content.manage', 'fields' => ['name', 'icon', 'url', 'token', 'state', 'sort_order']],
            'levels' => ['permission' => 'content.manage', 'fields' => ['type', 'lvl', 'points', 'icon', 'privileges']],
            'medals' => ['permission' => 'content.manage', 'fields' => ['name', 'icon', 'time', 'target', 'target_type', 'target_id', 'type', 'sort_order', 'sort', 'lvl', 'level_id', 'state']],
            'recharge_packages' => ['permission' => 'content.manage', 'fields' => ['android_product_id', 'ios_product_id', 'name', 'coins', 'diamonds', 'usd_price', 'state', 'sort_order']],
            'rocket_levels' => ['permission' => 'content.manage', 'fields' => ['lvl', 'name', 'score', 'icon', 'global', 'anim', 'icon_anim', 'state']],
            'rocket_rewards' => ['permission' => 'content.manage', 'fields' => ['level_id', 'lvl', 'title', 'reward_type', 'item_id', 'quantity', 'days', 'state']],
        ];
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
        $row = $this->one('SELECT id FROM `' . $actualTable . '` ' . $whereSql . ' AND id = :id LIMIT 1', $params);
        if (!$row) {
            throw new \RuntimeException('record_not_available_on_this_page');
        }
    }

    private function validState(mixed $value): int
    {
        $state = (int) $value;
        if (!in_array($state, self::STATE_VALUES, true)) {
            throw new \RuntimeException('invalid_state', 400);
        }
        return $state;
    }

    private function normalizeRocketRewardFields(array $fields): array
    {
        $fields['reward_type'] = $this->canonicalRocketRewardType($fields['reward_type'] ?? 'coins');
        foreach (['level_id', 'lvl', 'item_id', 'quantity', 'days'] as $field) {
            if (array_key_exists($field, $fields) && $fields[$field] !== null) {
                $fields[$field] = (int) $fields[$field];
            }
        }
        if (array_key_exists('quantity', $fields)) {
            $fields['quantity'] = max(1, (int) $fields['quantity']);
        }
        return $fields;
    }

    private function normalizeRocketLevelFields(array $fields): array
    {
        if (($fields['lvl'] ?? '') === '' || $fields['lvl'] === null) {
            throw new \RuntimeException('rocket_level_number_required');
        }
        if (($fields['score'] ?? '') === '' || $fields['score'] === null) {
            throw new \RuntimeException('rocket_level_score_required');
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
        $fields['state'] = $this->validState($fields['state'] ?? 9);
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

    private function adminPayload(?array $admin): ?array
    {
        if (!$admin) return null;
        return [
            'id' => (int) $admin['id'],
            'name' => (string) $admin['name'],
            'email' => (string) $admin['email'],
            'roles' => $admin['roles'] ?? [],
            'permissions' => $admin['permissions'] ?? [],
        ];
    }
}
