<?php

namespace App\Controllers;

class RoomAppController extends AppChatController
{
    public function index(bool $isPost, array $rs, array $user): array
    {
        $viewerUid = $this->uid($user);
        $page = max(1, (int) ($_POST['p'] ?? $_POST['page'] ?? 1));
        $limit = max(1, min(100, (int) ($_POST['limit'] ?? 50)));
        $offset = ($page - 1) * $limit;
        $search = trim((string) ($_POST['search'] ?? ''));
        $params = [];
        $where = 'r.state != 0';
        if ($search !== '') {
            $where .= ' AND (r.id LIKE :q OR r.title LIKE :q OR u.name LIKE :q OR u.username LIKE :q)';
            $params[':q'] = "%$search%";
        }
        $join = 'INNER JOIN users u ON u.id = r.uid';
        if ((int) ($_POST['followOnly'] ?? 0) === 1 && $viewerUid > 0) {
            $join .= ' INNER JOIN user_relations ur ON ur.target_uid = r.uid AND ur.uid = :viewer_uid AND ur.type = "follow"';
            $params[':viewer_uid'] = $viewerUid;
        }
        $rows = $this->all("SELECT r.*, u.name AS owner_name, u.avatar AS owner_avatar, u.country AS owner_country
            FROM rooms r $join
            WHERE $where ORDER BY r.total_points DESC, r.updated_at DESC LIMIT $limit OFFSET $offset", $params);
        $rooms = array_map(fn($r) => $this->roomPayload($r, $viewerUid), $rows);
        return $this->ok($rs, ['rooms' => $rooms, 'list' => $rooms]);
    }

    public function createRoom(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        if ($uid <= 0) {
            return $this->fail($rs, 'invalid_token', 401);
        }
        $title = trim((string) ($_POST['title'] ?? ''));
        if ($title === '') {
            $title = 'Room ' . $uid;
        }
        $seatCount = (int) ($_POST['micLngs'] ?? $this->business('default_room_seats', 9));
        $room = $this->one('SELECT * FROM rooms WHERE uid = :uid', [':uid' => $uid]);
        $roomId = (int) ($room['id'] ?? 0);
        if(!$room){
            $roomId = $this->execute("INSERT INTO rooms (uid, title, type, state, icon, bg, seat_count, created_at, updated_at)
                VALUES (:uid, :title, :type, 9, :icon, :bg, :seat_count, :created_at, :updated_at)", [
                ':uid' => $uid,
                ':title' => $title,
                ':type' => (int) ($_POST['type'] ?? 0),
                ':icon' => (string) ($_POST['icon'] ?? ''),
                ':bg' => (string) ($_POST['bg'] ?? ''),
                ':seat_count' => $seatCount,
                ':created_at' => $this->now(),
                ':updated_at' => $this->now(),
            ]);
            $room = $this->one('SELECT * FROM rooms WHERE id = :id', [':id' => $roomId]);
        }
        $this->ensureSeats($roomId, $seatCount);
        $this->invalidateUserCache($uid);
        return $this->ok($rs, ['room' => $this->roomPayload($room, $uid)]);
    }

    public function updateRoom(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $rid = (int) ($_POST['rid'] ?? $_POST['id'] ?? 0);
        $room = $this->one('SELECT * FROM rooms WHERE id = :id', [':id' => $rid]);
        if (!$room || !$this->canManageRoom($rid, $uid)) {
            return $this->fail($rs, 'permission_denied', 403);
        }
        $allowed = ['title', 'type', 'bg', 'icon', 'password', 'allow_messages', 'allow_mic', 'carizma'];
        $sets = [];
        $params = [':id' => $rid, ':updated_at' => $this->now()];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $_POST)) {
                $sets[] = "$field = :$field";
                $params[":$field"] = $field === 'password' && (string) $_POST[$field] === 'delete' ? '' : $_POST[$field];
            }
        }
        if ($sets) {
            $this->updateRows('UPDATE rooms SET ' . implode(', ', $sets) . ', updated_at = :updated_at WHERE id = :id', $params);
            $this->invalidateUserCache((int) $room['uid']);
        }
        $room = $this->one('SELECT * FROM rooms WHERE id = :id', [':id' => $rid]);
        $payload = $this->roomPayload($room, $uid);
        $this->publishSocket('room', 'roomData', $payload, $rid);
        return $this->ok($rs, ['room' => $payload]);
    }

    public function backgroundList(bool $isPost, array $rs, array $user): array
    {
        $page = max(1, (int) ($_POST['p'] ?? $_POST['page'] ?? 1));
        $limit = max(1, min(100, (int) ($_POST['limit'] ?? 30)));
        $offset = ($page - 1) * $limit;
        $rows = $this->all("SELECT id, name, url AS network FROM media_assets WHERE type = 'room_bg' AND state = 9 ORDER BY sort_order ASC LIMIT $limit OFFSET $offset");
        return $this->ok($rs, ['list' => $rows]);
    }

    public function changeRoomSeatsLng(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $rid = (int) ($_POST['rid'] ?? $_POST['id'] ?? 0);
        $count = max(1, min(20, (int) ($_POST['micLngs'] ?? $_POST['lng'] ?? $_POST['count'] ?? 9)));
        if (!$this->canManageRoom($rid, $uid)) {
            return $this->fail($rs, 'permission_denied', 403);
        }
        $this->updateRows('UPDATE rooms SET seat_count = :count WHERE id = :id', [':count' => $count, ':id' => $rid]);
        $this->ensureSeats($rid, $count);
        $this->deleteExtraSeats($rid, $count);
        $seats = $this->seatPayloads($rid);
        $this->publishSocket('room', 'roomSeats', $seats, $rid);
        return $this->ok($rs, ['seats' => $seats]);
    }

    protected function roomPayload(?array $room, int $viewerUid = 0): array
    {
        if (!$room) {
            return [];
        }
        $owner = $this->findUser((int) $room['uid']);
        return [
            'id' => (int) $room['id'],
            'uid' => (int) $room['uid'],
            'title' => (string) $room['title'],
            'type' => (int) $room['type'],
            'state' => (int) $room['state'],
            'bg' => $this->image($room['bg'] ?? ''),
            'icon' => $this->image($room['icon'] ?? ''),
            'created_at' => $room['created_at'],
            'owner' => $this->publicUser($owner, $viewerUid),
            'start' => (int) $room['is_live'],
            'ts' => time(),
            'usersCount' => $this->roomUserCount((int) $room['id']),
            'coin_number' => (int) $room['coin_number'],
            'total_points' => (int) $room['total_points'],
            'isPassword' => ($room['password'] ?? '') !== '' ? 1 : 0,
            'carizma' => (int) $room['carizma'],
            'seats' => $this->seatPayloads((int) $room['id'], $viewerUid),
            'my_rule' => $this->roomRole((int) $room['id'], $viewerUid),
            'red_box' => $this->activeRedBoxes((int) $room['id'], $viewerUid),
            'rocket_level' => $this->rocketLevelForRoom((int) $room['id']),
        ];
    }

    protected function activeRedBoxes(int $rid, int $viewerUid = 0): array
    {
        $rows = $this->all(
            'SELECT rb.*, u.name AS sender_name, u.username AS sender_username, u.avatar AS sender_avatar,
                u.pos AS sender_pos, u.role AS sender_role, u.type AS sender_type, u.state AS sender_state,
                c.reward AS my_reward,
                GREATEST(0, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), COALESCE(rb.expired_at, DATE_ADD(rb.created_at, INTERVAL COALESCE(rb.seconds, 60) SECOND)))) AS remaining_seconds
            FROM room_red_boxes rb
            LEFT JOIN users u ON u.id = rb.uid
            LEFT JOIN room_red_box_claims c ON c.box_id = rb.id AND c.uid = :viewer_uid
            WHERE rb.rid = :rid
            AND rb.state = 9
            AND COALESCE(rb.coins_remaining, 0) > 0
            AND COALESCE(rb.people_claimed_count, 0) < GREATEST(1, COALESCE(rb.people, 1))
            AND DATE_ADD(
                    COALESCE(rb.expired_at, DATE_ADD(rb.created_at, INTERVAL COALESCE(rb.seconds, 60) SECOND)),
                    INTERVAL 10 MINUTE
                ) > UTC_TIMESTAMP()
            ORDER BY rb.id ASC',
            [':rid' => $rid, ':viewer_uid' => $viewerUid]
        );
        return array_map(fn($row) => $this->redBoxPayload($row, $viewerUid), $rows);
    }

    protected function redBoxPayload(?array $row, int $viewerUid = 0): array
    {
        if (!$row) {
            return [];
        }
        $createdAt = (string) ($row['created_at'] ?? $this->now());
        $expiresAt = $row['expired_at'] ?? gmdate('Y-m-d H:i:s', strtotime($createdAt) + (int) ($row['seconds'] ?? 60));
        $remaining = array_key_exists('remaining_seconds', $row)
            ? (int) $row['remaining_seconds']
            : max(0, strtotime((string) $expiresAt) - time());
        $sender = $this->findUser((int) ($row['uid'] ?? 0));
        $claimReward = (int) ($row['my_reward'] ?? 0);
        $payload = [
            'id' => (int) ($row['id'] ?? 0),
            'type' => (int) ($row['type'] ?? 1),
            'rid' => (int) ($row['rid'] ?? 0),
            'liveuid' => (int) ($row['rid'] ?? 0),
            'uid' => (int) ($row['uid'] ?? 0),
            'coins' => (int) ($row['coins'] ?? $row['coins_remaining'] ?? 0),
            'coins_remaining' => (int) ($row['coins_remaining'] ?? 0),
            'people' => max(1, (int) ($row['people'] ?? 1)),
            'people_claimed_count' => (int) ($row['people_claimed_count'] ?? 0),
            'usersCount' => (int) ($row['people_claimed_count'] ?? 0),
            'is_claimed' => $claimReward > 0 ? 1 : 0,
            'seconds' => (int) ($row['seconds'] ?? 60),
            'remaining_seconds' => $remaining,
            'expired_at' => $expiresAt,
            'created_at' => $createdAt,
            'user' => $this->publicUser($sender, $viewerUid),
        ];
        if ($claimReward > 0) {
            $payload['reward'] = $claimReward;
        }
        return $payload;
    }

    protected function rocketLevelForRoom(int $rid): ?array
    {
        $levels = $this->rocketLevelsWithRewards();
        if (!$levels) {
            return null;
        }
        $score = $this->dailyRocketScore($rid);
        $current = null;
        $next = $levels[0] ?? null;
        foreach ($levels as $level) {
            if ($score >= (int) $level['target']) {
                $current = $level;
                $next = null;
                continue;
            }
            $next = $level;
            break;
        }
        $base = (int) ($current['target'] ?? 0);
        $target = (int) (($next ?? $current)['target'] ?? 0);
        $level = $current ?: ($levels[0] ?? []);
        $nextLevel = $next ?: $level;
        return [
            'level' => (int) ($current['level'] ?? 0),
            'lvl' => (int) ($current['level'] ?? 0),
            'points' => max(0, $score - $base),
            'score' => $score,
            'nextPoints' => max(0, $target - $base),
            'nextLevel' => (int) ($next ? $next['level'] : ($current['level'] ?? 0)),
            'icon' => (string) ($nextLevel['icon'] ?? $level['icon'] ?? ''),
            'global' => (string) ($nextLevel['global'] ?? $level['global'] ?? ''),
            'anim' => (string) ($nextLevel['anim'] ?? $level['anim'] ?? ''),
            'icon_anim' => (string) ($nextLevel['icon_anim'] ?? $level['icon_anim'] ?? ''),
            'name' => (string) ($level['name'] ?? ''),
        ];
    }

    protected function rocketLevelsWithRewards(): array
    {
        $levels = $this->all('SELECT * FROM rocket_levels WHERE state = 9 ORDER BY score ASC, lvl ASC');
        if (!$levels) {
            return [];
        }

        $levelsById = [];
        $levelsByLvl = [];
        foreach ($levels as $index => $level) {
            $levels[$index]['id'] = (int) ($level['id'] ?? 0);
            $levels[$index]['lvl'] = (int) ($level['lvl'] ?? 0);
            $levels[$index]['score'] = (int) ($level['score'] ?? 0);
            $levelsById[(int) ($level['id'] ?? 0)] = $index;
            $levelsByLvl[(int) ($level['lvl'] ?? 0)] = $index;
        }

        $levelIds = array_values(array_filter(array_map('intval', array_column($levels, 'id'))));
        $levelNumbers = array_values(array_filter(array_map('intval', array_column($levels, 'lvl')), fn($value) => $value >= 0));
        [$levelIdSql, $levelIdParams] = $this->rocketInClause('level_id', $levelIds, 'rocket_level_id');
        [$lvlSql, $lvlParams] = $this->rocketInClause('lvl', $levelNumbers, 'rocket_lvl');
        $whereParts = [];
        $params = [];
        if ($levelIdSql !== '') {
            $whereParts[] = $levelIdSql;
            $params += $levelIdParams;
        }
        if ($lvlSql !== '') {
            $whereParts[] = $lvlSql;
            $params += $lvlParams;
        }
        $rewardGroups = array_fill(0, count($levels), []);
        $seenByLevel = array_fill(0, count($levels), []);
        $rewards = $whereParts
            ? $this->all('SELECT * FROM rocket_rewards WHERE state = 9 AND (' . implode(' OR ', $whereParts) . ') ORDER BY id ASC', $params)
            : [];

        $giftIds = [];
        $equipmentIds = [];
        $vipIds = [];
        foreach ($rewards as $reward) {
            $type = $this->normalizeRocketRewardType($reward['reward_type'] ?? 'coins');
            $itemId = (int) ($reward['item_id'] ?? 0);
            if ($type === 2 && $itemId > 0) {
                $giftIds[] = $itemId;
            } elseif ($type === 3 && $itemId > 0) {
                $equipmentIds[] = $itemId;
            } elseif ($type === 4 && $itemId > 0) {
                $vipIds[] = $itemId;
            }
        }

        $giftCache = $this->rocketRowsByIds('gifts', $giftIds);
        $equipmentCache = $this->rocketRowsByIds('store_items', $equipmentIds);
        $vipCache = $this->rocketRowsByIds('vip_packages', $vipIds);
        $vipPrivileges = $this->rocketVipPrivileges(array_keys($vipCache));

        foreach ($rewards as $reward) {
            $rewardId = (int) ($reward['id'] ?? 0);
            $levelId = (int) ($reward['level_id'] ?? 0);
            $lvl = (int) ($reward['lvl'] ?? 0);
            $levelIndex = $levelId > 0 && array_key_exists($levelId, $levelsById)
                ? $levelsById[$levelId]
                : ($levelsByLvl[$lvl] ?? null);
            if ($levelIndex === null) {
                continue;
            }
            if (isset($seenByLevel[$levelIndex][$rewardId])) {
                continue;
            }
            $seenByLevel[$levelIndex][$rewardId] = true;
            $rewardGroups[$levelIndex][] = $this->rocketRewardPayload($reward, $giftCache, $equipmentCache, $vipCache, $vipPrivileges);
        }

        $count = count($levels);
        foreach ($levels as $index => &$level) {
            $next = $levels[$index + 1] ?? $level;
            $score = (int) ($level['score'] ?? 0);
            $nextScore = (int) ($next['score'] ?? $score);
            $levelNumber = (int) ($level['lvl'] ?? 0);
            $nextLevel = (int) ($next['lvl'] ?? $levelNumber);
            if ($index === $count - 1) {
                $nextScore = $score;
                $nextLevel = $levelNumber;
            }

            $level['level'] = $levelNumber;
            $level['points'] = $score;
            $level['target'] = $score;
            $level['nextPoints'] = $nextScore;
            $level['nextLevel'] = $nextLevel;
            $level['icon'] = (string) ($level['icon'] ?? '');
            $level['global'] = (string) ($level['global'] ?? '');
            $level['anim'] = (string) ($level['anim'] ?? '');
            $level['icon_anim'] = (string) ($level['icon_anim'] ?? '');
            $level['name'] = (string) ($level['name'] ?? '');
            $level['rewards'] = $rewardGroups[$index] ?? [];
        }
        return $levels;
    }

    protected function rocketRewardPayload(
        array $reward,
        array $giftCache = [],
        array $equipmentCache = [],
        array $vipCache = [],
        array $vipPrivileges = []
    ): array
    {
        $type = $this->normalizeRocketRewardType($reward['reward_type'] ?? 'coins');
        $itemId = (int) ($reward['item_id'] ?? 0);
        $quantity = max(0, (int) ($reward['quantity'] ?? 0));
        $days = isset($reward['days']) && $reward['days'] !== null ? max(0, (int) $reward['days']) : 0;
        $displayAmount = $days > 0 && in_array($type, [3, 4], true) ? $days : $quantity;

        $data = [
            'id' => (int) ($reward['id'] ?? 0),
            'lid' => (int) ($reward['level_id'] ?? 0),
            'lvl' => (int) ($reward['lvl'] ?? 0),
            'gift_type' => $type,
            'gift_count' => 0,
            'gift' => new \stdClass(),
            'equipment' => null,
            'vip' => null,
            'name' => (string) ($reward['title'] ?? ''),
            'coins' => 0,
            'entry' => new \stdClass(),
            'frame' => new \stdClass(),
            'lng' => $displayAmount,
            'isReward' => (bool) ($reward['isReward'] ?? false),
        ];

        if ($type === 1) {
            $data['coins'] = $quantity;
            if ($data['name'] === '') {
                $data['name'] = 'Coins';
            }
            return $data;
        }

        if ($type === 2) {
            $gift = $giftCache[$itemId] ?? null;
            if ($gift) {
                $data['gift'] = $this->rocketGiftPayload($gift, $quantity);
                $data['name'] = $data['name'] !== '' ? $data['name'] : (string) ($gift['name'] ?? '');
            } elseif ($itemId > 0) {
            }
            $data['gift_count'] = $quantity;
            return $data;
        }

        if ($type === 3) {
            $item = $equipmentCache[$itemId] ?? null;
            if ($item) {
                $equipment = $this->rocketEquipmentPayload($item);
                $data['equipment'] = $equipment;
                $data['name'] = $data['name'] !== '' ? $data['name'] : (string) ($item['name'] ?? '');
                $storeType = (int) ($item['type'] ?? 0);
                if ($storeType === 2) {
                    $data['entry'] = $equipment;
                } elseif (in_array($storeType, [0, 8], true)) {
                    $data['frame'] = $equipment;
                }
            } elseif ($itemId > 0) {
            }
            return $data;
        }

        if ($type === 4) {
            $vip = $vipCache[$itemId] ?? null;
            if ($vip) {
                $data['vip'] = $this->rocketVipPayload($vip, $vipPrivileges[$itemId] ?? []);
                $data['name'] = $data['name'] !== '' ? $data['name'] : 'VIP ' . (int) ($vip['num'] ?? 0);
            } elseif ($itemId > 0) {
            }
            return $data;
        }

        return $data;
    }

    protected function normalizeRocketRewardType(string|int $type): int
    {
        if (is_numeric($type)) {
            $value = (int) $type;
            return $value >= 1 && $value <= 4 ? $value : 1;
        }
        return match (strtolower(trim($type))) {
            'coins', 'coin' => 1,
            'gift', 'store_gift' => 2,
            'equipment', 'store', 'store_item', 'store_product' => 3,
            'vip' => 4,
            default => 1,
        };
    }

    private function rocketInClause(string $column, array $values, string $prefix): array
    {
        $values = array_values(array_unique(array_filter(array_map('intval', $values), fn($value) => $value >= 0)));
        if (!$values) {
            return ['', []];
        }
        $placeholders = [];
        $params = [];
        foreach ($values as $index => $value) {
            $key = ':' . $prefix . '_' . $index;
            $placeholders[] = $key;
            $params[$key] = $value;
        }
        return [$column . ' IN (' . implode(',', $placeholders) . ')', $params];
    }

    private function rocketRowsByIds(string $table, array $ids): array
    {
        $allowed = ['gifts', 'store_items', 'vip_packages'];
        if (!in_array($table, $allowed, true)) {
            return [];
        }
        [$where, $params] = $this->rocketInClause('id', $ids, 'rocket_' . $table);
        if ($where === '') {
            return [];
        }
        $rows = $this->all('SELECT * FROM ' . $table . ' WHERE ' . $where, $params);
        $indexed = [];
        foreach ($rows as $row) {
            $indexed[(int) ($row['id'] ?? 0)] = $row;
        }
        return $indexed;
    }

    private function rocketVipPrivileges(array $vipIds): array
    {
        [$where, $params] = $this->rocketInClause('vip_id', $vipIds, 'rocket_vip_privilege');
        if ($where === '') {
            return [];
        }
        $rows = $this->all('SELECT * FROM vip_privileges WHERE state = 9 AND ' . $where . ' ORDER BY sort_order ASC, id ASC', $params);
        $grouped = [];
        foreach ($rows as $row) {
            $vipId = (int) ($row['vip_id'] ?? 0);
            $row['id'] = (int) ($row['id'] ?? 0);
            $row['state'] = (int) ($row['state'] ?? 9);
            $row['type'] = (int) ($row['type'] ?? 0);
            $row['name'] = (string) ($row['name'] ?? '');
            $row['icon'] = (string) ($row['icon'] ?? '');
            $grouped[$vipId][] = $row;
        }
        return $grouped;
    }

    private function rocketGiftPayload(array $gift, int $count = 1): array
    {
        $icon = $this->image($gift['icon'] ?? '') ?? new \stdClass();
        return [
            'id' => (int) ($gift['id'] ?? 0),
            'type' => (int) ($gift['type'] ?? 1),
            'mark' => (int) ($gift['mark'] ?? 0),
            'global_notify_lvl' => (int) ($gift['global_notify_lvl'] ?? 0),
            'name' => (string) ($gift['name'] ?? ''),
            'coins' => (int) ($gift['coins'] ?? 0),
            'icon' => $icon,
            'img' => $icon,
            'anim' => $this->image($gift['anim'] ?? '') ?? new \stdClass(),
            'isAllNotify' => (int) ($gift['is_all_notify'] ?? 0),
            'isCp' => (int) ($gift['is_cp'] ?? 0),
            'lng' => (int) ($gift['lng'] ?? 0),
            'count' => $count,
        ];
    }

    private function rocketEquipmentPayload(array $item): array
    {
        $payload = $this->storeItemResource($item);
        $payload['icon'] = $payload['img'] ?? new \stdClass();
        return $payload;
    }

    private function rocketVipPayload(array $vip, array $privileges = []): array
    {
        return [
            'id' => (int) ($vip['id'] ?? 0),
            'state' => (int) ($vip['state'] ?? 9),
            'num' => (int) ($vip['num'] ?? 0),
            'icon' => (string) ($vip['icon'] ?? ''),
            'profile_frame' => (string) ($vip['profile_frame'] ?? ''),
            'bg' => (string) ($vip['bg'] ?? ''),
            'entry_effect' => (string) ($vip['entry_effect'] ?? ''),
            'name_entry_effect' => (string) ($vip['name_entry_effect'] ?? ''),
            'frame' => (string) ($vip['frame'] ?? ''),
            'bubble' => (string) ($vip['bubble'] ?? ''),
            'price' => (int) ($vip['price'] ?? 0),
            'renewal_price' => (int) ($vip['renewal_price'] ?? 0),
            'days' => (int) ($vip['days'] ?? 0),
            'color' => (string) ($vip['color'] ?? ''),
            'active' => 0,
            'privileges' => array_values($privileges),
        ];
    }

    protected function dailyRocketScore(int $rid): int
    {
        [$startAt, $endAt] = $this->rocketDayRange();
        return (int) ($this->one(
            'SELECT COALESCE(SUM(score), 0) AS score FROM rocket_records WHERE rid = :rid AND created_at >= :start_at AND created_at < :end_at',
            [':rid' => $rid, ':start_at' => $startAt, ':end_at' => $endAt]
        )['score'] ?? 0);
    }

    protected function rocketDayRange(?int $timestamp = null): array
    {
        $timezoneName = (string) $this->appSetting('app_timezone', $this->config['APP_TIMEZONE'] ?? 'UTC');
        try {
            $timezone = new \DateTimeZone($timezoneName ?: 'UTC');
        } catch (\Throwable) {
            $timezone = new \DateTimeZone('UTC');
        }
        $now = new \DateTimeImmutable('@' . ($timestamp ?? time()));
        $localStart = $now->setTimezone($timezone)->setTime(0, 0, 0);
        $localEnd = $localStart->modify('+1 day');
        return [
            $localStart->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
            $localEnd->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
        ];
    }

    protected function secondsUntilRocketDayReset(): int
    {
        [, $endAt] = $this->rocketDayRange();
        return max(0, strtotime($endAt) - time());
    }

    protected function ensureSeats(int $rid, int $count): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->execute('INSERT IGNORE INTO room_seats (rid, pos, state, mic_state, cam_state, created_at, updated_at)
                VALUES (:rid, :pos, :state, 1, 1, :created_at, :updated_at)', [
                ':rid' => $rid,
                ':pos' => $i,
                ':state' => (int) $this->business('default_seat_state', 0),
                ':created_at' => $this->now(),
                ':updated_at' => $this->now(),
            ]);
        }
    }

    protected function deleteExtraSeats(int $rid, int $count): void
    {
        $this->execute(
            'DELETE FROM room_seats WHERE rid = :rid AND pos >= :count',
            [
                ':rid' => $rid,
                ':count' => $count,
            ]
        );
    }

    protected function seatPayloads(int $rid, int $viewerUid = 0): array
    {
        $rows = $this->all('SELECT * FROM room_seats WHERE rid = :rid ORDER BY pos ASC', [':rid' => $rid]);
        return array_map(function ($seat) use ($viewerUid) {
            return [
                'pos' => (int) $seat['pos'],
                'score' => (int) $seat['score'],
                'isHost' => ((int) $seat['pos']) === 0,
                'percentageSize' => 1,
                'user' => $seat['uid'] ? $this->publicUser($this->findUser((int) $seat['uid']), $viewerUid) : null,
                'mute' => (int) $seat['mic_state'],
                'cam_state' => (int) $seat['cam_state'],
                'state' => (int) $seat['state'],
            ];
        }, $rows);
    }

    protected function roomRole(int $rid, int $uid): int
    {
        if ($uid <= 0) {
            return 3;
        }
        $room = $this->one('SELECT uid FROM rooms WHERE id = :rid', [':rid' => $rid]);
        if ((int) ($room['uid'] ?? 0) === $uid) {
            return 9;
        }
        $role = $this->one('SELECT role, expires_at FROM room_members WHERE rid = :rid AND uid = :uid AND state = 9 LIMIT 1', [':rid' => $rid, ':uid' => $uid]);
        return (int) ($role['role'] ?? 5);
    }

    protected function canManageRoom(int $rid, int $uid): bool
    {
        return in_array($this->roomRole($rid, $uid), [8, 9], true);
    }

    protected function roomUserCount(int $rid): int
    {
        return $this->redisSCard("room:$rid:online_users");
    }
}
