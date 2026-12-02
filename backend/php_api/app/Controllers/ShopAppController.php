<?php

namespace App\Controllers;

class ShopAppController extends AppChatController
{
    public function index(bool $isPost, array $rs, array $user): array
    {
        $type = $_POST['type'] ?? null;
        $params = [];
        $where = 'state = 9';
        if ($type !== null && $type !== '') {
            $where .= ' AND type = :type';
            $params[':type'] = (int) $type;
        }
        $rows = $this->all("SELECT * FROM store_items WHERE $where ORDER BY type ASC, sort_order ASC", $params);
        return $this->ok($rs, ['list' => array_map(fn($r) => $this->storeItemResource($r), $rows)]);
    }

    public function backpack(bool $isPost, array $rs, array $user): array
    {
        $type = $_POST['type'] ?? null;
        $rows = $this->all('SELECT si.*, ui.active, UNIX_TIMESTAMP(ui.expires_at) AS expire_at
            FROM user_inventory ui INNER JOIN store_items si ON si.id = ui.item_id And si.type = :type
            WHERE ui.uid = :uid AND ui.item_type = "store" AND ui.state = 9
            ORDER BY ui.id DESC', [':uid' => $this->uid($user),':type'=>$type]);
        return $this->ok($rs, ['list' => array_map(fn($r) => $this->storeItemResource($r), $rows)]);
    }

    public function buying(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $targetUid = (int) ($_POST['touid'] ?? $_POST['to_uid'] ?? $uid);
        $itemId = (int) ($_POST['id'] ?? $_POST['item_id'] ?? 0);
        $item = $this->one('SELECT * FROM store_items WHERE id = :id AND state = 9', [':id' => $itemId]);
        $buyer = $this->findUser($uid);
        if (!$item || !$buyer) {
            return $this->fail($rs, 'item_not_found', 404);
        }
        $price = (int) $item['price'];
        if ((int) $buyer['coins'] < $price) {
            return $this->fail($rs, 'not_enough_coins');
        }
        $expires = gmdate('Y-m-d H:i:s', time() + max(1, (int) $item['days']) * 86400);
        $this->transaction(function () use ($uid, $targetUid, $itemId, $price, $expires) {
            $this->updateRows('UPDATE users SET coins = coins - :price WHERE id = :uid', [':price' => $price, ':uid' => $uid]);
            $this->execute('INSERT INTO user_inventory (uid, item_type, item_id, quantity, active, expires_at, state, created_at, updated_at)
                VALUES (:uid, "store", :item_id, 1, 0, :expires_at, 9, :created_at, :updated_at)', [
                ':uid' => $targetUid,
                ':item_id' => $itemId,
                ':expires_at' => $expires,
                ':created_at' => $this->now(),
                ':updated_at' => $this->now(),
            ]);
        });
        $this->invalidateUserCache(array_unique([$uid, $targetUid]));
        $buyer = $this->findUser($uid);
        if ($targetUid !== $uid) {
            $senderName = (string) ($buyer['name'] ?? ('User ' . $uid));
            $this->notifyUser(
                $targetUid,
                'store_item_or_vip',
                $uid,
                $itemId,
                'store_item',
                'Store item received',
                $senderName . ' sent you ' . (string) ($item['name'] ?? 'a store item'),
                $buyer['avatar']['network'] ?? null,
                ['item_id' => $itemId, 'kind' => 'store_item']
            );
        }
        return $this->ok($rs, ['coins' => (int) $buyer['coins'], 'item' => $this->storeItemResource($item), 'user' => $this->publicUser($buyer)]);
    }

    public function activeItem(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $id = (int) ($_POST['id'] ?? $_POST['inventory_id'] ?? 0);
        $active = (int) ($_POST['active'] ?? 0);
        $row = $this->one('SELECT ui.*, si.type FROM user_inventory ui INNER JOIN store_items si ON si.id = ui.item_id WHERE (ui.id = :id OR ui.item_id = :id) AND ui.uid = :uid AND ui.item_type = "store" AND ui.state = 9 ORDER BY ui.id DESC LIMIT 1', [':id' => $id, ':uid' => $uid]);
        if (!$row) {
            return $this->fail($rs, 'item_not_found', 404);
        }
        $inventoryId = $row['id']; 
        $this->updateRows('UPDATE user_inventory ui INNER JOIN store_items si ON si.id = ui.item_id SET ui.active = 0 WHERE ui.uid = :uid AND si.type = :type', [':uid' => $uid, ':type' => (int) $row['type']]);
        if($active == 1){
            $this->updateRows('UPDATE user_inventory SET active = 1 WHERE id = :id', [':id' => $inventoryId]);
        }
        $this->invalidateUserCache($uid);
        return $this->ok($rs, ['updated' => true, 'user' => $this->publicUser($this->findUser($uid))]);
    }

    public function sendFromBackpack(bool $isPost, array $rs, array $user): array
    {
        return $this->ok($rs, ['sent' => true]);
    }

    public function vipList(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $rows = $this->all('SELECT * FROM vip_packages WHERE state = 9 ORDER BY num ASC');
        $ownership = $this->vipOwnershipByPackage($uid);
        $privileges = $this->vipPrivilegesByPackage(array_map(fn($v) => (int) $v['id'], $rows));
        $list = array_map(
            fn($v) => $this->vipPayload($v, $uid, $ownership[(int) $v['id']] ?? null, $privileges[(int) $v['id']] ?? []),
            $rows
        );
        return $this->ok($rs, ['list' => $list, 'vip' => $list]);
    }

    public function vipBuying(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $targetUid = (int) ($_POST['touid'] ?? $_POST['to_uid'] ?? $uid);
        $vipId = (int) ($_POST['id'] ?? $_POST['vip_id'] ?? 0);
        $vipNum = (int) ($_POST['num'] ?? 0);
        $vip = $vipId > 0
            ? $this->one('SELECT * FROM vip_packages WHERE id = :id AND state = 9', [':id' => $vipId])
            : $this->one('SELECT * FROM vip_packages WHERE num = :num AND state = 9', [':num' => $vipNum]);
        $buyer = $this->findUser($uid);
        if (!$vip || !$buyer || (int) $buyer['coins'] < (int) $vip['price']) {
            return $this->fail($rs, 'not_enough_coins');
        }
        $expires = (int) ($vip['days'] ?? 0) <= 0
            ? '9999-12-31 23:59:59'
            : gmdate('Y-m-d H:i:s', time() + ((int) $vip['days'] * 86400));

        $this->transaction(function () use ($uid, $targetUid, $vip, $expires) {
            $this->updateRows('UPDATE users SET coins = coins - :price WHERE id = :uid', [':price' => (int) $vip['price'], ':uid' => $uid]);
            $this->updateRows('UPDATE user_vips SET active = 0, updated_at = :updated_at WHERE uid = :uid AND active = 1', [
                ':updated_at' => $this->now(),
                ':uid' => $targetUid,
            ]);
            $this->execute('INSERT INTO user_vips (uid, vip_id, active, state, starts_at, expires_at, created_at, updated_at) VALUES (:uid, :vip_id, 1, 9, :starts_at, :expires_at, :created_at, :updated_at)', [
                ':uid' => $targetUid,
                ':vip_id' => (int) $vip['id'],
                ':starts_at' => $this->now(),
                ':expires_at' => $expires,
                ':created_at' => $this->now(),
                ':updated_at' => $this->now(),
            ]);
        });
        $this->invalidateUserCache(array_unique([$uid, $targetUid]));
        $buyer = $this->findUser($uid);
        if ($targetUid !== $uid) {
            $senderName = (string) ($buyer['name'] ?? ('User ' . $uid));
            $this->notifyUser(
                $targetUid,
                'store_item_or_vip',
                $uid,
                (int) $vip['id'],
                'vip',
                'VIP received',
                $senderName . ' sent you VIP ' . (string) ($vip['num'] ?? ''),
                $buyer['avatar']['network'] ?? null,
                ['vip_id' => (int) $vip['id'], 'kind' => 'vip']
            );
        }
        return $this->ok($rs, ['coins' => (int) $buyer['coins'], 'vip' => $this->activeVip($targetUid), 'user' => $this->publicUser($buyer)]);
    }

    public function vipChangeActive(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $vipId = (int) ($_POST['id'] ?? $_POST['vip_id'] ?? 0);
        if ($vipId <= 0 && (int) ($_POST['num'] ?? 0) > 0) {
            $row = $this->one('SELECT id FROM vip_packages WHERE num = :num AND state = 9 LIMIT 1', [':num' => (int) $_POST['num']]);
            $vipId = (int) ($row['id'] ?? 0);
        }
        if ($uid <= 0) {
            return $this->fail($rs, 'auth_required', 401);
        }
        if ($vipId <= 0 || !$this->one('SELECT id FROM vip_packages WHERE id = :id AND state = 9 LIMIT 1', [':id' => $vipId])) {
            return $this->fail($rs, 'vip_not_found', 404);
        }
        $active = (int) ($_POST['active'] ?? 1) === 0 ? 0 : 1;
        $result = $this->transaction(function () use ($uid, $vipId, $active) {
            $owned = $this->one('SELECT * FROM user_vips
                WHERE uid = :uid AND vip_id = :vip_id AND state = 9
                ORDER BY (expires_at > UTC_TIMESTAMP()) DESC, active DESC, expires_at DESC, id DESC
                LIMIT 1 FOR UPDATE', [':uid' => $uid, ':vip_id' => $vipId]);
            if (!$owned) {
                return ['ok' => false, 'error' => 'vip_not_owned'];
            }

            if (!$this->vipIsLifetime($owned['expires_at'] ?? null) && $this->vipRemainingSeconds($owned['expires_at'] ?? null) <= 0) {
                $this->updateRows('UPDATE user_vips SET active = 0, updated_at = :updated_at WHERE id = :id', [
                    ':updated_at' => $this->now(),
                    ':id' => (int) $owned['id'],
                ]);
                return ['ok' => false, 'error' => 'vip_expired'];
            }

            $this->updateRows('UPDATE user_vips SET active = 0, updated_at = :updated_at WHERE uid = :uid AND active = 1', [
                ':updated_at' => $this->now(),
                ':uid' => $uid,
            ]);
            if ($active === 1) {
                $this->updateRows('UPDATE user_vips SET active = 1, updated_at = :updated_at WHERE id = :id', [
                    ':updated_at' => $this->now(),
                    ':id' => (int) $owned['id'],
                ]);
            }
            return ['ok' => true];
        });
        if (!is_array($result) || empty($result['ok'])) {
            $error = is_array($result) ? (string) ($result['error'] ?? 'vip_active_failed') : 'vip_active_failed';
            if ($error === 'vip_expired') {
                $this->invalidateUserCache($uid);
            }
            return $this->fail($rs, $error, $error === 'vip_not_owned' ? 403 : 400);
        }
        $this->invalidateUserCache($uid);
        $rows = $this->all('SELECT * FROM vip_packages WHERE state = 9 ORDER BY num ASC');
        $ownership = $this->vipOwnershipByPackage($uid);
        $privileges = $this->vipPrivilegesByPackage(array_map(fn($v) => (int) $v['id'], $rows));
        $list = array_map(
            fn($v) => $this->vipPayload($v, $uid, $ownership[(int) $v['id']] ?? null, $privileges[(int) $v['id']] ?? []),
            $rows
        );
        return $this->ok($rs, [
            'updated' => true,
            'vip' => $this->activeVip($uid),
            'list' => $list,
            'user' => $this->publicUser($this->findUser($uid)),
        ]);
    }

    private function vipPayload(array $row, int $uid, ?array $ownership = null, ?array $privileges = null): array
    {
        $remaining = $ownership ? $this->vipRemainingSeconds($ownership['expires_at'] ?? null) : 0;
        $lifetime = $ownership ? $this->vipIsLifetime($ownership['expires_at'] ?? null) : false;
        $owned = $ownership !== null;
        $expired = $owned && !$lifetime && $remaining <= 0;
        $active = $owned && !$expired && (int) ($ownership['active'] ?? 0) === 1 ? 1 : 0;
        $expireAt = $lifetime ? 2147483647 : ($expired ? 0 : $remaining);
        $privileges ??= $this->vipPrivilegesByPackage([(int) $row['id']])[(int) $row['id']] ?? [];
        return [
            'id' => (int) $row['id'],
            'state' => (int) $row['state'],
            'num' => (int) $row['num'],
            'icon' => $row['icon'],
            'profile_frame' => $row['profile_frame'],
            'bg' => $row['bg'],
            'entry_effect' => $row['entry_effect'],
            'name_entry_effect' => $row['name_entry_effect'],
            'frame' => $row['frame'],
            'bubble' => $row['bubble'],
            'price' => (int) $row['price'],
            'renewal_price' => (int) $row['renewal_price'],
            'days' => (int) $row['days'],
            'color' => $row['color'],
            'expire_at' => (int) $expireAt,
            'active' => $active,
            'owned' => $owned ? 1 : 0,
            'expired' => $expired ? 1 : 0,
            'lifetime' => $lifetime ? 1 : 0,
            'subscription_id' => (int) ($ownership['id'] ?? 0),
            'subscription_state' => !$owned ? 'not_owned' : ($expired ? 'expired' : ($active === 1 ? 'active' : 'inactive')),
            'expires_at' => $ownership['expires_at'] ?? null,
            'starts_at' => $ownership['starts_at'] ?? null,
            'privileges' => $privileges,
        ];
    }

    private function vipOwnershipByPackage(int $uid): array
    {
        if ($uid <= 0) {
            return [];
        }
        $rows = $this->all('SELECT * FROM user_vips
            WHERE uid = :uid AND state = 9
            ORDER BY vip_id ASC, (expires_at > UTC_TIMESTAMP()) DESC, active DESC, expires_at DESC, id DESC', [':uid' => $uid]);
        $owned = [];
        foreach ($rows as $row) {
            $vipId = (int) ($row['vip_id'] ?? 0);
            if ($vipId > 0 && !isset($owned[$vipId])) {
                $owned[$vipId] = $row;
            }
        }
        return $owned;
    }

    private function vipPrivilegesByPackage(array $vipIds): array
    {
        $vipIds = array_values(array_unique(array_filter(array_map('intval', $vipIds), fn($id) => $id > 0)));
        if (!$vipIds) {
            return [];
        }
        $params = [];
        $placeholders = [];
        foreach ($vipIds as $i => $vipId) {
            $key = ':vip_' . $i;
            $placeholders[] = $key;
            $params[$key] = $vipId;
        }
        $rows = $this->all('SELECT * FROM vip_privileges WHERE state = 9 AND vip_id IN (' . implode(',', $placeholders) . ') ORDER BY sort_order ASC, id ASC', $params);
        $grouped = [];
        foreach ($rows as $row) {
            $vipId = (int) ($row['vip_id'] ?? 0);
            $grouped[$vipId][] = [
                'id' => (int) ($row['id'] ?? 0),
                'shop_item' => $row['shop_item'] ?? null,
                'icon' => (string) ($row['icon'] ?? ''),
                'state' => (int) ($row['state'] ?? 9),
                'type' => (int) ($row['type'] ?? 1),
                'name' => (string) ($row['name'] ?? ''),
            ];
        }
        return $grouped;
    }

    private function vipRemainingSeconds(?string $expiresAt): int
    {
        if ($this->vipIsLifetime($expiresAt)) {
            return 2147483647;
        }
        $timestamp = $expiresAt ? strtotime($expiresAt . ' UTC') : false;
        if (!$timestamp) {
            return 0;
        }
        return max(0, $timestamp - time());
    }

    private function vipIsLifetime(?string $expiresAt): bool
    {
        if ($expiresAt === null || $expiresAt === '' || strncmp($expiresAt, '0000-00-00', 10) === 0) {
            return true;
        }
        $year = (int) substr($expiresAt, 0, 4);
        if ($year >= 2099) {
            return true;
        }
        $timestamp = strtotime($expiresAt . ' UTC');
        return $timestamp !== false && $timestamp >= strtotime('2099-01-01 00:00:00 UTC');
    }
}
