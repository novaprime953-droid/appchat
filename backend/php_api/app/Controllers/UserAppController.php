<?php

namespace App\Controllers;

class UserAppController extends AppChatController
{
    public function index(bool $isPost, array $rs, array $user): array
    {
        $target = (int) ($_POST['id'] ?? $_POST['user_id'] ?? $_POST['touid'] ?? $this->uid($user));
        $row = $this->findUser($target);
        if (!$row) {
            return $this->fail($rs, 'user_not_found', 404);
        }
        if ($target !== $this->uid($user)) {
            $visitor = $this->uid($user);
            $visitedToday = $this->all( 'SELECT id FROM profile_visits WHERE uid = :uid AND visitor_uid = :visitor_uid AND created_at >= CURRENT_DATE() AND created_at < DATE_ADD(CURRENT_DATE(), INTERVAL 1 DAY) LIMIT 1',[':uid' => $target, ':visitor_uid' => $visitor,]);

            if (empty($visitedToday)) {
                $this->transaction(function () use ($target, $visitor) {
                    $this->execute('INSERT INTO profile_visits (uid, visitor_uid, created_at) VALUES (:uid, :visitor_uid, :created_at)', [
                        ':uid' => $target,
                        ':visitor_uid' => $visitor,
                        ':created_at' => $this->now(),
                    ]);
                    $this->updateRows('UPDATE users SET visiters_count = visiters_count + 1, view_count = view_count + 1 WHERE id = :uid', [':uid' => $target]);
                });
            }
            $this->invalidateUserCache($target);
            $row = $this->findUser($target);
        }
        return $this->ok($rs, ['user' => $this->publicUser($row, $this->uid($user)), 'profile' => $this->publicUser($row, $this->uid($user))]);
    }

    public function search(bool $isPost, array $rs, array $user): array
    {
        $search = trim((string) ($_POST['search'] ?? ''));
        $page = max(1, (int) ($_POST['p'] ?? $_POST['page'] ?? 1));
        $limit = max(1, min(100, (int) ($_POST['limit'] ?? 30)));
        $offset = ($page - 1) * $limit;
        $params = [];
        $where = 'state != 0';
        if ($search !== '') {
            $where .= ' AND (id LIKE :q OR username LIKE :q OR name LIKE :q)';
            $params[':q'] = "%$search%";
        }
        $rows = $this->all("SELECT * FROM users WHERE $where ORDER BY id DESC LIMIT $limit OFFSET $offset", $params);
        $users = array_values(array_filter(array_map(fn($r) => $this->publicUser($r, $this->uid($user),false), $rows)));
        return $this->ok($rs, ['list' => $users]);
    }

    public function attention(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $target = (int) ($_POST['id'] ?? $_POST['touid'] ?? $_POST['user_id'] ?? 0);
        if ($uid <= 0 || $target <= 0 || $uid === $target) {
            return $this->fail($rs, 'invalid_request');
        }
        $exists = $this->one('SELECT id FROM user_relations WHERE uid = :uid AND target_uid = :target AND type = "follow"', [':uid' => $uid, ':target' => $target]);
        if ($exists) {
            $this->transaction(function () use ($exists, $uid, $target) {
                $this->updateRows('DELETE FROM user_relations WHERE id = :id', [':id' => (int) $exists['id']]);
                $this->updateRows('UPDATE users SET following_count = GREATEST(0, following_count - 1) WHERE id = :uid', [':uid' => $uid]);
                $this->updateRows('UPDATE users SET followers_count = GREATEST(0, followers_count - 1) WHERE id = :target', [':target' => $target]);
            });
            $this->invalidateUserCache([$uid, $target]);
            return $this->ok($rs, ['button' => $this->relationButton($uid, $target), 'following' => false, 'user' => $this->publicUser($this->findUser($target), $uid)]);
        }
        $this->transaction(function () use ($uid, $target) {
            $this->execute('INSERT INTO user_relations (uid, target_uid, type, created_at) VALUES (:uid, :target, "follow", :created_at)', [
                ':uid' => $uid,
                ':target' => $target,
                ':created_at' => $this->now(),
            ]);
            $this->updateRows('UPDATE users SET following_count = following_count + 1 WHERE id = :uid', [':uid' => $uid]);
            $this->updateRows('UPDATE users SET followers_count = followers_count + 1 WHERE id = :target', [':target' => $target]);
        });
        $this->invalidateUserCache([$uid, $target]);
        $sender = $this->publicUser($this->findUser($uid), $target, false);
        $senderName = (string) ($sender['name'] ?? ('User ' . $uid));
        $this->notifyUser(
            $target,
            'new_follower',
            $uid,
            $uid,
            'user',
            'New follower',
            $senderName . ' started following you',
            $sender['avatar']['network'] ?? null,
            ['user_id' => $uid]
        );
        return $this->ok($rs, ['button' => $this->relationButton($uid, $target), 'following' => true, 'user' => $this->publicUser($this->findUser($target), $uid)]);
    }

    public function myMedals(bool $isPost, array $rs, array $user): array
    {
        return $this->ok($rs, ['medals' => $this->userMedals($this->uid($user))]);
    }

    public function useMedals(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $medalId = (int) ($_POST['id'] ?? $_POST['medal_id'] ?? 0);
        $this->updateRows('UPDATE user_medals SET is_used = 0 WHERE uid = :uid', [':uid' => $uid]);
        if ($medalId > 0) {
            $this->updateRows('UPDATE user_medals SET is_used = 1 WHERE uid = :uid AND medal_id = :medal_id', [':uid' => $uid, ':medal_id' => $medalId]);
        }
        $this->invalidateUserCache($uid);
        return $this->ok($rs, ['updated' => true, 'user' => $this->publicUser($this->findUser($uid))]);
    }

    public function getProfileVisit(bool $isPost, array $rs, array $user): array
    {
        $rows = $this->all('SELECT u.* FROM profile_visits pv INNER JOIN users u ON u.id = pv.visitor_uid WHERE pv.uid = :uid ORDER BY pv.id DESC LIMIT 50', [':uid' => $this->uid($user)]);
        return $this->ok($rs, ['list' => array_map(fn($r) => $this->publicUser($r, $this->uid($user),false), $rows)]);
    }

    public function getUsersAttention(bool $isPost, array $rs, array $user): array
    {
        $type = (string) ($_POST['state'] ?? 'following');
        if ($type === 'follower') {
            $rows = $this->all('SELECT u.* FROM user_relations r INNER JOIN users u ON u.id = r.uid WHERE r.target_uid = :uid AND r.type = "follow"', [':uid' => $this->uid($user)]);
        } else {
            $rows = $this->all('SELECT u.* FROM user_relations r INNER JOIN users u ON u.id = r.target_uid WHERE r.uid = :uid AND r.type = "follow"', [':uid' => $this->uid($user)]);
        }
        return $this->ok($rs, ['list' => array_map(fn($r) => $this->publicUser($r, $this->uid($user),false), $rows)]);
    }
}
