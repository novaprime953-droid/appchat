<?php

namespace App\Controllers;

class NotificationAppController extends AppChatController
{
    public function index(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $page = max(1, (int) ($_POST['p'] ?? $_POST['page'] ?? 1));
        $limit = max(1, min(50, (int) ($_POST['limit'] ?? 20)));
        $offset = ($page - 1) * $limit;
        $types = $this->requestedTypes();
        $params = [':uid' => $uid];
        $where = '(receiver_uid = :uid OR uid = :uid OR uid IS NULL) AND state != 0';
        if ($types) {
            $placeholders = [];
            foreach ($types as $i => $type) {
                $key = ':type' . $i;
                $placeholders[] = $key;
                $params[$key] = $type;
            }
            $where .= ' AND `type` IN (' . implode(',', $placeholders) . ')';
        }
        $rows = $this->all("SELECT * FROM notifications WHERE $where ORDER BY id DESC LIMIT $limit OFFSET $offset", $params);
        $markIds = [];
        foreach ($rows as $row) {
            $ownerUid = (int) ($row['receiver_uid'] ?? $row['uid'] ?? 0);
            if ($ownerUid === $uid && empty($row['read_at'])) {
                $markIds[] = (int) $row['id'];
            }
        }

        $list = array_map(fn($row) => $this->notificationPayload($row), $rows);

        if ($markIds) {
            $readAt = $this->now();
            $markParams = [
                ':uid' => $uid,
                ':read_at' => $readAt,
                ':updated_at' => $readAt,
            ];
            $placeholders = [];
            foreach (array_values(array_unique($markIds)) as $i => $id) {
                $key = ':id' . $i;
                $placeholders[] = $key;
                $markParams[$key] = $id;
            }
            $this->updateRows('UPDATE notifications
                SET read_at = COALESCE(read_at, :read_at), updated_at = :updated_at
                WHERE (receiver_uid = :uid OR uid = :uid)
                  AND id IN (' . implode(',', $placeholders) . ')
                  AND read_at IS NULL', $markParams);
        }

        $unread = (int) ($this->one('SELECT COUNT(*) c FROM notifications WHERE (receiver_uid = :uid OR uid = :uid) AND state != 0 AND read_at IS NULL', [':uid' => $uid])['c'] ?? 0);
        return $this->ok($rs, [
            'list' => $list,
            'page' => $page,
            'limit' => $limit,
            'unread_count' => $unread,
        ]);
    }

    public function settings(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        return $this->ok($rs, ['settings' => $this->settingsPayload($uid)]);
    }

    public function unreadCount(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $unread = (int) ($this->one('SELECT COUNT(*) c FROM notifications WHERE (receiver_uid = :uid OR uid = :uid) AND state != 0 AND read_at IS NULL', [':uid' => $uid])['c'] ?? 0);
        return $this->ok($rs, ['unread_count' => $unread]);
    }

    public function updateSettings(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $incoming = $_POST['settings'] ?? null;
        if (is_string($incoming)) {
            $decoded = json_decode($incoming, true);
            $incoming = is_array($decoded) ? $decoded : null;
        }
        if (!is_array($incoming)) {
            $incoming = $_POST;
        }
        foreach ($this->notificationTypes() as $type) {
            if (!array_key_exists($type, $incoming)) {
                continue;
            }
            $enabled = (int) filter_var($incoming[$type], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($enabled !== 1) {
                $enabled = (int) $incoming[$type] === 1 ? 1 : 0;
            }
            $this->execute('INSERT INTO user_notification_settings (uid, type, push_enabled, created_at, updated_at)
                VALUES (:uid, :type, :push_enabled, :created_at, :updated_at)
                ON DUPLICATE KEY UPDATE push_enabled = VALUES(push_enabled), updated_at = VALUES(updated_at)', [
                ':uid' => $uid,
                ':type' => $type,
                ':push_enabled' => $enabled,
                ':created_at' => $this->now(),
                ':updated_at' => $this->now(),
            ]);
        }
        return $this->ok($rs, ['settings' => $this->settingsPayload($uid)]);
    }

    private function settingsPayload(int $uid): array
    {
        $rows = $this->all('SELECT type, push_enabled FROM user_notification_settings WHERE uid = :uid', [':uid' => $uid]);
        $settings = array_fill_keys($this->notificationTypes(), true);
        foreach ($rows as $row) {
            $type = (string) ($row['type'] ?? '');
            if (array_key_exists($type, $settings)) {
                $settings[$type] = (int) $row['push_enabled'] === 1;
            }
        }
        return $settings;
    }

    private function requestedTypes(): array
    {
        $raw = $_POST['type'] ?? $_POST['types'] ?? '';
        if (is_array($raw)) {
            $types = $raw;
        } else {
            $types = preg_split('/\s*,\s*/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        $allowed = $this->notificationTypes();
        $legacy = [
            'lives_start' => 'live_started',
            'profile_follow' => 'new_follower',
            'comments_add' => 'post_interaction',
            'comments_like' => 'post_interaction',
            'comments_replay' => 'post_interaction',
            'videos_like' => 'post_interaction',
            'gifts' => 'store_item_or_vip',
        ];
        $result = [];
        foreach ($types as $type) {
            $type = trim((string) $type);
            if (isset($legacy[$type])) {
                $type = $legacy[$type];
            }
            if (in_array($type, $allowed, true)) {
                $result[] = $type;
            }
        }
        return array_values(array_unique($result));
    }
}
