<?php

namespace App\Admin;

class AdminAuth
{
    private ?array $current = null;

    public function __construct(private AdminRepository $repo)
    {
    }

    public function login(string $email, string $password): bool
    {
        $admin = $this->repo->fetchOne('SELECT * FROM admin_users WHERE email = :email AND state = 9 LIMIT 1', [
            ':email' => trim(strtolower($email)),
        ]);
        if (!$admin || !password_verify($password, (string) $admin['password_hash'])) {
            return false;
        }

        $token = bin2hex(random_bytes(32));
        $now = $this->repo->utcNow();
        $this->repo->insert('INSERT INTO admin_sessions (admin_id, token_hash, ip, user_agent, expires_at, created_at, last_seen_at)
            VALUES (:admin_id, :token_hash, :ip, :user_agent, :expires_at, :created_at, :last_seen_at)', [
            ':admin_id' => (int) $admin['id'],
            ':token_hash' => $this->hashToken($token),
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? '',
            ':user_agent' => substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255),
            ':expires_at' => gmdate('Y-m-d H:i:s', time() + 60 * 60 * 12),
            ':created_at' => $now,
            ':last_seen_at' => $now,
        ]);
        $this->repo->update('UPDATE admin_users SET last_login_at = :last_login_at WHERE id = :id', [
            ':last_login_at' => $now,
            ':id' => (int) $admin['id'],
        ]);
        $_SESSION['admin_session_token'] = $token;
        $this->current = null;
        $this->log('auth.login', 'auth.login', 'admin_user', (int) $admin['id']);
        return true;
    }

    public function logout(): void
    {
        $token = $_SESSION['admin_session_token'] ?? null;
        if (is_string($token) && $token !== '') {
            $this->repo->update('UPDATE admin_sessions SET revoked_at = :revoked_at WHERE token_hash = :token_hash', [
                ':revoked_at' => $this->repo->utcNow(),
                ':token_hash' => $this->hashToken($token),
            ]);
        }
        unset($_SESSION['admin_session_token']);
        $this->current = null;
    }

    public function current(): ?array
    {
        if ($this->current !== null) {
            return $this->current;
        }

        $token = $this->sessionToken();
        if (!$token) {
            return null;
        }

        $row = $this->repo->fetchOne('SELECT au.*, s.id AS session_id
            FROM admin_sessions s
            INNER JOIN admin_users au ON au.id = s.admin_id
            WHERE s.token_hash = :token_hash AND s.revoked_at IS NULL AND s.expires_at > UTC_TIMESTAMP() AND au.state = 9
            LIMIT 1', [':token_hash' => $this->hashToken($token)]);
        if (!$row) {
            return null;
        }

        $roles = $this->repo->fetchAll('SELECT r.* FROM admin_user_roles aur INNER JOIN admin_roles r ON r.id = aur.role_id WHERE aur.admin_id = :id AND r.state = 9', [
            ':id' => (int) $row['id'],
        ]);
        $permissions = $this->repo->fetchAll('SELECT DISTINCT p.slug
            FROM admin_user_roles aur
            INNER JOIN admin_role_permissions rp ON rp.role_id = aur.role_id
            INNER JOIN admin_permissions p ON p.id = rp.permission_id
            INNER JOIN admin_roles r ON r.id = aur.role_id
            WHERE aur.admin_id = :id AND r.state = 9', [':id' => (int) $row['id']]);

        $row['roles'] = $roles;
        $row['permissions'] = array_map(fn($p) => $p['slug'], $permissions);
        $this->repo->update('UPDATE admin_sessions SET last_seen_at = :last_seen_at WHERE id = :id', [
            ':last_seen_at' => $this->repo->utcNow(),
            ':id' => (int) $row['session_id'],
        ]);
        $this->current = $row;
        return $this->current;
    }

    public function can(string $permission): bool
    {
        $admin = $this->current();
        if (!$admin) {
            return false;
        }
        return in_array($permission, $admin['permissions'] ?? [], true);
    }

    public function refresh(): ?array
    {
        $this->current = null;
        return $this->current();
    }

    public function require(string $permission): void
    {
        if (!$this->can($permission)) {
            throw new \RuntimeException('Permission denied: ' . $permission, 403);
        }
    }

    public function csrf(): string
    {
        if (empty($_SESSION['admin_csrf'])) {
            $_SESSION['admin_csrf'] = bin2hex(random_bytes(24));
        }
        return (string) $_SESSION['admin_csrf'];
    }

    public function verifyCsrf(): void
    {
        $posted = (string) ($_POST['_csrf'] ?? '');
        if ($posted === '' || !hash_equals($this->csrf(), $posted)) {
            throw new \RuntimeException('Invalid request token', 419);
        }
    }

    public function log(string $action, ?string $permission = null, ?string $targetType = null, ?int $targetId = null, array $metadata = []): void
    {
        $admin = $this->current();
        $this->repo->insert('INSERT INTO admin_activity_logs (admin_id, permission_slug, action, target_type, target_id, metadata, ip, created_at)
            VALUES (:admin_id, :permission_slug, :action, :target_type, :target_id, :metadata, :ip, :created_at)', [
            ':admin_id' => (int) ($admin['id'] ?? 0) ?: null,
            ':permission_slug' => $permission,
            ':action' => $action,
            ':target_type' => $targetType,
            ':target_id' => $targetId,
            ':metadata' => $metadata ? json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
            ':ip' => $_SERVER['REMOTE_ADDR'] ?? '',
            ':created_at' => $this->repo->utcNow(),
        ]);
    }

    public function apiAdmin(): ?array
    {
        return $this->current();
    }

    private function sessionToken(): ?string
    {
        $token = $_SESSION['admin_session_token'] ?? null;
        if (is_string($token) && $token !== '') {
            return $token;
        }
        $header = $_SERVER['HTTP_ADMIN_TOKEN'] ?? $_SERVER['HTTP_X_ADMIN_TOKEN'] ?? '';
        if (is_string($header) && trim($header) !== '') {
            return trim($header);
        }
        $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
        if (preg_match('/^Bearer\s+(.+)$/i', $auth, $matches) === 1) {
            return trim($matches[1]);
        }
        return null;
    }

    private function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
