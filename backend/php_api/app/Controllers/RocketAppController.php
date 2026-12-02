<?php

namespace App\Controllers;

class RocketAppController extends RoomAppController
{
    public function index(bool $isPost, array $rs, array $user): array
    {
        $rid = (int) ($_POST['rid'] ?? $_POST['liveuid'] ?? 0);
        $room = $rid > 0 ? $this->one('SELECT * FROM rooms WHERE id = :id AND state != 0 LIMIT 1', [':id' => $rid]) : null;
        if (!$room && $rid > 0) {
            $room = $this->one('SELECT * FROM rooms WHERE uid = :uid AND state != 0 ORDER BY id DESC LIMIT 1', [':uid' => $rid]);
            $rid = (int) ($room['id'] ?? 0);
        }
        $levels = $this->rocketLevelsWithRewards();
        $rocket = $rid > 0 ? $this->rocketLevelForRoom($rid) : null;
        return $this->ok($rs, [
            'levels' => $levels,
            'list' => $levels,
            'myLevel' => $rocket,
            'rocket_level' => $rocket,
            'live' => $room ? $this->roomPayload($room, $this->uid($user)) : null,
            'sec' => $this->secondsUntilRocketDayReset(),
        ]);
    }

    public function ranking(bool $isPost, array $rs, array $user): array
    {
        $rid = (int) ($_POST['rid'] ?? $_POST['liveuid'] ?? 0);
        $params = [];
        [$startAt, $endAt] = $this->rocketDayRange();
        $where = 'WHERE rr.created_at >= :start_at AND rr.created_at < :end_at';
        $params[':start_at'] = $startAt;
        $params[':end_at'] = $endAt;
        if ($rid > 0) {
            $room = $this->one('SELECT id FROM rooms WHERE id = :id LIMIT 1', [':id' => $rid]);
            if (!$room) {
                $room = $this->one('SELECT id FROM rooms WHERE uid = :uid ORDER BY id DESC LIMIT 1', [':uid' => $rid]);
            }
            $rid = (int) ($room['id'] ?? 0);
        }
        if ($rid > 0) {
            $where .= ' AND rr.rid = :rid';
            $params[':rid'] = $rid;
        }
        return $this->ok($rs, [
            'list' => $this->all("SELECT rr.uid, u.id, u.name, u.username, u.avatar, u.type, u.pos, u.role, u.state, u.country, SUM(rr.score) AS total_points
                FROM rocket_records rr INNER JOIN users u ON u.id = rr.uid
                $where
                GROUP BY rr.uid, u.id, u.name, u.username, u.avatar, u.type, u.pos, u.role, u.state, u.country
                ORDER BY total_points DESC LIMIT 50", $params),
            'sec' => $this->secondsUntilRocketDayReset(),
        ]);
    }
}
