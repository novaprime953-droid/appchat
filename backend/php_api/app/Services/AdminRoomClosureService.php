<?php

namespace App\Services;

use App\Controllers\AppChatController;
use Core\RedisManager;

class AdminRoomClosureService extends AppChatController
{
    public function ownerPayload(int $uid): array
    {
        $payload = $this->publicUser($this->findUser($uid));
        if (!$payload) {
            throw new \RuntimeException('Room owner user was not found.');
        }
        return $payload;
    }

    public function cleanupRoomRedis(int $rid, array $userUids): void
    {
        if ($rid <= 0) {
            throw new \RuntimeException('Invalid room id.');
        }

        $redis = new RedisManager();
        $onlineUids = $redis->sMembers("room:$rid:online_users", 0, 10000);
        $uids = array_values(array_unique(array_filter(array_map(
            'intval',
            array_merge($userUids, is_array($onlineUids) ? $onlineUids : [])
        ))));

        foreach ($uids as $uid) {
            $redis->delete("room:$rid:user:$uid");
            $redis->delete("online:user:$uid");
            $redis->delete("user:$uid:full_data");
        }

        $redis->delete("room:$rid:online_users");
        $redis->delete("room:$rid:online_count");
    }

    public function publishStopRoom(int $rid, array $ownerPayload): void
    {
        if ($rid <= 0) {
            throw new \RuntimeException('Invalid room id.');
        }
        (new RedisManager())->publish('room', 'stopRoom', $ownerPayload, $rid);
    }
}
