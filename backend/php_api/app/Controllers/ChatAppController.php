<?php

namespace App\Controllers;

class ChatAppController extends AppChatController
{
    public function index(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        [$page, $limit, $offset] = $this->pagination(20);
        $rows = $this->all("SELECT
                c.id AS id,
                c.user_one AS user_one,
                c.user_two AS user_two,
                c.last_message_id AS last_message_id,
                c.created_at AS created_at,
                c.updated_at AS updated_at,
                fu.id AS from_user_id,
                m.id AS message_id,
                m.chat_id AS message_chat_id,
                m.uid AS message_uid,
                m.content AS message_content,
                m.image_url AS message_image_url,
                m.video_url AS message_video_url,
                m.voice_url AS message_voice_url,
                m.is_forwarded AS message_is_forwarded,
                m.is_view_once AS message_is_view_once,
                m.viewed_at AS message_viewed_at,
                m.state AS message_state,
                m.target_state AS message_target_state,
                m.created_at AS message_created_at,
                m.updated_at AS message_updated_at,
                COALESCE(unread.unread_count, 0) AS unread_count
            FROM conversations c
            LEFT JOIN messages m ON m.id = c.last_message_id
            INNER JOIN users fu ON fu.id = CASE WHEN c.user_one = :uid_case THEN c.user_two ELSE c.user_one END
            LEFT JOIN (
                SELECT chat_id, COUNT(*) AS unread_count
                FROM messages
                WHERE uid != :unread_uid AND target_state < 2 AND state != 0
                GROUP BY chat_id
            ) unread ON unread.chat_id = c.id
            WHERE c.user_one = :uid_one OR c.user_two = :uid_two
            ORDER BY COALESCE(m.created_at, c.updated_at) DESC
            LIMIT $limit OFFSET $offset", [':uid_case' => $uid, ':unread_uid' => $uid, ':uid_one' => $uid, ':uid_two' => $uid]);
        $rows = array_map(fn($row) => $this->conversationPayload($row, $uid), $rows);
        return $this->ok($rs, [
            'chats' => $rows,
            'list' => $rows,
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    public function getMessages(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        [$page, $limit, $offset] = $this->pagination(20);
        $chatId = (int) ($_POST['chat_id'] ?? $_POST['id'] ?? 0);
        $target = (int) ($_POST['touid'] ?? $_POST['uid2'] ?? $_POST['user_id'] ?? 0);
        if ($chatId <= 0 && $target > 0) {
            $chatId = $this->conversationId($uid, $target);
        }
        if ($chatId <= 0 || !$this->isConversationParticipant($chatId, $uid)) {
            return $this->fail($rs, 'invalid_chat');
        }
        $rows = $this->all("SELECT * FROM messages WHERE chat_id = :chat_id AND state != 0 ORDER BY id DESC LIMIT $limit OFFSET $offset", [':chat_id' => $chatId]);
        $messages = array_map(fn($m) => $this->messagePayload($m), $rows);
        return $this->ok($rs, [
            'messages' => $messages,
            'list' => $messages,
            'chat_id' => $chatId,
            'page' => $page,
            'limit' => $limit,
        ]);
    }

    public function sendMessage(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $target = (int) ($_POST['touid'] ?? $_POST['target_uid'] ?? $_POST['user_id'] ?? 0);
        $chatId = (int) ($_POST['chat_id'] ?? 0);
        if ($chatId <= 0 && $target > 0) {
            $chatId = $this->conversationId($uid, $target);
        }
        if ($chatId <= 0) {
            return $this->fail($rs, 'invalid_chat');
        }
        $conv = $this->one('SELECT * FROM conversations WHERE id = :id', [':id' => $chatId]);
        if (!$conv || !in_array($uid, [(int) $conv['user_one'], (int) $conv['user_two']], true)) {
            return $this->fail($rs, 'invalid_chat');
        }
        $other = (int) $conv['user_one'] === $uid ? (int) $conv['user_two'] : (int) $conv['user_one'];
        $isReadNow = $this->isUserActiveInChat($other, $chatId);
        $messageState = $isReadNow ? 2 : 1;
        $viewedAt = $isReadNow ? $this->now() : null;
        $id = $this->execute('INSERT INTO messages (chat_id, uid, content, image_url, video_url, voice_url, viewed_at, state, target_state, created_at, updated_at) VALUES (:chat_id, :uid, :content, :image_url, :video_url, :voice_url, :viewed_at, :state, :target_state, :created_at, :updated_at)', [
            ':chat_id' => $chatId,
            ':uid' => $uid,
            ':content' => (string) ($_POST['content'] ?? $_POST['message'] ?? ''),
            ':image_url' => (string) ($_POST['image_url'] ?? ''),
            ':video_url' => (string) ($_POST['video_url'] ?? ''),
            ':voice_url' => (string) ($_POST['voice_url'] ?? ''),
            ':viewed_at' => $viewedAt,
            ':state' => $messageState,
            ':target_state' => $messageState,
            ':created_at' => $this->now(),
            ':updated_at' => $this->now(),
        ]);
        $this->updateRows('UPDATE conversations SET last_message_id = :mid, updated_at = :updated_at WHERE id = :id', [':mid' => $id, ':updated_at' => $this->now(), ':id' => $chatId]);
        $msg = $this->messagePayload($this->one('SELECT * FROM messages WHERE id = :id', [':id' => $id]));
        $this->publishSocket('user', 'privateMessage', [
            'type' => 'message',
            'chat_id' => $chatId,
            'message' => $msg,
        ], $other);
        $sender = $this->publicUser($this->findUser($uid), $other, false);
        $senderName = (string) ($sender['name'] ?? ('User ' . $uid));
        $body = trim((string) ($_POST['content'] ?? $_POST['message'] ?? ''));
        if ($body === '') {
            $body = !empty($_POST['image_url']) ? 'Sent you an image' : (!empty($_POST['voice_url']) ? 'Sent you a voice message' : 'Sent you a message');
        }
        $this->notifyUser(
            $other,
            'private_message',
            $uid,
            (int) $id,
            'message',
            $senderName,
            $body,
            $sender['avatar']['network'] ?? null,
            ['chat_id' => $chatId, 'message_id' => (int) $id]
        );
        return $this->ok($rs, ['isReadNow'=>$isReadNow,'message' => $msg, 'chat_id' => $chatId]);
    }

    public function delete(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $messageId = (int) ($_POST['id'] ?? $_POST['msgID'] ?? $_POST['messageID'] ?? 0);
        $message = $this->one('SELECT * FROM messages WHERE id = :id AND uid = :uid AND state != 0', [':id' => $messageId, ':uid' => $uid]);
        if (!$message) {
            return $this->ok($rs, ['deleted' => true]);
        }
        $chatId = (int) $message['chat_id'];
        $conv = $this->one('SELECT * FROM conversations WHERE id = :id', [':id' => $chatId]);
        $this->updateRows('UPDATE messages SET state = 0, updated_at = :updated_at WHERE id = :id AND uid = :uid', [
            ':updated_at' => $this->now(),
            ':id' => $messageId,
            ':uid' => $uid,
        ]);
        $last = $this->one('SELECT * FROM messages WHERE chat_id = :chat_id AND state != 0 ORDER BY id DESC LIMIT 1', [':chat_id' => $chatId]);
        $this->updateRows('UPDATE conversations SET last_message_id = :last_message_id, updated_at = :updated_at WHERE id = :id', [
            ':last_message_id' => $last ? (int) $last['id'] : null,
            ':updated_at' => $this->now(),
            ':id' => $chatId,
        ]);
        $lastPayload = $last ? $this->messagePayload($last) : $this->deletedMessageFallback($message);
        if ($conv) {
            $other = (int) $conv['user_one'] === $uid ? (int) $conv['user_two'] : (int) $conv['user_one'];
            $socketLastPayload = $lastPayload;
            $socketLastPayload['uid'] = $uid;
            $socketLastPayload['user'] = $this->publicUser($this->findUser($uid));
            $this->publishSocket('user', 'privateMessage', [
                'type' => 'deleteMessage',
                'messageID' => $messageId,
                'chat_id' => $chatId,
                'last_message' => $socketLastPayload,
            ], $other);
        }
        return $this->ok($rs, ['deleted' => true, 'messageID' => $messageId, 'chat_id' => $chatId, 'last_message' => $lastPayload]);
    }

    public function addReaction(bool $isPost, array $rs, array $user): array
    {
        $mid = (int) ($_POST['id'] ?? $_POST['message_id'] ?? 0);
        $emoji = (string) ($_POST['emoji'] ?? '');
        $uid = $this->uid($user);
        $isDelete = (int) ($_POST['isDelete'] ?? $_POST['delete'] ?? 0) === 1;
        $message = $this->one('SELECT * FROM messages WHERE id = :id AND state != 0', [':id' => $mid]);
        if (!$message) {
            return $this->fail($rs, 'message_not_found', 404);
        }
        if ($isDelete) {
            $this->updateRows('DELETE FROM message_reactions WHERE message_id = :message_id AND uid = :uid', [
                ':message_id' => $mid,
                ':uid' => $uid,
            ]);
        } else {
            $this->execute('REPLACE INTO message_reactions (message_id, uid, emoji, created_at) VALUES (:message_id, :uid, :emoji, :created_at)', [
                ':message_id' => $mid,
                ':uid' => $uid,
                ':emoji' => $emoji,
                ':created_at' => $this->now(),
            ]);
        }
        $chat = $this->messagePayload($this->one('SELECT * FROM messages WHERE id = :id', [':id' => $mid]));
        $payload = [
            'type' => 'reactions',
            'msgID' => $mid,
            'chat' => $chat,
            'reactions' => $chat['reactions'] ?? [],
        ];
        $conv = $this->one('SELECT * FROM conversations WHERE id = :id', [':id' => (int) $message['chat_id']]);
        if ($conv) {
            $other = (int) $conv['user_one'] === $uid ? (int) $conv['user_two'] : (int) $conv['user_one'];
            $socketPayload = $payload;
            $socketPayload['chat']['id'] = (int) $message['chat_id'];
            $this->publishSocket('user', 'privateMessage', $socketPayload, $other);
        }
        return $this->ok($rs, ['updated' => true, 'reactions' => $payload['reactions'], 'chat' => $chat]);
    }

    public function openOnlineChat(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $chatId = (int) ($_POST['chat_id'] ?? $_POST['id'] ?? 0);
        $target = (int) ($_POST['touid'] ?? $_POST['uid2'] ?? $_POST['user_id'] ?? 0);
        if ($chatId <= 0 && $target > 0) {
            $chatId = $this->conversationId($uid, $target);
        }
        if ($chatId <= 0 || !$this->isConversationParticipant($chatId, $uid)) {
            return $this->fail($rs, 'invalid_chat');
        }
        $this->redisSet($this->activeChatKey($uid), $chatId, 60 * 60 * 8);
        $state = $this->markIncomingMessagesRead($chatId, $uid);
        if ($state['message_ids']) {
            $this->publishMessageState($chatId, $state['message_ids'], $state['sender_ids']);
        }
        return $this->ok($rs, ['opened' => true, 'chat_id' => $chatId, 'message_ids' => $state['message_ids'], 'unread_count' => 0]);
    }

    public function closeOnlineChat(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $chatId = (int) ($_POST['chat_id'] ?? $_POST['id'] ?? 0);
        $active = (int) ($this->redisGet($this->activeChatKey($uid)) ?? 0);
        if ($chatId <= 0 || $active === $chatId) {
            $this->redisDelete($this->activeChatKey($uid));
        }
        return $this->ok($rs, ['closed' => true, 'chat_id' => $chatId]);
    }

    private function conversationId(int $uid, int $target): int
    {
        $one = min($uid, $target);
        $two = max($uid, $target);
        $row = $this->one('SELECT id FROM conversations WHERE user_one = :one AND user_two = :two', [':one' => $one, ':two' => $two]);
        if ($row) return (int) $row['id'];
        return $this->execute('INSERT INTO conversations (user_one, user_two, created_at, updated_at) VALUES (:one, :two, :created_at, :updated_at)', [
            ':one' => $one,
            ':two' => $two,
            ':created_at' => $this->now(),
            ':updated_at' => $this->now(),
        ]);
    }

    private function conversationPayload(array $row, int $uid): array
    {
        $targetId = (int) $row['from_user_id'];
        $lastMessage = null;
        if (!empty($row['message_id'])) {
            $lastMessage = $this->messagePayload([
                'id' => (int) $row['message_id'],
                'chat_id' => (int) $row['message_chat_id'],
                'uid' => (int) $row['message_uid'],
                'content' => $row['message_content'],
                'image_url' => $row['message_image_url'],
                'video_url' => $row['message_video_url'],
                'voice_url' => $row['message_voice_url'],
                'is_forwarded' => (int) $row['message_is_forwarded'],
                'is_view_once' => (int) $row['message_is_view_once'],
                'viewed_at' => $row['message_viewed_at'],
                'state' => (int) $row['message_state'],
                'target_state' => (int) $row['message_target_state'],
                'created_at' => $row['message_created_at'],
                'updated_at' => $row['message_updated_at'],
            ]);
        }
        $fromUser = $this->publicUser($this->findUser($targetId), $uid);
        return [
            'id' => (int) $row['id'],
            'owner_uid' => (int) $uid,
            'title' => $fromUser['name'] ?? null,
            'type' => 0,
            'state' => 9,
            'target_id' => $targetId,
            'img' => $fromUser['avatar']['network'] ?? null,
            'auto_delete' => 0,
            'pin' => 0,
            'unread_count' => (int) ($row['unread_count'] ?? 0),
            'fromUser' => $fromUser,
            'last_message' => $lastMessage,
        ];
    }

    private function activeChatKey(int $uid): string
    {
        return "private_chat:$uid:active";
    }

    private function pagination(int $defaultLimit = 20, int $maxLimit = 50): array
    {
        $page = max(1, (int) ($_POST['p'] ?? $_POST['page'] ?? 1));
        $limit = max(1, min($maxLimit, (int) ($_POST['limit'] ?? $defaultLimit)));
        $offset = ($page - 1) * $limit;
        return [$page, $limit, $offset];
    }

    private function isUserActiveInChat(int $uid, int $chatId): bool
    {
        if ($uid <= 0 || $chatId <= 0) {
            return false;
        }
        return (int) ($this->redisGet($this->activeChatKey($uid)) ?? 0) === $chatId;
    }

    private function isConversationParticipant(int $chatId, int $uid): bool
    {
        return (bool) $this->one('SELECT 1 FROM conversations WHERE id = :id AND (user_one = :uid_one OR user_two = :uid_two) LIMIT 1', [
            ':id' => $chatId,
            ':uid_one' => $uid,
            ':uid_two' => $uid,
        ]);
    }

    private function markIncomingMessagesRead(int $chatId, int $uid): array
    {
        $rows = $this->all('SELECT id, uid FROM messages WHERE chat_id = :chat_id AND uid != :uid AND target_state < 2 AND state != 0', [
            ':chat_id' => $chatId,
            ':uid' => $uid,
        ]);
        $ids = array_map(fn($row) => (int) $row['id'], $rows);
        $senderIds = array_values(array_unique(array_map(fn($row) => (int) $row['uid'], $rows)));
        if ($ids) {
            $this->updateRows('UPDATE messages
                SET state = 2, target_state = 2, viewed_at = COALESCE(viewed_at, :viewed_at), updated_at = :updated_at
                WHERE chat_id = :chat_id AND uid != :uid AND target_state < 2 AND state != 0', [
                ':viewed_at' => $this->now(),
                ':updated_at' => $this->now(),
                ':chat_id' => $chatId,
                ':uid' => $uid,
            ]);
        }
        return ['message_ids' => $ids, 'sender_ids' => $senderIds];
    }

    private function publishMessageState(int $chatId, array $messageIds, array $toUids): void
    {
        $messageIds = array_values(array_unique(array_map('intval', $messageIds)));
        if (!$messageIds) {
            return;
        }
        $payload = [
            'type' => 'messageState',
            'chat_id' => $chatId,
            'message_ids' => $messageIds,
            'state' => 2,
            'target_state' => 2,
        ];
        foreach (array_values(array_unique(array_map('intval', $toUids))) as $toUid) {
            if ($toUid > 0) {
                $this->publishSocket('user', 'privateMessage', $payload, $toUid);
            }
        }
    }

    private function messagePayload(?array $m): array
    {
        if (!$m) return [];
        $reactions = $this->all('SELECT uid, emoji FROM message_reactions WHERE message_id = :id', [':id' => (int) $m['id']]);
        return [
            'id' => (int) $m['id'],
            'chat_id' => (int) $m['chat_id'],
            'uid' => (int) $m['uid'],
            'content' => $m['content'],
            'image_url' => $m['image_url'],
            'video_url' => $m['video_url'],
            'voice_url' => $m['voice_url'],
            'is_forwarded' => (int) $m['is_forwarded'],
            'is_view_once' => (int) $m['is_view_once'],
            'viewed_at' => $m['viewed_at'],
            'state' => (int) $m['state'],
            'target_state' => (int) $m['target_state'],
            'user' => $this->publicUser($this->findUser((int) $m['uid'])),
            'created_at' => $m['created_at'],
            'updated_at' => $m['updated_at'],
            'reactions' => $reactions,
            'reply_to' => null,
            'card' => null,
        ];
    }

    private function deletedMessageFallback(array $m): array
    {
        return [
            'id' => (int) $m['id'],
            'chat_id' => (int) $m['chat_id'],
            'uid' => (int) $m['uid'],
            'content' => $m['content'],
            'image_url' => $m['image_url'],
            'video_url' => $m['video_url'],
            'voice_url' => $m['voice_url'],
            'is_forwarded' => (int) $m['is_forwarded'],
            'is_view_once' => (int) $m['is_view_once'],
            'viewed_at' => $m['viewed_at'],
            'state' => 0,
            'target_state' => (int) $m['target_state'],
            'user' => $this->publicUser($this->findUser((int) $m['uid'])),
            'created_at' => $m['created_at'],
            'updated_at' => $this->now(),
            'reactions' => [],
            'reply_to' => null,
            'card' => null,
        ];
    }
}
