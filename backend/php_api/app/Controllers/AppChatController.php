<?php

namespace App\Controllers;

use Core\AppConfig;
use Core\FirebasePush;
use Core\RedisManager;
use Core\AppChatDatabase;

abstract class AppChatController extends AppChatDatabase
{
    protected const NOTIFICATION_TYPES = [
        'live_started',
        'new_follower',
        'post_interaction',
        'store_item_or_vip',
        'private_message',
    ];

    protected function ok(array $rs, array $data = []): array
    {
        $rs['code'] = 200;
        $rs['err'] = null;
        $rs['msg'] = null;
        $rs['data'] = $data;
        return $rs;
    }

    protected function fail(array $rs, array|string $errors, int $code = 400): array
    {
        $rs['code'] = $code;
        $rs['err'] = is_array($errors) ? $errors : [$errors];
        $rs['msg'] = $rs['err'];
        $rs['data'] = null;
        return $rs;
    }

    protected function uid(array $user): int
    {
        return (int) ($user['uid'] ?? 0);
    }

    protected function now(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    protected function image(?string $url): ?array
    {
        if ($url === null || $url === '') {
            return null;
        }
        return ['network' => $url];
    }

    protected function publicUser(?array $row, int $viewerUid = 0, bool $fullData = true): ?array
    {
        if (!$row) {
            return null;
        }
        $uid = (int) ($row['uid'] ?? $row['id'] ?? 0);
        $data = array_key_exists('uid', $row) ? $row : $this->findUser($uid, $fullData);
        if (!$data) {
            return null;
        }
        if (isset($row['guild_rule'])) {
            $data['rule'] = (int) $row['guild_rule'];
        }
        $data['is_online'] = $this->redisExists("online:user:$uid") ? 1 : 0;
        $data['online_rid'] = (int) ($row['online_rid'] ?? $data['online_rid'] ?? 0);
        if ($viewerUid > 0) {
            $data['button'] = $this->relationButton($viewerUid, $uid);
        }
        return $data;
    }

    protected function buildUserData(array $row, bool $fullData = true): array
    {
        $uid = (int) $row['id'];
        $equipment = $this->userEquipment($uid);
        $avatar = $this->image($row['avatar'] ?? '');
        $bg = $this->image($row['bg'] ?? '');
        $avatar['frame'] = $equipment['active_frame']['img']['network'] ?? null; 
        return [
            'uid' => $uid,
            'pos' => (int) ($row['pos'] ?? 3),
            'name' => (string) ($row['name'] ?? ''),
            'type' => (int) ($row['type'] ?? 1),
            'state' => (int) ($row['state'] ?? 9),
            'rule' => (int) ($row['role'] ?? 5),
            'avatar' => $avatar,
            'bg' => $bg,
            'theme' => $this->image($row['theme'] ?: ($equipment['active_chat_bg']['img']['network'] ?? '')),
            'entry' => $this->image($row['entry'] ?: ($equipment['active_entry']['animation']['network'] ?? $equipment['active_entry']['img']['network'] ?? '')),
            'profile_frame' => $this->image($row['profile_frame'] ?: ($equipment['active_profile_frame']['animation']['network'] ?? $equipment['active_profile_frame']['img']['network'] ?? '')),
            'comment' => (string) ($row['comment'] ?? ''),
            'country' => (string) ($row['country'] ?? ''),
            'birthday' => $row['birthday'] ?? null,
            'coins' => (int) ($row['coins'] ?? 0),
            'diamond' => (int) ($row['diamond'] ?? 0),
            'dollar_earnings' => (float) ($row['dollar_earnings'] ?? 0),
            'total_points' => (int) ($row['total_points'] ?? 0),
            'gifter_points_total' => (int) ($row['gifter_points_total'] ?? 0),
            'anchor_points_total' => (int) ($row['anchor_points_total'] ?? 0),
            'recharge_points_total' => (int) ($row['recharge_points_total'] ?? 0),
            'username' => $row['username'] ?? null,
            'email' => $row['email'] ?? null,
            'deviceId' => $row['device_id'] ?? null,
            'fmcToken' => $row['fcm_token'] ?? null,
            'banned' => ((int) ($row['state'] ?? 9)) === 0 ? 1 : 0,
            'created_at' => $row['created_at'] ?? null,
            'followers_count' => (int) ($row['followers_count'] ?? 0),
            'following_count' => (int) ($row['following_count'] ?? 0),
            'posts_count' => (int) ($row['posts_count'] ?? 0),
            'gift_sent_count' => (int) ($row['gift_sent_count'] ?? 0),
            'gift_received_count' => (int) ($row['gift_received_count'] ?? 0),
            'visiters_count' => (int) ($row['visiters_count'] ?? 0),
            'view_count' => (int) ($row['view_count'] ?? 0),
            'is_online' => $this->redisExists("online:user:$uid") ? 1 : 0,
            'online_rid' => (int) ($row['online_rid'] ?? 0),
            'vip' => $this->activeVip($uid),
            'levels' => $this->levelsForUser($uid),
            'medals' => $this->userMedals($uid),
            'features' => [],
            'button' => 'follow',
            'chatBubble' => $equipment['active_bubble']['animation']['network'] ?? $equipment['active_bubble']['img']['network'] ?? null,
            'entry_list' => $equipment['entry_list'],
            'frame_list' => $equipment['frame_list'],
            'equipmentBG' => $equipment['bg'],
            'gifts_list' => !$fullData ? null : $this->userGiftSummary($uid),
            'special_id' => $equipment['special_id'],
            'cp_love' => null,
            'cp_list' => [],
            'cp_love_date' => null,
            'guild' => !$fullData ? null : $this->userAgency($uid),
            'recharge_agency_id' => (int) ($row['recharge_agency_id'] ?? 0),
            'guildRequest' => !$fullData ? null : $this->userAgencyRequest($uid),
            'room' => $this->userRoomSummary($uid),
        ];
    }

    protected function invalidateUserCache(int|array $uids): void
    {
        foreach ((array) $uids as $uid) {
            $uid = (int) $uid;
            if ($uid > 0) {
                $this->redisDelete("user:$uid:full_data");
            }
        }
    }

    protected function refreshUserCache(int $uid): ?array
    {
        $row = $this->findUserRow($uid);
        if (!$row) {
            $this->invalidateUserCache($uid);
            return null;
        }
        $data = $this->buildUserData($row);
        $this->redisSet("user:$uid:full_data", $data, $this->userCacheTtl($data));
        return $data;
    }

    private function userCacheTtl(array $data): int
    {
        $ttl = 3600;
        $vipExpire = (int) ($data['vip']['expire_at'] ?? 0);
        if ($vipExpire > 0) {
            $ttl = max(1, min($ttl, $vipExpire - time()));
        }
        return $ttl;
    }

    protected function relationButton(int $viewerUid, int $targetUid): string
    {
        if ($viewerUid <= 0 || $targetUid <= 0 || $viewerUid === $targetUid) {
            return 'follow';
        }
        $iFollow = $this->one('SELECT 1 FROM user_relations WHERE uid = :uid AND target_uid = :target AND type = "follow" LIMIT 1', [':uid' => $viewerUid, ':target' => $targetUid]);
        $followsMe = $this->one('SELECT 1 FROM user_relations WHERE uid = :target AND target_uid = :uid AND type = "follow" LIMIT 1', [':uid' => $viewerUid, ':target' => $targetUid]);
        if ($iFollow && $followsMe) {
            return 'friends';
        }
        if ($iFollow) {
            return 'following';
        }
        if ($followsMe) {
            return 'followBack';
        }
        return 'follow';
    }

    protected function storeItemResource(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'img' => $this->image($row['img'] ?? '') ?? [],
            'animation' => $this->image($row['animation'] ?? '') ?? [],
            'name' => $row['name'] ?? '',
            'type' => (int) ($row['type'] ?? 0),
            'type_state' => (int) ($row['type_state'] ?? 0),
            'state' => (int) ($row['state'] ?? 9),
            'days' => (int) ($row['days'] ?? 0),
            'price' => ['lng' => (int) ($row['price'] ?? 0), 'type' => (int) ($row['price_type'] ?? 0)],
            'active' => (int) ($row['active'] ?? 0),
            'expire_at' => (int) ($row['expire_at'] ?? 0),
        ];
    }

    protected function agencyResource(?array $agency, bool $withOwner = false): ?array
    {
        if (!$agency) {
            return null;
        }
        $data = [
            'id' => (int) $agency['id'],
            'uid' => (int) $agency['uid'],
            'name' => $agency['name'] ?? '',
            'icon' => $this->image($agency['icon'] ?? ''),
            'notice' => $agency['notice'] ?? null,
            'description' => $agency['description'] ?? null,
            'percentage' => (float) ($agency['percentage'] ?? 0),
            'state' => (int) ($agency['state'] ?? 9),
            'updated_at' => $agency['updated_at'] ?? null,
            'create_at' => $agency['created_at'] ?? null,
            'badge' => $this->image($agency['badge'] ?? ''),
            'rule' => (int) ($agency['member_role'] ?? $agency['rule'] ?? 9),
        ];
        if ($withOwner) {
            $data['user'] = $this->publicUser($this->findUser((int) $agency['uid']));
        }
        return $data;
    }

    private function userEquipment(int $uid): array
    {
        $rows = $this->all('SELECT si.*, ui.active, UNIX_TIMESTAMP(ui.expires_at) AS expire_at
            FROM user_inventory ui
            INNER JOIN store_items si ON si.id = ui.item_id
            WHERE ui.uid = :uid AND ui.item_type = "store" AND ui.state = 9
            AND (ui.expires_at IS NULL OR ui.expires_at > UTC_TIMESTAMP())
            ORDER BY ui.active DESC, ui.id DESC', [':uid' => $uid]);
        $entryList = [];
        $frameList = [];
        $bg = [];
        $active = [
            'active_entry' => null,
            'active_frame' => null,
            'active_profile_frame' => null,
            'active_bubble' => null,
            'active_chat_bg' => null,
            'special_id' => null,
        ];
        foreach ($rows as $row) {
            $item = $this->storeItemResource($row);
            $type = (int) $row['type'];
            if ($type === 2) {
                $entryList[] = $item;
                if ((int) ($row['active'] ?? 0) === 1) $active['active_entry'] = $item;
            } elseif (in_array($type, [0, 8], true)) {
                $frameList[] = $item;
                if ((int) ($row['active'] ?? 0) === 1) {
                    $active[$type === 8 ? 'active_profile_frame' : 'active_frame'] = $item;
                }
            } elseif ($type === 1 && (int) ($row['active'] ?? 0) === 1) {
                $active['active_bubble'] = $item;
            } elseif ($type === 7) {
                if ((int) ($row['active'] ?? 0) === 1) $active['active_chat_bg'] = $item;
                $bg[] = $item['img'];
            } elseif ($type === 9 && (int) ($row['active'] ?? 0) === 1) {
                $active['special_id'] = ['val' => (int) $row['id'], 'img' => (string) ($row['img'] ?? '')];
            }
        }
        return $active + ['entry_list' => $entryList, 'frame_list' => $frameList, 'bg' => $bg];
    }

    private function userGiftSummary(int $uid): array
    {
        return $this->all('SELECT gt.gift_id, SUM(gt.count) AS counts, COALESCE(g.icon, "") AS img
            FROM gift_transactions gt
            LEFT JOIN gifts g ON g.id = gt.gift_id
            WHERE gt.to_uid = :uid
            GROUP BY gt.gift_id, g.icon
            ORDER BY counts DESC
            LIMIT 20', [':uid' => $uid]);
    }

    private function userAgency(int $uid): ?array
    {
        $agency = $this->one('SELECT a.*, am.role AS member_role
            FROM agency_members am
            INNER JOIN agencies a ON a.id = am.agency_id
            WHERE am.uid = :uid AND am.state = 9 AND a.state != 0
            ORDER BY am.id DESC LIMIT 1', [':uid' => $uid]);
        return $this->agencyResource($agency);
    }

    private function userAgencyRequest(int $uid): ?array
    {
        $request = $this->one('SELECT ar.*, a.id AS guild_id
            FROM agency_requests ar
            INNER JOIN agencies a ON a.id = ar.agency_id
            WHERE ar.uid = :uid AND ar.state = 1
            ORDER BY ar.id DESC LIMIT 1', [':uid' => $uid]);
        if (!$request) {
            return null;
        }
        $agency = $this->one('SELECT * FROM agencies WHERE id = :id LIMIT 1', [':id' => (int) $request['agency_id']]);
        return [
            'id' => (int) $request['id'],
            'state' => (int) $request['state'],
            'created_at' => $request['created_at'],
            'updated_at' => $request['updated_at'],
            'guild' => $this->agencyResource($agency),
        ];
    }

    private function userRoomSummary(int $uid): ?array
    {
        $room = $this->one('SELECT * FROM rooms WHERE uid = :uid AND state != 0 ORDER BY id DESC LIMIT 1', [':uid' => $uid]);
        if (!$room) {
            return null;
        }
        return [
            'id' => (int) $room['id'],
            'uid' => (int) $room['uid'],
            'title' => $room['title'] ?? '',
            'type' => (int) ($room['type'] ?? 0),
            'state' => (int) ($room['state'] ?? 9),
            'bg' => $this->image($room['bg'] ?? ''),
            'icon' => $this->image($room['icon'] ?? ''),
            'created_at' => $room['created_at'] ?? null,
            'usersCount' => $this->redisSCard('room:' . (int) $room['id'] . ':online_users'),
            'coin_number' => (int) ($room['coin_number'] ?? 0),
            'total_points' => (int) ($room['total_points'] ?? 0),
            'carizma' => (int) ($room['carizma'] ?? 0),
            'isPassword' => ($room['password'] ?? '') !== '' ? 1 : 0,
            'my_rule' => 9,
            'seats' => [],
            'red_box' => [],
        ];
    }

    protected function findUser(int $uid, bool $fullData = true): ?array
    {
        if ($uid <= 0) {
            return null;
        }
        $cached = $this->redisGet("user:$uid:full_data");
        if (is_array($cached)) {
            // Game settlement and concurrent app spending make cached balances unsuitable.
            $wallet = $this->one('SELECT coins FROM users WHERE id = :uid', [':uid' => $uid]);
            if (!$wallet) return null;
            $cached['coins'] = (int) $wallet['coins'];
            return $cached;
        }
        $row = $this->findUserRow($uid);
        if (!$row) {
            return null;
        }
        $data = $this->buildUserData($row, $fullData);
        $this->redisSet("user:$uid:full_data", $data, $this->userCacheTtl($data));
        return $data;
    }

    protected function findUserRow(int $uid): ?array
    {
        return $this->one('SELECT * FROM users WHERE id = :id LIMIT 1', [':id' => $uid]);
    }

    protected function activeVip(int $uid): ?array
    {
        $vip = $this->one("SELECT v.*, uv.expires_at
            FROM user_vips uv
            INNER JOIN vip_packages v ON v.id = uv.vip_id
            WHERE uv.uid = :uid AND uv.state = 9 AND uv.active = 1 AND uv.expires_at > UTC_TIMESTAMP()
            ORDER BY uv.expires_at DESC LIMIT 1", [':uid' => $uid]);
        if (!$vip) {
            return null;
        }
        $privileges = $this->all('SELECT * FROM vip_privileges WHERE vip_id = :vip_id AND state = 9 ORDER BY sort_order ASC', [':vip_id' => (int) $vip['id']]);
        return [
            'id' => (int) $vip['id'],
            'state' => (int) $vip['state'],
            'num' => (int) $vip['num'],
            'icon' => (string) $vip['icon'],
            'profile_frame' => (string) $vip['profile_frame'],
            'bg' => (string) $vip['bg'],
            'entry_effect' => (string) $vip['entry_effect'],
            'name_entry_effect' => (string) $vip['name_entry_effect'],
            'frame' => (string) $vip['frame'],
            'bubble' => (string) $vip['bubble'],
            'price' => (int) $vip['price'],
            'renewal_price' => (int) $vip['renewal_price'],
            'days' => (int) $vip['days'],
            'expire_at' => strtotime((string) $vip['expires_at']),
            'active' => 1,
            'color' => (string) $vip['color'],
            'privileges' => array_map(fn($p) => [
                'id' => (int) $p['id'],
                'shop_item' => $p['shop_item'],
                'icon' => $p['icon'],
                'state' => (int) $p['state'],
                'type' => (int) $p['type'],
                'name' => $p['name'],
            ], $privileges),
        ];
    }

    protected function levelsForUser(int $uid): array
    {
        $user = $this->one('SELECT gifter_points_total, anchor_points_total, recharge_points_total, total_points FROM users WHERE id = :uid LIMIT 1', [':uid' => $uid]) ?? [];
        $totals = [
            'consumption' => (int) ($user['total_points'] ?? 0),
            'gifter' => (int) ($user['gifter_points_total'] ?? 0),
            'charge' => (int) ($user['recharge_points_total'] ?? 0),
            'anchor' => (int) ($user['anchor_points_total'] ?? 0),
        ];
        $defaults = [
            'consumption' => ['lvl' => 0, 'nextLevelUp' => 0, 'progress' => 0, 'total' => 0, 'icon' => ''],
            'gifter' => ['lvl' => 0, 'nextLevelUp' => 0, 'progress' => 0, 'total' => 0, 'icon' => ''],
            'charge' => ['lvl' => 0, 'nextLevelUp' => 0, 'progress' => 0, 'total' => 0, 'icon' => ''],
            'anchor' => ['lvl' => 0, 'nextLevelUp' => 0, 'progress' => 0, 'total' => 0, 'icon' => ''],
        ];
        foreach ($totals as $type => $total) {
            $defaults[$type] = $this->levelPayloadForTotal($type, $total);
            $this->upsertUserLevel($uid, $type, $defaults[$type]);
        }
        return $defaults;
    }

    protected function addUserLevelPoints(int $uid, string $type, int $points): void
    {
        if ($uid <= 0 || $points <= 0) {
            return;
        }
        $column = match ($type) {
            'gifter' => 'gifter_points_total',
            'anchor' => 'anchor_points_total',
            'charge', 'recharge' => 'recharge_points_total',
            default => 'total_points',
        };
        $this->updateRows("UPDATE users SET `$column` = `$column` + :points WHERE id = :uid", [
            ':points' => $points,
            ':uid' => $uid,
        ]);
        $total = (int) ($this->one("SELECT `$column` AS total FROM users WHERE id = :uid LIMIT 1", [':uid' => $uid])['total'] ?? 0);
        $cacheType = $type === 'recharge' ? 'charge' : $type;
        $this->upsertUserLevel($uid, $cacheType, $this->levelPayloadForTotal($cacheType, $total));
    }

    protected function levelPayloadForTotal(string $type, int $total): array
    {
        $current = $this->one('SELECT * FROM levels WHERE type = :type AND points <= :points ORDER BY points DESC, lvl DESC LIMIT 1', [
            ':type' => $type,
            ':points' => $total,
        ]);
        $first = null;
        if (!$current) {
            $first = $this->one('SELECT * FROM levels WHERE type = :type ORDER BY points ASC, lvl ASC LIMIT 1', [':type' => $type]);
        }
        $level = $current ?: $first;
        $lvl = $current ? (int) $current['lvl'] : 0;
        $base = $current ? (int) $current['points'] : 0;
        $next = $this->one('SELECT * FROM levels WHERE type = :type AND points > :points ORDER BY points ASC, lvl ASC LIMIT 1', [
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
            'level' => $lvl,
            'nextLevelUp' => $nextDistance,
            'nextPoints' => $nextDistance,
            'progress' => max(0, $total - $base),
            'points' => max(0, $total - $base),
            'total' => $total,
            'icon' => (string) ($level['icon'] ?? ''),
            'phaseId' => (int) ($level['id'] ?? 0),
        ];
    }

    protected function upsertUserLevel(int $uid, string $type, array $payload): void
    {
        $existing = $this->one('SELECT id FROM user_levels WHERE uid = :uid AND type = :type LIMIT 1', [':uid' => $uid, ':type' => $type]);
        $params = [
            ':uid' => $uid,
            ':type' => $type,
            ':lvl' => (int) ($payload['lvl'] ?? $payload['level'] ?? 0),
            ':points' => (int) ($payload['progress'] ?? $payload['points'] ?? 0),
            ':next_points' => (int) ($payload['nextLevelUp'] ?? $payload['nextPoints'] ?? 0),
            ':icon' => (string) ($payload['icon'] ?? ''),
            ':updated_at' => $this->now(),
        ];
        if ($existing) {
            $params[':id'] = (int) $existing['id'];
            $this->updateRows('UPDATE user_levels SET lvl = :lvl, points = :points, next_points = :next_points, icon = :icon, updated_at = :updated_at WHERE id = :id', $params);
            return;
        }
        $params[':created_at'] = $this->now();
        $this->execute('INSERT INTO user_levels (uid, type, lvl, points, next_points, icon, created_at, updated_at) VALUES (:uid, :type, :lvl, :points, :next_points, :icon, :created_at, :updated_at)', $params);
    }

    protected function userMedals(int $uid): array
    {
        return $this->all("SELECT m.*, um.progress, um.expires_at,
            IF(um.id IS NULL, 0, 9) AS is_achieved, IF(um.is_used = 1, 9, 0) AS is_used
            FROM medals m
            LEFT JOIN user_medals um ON um.medal_id = m.id AND um.uid = :uid
            WHERE m.state = 9
            ORDER BY m.sort_order ASC", [':uid' => $uid]);
    }

    protected function redisSet(string $key, mixed $value, ?int $ttl = null): void
    {
        try {
            (new RedisManager())->set($key, $value, $ttl);
        } catch (\Throwable $e) {
        }
    }

    protected function redisGet(string $key): mixed
    {
        try {
            return (new RedisManager())->get($key);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function redisDelete(string $key): void
    {
        try {
            (new RedisManager())->delete($key);
        } catch (\Throwable $e) {
        }
    }

    protected function redisExists(string $key): bool
    {
        try {
            return (new RedisManager())->exists($key);
        } catch (\Throwable) {
            return false;
        }
    }

    protected function redisSAdd(string $key, string|int $value): void
    {
        try {
            (new RedisManager())->sAdd($key, (string) $value);
        } catch (\Throwable $e) {
        }
    }

    protected function redisSDel(string $key, string|int $value): void
    {
        try {
            (new RedisManager())->sDel($key, (string) $value);
        } catch (\Throwable $e) {
        }
    }

    protected function redisSCard(string $key): int
    {
        try {
            return (int) (new RedisManager())->sCard($key);
        } catch (\Throwable) {
            return 0;
        }
    }

    protected function redisSMembers(string $key, int $start = 0, int $limit = 500): array
    {
        try {
            return (new RedisManager())->sMembers($key, $start, $limit);
        } catch (\Throwable) {
            return [];
        }
    }

    protected function redisRoomJoin(int $rid, int $uid): int
    {
        if ($rid <= 0 || $uid <= 0) {
            return 0;
        }
        $this->redisSAdd("room:$rid:online_users", $uid);
        $this->redisSAdd('app:online_users', $uid);
        $count = $this->redisSCard("room:$rid:online_users");
        $this->redisSet("room:$rid:online_count", (string) $count, 7200);
        $this->redisSet('app:online_count', (string) $this->redisSCard('app:online_users'), 7200);
        $this->redisSet("online:user:$uid", (string) $rid, 7200);
        return $count;
    }

    protected function redisRoomLeave(int $rid, int $uid): int
    {
        if ($rid <= 0 || $uid <= 0) {
            return 0;
        }
        $this->redisSDel("room:$rid:online_users", $uid);
        $count = $this->redisSCard("room:$rid:online_users");
        $this->redisSet("room:$rid:online_count", (string) $count, 7200);
        $this->redisDelete("room:$rid:user:$uid");
        $this->redisDelete("online:user:$uid");
        return $count;
    }

    protected function publishSocket(string $channel, string $event, ?array $message = null, ?int $id = null, ?int $rid = null): void
    {
        try {
            (new RedisManager())->publish($channel, $event, $message, $id, $rid);
        } catch (\Throwable $e) {
        }
    }

    protected function business(string $key, mixed $default = null): mixed
    {
        $setting = $this->one('SELECT setting_value FROM app_settings WHERE setting_key = :key LIMIT 1', [':key' => $key]);
        if ($setting && $setting['setting_value'] !== null && $setting['setting_value'] !== '') {
            return is_numeric($setting['setting_value']) ? (float) $setting['setting_value'] : $setting['setting_value'];
        }
        return AppConfig::business($key, $default);
    }

    protected function appSetting(string $key, mixed $default = null): mixed
    {
        $setting = $this->one('SELECT setting_value FROM app_settings WHERE setting_key = :key LIMIT 1', [':key' => $key]);
        if ($setting && $setting['setting_value'] !== null && $setting['setting_value'] !== '') {
            return $setting['setting_value'];
        }
        return $this->config[strtoupper($key)] ?? $default;
    }

    protected function notificationTypes(): array
    {
        return self::NOTIFICATION_TYPES;
    }

    protected function notifyUser(
        int $receiverUid,
        string $type,
        ?int $senderUid,
        ?int $targetId,
        ?string $targetType,
        string $title,
        string $body,
        ?string $image = null,
        array $data = []
    ): ?array {
        if ($receiverUid <= 0 || !in_array($type, self::NOTIFICATION_TYPES, true)) {
            return null;
        }
        $row = $this->createDbNotification($receiverUid, $type, $senderUid, $targetId, $targetType, $title, $body, $image, $data);
        if ($row && $this->notificationPushEnabled($receiverUid, $type)) {
            $pushData = array_merge($data, [
                'notification_id' => (string) $row['id'],
                'type' => $type,
                'target_id' => $targetId !== null ? (string) $targetId : '',
                'target_type' => (string) ($targetType ?? ''),
            ]);
            $this->sendFirebasePushToUser($receiverUid, $title, $body, $pushData);
        }
        return $row ? $this->notificationPayload($row) : null;
    }

    protected function notifyUsers(
        array $receiverUids,
        string $type,
        ?int $senderUid,
        ?int $targetId,
        ?string $targetType,
        string $title,
        string $body,
        ?string $image = null,
        array $data = []
    ): void {
        foreach (array_values(array_unique(array_map('intval', $receiverUids))) as $receiverUid) {
            $this->notifyUser($receiverUid, $type, $senderUid, $targetId, $targetType, $title, $body, $image, $data);
        }
    }

    protected function createDbNotification(
        int $receiverUid,
        string $type,
        ?int $senderUid,
        ?int $targetId,
        ?string $targetType,
        string $title,
        string $body,
        ?string $image,
        array $data
    ): ?array {
        $id = $this->execute('INSERT INTO notifications
            (`type`, uid, sender_uid, receiver_uid, target_id, target_type, title, body, image, data, state, created_at, updated_at)
            VALUES (:type, :uid, :sender_uid, :receiver_uid, :target_id, :target_type, :title, :body, :image, :data, 9, :created_at, :updated_at)', [
            ':type' => $type,
            ':uid' => $receiverUid,
            ':sender_uid' => $senderUid,
            ':receiver_uid' => $receiverUid,
            ':target_id' => $targetId,
            ':target_type' => $targetType,
            ':title' => $title,
            ':body' => $body,
            ':image' => $image,
            ':data' => json_encode($data),
            ':created_at' => $this->now(),
            ':updated_at' => $this->now(),
        ]);
        return $id > 0 ? $this->one('SELECT * FROM notifications WHERE id = :id LIMIT 1', [':id' => $id]) : null;
    }

    protected function notificationPushEnabled(int $uid, string $type): bool
    {
        $row = $this->one('SELECT push_enabled FROM user_notification_settings WHERE uid = :uid AND type = :type LIMIT 1', [
            ':uid' => $uid,
            ':type' => $type,
        ]);
        return !$row || (int) $row['push_enabled'] === 1;
    }

    protected function sendFirebasePushToUser(int $uid, string $title, string $body, array $data = []): bool
    {
        $token = trim((string) ($this->one('SELECT fcm_token FROM users WHERE id = :uid LIMIT 1', [':uid' => $uid])['fcm_token'] ?? ''));
        if ($token === '') {
            return false;
        }
        $projectId = (string) $this->appSetting('firebase_project_id', $this->config['FIREBASE_PROJECT_ID'] ?? '');
        $jsonPath = (string) $this->appSetting('firebase_service_account_json', $this->config['FIREBASE_SERVICE_ACCOUNT_JSON'] ?? '');
        return FirebasePush::sendToToken($token, $title, $body, $data, $projectId, $jsonPath);
    }

    protected function notificationPayload(?array $row): array
    {
        if (!$row) {
            return [];
        }
        $data = [];
        if (!empty($row['data'])) {
            $decoded = json_decode((string) $row['data'], true);
            $data = is_array($decoded) ? $decoded : [];
        }
        $senderUid = (int) ($row['sender_uid'] ?? 0);
        $receiverUid = (int) ($row['receiver_uid'] ?? $row['uid'] ?? 0);
        $type = (string) ($row['type'] ?? 'system');
        return [
            'id' => (int) $row['id'],
            'uid' => $receiverUid,
            'sender_uid' => $senderUid,
            'sender_id' => $senderUid,
            'receiver_uid' => $receiverUid,
            'receiver_id' => $receiverUid,
            'type' => $type,
            'type_str' => $type,
            'target_id' => isset($row['target_id']) ? (int) $row['target_id'] : 0,
            'target_type' => $row['target_type'] ?? null,
            'title' => (string) ($row['title'] ?? ''),
            'body' => (string) ($row['body'] ?? ''),
            'string' => (string) ($row['body'] ?? ''),
            'image' => $row['image'] ?? null,
            'data' => $data,
            'txt' => $data,
            'state' => (int) ($row['state'] ?? 9),
            'read' => !empty($row['read_at']) ? 1 : 0,
            'read_at' => $row['read_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
            'user' => $senderUid > 0 ? $this->publicUser($this->findUser($senderUid), $receiverUid, false) : null,
        ];
    }
}
