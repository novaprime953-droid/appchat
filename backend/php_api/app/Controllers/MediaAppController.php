<?php

namespace App\Controllers;

use App\Services\ImageStorageService;

class MediaAppController extends AppChatController
{
    public function videoCreate(bool $isPost, array $rs, array $user): array
    {
        $id = $this->execute('INSERT INTO videos (uid, description, url, thum, gif, multi_url, duration, width, height, state, created_at, updated_at) VALUES (:uid, :description, :url, :thum, :gif, :multi_url, :duration, :width, :height, 1, :created_at, :updated_at)', [
            ':uid' => $this->uid($user),
            ':description' => (string) ($_POST['description'] ?? ''),
            ':url' => (string) ($_POST['url'] ?? $_POST['video'] ?? ''),
            ':thum' => (string) ($_POST['thum'] ?? ''),
            ':gif' => (string) ($_POST['gif'] ?? ''),
            ':multi_url' => (string) ($_POST['multi_url'] ?? '[]'),
            ':duration' => (float) ($_POST['duration'] ?? 0),
            ':width' => (int) ($_POST['width'] ?? 0),
            ':height' => (int) ($_POST['height'] ?? 0),
            ':created_at' => $this->now(),
            ':updated_at' => $this->now(),
        ]);
        return $this->ok($rs, ['video' => $this->videoPayload($this->one('SELECT * FROM videos WHERE id = :id', [':id' => $id]))]);
    }

    public function videoUploadPlan(bool $isPost, array $rs, array $user): array
    {
        $storage = new ImageStorageService($this->db);
        $base = 'videos/' . $this->uid($user) . '/' . time();
        $q360 = $storage->uploadPlan(dirname("$base/360p.mp4"), basename("$base/360p.mp4"));
        $q720 = $storage->uploadPlan(dirname("$base/720p.mp4"), basename("$base/720p.mp4"));
        $q1080 = $storage->uploadPlan(dirname("$base/1080p.mp4"), basename("$base/1080p.mp4"));
        $thumb = $storage->uploadPlan(dirname("$base/thumb.jpg"), basename("$base/thumb.jpg"));
        return $this->ok($rs, [
            'provider' => $storage->driver(),
            'qualities' => [
                ['quality' => '360p', 'path' => $q360['path'], 'url' => $q360['url']],
                ['quality' => '720p', 'path' => $q720['path'], 'url' => $q720['url']],
                ['quality' => '1080p', 'path' => $q1080['path'], 'url' => $q1080['url']],
            ],
            'thumbnail_path' => $thumb['path'],
            'thumbnail_url' => $thumb['url'],
            'headers' => $q360['headers'],
        ]);
    }

    private function videoPayload(?array $v): array
    {
        if (!$v) return [];
        return [
            'id' => (int) $v['id'],
            'uid' => (int) $v['uid'],
            'user_id' => (int) $v['uid'],
            'description' => $v['description'],
            'url' => $v['url'],
            'video' => $v['url'],
            'thum' => $v['thum'],
            'gif' => $v['gif'],
            'multi_url' => json_decode((string) $v['multi_url'], true) ?: [],
            'view' => (int) $v['view_count'],
            'duration' => (float) $v['duration'],
            'state' => (int) $v['state'],
            'width' => (int) $v['width'],
            'height' => (int) $v['height'],
            'created_at' => $v['created_at'],
            'user' => $this->publicUser($this->findUser((int) $v['uid'])),
            'sound' => [],
            'like_count' => 0,
            'comment_count' => 0,
            'favourite_count' => 0,
        ];
    }
}
