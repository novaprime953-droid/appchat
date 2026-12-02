<?php

namespace Core;

class AppConfig
{
    private static ?array $config = null;

    public static function all(): array
    {
        if (self::$config === null) {
            self::$config = include __DIR__ . '/Config.php';
        }
        return self::$config;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $config = self::all();
        return $config[$key] ?? $default;
    }

    public static function business(string $key, mixed $default = null): mixed
    {
        $business = self::get('BUSINESS', []);
        return $business[$key] ?? $default;
    }

    public static function agora(): array
    {
        return [
            'app_id' => (string) self::get('AGORA_APP_ID', ''),
            'app_certificate' => (string) self::get('AGORA_APP_CERTIFICATE', ''),
            'token_ttl' => (int) self::get('AGORA_TOKEN_TTL', 3600),
        ];
    }

    public static function bunny(): array
    {
        return [
            'storage_zone' => (string) self::get('BUNNY_STORAGE_ZONE', ''),
            'storage_region' => (string) self::get('BUNNY_STORAGE_REGION', 'de'),
            'storage_api_key' => (string) self::get('BUNNY_STORAGE_API_KEY', ''),
            'cdn_url' => rtrim((string) self::get('BUNNY_CDN_URL', ''), '/'),
        ];
    }

    public static function firebase(): array
    {
        return [
            'project_id' => (string) self::get('FIREBASE_PROJECT_ID', ''),
            'service_account_json' => (string) self::get('FIREBASE_SERVICE_ACCOUNT_JSON', ''),
        ];
    }
}
