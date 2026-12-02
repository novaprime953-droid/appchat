<?php

namespace App\Admin;

class AdminProfile
{
    private AdminProfileImages $images;

    public function __construct(private AdminRepository $repo, private AdminAuth $auth, ?AdminProfileImages $images = null)
    {
        $this->images = $images ?? new AdminProfileImages();
    }

    public function update(array $input, ?array $file = null): void
    {
        $admin = $this->auth->current();
        if (!$admin) throw new \RuntimeException('Please sign in to update your profile.', 401);
        $this->auth->verifyCsrf();
        if (array_key_exists('email', $input) && $input['email'] !== $admin['email']) {
            throw new \RuntimeException('Your email address cannot be changed.');
        }
        foreach (['name', 'current_password', 'new_password', 'password_confirmation'] as $field) {
            if (isset($input[$field]) && !is_string($input[$field])) {
                throw new \RuntimeException('Invalid profile details.');
            }
        }
        $name = trim($input['name'] ?? '');
        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name, 'UTF-8') > 120) {
            throw new \RuntimeException('Display name must contain 1 to 120 characters.');
        }
        $fields = ['name' => $name];
        $currentPassword = $input['current_password'] ?? '';
        $password = $input['new_password'] ?? '';
        $confirmation = $input['password_confirmation'] ?? '';
        if ($password !== '' || $confirmation !== '') {
            if ($currentPassword === '' || $password === '' || $confirmation === '') {
                throw new \RuntimeException('Complete all three password fields to change your password.');
            }
            if (!password_verify($currentPassword, (string) $admin['password_hash'])) {
                throw new \RuntimeException('Current password is incorrect.');
            }
            if ($password !== $confirmation) {
                throw new \RuntimeException('New password and confirmation do not match.');
            }
            if (mb_strlen($password, 'UTF-8') < 10) {
                throw new \RuntimeException('Admin password must be at least 10 characters.');
            }
            // PASSWORD_DEFAULT currently uses bcrypt, which accepts at most 72 bytes.
            if (strlen($password) > 72 || str_contains($password, "\0")) {
                throw new \RuntimeException('New password is too long or contains invalid characters.');
            }
            $fields['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
        }
        $newImage = null;
        try {
            if ($file !== null && ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                if (!$this->repo->columnExists('admin_users', 'profile_image')) {
                    throw new \RuntimeException('Profile image uploads are temporarily unavailable.');
                }
                $newImage = $this->images->store($file);
                $fields['profile_image'] = $newImage;
            }
            // The identity comes exclusively from AdminAuth; input IDs are never used.
            $this->repo->saveAdminProfile((int) $admin['id'], $fields, (string) $admin['password_hash']);
        } catch (\Throwable $e) {
            if ($newImage !== null) $this->images->delete($newImage);
            throw $e;
        }
        if ($newImage !== null) $this->images->delete($admin['profile_image'] ?? null);
        $this->auth->refresh();
        $this->auth->log('admin.profile', null, 'admin_user', (int) $admin['id'], [
            'password_changed' => isset($fields['password_hash']),
            'image_changed' => $newImage !== null,
        ]);
    }
}
