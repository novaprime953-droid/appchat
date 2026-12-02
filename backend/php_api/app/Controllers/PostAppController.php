<?php

namespace App\Controllers;

class PostAppController extends AppChatController
{
    public function index(bool $isPost, array $rs, array $user): array
    {
        $uid = (int) ($_POST['touid'] ?? 0);
        $params = [':viewer' => $this->uid($user)];
        $where = 'p.state = 9';
        if ($uid > 0) {
            $where .= ' AND p.uid = :uid';
            $params[':uid'] = $uid;
        }
        $rows = $this->all("SELECT p.*, EXISTS(SELECT 1 FROM post_likes pl WHERE pl.post_id = p.id AND pl.uid = :viewer) AS liked
            FROM posts p WHERE $where ORDER BY p.id DESC LIMIT 50", $params);
        return $this->ok($rs, ['posts' => array_map(fn($p) => $this->postPayload($p), $rows), 'list' => array_map(fn($p) => $this->postPayload($p), $rows)]);
    }

    public function add(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $id = $this->execute('INSERT INTO posts (uid, title, description, url, state, like_count, comment_count, created_at, updated_at) VALUES (:uid, :title, :description, :url, 9, 0, 0, :created_at, :updated_at)', [
            ':uid' => $uid,
            ':title' => (string) ($_POST['title'] ?? ''),
            ':description' => (string) ($_POST['description'] ?? ''),
            ':url' => (string) ($_POST['url'] ?? ''),
            ':created_at' => $this->now(),
            ':updated_at' => $this->now(),
        ]);
        $this->updateRows('UPDATE users SET posts_count = posts_count + 1 WHERE id = :uid', [':uid' => $uid]);
        $this->invalidateUserCache($uid);
        return $this->ok($rs, ['post' => $this->postPayload($this->one('SELECT * FROM posts WHERE id = :id', [':id' => $id]))]);
    }

    public function like(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $postId = (int) ($_POST['id'] ?? $_POST['post_id'] ?? 0);
        $post = $this->one('SELECT id, uid FROM posts WHERE id = :id AND state = 9 LIMIT 1', [':id' => $postId]);
        $exists = $this->one('SELECT 1 FROM post_likes WHERE post_id = :post_id AND uid = :uid', [':post_id' => $postId, ':uid' => $uid]);
        if ($exists) {
            $this->transaction(function () use ($postId, $uid) {
                $this->updateRows('DELETE FROM post_likes WHERE post_id = :post_id AND uid = :uid', [':post_id' => $postId, ':uid' => $uid]);
                $this->updateRows('UPDATE posts SET like_count = GREATEST(0, like_count - 1) WHERE id = :post_id', [':post_id' => $postId]);
            });
        } else {
            $this->transaction(function () use ($postId, $uid) {
                $this->execute('INSERT INTO post_likes (post_id, uid, created_at) VALUES (:post_id, :uid, :created_at)', [':post_id' => $postId, ':uid' => $uid, ':created_at' => $this->now()]);
                $this->updateRows('UPDATE posts SET like_count = like_count + 1 WHERE id = :post_id', [':post_id' => $postId]);
            });
            if ($post && (int) $post['uid'] !== $uid) {
                $this->notifyPostOwner((int) $post['uid'], $uid, $postId, 'liked your post', ['interaction' => 'like']);
            }
        }
        return $this->ok($rs, ['like' => $exists ? 0 : 1]);
    }

    public function getComments(bool $isPost, array $rs, array $user): array
    {
        $postId = (int) ($_POST['id'] ?? $_POST['post_id'] ?? 0);
        $rows = $this->all('SELECT c.*, EXISTS(SELECT 1 FROM comment_likes cl WHERE cl.comment_id = c.id AND cl.uid = :uid) AS liked FROM comments c WHERE c.post_id = :post_id AND c.state = 9 ORDER BY c.id DESC LIMIT 100', [':post_id' => $postId, ':uid' => $this->uid($user)]);
        return $this->ok($rs, ['comments' => array_map(fn($c) => $this->commentPayload($c), $rows), 'list' => array_map(fn($c) => $this->commentPayload($c), $rows)]);
    }

    public function comment(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $postId = (int) ($_POST['id'] ?? $_POST['post_id'] ?? 0);
        $content = (string) ($_POST['comment'] ?? $_POST['content'] ?? '');
        $id = $this->transaction(function () use ($postId, $uid, $content) {
            $id = $this->execute('INSERT INTO comments (post_id, uid, content, state, like_count, created_at, updated_at) VALUES (:post_id, :uid, :content, 9, 0, :created_at, :updated_at)', [
                ':post_id' => $postId,
                ':uid' => $uid,
                ':content' => $content,
                ':created_at' => $this->now(),
                ':updated_at' => $this->now(),
            ]);
            $this->updateRows('UPDATE posts SET comment_count = comment_count + 1 WHERE id = :post_id', [':post_id' => $postId]);
            return $id;
        });
        $post = $this->one('SELECT id, uid FROM posts WHERE id = :id AND state = 9 LIMIT 1', [':id' => $postId]);
        if ($post && (int) $post['uid'] !== $uid) {
            $this->notifyPostOwner((int) $post['uid'], $uid, $postId, 'commented on your post', ['interaction' => 'comment', 'comment_id' => $id]);
        }
        return $this->ok($rs, ['comment' => $this->commentPayload($this->one('SELECT * FROM comments WHERE id = :id', [':id' => $id]))]);
    }

    public function commentLike(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $commentId = (int) ($_POST['id'] ?? $_POST['comment_id'] ?? 0);
        $comment = $this->one('SELECT c.id, c.post_id, p.uid AS post_uid FROM comments c INNER JOIN posts p ON p.id = c.post_id WHERE c.id = :id AND c.state = 9 AND p.state = 9 LIMIT 1', [':id' => $commentId]);
        $exists = $this->one('SELECT 1 FROM comment_likes WHERE comment_id = :comment_id AND uid = :uid', [':comment_id' => $commentId, ':uid' => $uid]);
        if ($exists) {
            $this->transaction(function () use ($commentId, $uid) {
                $this->updateRows('DELETE FROM comment_likes WHERE comment_id = :comment_id AND uid = :uid', [':comment_id' => $commentId, ':uid' => $uid]);
                $this->updateRows('UPDATE comments SET like_count = GREATEST(0, like_count - 1) WHERE id = :comment_id', [':comment_id' => $commentId]);
            });
        } else {
            $this->transaction(function () use ($commentId, $uid) {
                $this->execute('INSERT INTO comment_likes (comment_id, uid, created_at) VALUES (:comment_id, :uid, :created_at)', [':comment_id' => $commentId, ':uid' => $uid, ':created_at' => $this->now()]);
                $this->updateRows('UPDATE comments SET like_count = like_count + 1 WHERE id = :comment_id', [':comment_id' => $commentId]);
            });
            if ($comment && (int) $comment['post_uid'] !== $uid) {
                $this->notifyPostOwner((int) $comment['post_uid'], $uid, (int) $comment['post_id'], 'liked a comment on your post', ['interaction' => 'comment_like', 'comment_id' => $commentId]);
            }
        }
        return $this->ok($rs, ['like' => $exists ? 0 : 1]);
    }

    public function deleteComment(bool $isPost, array $rs, array $user): array
    {
        $comment = $this->one('SELECT id, post_id, state FROM comments WHERE id = :id AND uid = :uid', [':id' => (int) ($_POST['id'] ?? 0), ':uid' => $this->uid($user)]);
        if ($comment && (int) $comment['state'] === 9) {
            $this->transaction(function () use ($comment) {
                $this->updateRows('UPDATE comments SET state = 0 WHERE id = :id', [':id' => (int) $comment['id']]);
                $this->updateRows('UPDATE posts SET comment_count = GREATEST(0, comment_count - 1) WHERE id = :post_id', [':post_id' => (int) $comment['post_id']]);
            });
        }
        return $this->ok($rs, ['deleted' => true]);
    }

    private function postPayload(?array $p): array
    {
        if (!$p) return [];
        return [
            'id' => (int) $p['id'],
            'uid' => (int) $p['uid'],
            'title' => $p['title'],
            'url' => $p['url'],
            'like_count' => (int) ($p['like_count'] ?? 0),
            'comment_count' => (int) ($p['comment_count'] ?? 0),
            'like' => (int) ($p['liked'] ?? 0),
            'state' => (int) $p['state'],
            'description' => $p['description'],
            'created_at' => $p['created_at'],
            'updated_at' => $p['updated_at'],
            'user' => $this->publicUser($this->findUser((int) $p['uid'])),
        ];
    }

    private function commentPayload(?array $c): array
    {
        if (!$c) return [];
        return [
            'id' => (int) $c['id'],
            'post_id' => (int) $c['post_id'],
            'uid' => (int) $c['uid'],
            'content' => $c['content'],
            'like_count' => (int) ($c['like_count'] ?? 0),
            'like' => (int) ($c['liked'] ?? 0),
            'created_at' => $c['created_at'],
            'user' => $this->publicUser($this->findUser((int) $c['uid'])),
        ];
    }

    private function notifyPostOwner(int $ownerUid, int $senderUid, int $postId, string $action, array $data = []): void
    {
        $sender = $this->publicUser($this->findUser($senderUid), $ownerUid, false);
        $senderName = (string) ($sender['name'] ?? ('User ' . $senderUid));
        $this->notifyUser(
            $ownerUid,
            'post_interaction',
            $senderUid,
            $postId,
            'post',
            'Post interaction',
            $senderName . ' ' . $action,
            $sender['avatar']['network'] ?? null,
            array_merge(['post_id' => $postId], $data)
        );
    }
}
