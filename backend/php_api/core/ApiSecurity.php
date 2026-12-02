<?php

namespace Core;

use PDO;

class ApiSecurity
{
    private array $config;

    public function __construct(?array $config = null)
    {
        $this->config = $config ?? include __DIR__ . '/Config.php';
    }

    public function normalizeApiUrlParts(array $urlParts): array
    {
        if (($urlParts[0] ?? '') === 'api') {
            array_shift($urlParts);
        }

        return $urlParts;
    }

    public function validateApiKey(): bool
    {
        $expected = (string) ($this->config['API_KEY'] ?? '');
        $given = (string) ($_SERVER['HTTP_API_KEY'] ?? $_SERVER['HTTP_X_API_KEY'] ?? '');

        return $expected !== '' && $given !== '' && hash_equals($expected, $given);
    }

    public function bearerToken(): ?string
    {
        $authToken = $_SERVER['HTTP_AUTH_TOKEN'] ?? $_SERVER['HTTP_X_AUTH_TOKEN'] ?? '';
        if (is_string($authToken) && trim($authToken) !== '') {
            return trim($authToken);
        }

        $header = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+(.+)$/i', $header, $matches) === 1) {
            return trim($matches[1]);
        }

        $bodyToken = $_POST['token'] ?? null;
        if (is_string($bodyToken) && $bodyToken !== '') {
            return $bodyToken;
        }

        return null;
    }

    public function deviceId(): ?string
    {
        $deviceId = $_POST['device_id'] ?? $_POST['deviceid'] ?? null;

        return is_string($deviceId) && $deviceId !== '' ? $deviceId : null;
    }

    public function authenticatedUser(): array
    {
        $token = $this->bearerToken();
        if (!$token) {
            return [];
        }

        $deviceId = $this->deviceId();
        return $this->tokenAuthenticatedUser($token, $deviceId);
    }

    private function tokenAuthenticatedUser(string $token, ?string $deviceId): array
    {
        if ($token === '') {
            return [];
        }

        $dsn = 'mysql:host=' . $this->config['LEGACY_SQL_HOST']
            . ';dbname=' . $this->config['LEGACY_SQL_DB']
            . ';charset=' . $this->config['LEGACY_SQL_CHARSET']
            . ';port=' . $this->config['LEGACY_SQL_PORT'];

        try {
            $pdo = new PDO($dsn, $this->config['LEGACY_SQL_USER'], $this->config['LEGACY_SQL_PASS'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);

            $sql = "SELECT ut.uid, ut.device_id
                FROM user_tokens AS ut
                INNER JOIN users AS u ON u.id = ut.uid
                WHERE ut.token = :token
                AND u.state NOT IN (0)";
            $params = [':token' => $token];

            if ($deviceId) {
                $sql .= " AND (ut.device_id = :device_id OR ut.device_id IS NULL OR ut.device_id = '')";
                $params[':device_id'] = $deviceId;
            }

            $stmt = $pdo->prepare($sql . " ORDER BY ut.id DESC LIMIT 1");
            $stmt->execute($params);
            $row = $stmt->fetch();

            if (!$row) {
                return [];
            }

            return [
                'uid' => (int) $row['uid'],
                'token' => $token,
                'device_id' => $row['device_id'] ?: $deviceId,
            ];
        } catch (\Throwable $e) {
            return [];
        }
    }
}
