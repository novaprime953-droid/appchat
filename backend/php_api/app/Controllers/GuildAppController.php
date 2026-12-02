<?php

namespace App\Controllers;

class GuildAppController extends RoomAppController
{
    public function index(bool $isPost, array $rs, array $user): array
    {
        $gid = (int) ($_POST['id'] ?? $_POST['guild_id'] ?? 0);
        if ($gid > 0) {
            $agency = $this->one('SELECT a.*, u.name AS owner_name FROM agencies a LEFT JOIN users u ON u.id = a.uid WHERE a.id = :id AND a.state != 0 LIMIT 1', [':id' => $gid]);
            if (!$agency) {
                return $this->fail($rs, 'agency_not_found', 404);
            }
            $member = $this->one('SELECT id, uid, agency_id AS gid, role, state FROM agency_members WHERE agency_id = :gid AND uid = :uid LIMIT 1', [
                ':gid' => $gid,
                ':uid' => (int) ($_POST['uid'] ?? $this->uid($user)),
            ]);
            $today = $this->one('SELECT COALESCE(SUM(gt.coins), 0) AS total FROM gift_transactions gt INNER JOIN agency_members am ON am.uid = gt.to_uid WHERE am.agency_id = :gid AND DATE(gt.created_at) = UTC_DATE()', [':gid' => $gid]);
            $week = $this->one('SELECT COALESCE(SUM(gt.coins), 0) AS total FROM gift_transactions gt INNER JOIN agency_members am ON am.uid = gt.to_uid WHERE am.agency_id = :gid AND gt.created_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 7 DAY)', [':gid' => $gid]);
            $total = $this->one('SELECT COALESCE(SUM(gt.coins), 0) AS total FROM gift_transactions gt INNER JOIN agency_members am ON am.uid = gt.to_uid WHERE am.agency_id = :gid', [':gid' => $gid]);
            return $this->ok($rs, [
                'guild' => $this->agencyResource($agency, true),
                'agency' => $this->agencyResource($agency, true),
                'userGuild' => $member,
                'today_earning' => (float) ($today['total'] ?? 0),
                'week_earning' => (float) ($week['total'] ?? 0),
                'total_earning' => (float) ($total['total'] ?? 0),
            ]);
        }
        $rows = $this->all('SELECT a.*, u.name AS owner_name FROM agencies a LEFT JOIN users u ON u.id = a.uid WHERE a.state != 0 ORDER BY a.id DESC LIMIT 50');
        return $this->ok($rs, ['list' => array_map(fn($a) => $this->agencyResource($a, true), $rows), 'guilds' => array_map(fn($a) => $this->agencyResource($a, true), $rows)]);
    }

    public function usersList(bool $isPost, array $rs, array $user): array
    {
        $gid = (int) ($_POST['id'] ?? $_POST['guild_id'] ?? 0);
        $page = max(1, (int) ($_POST['p'] ?? $_POST['page'] ?? 1));
        $limit = max(1, min(100, (int) ($_POST['limit'] ?? 50)));
        $offset = ($page - 1) * $limit;
        $rows = $this->all("SELECT u.*, am.id AS member_id, am.role AS guild_rule, am.state AS member_state
            FROM agency_members am INNER JOIN users u ON u.id = am.uid
            WHERE am.agency_id = :gid AND am.state = 9 ORDER BY am.id DESC LIMIT $limit OFFSET $offset", [':gid' => $gid]);
        $list = array_map(fn($u) => [
            'id' => (int) ($u['member_id'] ?? 0),
            'uid' => (int) $u['id'],
            'gid' => $gid,
            'rule' => (int) ($u['guild_rule'] ?? 5),
            'role' => (int) ($u['guild_rule'] ?? 5),
            'state' => (int) ($u['member_state'] ?? 9),
            'user' => $u,
        ], $rows);
        return $this->ok($rs, ['list' => $list]);
    }

    public function requestUsersList(bool $isPost, array $rs, array $user): array
    {
        $gid = (int) ($_POST['id'] ?? $_POST['guild_id'] ?? 0);
        $page = max(1, (int) ($_POST['p'] ?? $_POST['page'] ?? 1));
        $limit = max(1, min(100, (int) ($_POST['limit'] ?? 50)));
        $offset = ($page - 1) * $limit;
        $rows = $this->all("SELECT u.*, ar.id AS request_id, ar.agency_id, ar.state AS request_state, ar.created_at AS request_created_at, ar.updated_at AS request_updated_at
            FROM agency_requests ar INNER JOIN users u ON u.id = ar.uid
            WHERE ar.agency_id = :gid AND ar.state = 1 ORDER BY ar.id DESC LIMIT $limit OFFSET $offset", [':gid' => $gid]);
        $list = array_map(fn($r) => [
            'id' => (int) $r['request_id'],
            'uid' => (int) $r['id'],
            'gid' => (int) $r['agency_id'],
            'state' => (int) $r['request_state'],
            'rule' => 5,
            'user' => $r,
            'created_at' => $r['request_created_at'],
            'updated_at' => $r['request_updated_at'],
        ], $rows);
        return $this->ok($rs, ['list' => $list]);
    }

    public function rooms(bool $isPost, array $rs, array $user): array
    {
        $gid = (int) ($_POST['id'] ?? $_POST['guild_id'] ?? 0);
        $page = max(1, (int) ($_POST['p'] ?? $_POST['page'] ?? 1));
        $limit = max(1, min(100, (int) ($_POST['limit'] ?? 50)));
        $offset = ($page - 1) * $limit;
        $rows = $this->all("SELECT r.* FROM rooms r INNER JOIN agency_members am ON am.uid = r.uid WHERE am.agency_id = :gid ORDER BY r.updated_at DESC LIMIT $limit OFFSET $offset", [':gid' => $gid]);
        $rooms = array_map(fn($r) => $this->roomPayload($r, $this->uid($user)), $rows);
        return $this->ok($rs, ['rooms' => $rooms, 'list' => $rooms]);
    }

    public function search(bool $isPost, array $rs, array $user): array
    {
        $q = '%' . trim((string) ($_POST['search'] ?? $_POST['name'] ?? '')) . '%';
        $rows = $this->all('SELECT * FROM agencies WHERE state != 0 AND name LIKE :q ORDER BY id DESC LIMIT 30', [':q' => $q]);
        return $this->ok($rs, ['list' => array_map(fn($a) => $this->agencyResource($a, true), $rows)]);
    }

    public function addRequest(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $this->execute('INSERT INTO agency_requests (agency_id, uid, state, created_at, updated_at) VALUES (:agency_id, :uid, 1, :created_at, :updated_at)', [
            ':agency_id' => (int) ($_POST['id'] ?? $_POST['guild_id'] ?? 0),
            ':uid' => $uid,
            ':created_at' => $this->now(),
            ':updated_at' => $this->now(),
        ]);
        $this->invalidateUserCache($uid);
        return $this->ok($rs, ['requested' => true, 'user' => $this->publicUser($this->findUser($uid))]);
    }

    public function requestState(bool $isPost, array $rs, array $user): array
    {
        $requestId = (int) ($_POST['request_id'] ?? $_POST['id'] ?? 0);
        $targetUid = (int) ($_POST['touid'] ?? $_POST['uid'] ?? $_POST['user_id'] ?? 0);
        $gid = (int) ($_POST['guild_id'] ?? $_POST['agency_id'] ?? 0);
        if ($gid <= 0) {
            $agency = $this->one('SELECT id FROM agencies WHERE uid = :uid AND state != 0 ORDER BY id DESC LIMIT 1', [':uid' => $this->uid($user)]);
            $gid = (int) ($agency['id'] ?? 0);
        }
        $state = (int) ($_POST['state'] ?? 9);
        if ($requestId <= 0 && $gid > 0 && $targetUid > 0) {
            $reqByUser = $this->one('SELECT * FROM agency_requests WHERE agency_id = :gid AND uid = :uid AND state = 1 ORDER BY id DESC LIMIT 1', [
                ':gid' => $gid,
                ':uid' => $targetUid,
            ]);
            $requestId = (int) ($reqByUser['id'] ?? 0);
        }
        $req = $this->one('SELECT * FROM agency_requests WHERE id = :id', [':id' => $requestId]);
        if ($req) {
            $this->updateRows('UPDATE agency_requests SET state = :state, updated_at = :updated_at WHERE id = :id', [':state' => $state, ':updated_at' => $this->now(), ':id' => $requestId]);
            if ($state === 9) {
                $this->execute(
                    'INSERT INTO agency_members (agency_id, uid, role, state, joined_at)
                    VALUES (:agency_id, :uid, 5, 9, :joined_at)
                    ON DUPLICATE KEY UPDATE
                        state = 9',
                    [
                        ':agency_id' => (int) $req['agency_id'],
                        ':uid' => (int) $req['uid'],
                        ':joined_at' => $this->now(),
                    ]
                );
            } elseif ($state === 0) {
                $this->updateRows('UPDATE agency_members SET state = 0 WHERE agency_id = :agency_id AND uid = :uid', [':agency_id' => (int) $req['agency_id'], ':uid' => (int) $req['uid']]);
            }
            $this->invalidateUserCache((int) $req['uid']);
        } elseif ($gid > 0 && $targetUid > 0) {
            $this->updateRows('UPDATE agency_members SET state = :state WHERE agency_id = :agency_id AND uid = :uid', [
                ':state' => $state === 0 ? 0 : 9,
                ':agency_id' => $gid,
                ':uid' => $targetUid,
            ]);
            $this->invalidateUserCache($targetUid);
        }
        return $this->ok($rs, ['updated' => true]);
    }

    public function update(bool $isPost, array $rs, array $user): array
    {
        $gid = (int) ($_POST['id'] ?? $_POST['agency_id'] ?? 0);
        if ($gid <= 0) {
            $row = $this->one('SELECT id FROM agencies WHERE uid = :uid AND state != 0 ORDER BY id DESC LIMIT 1', [':uid' => $this->uid($user)]);
            $gid = (int) ($row['id'] ?? 0);
        }
        $agency = $this->one('SELECT * FROM agencies WHERE id = :id', [':id' => $gid]);
        if (!$agency || (int) $agency['uid'] !== $this->uid($user)) return $this->fail($rs, 'permission_denied', 403);
        $this->updateRows('UPDATE agencies SET name = COALESCE(:name, name), notice = COALESCE(:notice, notice), description = COALESCE(:description, description), icon = COALESCE(:icon, icon), updated_at = :updated_at WHERE id = :id', [
            ':name' => $_POST['name'] ?? null,
            ':notice' => $_POST['notice'] ?? null,
            ':description' => $_POST['description'] ?? null,
            ':icon' => $_POST['icon'] ?? null,
            ':updated_at' => $this->now(),
            ':id' => $gid,
        ]);
        $memberRows = $this->all('SELECT uid FROM agency_members WHERE agency_id = :id', [':id' => $gid]);
        $this->invalidateUserCache(array_map(fn($m) => (int) $m['uid'], $memberRows));
        return $this->ok($rs, ['agency' => $this->agencyResource($this->one('SELECT * FROM agencies WHERE id = :id', [':id' => $gid]), true)]);
    }
}
