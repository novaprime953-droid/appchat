<?php

namespace Core;

function InputsFilter(?string $value, string $type = 'str', bool $isLower = false): string|int|float|null
{
    if ($value === null || $value === '') {
        return null;
    }

    $value = $isLower ? strtolower($value) : $value;

    return match ($type) {
        'int' => filter_var($value, FILTER_VALIDATE_INT),
        'float' => filter_var($value, FILTER_VALIDATE_FLOAT),
        'email' => filter_var($value, FILTER_VALIDATE_EMAIL),
        'url' => filter_var($value, FILTER_VALIDATE_URL),
        default => filter_var($value, FILTER_UNSAFE_RAW, FILTER_FLAG_STRIP_LOW),
    };
}

function getIp(): string
{
    return $_SERVER['HTTP_CLIENT_IP']
        ?? $_SERVER['HTTP_X_FORWARDED_FOR']
        ?? $_SERVER['REMOTE_ADDR']
        ?? '';
}

function randStr(int $length = 32): string
{
    $alphabet = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';
    $max = strlen($alphabet) - 1;
    $value = '';

    for ($i = 0; $i < $length; $i++) {
        $value .= $alphabet[random_int(0, $max)];
    }

    return $value;
}

function debugLog(string $message, mixed $data = null): void
{
    $dir = __DIR__ . '/../logs';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    $line = '[' . gmdate('Y-m-d H:i:s') . '] ' . $message;
    if ($data !== null) {
        $line .= ' ' . json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    file_put_contents($dir . '/debug.log', $line . PHP_EOL, FILE_APPEND);
}
