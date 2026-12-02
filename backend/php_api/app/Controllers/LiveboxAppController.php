<?php

namespace App\Controllers;

use DateTimeImmutable;
use DateTimeZone;

class LiveboxAppController extends RoomAppController
{
    public function send(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $rid = (int) ($_POST['liveuid'] ?? $_POST['rid'] ?? 0);
        $coins = max(1, (int) ($_POST['coins'] ?? 0));
        $people = max(1, (int) ($_POST['people'] ?? 1));
        $minutes = max(1, (int) ($_POST['minutes'] ?? 10));
        $type = (int) ($_POST['type'] ?? 1);
        $sender = $this->findUser($uid);
        $room = $this->one('SELECT id FROM rooms WHERE id = :rid AND state != 0 LIMIT 1', [':rid' => $rid]);
        if (!$room) {
            return $this->fail($rs, 'room_not_found', 404);
        }
        if (!$sender || (int) $sender['coins'] < $coins) {
            return $this->fail($rs, 'not_enough_coins');
        }
        $boxId = $this->transaction(function () use ($uid, $rid, $coins, $people, $minutes, $type) {
            $lastBox = $this->one(
                'SELECT expired_at FROM room_red_boxes
                 WHERE rid = :rid AND state = 9
                   AND COALESCE(expired_at, DATE_ADD(created_at, INTERVAL COALESCE(seconds, 60) SECOND)) > UTC_TIMESTAMP()
                 ORDER BY id DESC LIMIT 1 FOR UPDATE',
                [':rid' => $rid]
            );
            $baseTime = $lastBox && !empty($lastBox['expired_at'])
                ? strtotime((string) $lastBox['expired_at'])
                : time();
            $expiredAt = gmdate('Y-m-d H:i:s', $baseTime + ($minutes * 60));
            $this->updateRows('UPDATE users SET coins = coins - :coins WHERE id = :uid', [':coins' => $coins, ':uid' => $uid]);
            $this->execute('INSERT INTO wallet_transactions (uid, target_uid, currency, amount, type, status, created_at) VALUES (:uid, :target_uid, "coins", :amount, "red_box_send", 9, :created_at)', [
                ':uid' => $uid,
                ':target_uid' => $rid,
                ':amount' => -$coins,
                ':created_at' => $this->now(),
            ]);
            return $this->execute('INSERT INTO room_red_boxes (type, rid, uid, coins, reward, coins_remaining, people, people_claimed_count, seconds, expired_at, state, created_at, updated_at)
                VALUES (:type, :rid, :uid, :coins, :reward, :coins, :people, 0, :seconds, :expired_at, 9, :created_at, :updated_at)', [
                ':type' => $type,
                ':rid' => $rid,
                ':uid' => $uid,
                ':reward' => 0,
                ':coins' => $coins,
                ':people' => $people,
                ':seconds' => $minutes * 60,
                ':expired_at' => $expiredAt,
                ':created_at' => $this->now(),
                ':updated_at' => $this->now(),
            ]);
        });
        if (!$boxId) return $this->fail($rs, 'not_enough_coins');
        $this->invalidateUserCache($uid);
        $box = $this->one('SELECT * FROM room_red_boxes WHERE id = :id', [':id' => (int) $boxId]);
        if ($box) {
            $box['remaining_seconds'] = max(1, (int) ($box['seconds'] ?? ($minutes * 60)));
        }
        $payload = $this->redBoxPayload($box, $uid);
        $this->publishSocket('room', 'redBox', ['box' => $payload], $type === 2 ? 0 : $rid);
        return $this->ok($rs, ['done' => 1, 'box' => $payload, 'red' => $payload, 'coins' => (int) (($this->findUser($uid)['coins'] ?? 0))]);
    }

    public function use(bool $isPost, array $rs, array $user): array
    {
        $boxId = (int) ($_POST['box_id'] ?? $_POST['id'] ?? 0);
        $uid = $this->uid($user);
        $result = $this->transaction(function () use ($boxId, $uid) {
            $box = $this->one(
                'SELECT * FROM room_red_boxes
                 WHERE id = :id AND state = 9
                 FOR UPDATE',
                [':id' => $boxId]
            );
            if (!$box) {
                return ['error' => 'no_red_box'];
            }
            $expiresAt = $box['expired_at'] ?: gmdate('Y-m-d H:i:s',strtotime((string) $box['created_at'].' UTC') + (int) ($box['seconds'] ?? 60));
            $expiresAtTs = (new DateTimeImmutable((string) $expiresAt,new DateTimeZone('UTC')))->getTimestamp();
            $claimDeadlineTs = $expiresAtTs + 600; // 10 minutes
            if ($claimDeadlineTs <= time() || (int) ($box['coins_remaining'] ?? 0) <= 0) {
                return ['error' => 'no_red_box'.$claimDeadlineTs];
            }
            $people = max(1, (int) ($box['people'] ?? 1));
            $claimed = (int) ($box['people_claimed_count'] ?? 0);
            $remainingCoins = (int) ($box['coins_remaining'] ?? 0);
            if ($claimed >= $people || $remainingCoins <= 0) {
                return ['done' => 0, 'coins' => $remainingCoins, 'people' => $claimed];
            }
            $oldClaim = $this->one('SELECT id FROM room_red_box_claims WHERE box_id = :box_id AND uid = :uid LIMIT 1', [
                ':box_id' => $boxId,
                ':uid' => $uid,
            ]);
            if ($oldClaim) {
                return ['error' => 'already_taken'];
            }
            $remainingUsers = max(1, $people - $claimed);
            if ($remainingUsers === 1) {
                $reward = $remainingCoins;
            } else {
                $maxPossible = $remainingCoins / $remainingUsers;
                $reward = (int) floor($maxPossible * (random_int(50, 100) / 100));
                $reward = max(1, min($reward, $remainingCoins));
            }
            $this->execute('INSERT INTO room_red_box_claims (box_id, uid, reward, created_at) VALUES (:box_id, :uid, :reward, :created_at)', [
                ':box_id' => $boxId,
                ':uid' => $uid,
                ':reward' => $reward,
                ':created_at' => $this->now(),
            ]);
            $this->updateRows('UPDATE room_red_boxes
                SET coins_remaining = GREATEST(0, coins_remaining - :reward),
                    people_claimed_count = people_claimed_count + 1,
                    updated_at = :updated_at
                WHERE id = :id', [
                ':reward' => $reward,
                ':updated_at' => $this->now(),
                ':id' => $boxId,
            ]);
            $this->updateRows('UPDATE users SET coins = coins + :reward WHERE id = :uid', [':reward' => $reward, ':uid' => $uid]);
            $this->execute('INSERT INTO wallet_transactions (uid, target_uid, currency, amount, type, status, created_at) VALUES (:uid, :target_uid, "coins", :amount, "red_box_claim", 9, :created_at)', [
                ':uid' => $uid,
                ':target_uid' => (int) $box['uid'],
                ':amount' => $reward,
                ':created_at' => $this->now(),
            ]);
            return [
                'done' => 1,
                'reward' => $reward,
                'coins' => max(0, $remainingCoins - $reward),
                'people' => $claimed + 1,
                'rid' => (int) $box['rid'],
            ];
        });
        if (!$result || isset($result['error'])) {
            return $this->fail($rs, $result['error'] ?? 'box_empty');
        }
        $this->invalidateUserCache($uid);
        if (($result['done'] ?? 0) === 1) {
            $this->publishSocket('room', 'redBoxUse', [
                'uid' => $uid,
                'liveuid' => (int) ($result['rid'] ?? 0),
                'rid' => (int) ($result['rid'] ?? 0),
                'box_id' => $boxId,
                'reward' => (int) $result['reward'],
                'coins' => (int) $result['coins'],
                'usersCount' => (int) $result['people'],
            ], (int) ($result['rid'] ?? 0));
        }
        return $this->ok($rs, $result);
    }
}
