<?php

namespace App\Admin;

class AdminProfileImages
{
    public const MAX_BYTES = 2097152;

    public function __construct(private string $directory = __DIR__ . '/../../var/admin-profile-images')
    {
    }

    public function store(array $file): string
    {
        $error = $file['error'] ?? UPLOAD_ERR_NO_FILE;
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) {
            throw new \RuntimeException('Profile image must be 2 MB or smaller.');
        }
        if ($error !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
            throw new \RuntimeException('Profile image upload failed. Please select the file again.');
        }
        $source = $file['tmp_name'];
        $size = filesize($source);
        if ($size === false || $size < 1 || $size > self::MAX_BYTES) {
            throw new \RuntimeException('Profile image must be 2 MB or smaller.');
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($source);
        $dimensions = @getimagesize($source);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || !$dimensions || ($dimensions['mime'] ?? '') !== $mime) {
            throw new \RuntimeException('Select a valid JPEG, PNG, or WebP profile image.');
        }
        [$width, $height] = $dimensions;
        if ($width < 1 || $height < 1 || $width > 4096 || $height > 4096 || $width * $height > 4194304) {
            throw new \RuntimeException('Profile image dimensions are too large. Use an image up to 4 megapixels and 4096 pixels per side.');
        }
        if (!function_exists('imagecreatefromstring')) {
            throw new \RuntimeException('Profile image uploads are temporarily unavailable.');
        }
        $image = @imagecreatefromstring((string) file_get_contents($source));
        if (!$image) {
            throw new \RuntimeException('Select a valid JPEG, PNG, or WebP profile image.');
        }
        $thumbnail = null;
        $target = null;
        try {
            $scale = min(1, 512 / max($width, $height));
            $targetWidth = max(1, (int) round($width * $scale));
            $targetHeight = max(1, (int) round($height * $scale));
            $thumbnail = imagecreatetruecolor($targetWidth, $targetHeight);
            imagealphablending($thumbnail, false);
            imagesavealpha($thumbnail, true);
            imagecopyresampled($thumbnail, $image, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);
            if (!is_dir($this->directory) && !@mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
                throw new \RuntimeException('Unable to save your profile image. Please try again.');
            }
            // Never keep the original filename, extension, metadata, or uploaded bytes.
            $reference = bin2hex(random_bytes(16)) . '.png';
            $target = $this->path($reference);
            if (!@imagepng($thumbnail, $target)) {
                throw new \RuntimeException('Unable to save your profile image. Please try again.');
            }
            @chmod($target, 0640);
            return $reference;
        } catch (\Throwable $e) {
            if ($target && is_file($target)) @unlink($target);
            throw $e;
        } finally {
            imagedestroy($image);
            if ($thumbnail) imagedestroy($thumbnail);
        }
    }

    public function path(?string $reference): ?string
    {
        if (!is_string($reference) || !preg_match('/\A[a-f0-9]{32}\.png\z/', $reference)) return null;
        return $this->directory . '/' . $reference;
    }

    public function exists(?string $reference): bool
    {
        $path = $this->path($reference);
        return $path !== null && is_file($path);
    }

    public function delete(?string $reference): void
    {
        $path = $this->path($reference);
        if ($path !== null && is_file($path)) @unlink($path);
    }
}
