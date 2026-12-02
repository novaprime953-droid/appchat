<?php

namespace App\Services;

use Core\AppConfig;
use PDO;

class ImageStorageService
{
    private const DRIVER_BUNNY = 'bunny';
    private const DRIVER_SERVER = 'server';
    private const MAX_UPLOAD_BYTES = 26214400;
    private const EXTENSIONS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'svga', 'mp4'];

    public function __construct(private ?PDO $pdo = null)
    {
    }

    public function driver(): string
    {
        $driver = $this->setting('image_storage_driver', self::DRIVER_BUNNY);
        return in_array($driver, [self::DRIVER_BUNNY, self::DRIVER_SERVER], true) ? $driver : self::DRIVER_BUNNY;
    }

    public function uploadPlan(string $folder, string $filename): array
    {
        $folder = $this->cleanFolder($folder);
        $filename = $this->cleanFilename($filename);
        $path = trim($folder . '/' . $filename, '/');
        $this->validateExtension($path);

        if ($this->driver() === self::DRIVER_SERVER) {
            $url = $this->serverUploadUrl($path);
            return [
                'provider' => self::DRIVER_SERVER,
                'path' => $path,
                'url' => $url,
                'upload_url' => $url,
                'headers' => [],
            ];
        }

        $bunny = AppConfig::bunny();
        return [
            'provider' => self::DRIVER_BUNNY,
            'path' => $path,
            'url' => $bunny['cdn_url'] !== '' ? $bunny['cdn_url'] . '/' . $path : $path,
            'upload_url' => $path,
            'headers' => ['AccessKey' => $bunny['storage_api_key']],
        ];
    }

    public function adminUpload(array $file, string $field): string
    {
        $this->validateUploadedFile($file, $field);
        $extension = strtolower(pathinfo((string) $file['name'], PATHINFO_EXTENSION));
        $name = $this->cleanFilename($field . '_' . bin2hex(random_bytes(8)) . '.' . $extension);
        $path = 'uploads/admin/' . $name;

        if ($this->driver() === self::DRIVER_SERVER) {
            $target = $this->publicPath($path);
            $dir = dirname($target);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            if (!move_uploaded_file((string) $file['tmp_name'], $target)) {
                throw new \RuntimeException('Unable to save upload for ' . $field);
            }
            return $this->publicUrl($path);
        }

        $this->uploadToBunny((string) $file['tmp_name'], $path);
        $bunny = AppConfig::bunny();
        return $bunny['cdn_url'] !== '' ? $bunny['cdn_url'] . '/' . $path : $path;
    }

    public static function handleServerUploadEndpoint(): void
    {
        $path = trim((string) ($_SERVER['PATH_INFO'] ?? ''), '/');
        $service = new self();

        if ($_SERVER['REQUEST_METHOD'] === 'PUT') {
            $expires = (int) ($_GET['expires'] ?? 0);
            $token = (string) ($_GET['token'] ?? '');
            if (!$service->isValidToken($path, $expires, $token)) {
                http_response_code(403);
                echo 'Invalid upload token';
                return;
            }
            $service->validateExtension($path);
            $target = $service->publicPath($path);
            $dir = dirname($target);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            $input = fopen('php://input', 'rb');
            $output = fopen($target, 'wb');
            if (!$input || !$output) {
                http_response_code(500);
                echo 'Unable to open upload stream';
                return;
            }
            $bytes = stream_copy_to_stream($input, $output, self::MAX_UPLOAD_BYTES + 1);
            fclose($input);
            fclose($output);
            if ($bytes === false || $bytes > self::MAX_UPLOAD_BYTES) {
                @unlink($target);
                http_response_code(413);
                echo 'Upload too large';
                return;
            }
            http_response_code(200);
            echo 'OK';
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] === 'GET') {
            $file = $service->publicPath($path);
            if ($path === '' || !is_file($file)) {
                http_response_code(404);
                return;
            }
            header('Content-Type: ' . $service->contentType($path));
            header('Content-Length: ' . filesize($file));
            readfile($file);
            return;
        }

        http_response_code(405);
    }

    private function uploadToBunny(string $source, string $path): void
    {
        $bunny = AppConfig::bunny();
        if ($bunny['storage_zone'] === '' || $bunny['storage_api_key'] === '') {
            throw new \RuntimeException('Bunny storage is not configured.');
        }
        $host = $bunny['storage_region'] !== '' && $bunny['storage_region'] !== 'de'
            ? $bunny['storage_region'] . '.storage.bunnycdn.com'
            : 'storage.bunnycdn.com';
        $url = 'https://' . $host . '/' . rawurlencode($bunny['storage_zone']) . '/' . str_replace('%2F', '/', rawurlencode($path));
        $body = file_get_contents($source);
        if ($body === false) {
            throw new \RuntimeException('Unable to read upload file.');
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'PUT',
                'header' => "AccessKey: {$bunny['storage_api_key']}\r\nContent-Type: " . $this->contentType($path),
                'content' => $body,
                'ignore_errors' => true,
            ],
        ]);
        $result = @file_get_contents($url, false, $context);
        $status = $http_response_header[0] ?? '';
        if ($result === false || !preg_match('/\s(2\d\d)\s/', $status)) {
            throw new \RuntimeException('Bunny upload failed for ' . basename($path));
        }
    }

    private function validateUploadedFile(array $file, string $field): void
    {
        if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            throw new \RuntimeException('Upload failed for ' . $field);
        }
        if ((int) ($file['size'] ?? 0) > self::MAX_UPLOAD_BYTES) {
            throw new \RuntimeException('Upload too large for ' . $field);
        }
        $this->validateExtension((string) ($file['name'] ?? ''));
    }

    private function validateExtension(string $path): void
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if ($extension === '' || !in_array($extension, self::EXTENSIONS, true)) {
            throw new \RuntimeException('Unsupported upload type.');
        }
    }

    private function setting(string $key, string $default): string
    {
        if (!$this->pdo) {
            return $default;
        }
        try {
            $stmt = $this->pdo->prepare('SELECT setting_value FROM app_settings WHERE setting_key = :key LIMIT 1');
            $stmt->execute([':key' => $key]);
            $value = $stmt->fetchColumn();
            return is_string($value) && $value !== '' ? $value : $default;
        } catch (\Throwable) {
            return $default;
        }
    }

    private function serverUploadUrl(string $path): string
    {
        $expires = time() + 900;
        $token = $this->token($path, $expires);
        return $this->publicUrl('server_upload.php/' . $path) . '?expires=' . $expires . '&token=' . rawurlencode($token);
    }

    private function isValidToken(string $path, int $expires, string $token): bool
    {
        return $path !== '' && $expires >= time() && hash_equals($this->token($path, $expires), $token);
    }

    private function token(string $path, int $expires): string
    {
        return hash_hmac('sha256', $path . '|' . $expires, (string) AppConfig::get('API_KEY', 'appchat'));
    }

    private function cleanFolder(string $folder): string
    {
        $folder = preg_replace('/[^a-zA-Z0-9\/_-]/', '', trim($folder, '/')) ?: 'uploads';
        return trim($folder, '/');
    }

    private function cleanFilename(string $filename): string
    {
        $filename = preg_replace('/[^a-zA-Z0-9._-]/', '', $filename) ?: ('file_' . time());
        return $filename;
    }

    private function publicUrl(string $path): string
    {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $host = (string) ($_SERVER['HTTP_HOST'] ?? parse_url((string) AppConfig::get('base_url', 'http://127.0.0.1'), PHP_URL_HOST) ?: '127.0.0.1');
        $scriptDir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php')));
        if (basename($scriptDir) === 'admin') {
            $scriptDir = dirname($scriptDir);
        }
        $scriptDir = rtrim($scriptDir, '/');
        return $scheme . '://' . $host . ($scriptDir === '' ? '' : $scriptDir) . '/' . ltrim($path, '/');
    }

    private function publicPath(string $path): string
    {
        return realpath(__DIR__ . '/../../public') . '/' . ltrim(str_replace(['..', '\\'], ['', '/'], $path), '/');
    }

    private function contentType(string $path): string
    {
        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'svga' => 'application/octet-stream',
            'mp4' => 'video/mp4',
            default => 'application/octet-stream',
        };
    }
}
