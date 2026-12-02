<?php

namespace App\Controllers;

use App\Services\ImageStorageService;
use Core\AppConfig;

class HelperAppController extends AppChatController
{
    public function index(bool $isPost, array $rs, array $user): array
    {
        return $this->config($isPost, $rs, $user);
    }

    public function config(bool $isPost, array $rs, array $user): array
    {
        $agora = AppConfig::agora();
        return $this->ok($rs, [
            'agora' => $agora['app_id'],
            'agora_token_ttl' => $agora['token_ttl'],
            'socket_ip' => $this->config['SOCKET_IP'] ?? '127.0.0.1',
            'socket_port' => (int) ($this->config['SOCKET_PORT'] ?? 65535),
            'business' => $this->config['BUSINESS'] ?? [],
        ]);
    }

    public function getBanners(bool $isPost, array $rs, array $user): array
    {
        $rows = $this->all('SELECT *,image as img FROM banners WHERE state = 9 ORDER BY sort_order ASC, id DESC');
        return $this->ok($rs, ['list' => $rows, 'banners' => $rows]);
    }

    public function levels(bool $isPost, array $rs, array $user): array
    {
        $type = (string) ($_POST['type'] ?? '');
        $page = max(1, (int) ($_POST['p'] ?? $_POST['page'] ?? 1));
        $limit = max(1, min(100, (int) ($_POST['limit'] ?? 30)));
        $offset = ($page - 1) * $limit;
        $params = [];
        $where = '1=1';
        if ($type !== '') {
            $where = 'type = :type';
            $params[':type'] = $type;
        }
        return $this->ok($rs, ['list' => $this->all("SELECT * FROM levels WHERE $where ORDER BY type ASC, lvl ASC LIMIT $limit OFFSET $offset", $params)]);
    }

    public function globalUploadFile(bool $isPost, array $rs, array $user): array
    {
        $extension = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', (string) ($_POST['extension'] ?? 'jpg')));
        $filename = preg_replace('/[^a-zA-Z0-9._-]/', '', (string) ($_POST['filename'] ?? ('file_' . time() . '.' . $extension)));
        if (pathinfo($filename, PATHINFO_EXTENSION) === '' && $extension !== '') {
            $filename .= '.' . $extension;
        }
        $folder = trim((string) ($_POST['folder'] ?? 'uploads'), '/');
        return $this->ok($rs, (new ImageStorageService($this->db))->uploadPlan($folder, $filename));
    }
}
