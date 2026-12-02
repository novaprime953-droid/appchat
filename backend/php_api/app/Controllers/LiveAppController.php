<?php

namespace App\Controllers;

use App\Libraries\Agora\RtcTokenBuilder2;
use Core\AppConfig;
use InvalidArgumentException;

class LiveAppController extends RoomAppController
{
    public function startLive(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $room = $this->one('SELECT * FROM rooms WHERE uid = :uid AND state != 0 ORDER BY id DESC LIMIT 1', [':uid' => $uid]);
        if (!$room) {
            $_POST['title'] = 'Room ' . $uid;
            return $this->createRoom($isPost, $rs, $user);
        }
        $rid = (int) $room['id'];
        $this->updateRows('UPDATE rooms SET is_live = 1, updated_at = :updated_at WHERE id = :id', [':updated_at' => $this->now(), ':id' => $rid]);
        $this->enterMember($rid, $uid, 9);
        $payload = $this->livePayload($rid, $uid);
        $this->publishSocket('user', 'enterRoom', $payload['owner'] ?? [], $uid, $rid);
        $followers = $this->all('SELECT uid FROM user_relations WHERE target_uid = :uid AND type = "follow"', [':uid' => $uid]);
        $receiverUids = array_map(fn($row) => (int) $row['uid'], $followers);
        if ($receiverUids) {
            $senderName = (string) ($payload['owner']['name'] ?? ('User ' . $uid));
            $this->notifyUsers(
                $receiverUids,
                'live_started',
                $uid,
                $rid,
                'room',
                'Live started',
                $senderName . ' started a live room',
                $payload['owner']['avatar']['network'] ?? null,
                ['rid' => $rid, 'room_id' => $rid, 'liveuid' => $uid]
            );
        }
        return $this->ok($rs, $payload);
    }

    public function enterRoom(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $rid = (int) ($_POST['rid'] ?? 0);
        $room = $this->one('SELECT * FROM rooms WHERE id = :id AND state != 0 LIMIT 1', [':id' => $rid]);
        if (!$room) {
            return $this->fail($rs, 'room_not_found', 404);
        }
        if (($room['password'] ?? '') !== '' && (string) ($_POST['password'] ?? '') !== (string) $room['password'] && !$this->canManageRoom($rid, $uid)) {
            return $this->ok($rs, ['state' => 'bad_password', 'err' => 'bad_password']);
        }
        $member = $this->one('SELECT role, expires_at FROM room_members WHERE rid = :rid AND uid = :uid AND role IN (0,1) ORDER BY id DESC LIMIT 1', [':rid' => $rid, ':uid' => $uid]);
        if ($member && ($member['expires_at'] === null || strtotime((string) $member['expires_at']) > time())) {
            return $this->ok($rs, ['state' => 'banned', 'err' => 'banned']);
        }
        $this->enterMember($rid, $uid, $this->roomRole($rid, $uid));
        $payload = $this->livePayload($rid, $uid);
        $enterUser = $this->publicUser($this->findUser($uid));
        $enterUser['users_count'] = $payload['usersCount'];
        $this->publishSocket('user', 'enterRoom', $enterUser, $uid, $rid);
        return $this->ok($rs, $payload);
    }

    public function leaveRoom(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $rid = (int) ($_POST['rid'] ?? 0);
        $this->updateRows('UPDATE room_members SET online = 0, left_at = :left_at WHERE rid = :rid AND uid = :uid', [':left_at' => $this->now(), ':rid' => $rid, ':uid' => $uid]);
        $seatChanged = $this->updateRows('UPDATE room_seats SET uid = NULL, mic_state = 1, cam_state = 1, score = 0, updated_at = :updated_at WHERE rid = :rid AND uid = :uid', [':updated_at' => $this->now(), ':rid' => $rid, ':uid' => $uid]) > 0;
        $count = $this->redisRoomLeave($rid, $uid);
        $this->publishSocket('room', 'leaveRoom', ['uid' => $uid, 'users_count' => $count, 'oldSeat' => -1], $rid);
        if ($seatChanged) {
            $this->publishSocket('room', 'roomSeats', $this->seatPayloads($rid), $rid);
        }
        return $this->ok($rs, ['left' => true, 'users_count' => $count]);
    }

    public function giftList(bool $isPost, array $rs, array $user): array
    {
        $rows = $this->all('SELECT * FROM gifts WHERE state = 9 ORDER BY type ASC, sort_order ASC, coins ASC');
        $groups = [];
        foreach ($rows as $gift) {
            $groups[(string) $gift['type']][] = $this->giftPayload($gift);
        }
        return $this->ok($rs, ['gifts' => $groups, 'combo' => [1, 7, 77, 777, 7777]]);
    }

    public function giftBackpack(bool $isPost, array $rs, array $user): array
    {
        $rows = $this->all('SELECT g.*, ui.quantity AS lng
            FROM user_inventory ui INNER JOIN gifts g ON g.id = ui.item_id
            WHERE ui.uid = :uid
              AND ui.item_type = "gift"
              AND ui.state = 9
              AND ui.quantity > 0
              AND (ui.expires_at IS NULL OR ui.expires_at > UTC_TIMESTAMP())
              AND g.state = 9', [':uid' => $this->uid($user)]);
        return $this->ok($rs, ['gifts' => array_map(fn($g) => $this->giftPayload($g), $rows)]);
    }

    public function sendGift(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $rid = (int) ($_POST['rid'] ?? 0);
        $giftId = (int) ($_POST['gift'] ?? 0);
        $count = (int) ($_POST['count'] ?? 1);
        $isBackpack = (int) ($_POST['is_backpack'] ?? $_POST['isBackpack'] ?? 0) === 1;
        $toUsersRaw = preg_split('/\s*,\s*/', trim((string) ($_POST['toUsers'] ?? '')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $toUsers = array_values(array_unique(array_filter(array_map('intval', $toUsersRaw), fn($id) => $id > 0)));
        $gift = $this->one('SELECT * FROM gifts WHERE id = :id AND state = 9', [':id' => $giftId]);
        $sender = $this->findUser($uid);
        if ($count <= 0) {
            return $this->fail($rs, 'invalid_count');
        }
        if (!$gift || !$sender || !$toUsers) {
            return $this->fail($rs, 'invalid_request');
        }
        $coinsPerReceiver = (int) $gift['coins'] * $count;
        $total = $coinsPerReceiver * count($toUsers);
        $inventoryCount = $count * count($toUsers);
        if (!$isBackpack && (int) $sender['coins'] < $total) {
            return $this->fail($rs, 'not_enough_coins');
        }
        $cashback = (!$isBackpack && (int) $gift['type'] === 4) ? $this->luckyCashback($total) : 0;
        $receiverPercent = (int) $this->business('gift_owner_percent', 50);
        $room = $this->one('SELECT * FROM rooms WHERE id = :id', [':id' => $rid]);
        $seatScoresChanged = false;
        $receiverLevelPoints = [];
        $result = $this->transaction(function () use ($uid, $rid, $giftId, $count, $toUsers, $total, $cashback, $receiverPercent, $room, $coinsPerReceiver, $isBackpack, $inventoryCount, &$seatScoresChanged, &$receiverLevelPoints) {
            if ($isBackpack) {
                $inventoryRows = $this->all(
                    'SELECT id, quantity FROM user_inventory
                     WHERE uid = :uid AND item_type = "gift" AND item_id = :gift_id AND state = 9
                       AND (expires_at IS NULL OR expires_at > UTC_TIMESTAMP())
                     ORDER BY id ASC FOR UPDATE',
                    [':uid' => $uid, ':gift_id' => $giftId]
                );
                $ownedQuantity = array_sum(array_map(fn($row) => (int) $row['quantity'], $inventoryRows));
                if ($ownedQuantity < $inventoryCount) {
                    return ['error' => 'not_enough_backpack_gifts'];
                }
                $remainingToDeduct = $inventoryCount;
                foreach ($inventoryRows as $inventory) {
                    if ($remainingToDeduct <= 0) {
                        break;
                    }
                    $rowQuantity = (int) $inventory['quantity'];
                    if ($rowQuantity <= 0) {
                        continue;
                    }
                    $deduct = min($rowQuantity, $remainingToDeduct);
                    $this->updateRows('UPDATE user_inventory
                        SET quantity = quantity - :quantity, updated_at = :updated_at
                        WHERE id = :id AND quantity >= :quantity', [
                        ':quantity' => $deduct,
                        ':updated_at' => $this->now(),
                        ':id' => (int) $inventory['id'],
                    ]);
                    $remainingToDeduct -= $deduct;
                }
            } else {
                $this->updateRows('UPDATE users SET coins = coins - :total + :cashback WHERE id = :uid', [':total' => $total, ':cashback' => $cashback, ':uid' => $uid]);
            }
            $this->updateRows('UPDATE users SET gift_sent_count = gift_sent_count + :count, total_points = total_points + :total WHERE id = :uid', [':count' => $count * count($toUsers), ':total' => $total, ':uid' => $uid]);
            if ($room) {
                $this->updateRows('UPDATE rooms SET coin_number = coin_number + :total, total_points = total_points + :total WHERE id = :rid', [':total' => $total, ':rid' => $rid]);
            }
            foreach ($toUsers as $toUid) {
                $receiverDiamonds = (int) floor($coinsPerReceiver * ($receiverPercent / 100));
                $agency = $this->receiverAgency($toUid);
                if ($agency) {
                    $agencyPercent = max(0, (float) ($agency['percentage'] ?? 0));
                    $earningCoins = (int) floor($coinsPerReceiver * ($agencyPercent / 100));
                    if ($receiverDiamonds > 0) {
                        $this->updateRows('UPDATE users SET diamond = diamond + :diamonds WHERE id = :uid', [
                            ':diamonds' => $receiverDiamonds,
                            ':uid' => $toUid,
                        ]);
                    }
                    if ($earningCoins > 0) {
                        $this->updateRows('UPDATE agencies SET income = income + :coins, balance = balance + :coins WHERE id = :agency_id', [
                            ':coins' => $earningCoins,
                            ':agency_id' => (int) $agency['id'],
                        ]);
                        $this->execute('INSERT INTO wallet_transactions (uid, target_uid, currency, amount, type, status, meta, created_at)
                            VALUES (:uid, :target_uid, "diamond", :amount, "agency_gift_credit", 9, :meta, :created_at)', [
                            ':uid' => $toUid,
                            ':target_uid' => $uid,
                            ':amount' => $receiverDiamonds,
                            ':meta' => json_encode([
                                'agency_id' => (int) $agency['id'],
                                'agency_percentage' => $agencyPercent,
                                'gift_coins' => $coinsPerReceiver,
                                'gift_id' => $giftId,
                                'rid' => $rid,
                            ]),
                            ':created_at' => $this->now(),
                        ]);
                    }
                } elseif ($receiverDiamonds > 0) {
                    $this->updateRows('UPDATE users SET diamond = diamond + :diamonds WHERE id = :uid', [
                        ':diamonds' => $receiverDiamonds,
                        ':uid' => $toUid,
                    ]);
                    $this->execute('INSERT INTO wallet_transactions (uid, target_uid, currency, amount, type, status, meta, created_at)
                        VALUES (:uid, :target_uid, "diamond", :amount, "gift_receive", 9, :meta, :created_at)', [
                        ':uid' => $toUid,
                        ':target_uid' => $uid,
                        ':amount' => $receiverDiamonds,
                        ':meta' => json_encode(['gift_coins' => $coinsPerReceiver, 'gift_id' => $giftId, 'rid' => $rid]),
                        ':created_at' => $this->now(),
                    ]);
                }
                $this->updateRows('UPDATE users SET gift_received_count = gift_received_count + :count WHERE id = :uid', [':count' => $count, ':uid' => $toUid]);
                $this->execute('INSERT INTO gift_transactions (rid, uid, to_uid, gift_id, count, coins, cashback, created_at) VALUES (:rid, :uid, :to_uid, :gift_id, :count, :coins, :cashback, :created_at)', [
                    ':rid' => $rid,
                    ':uid' => $uid,
                    ':to_uid' => $toUid,
                    ':gift_id' => $giftId,
                    ':count' => $count,
                    ':coins' => $coinsPerReceiver,
                    ':cashback' => $cashback,
                    ':created_at' => $this->now(),
                ]);
                $receiverLevelPoints[$toUid] = ($receiverLevelPoints[$toUid] ?? 0) + $coinsPerReceiver;
                if ($rid > 0 && $coinsPerReceiver > 0) {
                    $seatScoresChanged = $this->incrementSeatScore($rid, $toUid, $coinsPerReceiver) > 0 || $seatScoresChanged;
                }
            }
            return ['ok' => true];
        });
        if (!$result || isset($result['error'])) {
            return $this->fail($rs, $result['error'] ?? 'gift_send_failed');
        }
        $this->addUserLevelPoints($uid, 'gifter', $total);
        foreach ($receiverLevelPoints as $toUid => $points) {
            $this->addUserLevelPoints((int) $toUid, 'anchor', (int) $points);
        }
        $rocketUpdate = $this->updateRocketProgress($rid, $uid, $total);
        $changedUsers = array_merge([$uid], $toUsers, $room ? [(int) $room['uid']] : []);
        $this->invalidateUserCache(array_unique($changedUsers));
        $sender = $this->findUser($uid);
        $socketGift = [];
        foreach ($toUsers as $toUid) {
            $to = $this->findUser($toUid);
            $socketGift[] = $this->socketGiftPayload($room, $gift, $sender, $to, $rid, $count, $total);
        }
        if ($seatScoresChanged) {
            $this->publishSocket('room', 'roomSeats', $this->seatPayloads($rid), $rid);
        }
        if ((int) $gift['is_all_notify'] === 1) {
            $this->publishSocket('room', 'roomGift', $socketGift, 0);
        }else{
            $this->publishSocket('room', 'roomGift', $socketGift, $rid);        
        }
        return $this->ok($rs, [
            'coins' => (int) ($sender['coins'] ?? 0),
            'diamond' => (int) ($sender['diamond'] ?? 0),
            'coinsBack' => $cashback,
            'rocket' => $rocketUpdate,
        ]);
    }

    private function receiverAgency(int $uid): ?array
    {
        return $this->one('SELECT a.*
            FROM agency_members am
            INNER JOIN agencies a ON a.id = am.agency_id
            WHERE am.uid = :uid AND am.state = 9 AND a.state != 0
            ORDER BY am.id DESC LIMIT 1', [':uid' => $uid]);
    }

    private function coinsToUsd(int $coins): float
    {
        if ($coins <= 0) {
            return 0.0;
        }
        $coinsPer100 = (float) $this->business('agency_coins_per_100_usd', $this->business('coins_per_100_usd', 1500000));
        if ($coinsPer100 <= 0) {
            return 0.0;
        }
        return round(($coins / $coinsPer100) * 100, 8);
    }

    private function updateRocketProgress(int $rid, int $uid, int $points): ?array
    {
        if ($rid <= 0 || $uid <= 0 || $points <= 0) {
            return null;
        }
        $oldScore = $this->dailyRocketScore($rid);
        $this->execute('INSERT INTO rocket_records (uid, rid, level_id, score, created_at, updated_at)
            VALUES (:uid, :rid, 0, :score, :created_at, :updated_at)', [
            ':uid' => $uid,
            ':rid' => $rid,
            ':score' => $points,
            ':created_at' => $this->now(),
            ':updated_at' => $this->now(),
        ]);
        $newScore = $oldScore + $points;
        $levels = $this->rocketLevelsWithRewards();
        $oldLevel = null;
        $newLevel = null;
        foreach ($levels as $level) {
            if ($oldScore >= (int) $level['target']) {
                $oldLevel = $level;
            }
            if ($newScore >= (int) $level['target']) {
                $newLevel = $level;
            }
        }
        $rocket = $this->rocketLevelForRoom($rid);
        $payload = ['rocket' => $rocket, 'score' => $newScore, 'old_score' => $oldScore, 'win' => ['top3' => [], 'list' => []]];
        if (($oldLevel['level'] ?? null) !== ($newLevel['level'] ?? null)) {
            $rewardLevel = $oldLevel ?: ($levels[0] ?? null);
            if ($rewardLevel) {
                $payload['win'] = $this->distributeRocketRewards($rid, $rewardLevel);
                $payload['level'] = $rewardLevel;
            }
            $room = $this->one('SELECT * FROM rooms WHERE id = :id LIMIT 1', [':id' => $rid]);
            $payload['room'] = $this->roomPayload($room, $uid);
            $payload['live'] = $payload['room'];
            $this->publishSocket('room', 'rocket', $payload, 0);
        } else {
            $this->publishSocket('room', 'rocketProgress', $payload, $rid);
        }
        return $payload;
    }

    private function distributeRocketRewards(int $rid, array $level): array
    {
        $win = ['top3' => [], 'list' => []];
        $target = (int) ($level['target'] ?? 0);
        [$startAt, $endAt] = $this->rocketDayRange();
        $top = $this->all('SELECT uid, SUM(score) AS total_score
            FROM rocket_records
            WHERE rid = :rid AND created_at >= :start_at AND created_at < :end_at
            GROUP BY uid
            ORDER BY total_score DESC
            LIMIT 3', [':rid' => $rid, ':start_at' => $startAt, ':end_at' => $endAt]);
        $topCoins = count($top) > 0 ? (int) floor(($target * 0.1) / count($top)) : 0;
        if ($topCoins > 0) {
            foreach ($top as $row) {
                $winUid = (int) $row['uid'];
                $this->applyRocketReward($winUid, ['reward_type' => 'coins', 'quantity' => $topCoins]);
                $info = $this->publicUser($this->findUser($winUid));
                if ($info) {
                    $info['totalcoin'] = $topCoins;
                    $win['top3'][] = $info;
                }
            }
        }
        $rewards = $level['rewards'] ?? [];
        if (!$rewards) {
            return $win;
        }
        $online = array_values(array_filter(array_map('intval', $this->redisSMembers("room:$rid:online_users", 0, 1000))));
        if (!$online) {
            $online = array_values(array_filter(array_map('intval', array_column($top, 'uid'))));
        }
        shuffle($online);
        foreach ($rewards as $index => $reward) {
            if (!isset($online[$index])) {
                break;
            }
            $winUid = (int) $online[$index];
            $reward['isReward'] = true;
            $this->applyRocketReward($winUid, $reward);
            $info = $this->publicUser($this->findUser($winUid));
            if ($info) {
                $info['reward'] = $reward;
                $win['list'][] = $info;
            }
        }
        return $win;
    }

    private function applyRocketReward(int $uid, array $reward): void
    {
        if ($uid <= 0) {
            return;
        }
        $type = $this->normalizeRocketRewardType($reward['reward_type'] ?? $reward['gift_type'] ?? 'coins');
        $quantity = max(1, (int) ($reward['quantity'] ?? $reward['gift_count'] ?? $reward['coins'] ?? $reward['lng'] ?? 1));
        $itemId = (int) ($reward['item_id'] ?? $reward['other_id'] ?? 0);
        if ($type === 2 && $itemId <= 0 && is_array($reward['gift'] ?? null)) {
            $itemId = (int) ($reward['gift']['id'] ?? 0);
        } elseif ($type === 3 && $itemId <= 0 && is_array($reward['equipment'] ?? null)) {
            $itemId = (int) ($reward['equipment']['id'] ?? 0);
        } elseif ($type === 4 && $itemId <= 0 && is_array($reward['vip'] ?? null)) {
            $itemId = (int) ($reward['vip']['id'] ?? 0);
        }
        if ($type === 1) {
            $this->updateRows('UPDATE users SET coins = coins + :amount WHERE id = :uid', [':amount' => $quantity, ':uid' => $uid]);
            $currency = 'coins';
            $amount = $quantity;
        } elseif ($type === 2 && $itemId > 0) {
            $this->grantInventory($uid, 'gift', $itemId, $quantity, null);
            $currency = 'gift';
            $amount = $quantity;
        } elseif ($type === 3 && $itemId > 0) {
            $days = (int) ($reward['days'] ?? $reward['lng'] ?? $quantity);
            $this->grantInventory($uid, 'store', $itemId, 1, $days > 0 ? $days : null);
            $currency = 'store';
            $amount = $itemId;
        } elseif ($type === 4 && $itemId > 0) {
            $days = max(1, (int) ($reward['days'] ?? $reward['lng'] ?? $quantity));
            $this->grantVip($uid, $itemId, $days);
            $currency = 'vip';
            $amount = $itemId;
        } else {
            return;
        }
        $this->execute('INSERT INTO wallet_transactions (uid, currency, amount, type, status, meta, created_at)
            VALUES (:uid, :currency, :amount, "rocket_reward", 9, :meta, :created_at)', [
            ':uid' => $uid,
            ':currency' => $currency,
            ':amount' => $amount,
            ':meta' => json_encode($reward),
            ':created_at' => $this->now(),
        ]);
        $this->invalidateUserCache($uid);
    }

    private function grantInventory(int $uid, string $itemType, int $itemId, int $quantity, ?int $days): void
    {
        $existing = $this->one('SELECT * FROM user_inventory WHERE uid = :uid AND item_type = :item_type AND item_id = :item_id LIMIT 1', [
            ':uid' => $uid,
            ':item_type' => $itemType,
            ':item_id' => $itemId,
        ]);
        $expiresAt = $days !== null ? gmdate('Y-m-d H:i:s', time() + ($days * 86400)) : null;
        if ($existing) {
            $this->updateRows('UPDATE user_inventory
                SET quantity = quantity + :quantity,
                    state = 9,
                    expires_at = COALESCE(:expires_at, expires_at),
                    updated_at = :updated_at
                WHERE id = :id', [
                ':quantity' => $quantity,
                ':expires_at' => $expiresAt,
                ':updated_at' => $this->now(),
                ':id' => (int) $existing['id'],
            ]);
            return;
        }
        $this->execute('INSERT INTO user_inventory (uid, item_type, item_id, quantity, active, expires_at, state, created_at, updated_at)
            VALUES (:uid, :item_type, :item_id, :quantity, 0, :expires_at, 9, :created_at, :updated_at)', [
            ':uid' => $uid,
            ':item_type' => $itemType,
            ':item_id' => $itemId,
            ':quantity' => $quantity,
            ':expires_at' => $expiresAt,
            ':created_at' => $this->now(),
            ':updated_at' => $this->now(),
        ]);
    }

    private function grantVip(int $uid, int $vipId, int $days): void
    {
        $active = $this->one('SELECT * FROM user_vips WHERE uid = :uid AND vip_id = :vip_id AND state = 9 ORDER BY expires_at DESC LIMIT 1', [
            ':uid' => $uid,
            ':vip_id' => $vipId,
        ]);
        $base = $active && strtotime((string) $active['expires_at']) > time() ? strtotime((string) $active['expires_at']) : time();
        $expiresAt = gmdate('Y-m-d H:i:s', $base + ($days * 86400));
        if ($active) {
            $this->updateRows('UPDATE user_vips SET active = 1, expires_at = :expires_at, updated_at = :updated_at WHERE id = :id', [
                ':expires_at' => $expiresAt,
                ':updated_at' => $this->now(),
                ':id' => (int) $active['id'],
            ]);
            return;
        }
        $this->execute('INSERT INTO user_vips (uid, vip_id, active, state, starts_at, expires_at, created_at, updated_at)
            VALUES (:uid, :vip_id, 1, 9, :starts_at, :expires_at, :created_at, :updated_at)', [
            ':uid' => $uid,
            ':vip_id' => $vipId,
            ':starts_at' => $this->now(),
            ':expires_at' => $expiresAt,
            ':created_at' => $this->now(),
            ':updated_at' => $this->now(),
        ]);
    }

    public function seatTake(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $rid = (int) ($_POST['rid'] ?? 0);
        $pos = (int) ($_POST['seat'] ?? $_POST['pos'] ?? 0);
        $isUp = (int) ($_POST['isUp'] ?? 0);
        $targetUid = (int) ($_POST['touid'] ?? $_POST['uid'] ?? $uid);
        $canManage = $this->canManageRoom($rid, $uid);
        if ($targetUid !== $uid && !$canManage) {
            return $this->fail($rs, 'permission_denied', 403);
        }
        $seat = $this->one('SELECT * FROM room_seats WHERE rid = :rid AND pos = :pos', [':rid' => $rid, ':pos' => $pos]);
        if (!$seat) {
            return $this->fail($rs, 'seat_not_found');
        }
        if ((int) $seat['state'] === 2 && !$canManage) {
            $this->execute('INSERT INTO room_seat_requests (rid, uid, pos, state, created_at) VALUES (:rid, :uid, :pos, 1, :created_at)', [
                ':rid' => $rid,
                ':uid' => $targetUid,
                ':pos' => $pos,
                ':created_at' => $this->now(),
            ]);
            $this->publishSocket('room', 'seatRequest', ['type' => 'request', 'seat' => $pos, 'user' => $this->publicUser($this->findUser($targetUid))], $rid);
            return $this->ok($rs, ['requested' => true]);
        }
        if ((int) $seat['uid'] > 0 && (int) $seat['uid'] !== $targetUid && !$canManage) {
            return $this->fail($rs, 'seat_busy');
        }
        if($seat['uid'] != $targetUid && $seat['uid'] != NULL && $isUp == 0){
            $targetUid = $seat['uid'];
        }
        $this->updateRows('UPDATE room_seats SET uid = NULL, score = 0, updated_at = :updated_at WHERE rid = :rid AND uid = :uid', [':uid' => $targetUid, ':rid' => $rid, ':updated_at' => $this->now()]);
        if($isUp == 1){
            $this->updateRows('UPDATE room_seats SET uid = :uid, score = 0, updated_at = :updated_at WHERE rid = :rid AND pos = :pos', [':uid' => $targetUid, ':updated_at' => $this->now(), ':rid' => $rid, ':pos' => $pos]);
        }
        $this->publishSocket('room', 'roomSeats', $this->seatPayloads($rid), $rid);
        return $this->ok($rs, ['seats' => $this->seatPayloads($rid)]);
    }

    public function seatRequestAccept(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $rid = (int) ($_POST['rid'] ?? 0);
        if (!$this->canManageRoom($rid, $uid)) {
            return $this->fail($rs, 'permission_denied', 403);
        }
        $target = 0;
        $pos = (int) ($_POST['seat'] ?? $_POST['pos'] ?? 0);
        if ($target <= 0) {
            $request = $this->one('SELECT uid FROM room_seat_requests WHERE rid = :rid AND pos = :pos AND state = 1 ORDER BY id DESC LIMIT 1', [':rid' => $rid, ':pos' => $pos]);
            $target = (int) ($request['uid'] ?? 0);
        }
        $accept = (int) ($_POST['accept'] ?? $_POST['state'] ?? 9) !== 0;
        $this->updateRows('UPDATE room_seat_requests SET state = :state WHERE rid = :rid AND uid = :uid AND pos = :pos', [':state' => $accept ? 9 : 0, ':rid' => $rid, ':uid' => $target, ':pos' => $pos]);
        if ($accept) {
            $this->updateRows('UPDATE room_seats SET uid = NULL, score = 0, updated_at = :updated_at WHERE rid = :rid AND uid = :uid', [':uid' => $target, ':rid' => $rid, ':updated_at' => $this->now()]);
            $this->updateRows('UPDATE room_seats SET uid = :uid, score = 0, updated_at = :updated_at WHERE rid = :rid AND pos = :pos AND uid IS NULL', [':uid' => $target, ':rid' => $rid, ':pos' => $pos, ':updated_at' => $this->now()]);
            $this->publishSocket('room', 'roomSeats', $this->seatPayloads($rid), $rid);
        }
        return $this->ok($rs, ['updated' => true,'target' => $target]);
    }

    public function seatState(bool $isPost, array $rs, array $user): array
    {
        return $this->changeSeatField($rs, $user, 'state');
    }

    public function seatMic(bool $isPost, array $rs, array $user): array
    {
        return $this->changeSeatField($rs, $user, 'mic_state');
    }

    public function onlineUsers(bool $isPost, array $rs, array $user): array
    {
        $rid = (int) ($_POST['rid'] ?? 0);
        $ids = array_values(array_filter(array_map('intval', $this->redisSMembers("room:$rid:online_users", 0, 500))));
        if (!$ids) {
            return $this->ok($rs, ['users' => [], 'list' => []]);
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $rows = $this->all("SELECT * FROM users WHERE id IN ($placeholders)", $ids);
        return $this->ok($rs, ['list' => $rows]);
    }

    public function getMembersList(bool $isPost, array $rs, array $user): array
    {
        $rid = (int) ($_POST['rid'] ?? 0);
        $role = $_POST['rule'] ?? $_POST['role'] ?? null;
        if ($role === null || $role === '') {
            return $this->onlineUsers($isPost, $rs, $user);
        }
        $page = max(1, (int) ($_POST['p'] ?? $_POST['page'] ?? 1));
        $limit = max(1, min(100, (int) ($_POST['limit'] ?? 50)));
        $offset = ($page - 1) * $limit;
        $rows = $this->all("SELECT rm.role AS rule,u.*
            FROM room_members rm INNER JOIN users u ON u.id = rm.uid
            WHERE rm.rid = :rid AND rm.state = 9 AND rm.role = :role
            ORDER BY rm.online DESC, rm.id DESC LIMIT $limit OFFSET $offset", [
            ':rid' => $rid,
            ':role' => (int) $role,
        ]);
        return $this->ok($rs, ['list' => $rows]);
    }

    public function sendMessage(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $rid = (int) ($_POST['rid'] ?? 0);
        if ($this->roomRole($rid, $uid) === 2) {
            return $this->fail($rs, 'muted');
        }
        $msg = ['type' => 'normal','text' => (string) ($_POST['msg'] ?? ''), 'msg' => (string) ($_POST['message'] ?? $_POST['content'] ?? ''), 'person' => $this->publicUser($this->findUser($uid), $uid)];
        $this->publishSocket('room', 'roomMessage', $msg, $rid);
        return $this->ok($rs, ['message' => $msg]);
    }

    public function emojiList(bool $isPost, array $rs, array $user): array
    {
        return $this->ok($rs, ['list' => $this->all('SELECT * FROM emojis WHERE state = 9 ORDER BY sort_order ASC')]);
    }

    public function sendEmoji(bool $isPost, array $rs, array $user): array
    {
        $rid = (int) ($_POST['rid'] ?? 0);
        $this->publishSocket('room', 'seatEmoji', ['seat' => (int) ($_POST['seat'] ?? 0), 'name' => (string) ($_POST['name'] ?? '')], $rid);
        return $this->ok($rs, ['sent' => true]);
    }

    public function clearChat(bool $isPost, array $rs, array $user): array
    {
        $rid = (int) ($_POST['rid'] ?? 0);
        if (!$this->canManageRoom($rid, $this->uid($user))) {
            return $this->fail($rs, 'permission_denied', 403);
        }
        $this->publishSocket('room', 'clearChat', ['rid' => $rid], $rid);
        return $this->ok($rs, ['cleared' => true]);
    }

    public function clearRoomGifts(bool $isPost, array $rs, array $user): array
    {
        $rid = (int) ($_POST['rid'] ?? 0);
        $this->updateRows('UPDATE room_seats SET score = 0, updated_at = :updated_at WHERE rid = :rid', [':rid' => $rid, ':updated_at' => $this->now()]);
        $this->publishSocket('room', 'clearRoomGifts', ['rid' => $rid], $rid);
        return $this->ok($rs, ['cleared' => true]);
    }

    public function userAction(bool $isPost, array $rs, array $user): array
    {
        $rid = (int) ($_POST['rid'] ?? 0);
        $target = (int) ($_POST['touid'] ?? $_POST['user_id'] ?? 0);
        $role = (int) ($_POST['rule'] ?? $_POST['role'] ?? 5);
        $hours = (int) ($_POST['hours'] ?? 0);
        if (!$this->canManageRoom($rid, $this->uid($user))) {
            return $this->fail($rs, 'permission_denied', 403);
        }
        $expires = in_array($role, [0, 1, 2], true) && $hours > 0 ? gmdate('Y-m-d H:i:s', time() + ($hours * 3600)) : null;
        $existing = $this->one('SELECT id FROM room_members WHERE rid = :rid AND uid = :uid', [':rid' => $rid, ':uid' => $target]);
        if ($existing) {
            $this->updateRows('UPDATE room_members SET role = :role, state = 9, expires_at = :expires_at WHERE id = :id', [':role' => $role, ':expires_at' => $expires, ':id' => (int) $existing['id']]);
        } else {
            $this->execute('INSERT INTO room_members (rid, uid, role, state, online, expires_at, joined_at) VALUES (:rid, :uid, :role, 9, 0, :expires_at, :joined_at)', [':rid' => $rid, ':uid' => $target, ':role' => $role, ':expires_at' => $expires, ':joined_at' => $this->now()]);
        }
        $payload = ['uid' => $target, 'rule' => $role, 'expires_at' => $expires];
        $this->publishSocket('room', 'userAction', $payload, $rid);
        return $this->ok($rs, $payload);
    }

    private function incrementSeatScore(int $rid, int $uid, int $coins): int
    {
        if ($rid <= 0 || $uid <= 0 || $coins <= 0) {
            return 0;
        }
        return $this->updateRows('UPDATE room_seats
            SET score = COALESCE(score, 0) + :coins, updated_at = :updated_at
            WHERE rid = :rid AND uid = :uid', [
            ':coins' => $coins,
            ':updated_at' => $this->now(),
            ':rid' => $rid,
            ':uid' => $uid,
        ]);
    }

    public function ranking(bool $isPost, array $rs, array $user): array
    {
        $viewerUid = $this->uid($user);
        $time = strtolower(trim((string) ($_POST['time'] ?? 'daily')));
        $type = strtolower(trim((string) ($_POST['type'] ?? 'gifter')));
        if (!in_array($time, ['daily', 'week', 'month'], true)) {
            $time = 'daily';
        }
        if (!in_array($type, ['gifter', 'anchor', 'rooms'], true)) {
            $type = 'gifter';
        }

        [$startAt, $endAt] = $this->rankingTimeRange($time);
        $rid = max(0, (int) ($_POST['rid'] ?? 0));
        $limit = max(1, min(50, (int) ($_POST['limit'] ?? 50)));
        $page = max(1, (int) ($_POST['p'] ?? $_POST['page'] ?? 1));
        $offset = ($page - 1) * $limit;
        $params = [
            ':start_at' => $startAt,
            ':end_at' => $endAt,
        ];
        $roomWhere = '';
        if ($rid > 0) {
            $roomWhere = ' AND gt.rid = :rid';
            $params[':rid'] = $rid;
        }

        if ($type === 'rooms') {
            $rows = $this->all("SELECT r.*, ranked.total_points AS ranking_total_points
                FROM (
                    SELECT gt.rid AS room_id, SUM(gt.coins) AS total_points
                    FROM gift_transactions gt
                    WHERE gt.created_at BETWEEN :start_at AND :end_at$roomWhere
                    GROUP BY gt.rid
                ) ranked
                INNER JOIN rooms r ON r.id = ranked.room_id
                WHERE r.state != 0
                ORDER BY ranked.total_points DESC
                LIMIT $limit OFFSET $offset", $params);
            $list = array_map(function ($row) use ($viewerUid) {
                $room = $this->roomPayload($row, $viewerUid);
                $room['total_points'] = (int) ($row['ranking_total_points'] ?? 0);
                return $room;
            }, $rows);
            return $this->ok($rs, ['list' => $list]);
        }

        $rankColumn = $type === 'anchor' ? 'to_uid' : 'uid';
        $rows = $this->all("SELECT u.*, ranked.total_points AS ranking_total_points
            FROM (
                SELECT gt.$rankColumn AS user_id, SUM(gt.coins) AS total_points
                FROM gift_transactions gt
                WHERE gt.created_at BETWEEN :start_at AND :end_at$roomWhere
                GROUP BY gt.$rankColumn
            ) ranked
            INNER JOIN users u ON u.id = ranked.user_id
            WHERE u.state != 0
            ORDER BY ranked.total_points DESC
            LIMIT $limit OFFSET $offset", $params);
        $list = array_values(array_filter(array_map(function ($row) use ($viewerUid) {
            $rankedUser = $row;
            if (!$rankedUser) {
                return null;
            }
            $rankedUser['total_points'] = (int) ($row['ranking_total_points'] ?? 0);
            return $rankedUser;
        }, $rows)));
        return $this->ok($rs, ['list' => $list]);
    }

    private function rankingTimeRange(string $time): array
    {
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        if ($time === 'week') {
            $daysSinceSunday = (int) $now->format('w');
            $start = $now->modify("-$daysSinceSunday days")->setTime(0, 0, 0);
            $end = $start->modify('+6 days')->setTime(23, 59, 59);
            return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
        }
        if ($time === 'month') {
            $start = $now->modify('first day of this month')->setTime(0, 0, 0);
            $end = $now->modify('last day of this month')->setTime(23, 59, 59);
            return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
        }
        $start = $now->setTime(0, 0, 0);
        $end = $now->setTime(23, 59, 59);
        return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    }

    private function livePayload(int $rid, int $uid): array
    {
        $room = $this->one('SELECT * FROM rooms WHERE id = :id', [':id' => $rid]);
        $payload = $this->roomPayload($room, $uid);
        $agoraChannel = $this->agoraChannel($rid);
        $payload['agora_channel'] = $agoraChannel;
        $payload['agora_uid'] = $uid;
        $payload['user_sw_token'] = $this->agoraToken($agoraChannel, $uid);
        return [
            'room' => $payload,
            'owner' => $payload['owner'],
            'seats' => $payload['seats'],
            'usersCount' => $payload['usersCount'],
            'coin_number' => $payload['coin_number'],
            'state' => 'ok',
        ];
    }

    private function enterMember(int $rid, int $uid, int $role): void
    {
        $existing = $this->one('SELECT id FROM room_members WHERE rid = :rid AND uid = :uid LIMIT 1', [':rid' => $rid, ':uid' => $uid]);
        if ($existing) {
            $this->updateRows('UPDATE room_members SET online = 1, role = IF(role IN (8,9), role, :role), joined_at = :joined_at, left_at = NULL WHERE id = :id', [':role' => $role, ':joined_at' => $this->now(), ':id' => (int) $existing['id']]);
        } else {
            $this->execute('INSERT INTO room_members (rid, uid, role, state, online, joined_at) VALUES (:rid, :uid, :role, 9, 1, :joined_at)', [':rid' => $rid, ':uid' => $uid, ':role' => $role, ':joined_at' => $this->now()]);
        }
        $this->redisSet("room:$rid:user:$uid", '1', 7200);
        $this->redisRoomJoin($rid, $uid);
    }

    private function changeSeatField(array $rs, array $user, string $field): array
    {
        $uid = $this->uid($user);
        $rid = (int) ($_POST['rid'] ?? 0);
        $pos = (int) ($_POST['seat'] ?? $_POST['pos'] ?? 0);
        $value = max(0, min(2, (int) ($_POST['state'] ?? $_POST['mute'] ?? 0)));
        $seat = $this->one('SELECT * FROM room_seats WHERE rid = :rid AND pos = :pos', [':rid' => $rid, ':pos' => $pos]);
        $isManager = $this->canManageRoom($rid, $uid);
        if (!$seat || (!$isManager && (int) $seat['uid'] !== $uid)) {
            return $this->fail($rs, 'permission_denied', 403);
        }
        if ($field !== 'state' && (int) $seat[$field] === 2 && !$isManager) {
            return $this->fail($rs, 'permission_denied', 403);
        }
        $this->updateRows("UPDATE room_seats SET $field = :value, updated_at = :updated_at WHERE rid = :rid AND pos = :pos", [':value' => $value, ':updated_at' => $this->now(), ':rid' => $rid, ':pos' => $pos]);
        $this->publishSocket('room', 'roomSeats', $this->seatPayloads($rid), $rid);
        return $this->ok($rs, ['seats' => $this->seatPayloads($rid)]);
    }

    private function giftPayload(array $gift): array
    {
        return [
            'id' => (int) $gift['id'],
            'type' => (int) $gift['type'],
            'mark' => (int) $gift['mark'],
            'global_notify_lvl' => (int) $gift['global_notify_lvl'],
            'name' => $gift['name'],
            'coins' => (int) $gift['coins'],
            'icon' => $this->image($gift['icon'] ?? ''),
            'anim' => $this->image($gift['anim'] ?? ''),
            'isAllNotify' => (int) $gift['is_all_notify'],
            'isCp' => (int) $gift['is_cp'],
            'lng' => (int) ($gift['lng'] ?? 0),
        ];
    }

    private function socketGiftPayload(array $room, array $gift, ?array $sender, ?array $to, int $rid, int $count, $total): array
    {
        return [
            'uid' => (int) ($sender['uid'] ?? $sender['id'] ?? 0),
            'uPos' => (int) ($sender['pos'] ?? 3),
            'uRule' => (int) ($sender['rule'] ?? $sender['role'] ?? 5),
            'uName' => (string) ($sender['name'] ?? ''),
            'uAvatar' => is_array($sender['avatar'] ?? null) ? $sender['avatar'] : $this->image($sender['avatar'] ?? ''),
            'touid' => (int) ($to['uid'] ?? $to['id'] ?? 0),
            'toPos' => (int) ($to['pos'] ?? 3),
            'toRule' => (int) ($to['rule'] ?? $to['role'] ?? 5),
            'toName' => (string) ($to['name'] ?? ''),
            'toAvatar' => is_array($to['avatar'] ?? null) ? $to['avatar'] : $this->image($to['avatar'] ?? ''),
            'sender' => $this->publicUser($sender),
            'to' => $this->publicUser($to),
            'gid' => (int) $gift['id'],
            'name' => $gift['name'],
            'img' => $this->image($gift['icon'] ?? ''),
            'anim' => $this->image($gift['anim'] ?? ''),
            'count' => $count,
            'rid' => $rid,
            'liveuid' => (int) ($room['uid'] ?? 0),
            'is_all_notify' => (int) $gift['is_all_notify'],
            'coin_number' => $room['coin_number'] + $total
        ];
    }

    private function luckyCashback(int $total): int
    {
        $highRoll = random_int(1, 100) <= (int) $this->business('lucky_cashback_high_roll_rate', 3);
        $max = $highRoll ? (int) $this->business('lucky_cashback_max_percent', 200) : (int) $this->business('lucky_cashback_common_cap_percent', 50);
        $percent = random_int((int) $this->business('lucky_cashback_min_percent', 0), $max);
        return (int) floor($total * $percent / 100);
    }

    private function agoraChannel(int $rid): string
    {
        return 'room_' . $rid;
    }

    private function agoraToken(string $channel, int $uid): string
    {
        $agora = AppConfig::agora();

        $appId = trim((string) ($agora['app_id'] ?? ''));
        $appCertificate = trim((string) ($agora['app_certificate'] ?? ''));
        $channel = trim($channel);

        if (
            $appId === '' ||
            $appCertificate === '' ||
            $channel === '' ||
            str_starts_with($appId, 'CHANGE_ME') ||
            str_starts_with($appCertificate, 'CHANGE_ME')
        ) {
            return '';
        }

        if ($uid < 0 || $uid > 4294967295) {
            throw new InvalidArgumentException('Agora UID must be between 0 and 4294967295.');
        }

        $ttl = max(60, (int) ($agora['token_ttl'] ?? 3600));
        $token = RtcTokenBuilder2::buildTokenWithUid(
            $appId,
            $appCertificate,
            $channel,
            $uid,
            RtcTokenBuilder2::ROLE_PUBLISHER,
            $ttl,
            $ttl
        );


        return $token;
    }
}