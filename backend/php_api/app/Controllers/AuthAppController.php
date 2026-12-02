<?php

namespace App\Controllers;

class AuthAppController extends AppChatController
{
    public function index(bool $isPost, array $rs, array $user): array
    {
        $provider = (string) ($_POST['provider'] ?? '');
        $googleId = trim((string) ($_POST['googleid'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $name = trim((string) ($_POST['name'] ?? ''));
        if ($provider === 'google' && ($googleId !== '' || $email !== '')) {
            $row = $this->one('SELECT * FROM users WHERE (google_id = :google_id AND :google_id != "") OR (email = :email AND :email != "") LIMIT 1', [
                ':google_id' => $googleId,
                ':email' => $email,
            ]);
            if (!$row) {
                $uid = $this->execute("INSERT INTO users
                    (name, username, email, google_id, auth_token, pos, role, type, state, device_id, created_at, updated_at)
                    VALUES (:name, :username, :email, :google_id, :auth_token, 2, 5, 1, 9, :device_id, :created_at, :updated_at)", [
                    ':name' => $name !== '' ? $name : 'user',
                    ':username' => $this->nextUsername(),
                    ':email' => $email,
                    ':google_id' => $googleId,
                    ':auth_token' => (string) ($_POST['auth_token'] ?? ''),
                    ':device_id' => (string) ($_POST['device_id'] ?? ''),
                    ':created_at' => $this->now(),
                    ':updated_at' => $this->now(),
                ]);
                $this->seedUserLevels($uid);
                $this->invalidateUserCache($uid);
                $row = $this->findUser($uid);
            }
            if($row["state"] > 1){
                return $this->loginResponse($rs, $row ?: []);
            }
        }
        return $this->fail($rs, 'unsupported_auth_provider');
    }

    public function loginById(bool $isPost, array $rs, array $user): array
    {
        $id = trim((string) ($_POST['id'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        if ($id === '' || $password === '') {
            return $this->fail($rs, 'login_required');
        }
        $row = $this->one('SELECT * FROM users WHERE (id = :id OR username = :id) AND state > 1 LIMIT 1', [':id' => $id]);
        if (!$row || !password_verify($password, (string) ($row['password_hash'] ?? ''))) {
            return $this->fail($rs, 'login_error');
        }
        $this->redisDelete("user:$id:full_data");
        return $this->loginResponse($rs, $row);
    }

    public function tokenLogin(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        if ($uid <= 0) {
            return $this->fail($rs, 'invalid_token', 401);
        }
        $this->redisDelete("user:$uid:full_data");
        $row = $this->findUser($uid);
        if (!$row) {
            return $this->fail($rs, 'user_not_found', 404);
        }
        $this->redisSet($user['token'], (string) $uid, 60 * 60 * 24 * 60);
        $data = $this->sessionData($row, (string) ($user['token'] ?? ''));
        $this->updateRows('UPDATE users SET last_connected_at = :last_connected_at WHERE id = :id', [
            ':last_connected_at' => $this->now(),
            ':id' => $uid,
        ]);
        return $this->ok($rs, $data);
    }

    public function update(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        if ($uid <= 0) {
            return $this->fail($rs, 'invalid_token', 401);
        }
        $row = $this->findUserRow($uid);
        if (!$row) {
            return $this->fail($rs, 'user_not_found', 404);
        }
        $allowed = ['name', 'avatar', 'bg', 'type', 'country', 'comment', 'birthday', 'username', 'profile_frame', 'entry', 'theme'];
        $sets = [];
        $params = [':id' => $uid, ':updated_at' => $this->now()];
        foreach ($allowed as $field) {
            if (array_key_exists($field, $_POST)) {
                $sets[] = "$field = :$field";
                $params[":$field"] = $_POST[$field];
            }
        }
        if (isset($_POST['name']) || isset($_POST['birthday']) || isset($_POST['country'])) {
            $sets[] = 'pos = GREATEST(pos, 3)';
        }
        $passwordResult = $this->passwordUpdatePayload($row);
        if ($passwordResult['error'] !== null) {
            return $this->fail($rs, $passwordResult['error']);
        }
        if ($passwordResult['hash'] !== null) {
            $sets[] = 'password_hash = :password_hash';
            $params[':password_hash'] = $passwordResult['hash'];
        }
        if ($sets) {
            $this->updateRows('UPDATE users SET ' . implode(', ', $sets) . ', updated_at = :updated_at WHERE id = :id', $params);
        }
        $this->invalidateUserCache($uid);
        $row = $this->findUser($uid);
        return $this->ok($rs, ['user' => $this->publicUser($row), 'coins' => (int) ($row['coins'] ?? 0), 'diamond' => (int) ($row['diamond'] ?? 0)]);
    }

    private function passwordUpdatePayload(array $row): array
    {
        $passwordFields = ['password', 'new_password', 'old_password', 'current_password', 'confirm_password', 'password_confirmation'];
        $hasPasswordPayload = false;
        foreach ($passwordFields as $field) {
            if (array_key_exists($field, $_POST)) {
                $hasPasswordPayload = true;
                break;
            }
        }
        if (!$hasPasswordPayload) {
            return ['hash' => null, 'error' => null];
        }

        $newPassword = null;
        if (array_key_exists('new_password', $_POST)) {
            $newPassword = (string) $_POST['new_password'];
        } elseif (array_key_exists('password', $_POST)) {
            $newPassword = (string) $_POST['password'];
        }
        if ($newPassword === null || trim($newPassword) === '') {
            return ['hash' => null, 'error' => 'password_required'];
        }
        if (strlen($newPassword) < 6) {
            return ['hash' => null, 'error' => 'password_too_short'];
        }

        $confirmation = null;
        if (array_key_exists('confirm_password', $_POST)) {
            $confirmation = (string) $_POST['confirm_password'];
        } elseif (array_key_exists('password_confirmation', $_POST)) {
            $confirmation = (string) $_POST['password_confirmation'];
        }
        if ($confirmation !== null && $confirmation !== $newPassword) {
            return ['hash' => null, 'error' => 'password_confirmation_mismatch'];
        }

        $oldPassword = null;
        if (array_key_exists('old_password', $_POST)) {
            $oldPassword = (string) $_POST['old_password'];
        } elseif (array_key_exists('current_password', $_POST)) {
            $oldPassword = (string) $_POST['current_password'];
        }
        if ($oldPassword !== null) {
            $currentHash = (string) ($row['password_hash'] ?? '');
            if ($currentHash === '' || !password_verify($oldPassword, $currentHash)) {
                return ['hash' => null, 'error' => 'old_password_incorrect'];
            }
        }

        return ['hash' => password_hash($newPassword, PASSWORD_DEFAULT), 'error' => null];
    }

    public function updateFcmToken(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        if ($uid <= 0) {
            return $this->fail($rs, 'invalid_token', 401);
        }
        $this->updateRows('UPDATE users SET fcm_token = :fcm_token, updated_at = :updated_at WHERE id = :id', [
            ':fcm_token' => (string) ($_POST['fcm_token'] ?? $_POST['fcmToken'] ?? ''),
            ':updated_at' => $this->now(),
            ':id' => $uid,
        ]);
        $this->invalidateUserCache($uid);
        return $this->ok($rs, ['updated' => true]);
    }

    public function logout(bool $isPost, array $rs, array $user): array
    {
        $token = (string) ($user['token'] ?? ($_SERVER['HTTP_AUTH_TOKEN'] ?? ''));
        if ($token !== '') {
            $this->updateRows('DELETE FROM user_tokens WHERE token = :token', [':token' => $token]);
            $this->redisDelete($token);
        }
        return $this->ok($rs, ['logout' => true]);
    }

    public function deleteAccount(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        if ($uid <= 0) {
            return $this->fail($rs, 'invalid_token', 401);
        }
        $this->updateRows('UPDATE users SET state = 0, email = NULL, username = CONCAT("deleted_", id), updated_at = :updated_at WHERE id = :id', [
            ':updated_at' => $this->now(),
            ':id' => $uid,
        ]);
        $this->updateRows('DELETE FROM user_tokens WHERE uid = :uid', [':uid' => $uid]);
        $this->invalidateUserCache($uid);
        return $this->ok($rs, ['deleted' => true]);
    }

    public function changlanguage(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        if ($uid > 0) {
            $this->updateRows('UPDATE users SET language = :language WHERE id = :id', [
                ':language' => (string) ($_POST['language'] ?? $_POST['lang'] ?? 'en'),
                ':id' => $uid,
            ]);
            $this->invalidateUserCache($uid);
        }
        return $this->ok($rs, ['updated' => true]);
    }

    private function loginResponse(array $rs, array $row): array
    {
        $uid = (int) ($row['id'] ?? $row['uid'] ?? 0);
        if ($uid <= 0) {
            return $this->fail($rs, 'login_error');
        }
        $deviceId = (string) ($_POST['device_id'] ?? '');
        $oldTokens = $this->all('SELECT token FROM user_tokens WHERE uid = :uid', [':uid' => $uid]);
        foreach ($oldTokens as $old) {
            $this->redisDelete((string) $old['token']);
        }
        $token = bin2hex(random_bytes(32));
        $webToken = bin2hex(random_bytes(32));
        $this->transaction(function () use ($uid, $deviceId, $token, $webToken) {
            $this->updateRows('DELETE FROM user_tokens WHERE uid = :uid', [':uid' => $uid]);
            $this->execute("INSERT INTO user_tokens (uid, token, web_token, device_id, ip, platform, created_at, updated_at)
                VALUES (:uid, :token, :web_token, :device_id, :ip, :platform, :created_at, :updated_at)", [
                ':uid' => $uid,
                ':token' => $token,
                ':web_token' => $webToken,
                ':device_id' => $deviceId,
                ':ip' => $_SERVER['REMOTE_ADDR'] ?? '',
                ':platform' => (string) ($_POST['platform'] ?? ''),
                ':created_at' => $this->now(),
                ':updated_at' => $this->now(),
            ]);
            $this->updateRows('UPDATE users SET device_id = :device_id, last_connected_at = :last_connected_at WHERE id = :id', [
                ':device_id' => $deviceId,
                ':last_connected_at' => $this->now(),
                ':id' => $uid,
            ]);
        });
        $this->redisSet($token, (string) $uid, 60 * 60 * 24 * 60);
        $this->publishSocket('user', 'forceLogout', ['reason' => 'new_device_login'], $uid);
        $this->invalidateUserCache($uid);
        $row = $this->findUser($uid) ?: $row;
        return $this->ok($rs, $this->sessionData($row, $token));
    }

    private function sessionData(array $row, string $token): array
    {
        $user = $this->publicUser($row) ?? [];
        $user['token'] = $token;
        $record = $this->one('SELECT web_token FROM user_tokens WHERE uid = :uid AND token = :token LIMIT 1', [
            ':uid' => (int) ($row['id'] ?? $row['uid'] ?? 0), ':token' => $token,
        ]);
        $webToken = $record['web_token'] ?? null;
        $user['web_token'] = $webToken;
        $user['appPrefix'] = 'appchat';
        return [
            'user' => $user,
            'token' => $token,
            'appPrefix' => 'appchat',
            'socket_ip' => $this->config['SOCKET_IP'] ?? '127.0.0.1',
            'socket_port' => (int) ($this->config['SOCKET_PORT'] ?? 65535),
            'coins' => (int) ($row['coins'] ?? 0),
            'diamond' => (int) ($row['diamond'] ?? 0),
            'web_token' => $webToken,
        ];
    }

    private function nextUsername(): string
    {
        $row = $this->one('SELECT AUTO_INCREMENT AS next_id FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "users"');
        return 'user_' . (int) ($row['next_id'] ?? random_int(10000, 99999));
    }

    private function seedUserLevels(int $uid): void
    {
        foreach (['consumption', 'gifter', 'charge', 'anchor'] as $type) {
            $this->execute('INSERT IGNORE INTO user_levels (uid, type, lvl, points, next_points, created_at, updated_at) VALUES (:uid, :type, 0, 0, 0, :created_at, :updated_at)', [
                ':uid' => $uid,
                ':type' => $type,
                ':created_at' => $this->now(),
                ':updated_at' => $this->now(),
            ]);
        }
    }
}
