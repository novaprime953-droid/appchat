<?php

function appchat_load_env(string $path): void
{
    if (!is_file($path)) {
        return;
    }
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value, " \t\n\r\0\x0B\"'");
        if ($key !== '' && getenv($key) === false) {
            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }
    }
}

appchat_load_env(dirname(__DIR__) . '/.env');

function appchat_env(string $key, mixed $default = null): mixed
{
    $value = getenv($key);
    return $value === false || $value === '' ? $default : $value;
}

return [
    'base_url' => appchat_env('APP_URL', 'https://your-domain.com'),
    'base_path' => appchat_env('APP_BASE_PATH', ''),
    'default_controller' => 'helper',
    'default_method' => 'index',
    'SQL_HOST' => appchat_env('DB_HOST', '127.0.0.1'),
    'SQL_USER' => appchat_env('DB_USERNAME', 'appchat_user'),
    'SQL_PASS' => appchat_env('DB_PASSWORD', 'CHANGE_ME_DB_PASSWORD'),
    'SQL_CHARSET' => appchat_env('DB_CHARSET', 'utf8mb4'),
    'SQL_PORT' => appchat_env('DB_PORT', '3306'),
    'SQL_DB' => appchat_env('DB_DATABASE', 'appchat_db'),
    'API_KEY' => appchat_env('API_KEY', 'CHANGE_ME_APPCHAT_API_KEY'),
    'LEGACY_SQL_HOST' => appchat_env('DB_HOST', '127.0.0.1'),
    'LEGACY_SQL_USER' => appchat_env('DB_USERNAME', 'appchat_user'),
    'LEGACY_SQL_PASS' => appchat_env('DB_PASSWORD', 'CHANGE_ME_DB_PASSWORD'),
    'LEGACY_SQL_CHARSET' => appchat_env('DB_CHARSET', 'utf8mb4'),
    'LEGACY_SQL_PORT' => appchat_env('DB_PORT', '3306'),
    'LEGACY_SQL_DB' => appchat_env('DB_DATABASE', 'appchat_db'),
    'REDIS_HOST' => appchat_env('REDIS_HOST', '127.0.0.1'),
    'REDIS_PORT' => (int) appchat_env('REDIS_PORT', 6379),
    'REDIS_PASSWORD' => appchat_env('REDIS_PASSWORD', ''),
    'SOCKET_IP' => appchat_env('SOCKET_PUBLIC_HOST', 'socket.your-domain.com'),
    'SOCKET_PORT' => (int) appchat_env('SOCKET_PUBLIC_PORT', 443),
    'AGORA_APP_ID' => appchat_env('AGORA_APP_ID', 'CHANGE_ME_AGORA_APP_ID'),
    'AGORA_APP_CERTIFICATE' => appchat_env('AGORA_APP_CERTIFICATE', 'CHANGE_ME_AGORA_APP_CERTIFICATE'),
    'AGORA_TOKEN_TTL' => (int) appchat_env('AGORA_TOKEN_TTL', 3600),
    'BUNNY_STORAGE_ZONE' => appchat_env('BUNNY_STORAGE_ZONE', ''),
    'BUNNY_STORAGE_REGION' => appchat_env('BUNNY_STORAGE_REGION', 'de'),
    'BUNNY_STORAGE_API_KEY' => appchat_env('BUNNY_STORAGE_API_KEY', ''),
    'BUNNY_CDN_URL' => appchat_env('BUNNY_CDN_URL', ''),
    'APP_TIMEZONE' => appchat_env('APP_TIMEZONE', 'UTC'),
    'APP_DEBUG' => appchat_env('APP_DEBUG', 'false') === 'true',
    'FIREBASE_PROJECT_ID' => appchat_env('FIREBASE_PROJECT_ID', ''),
    'FIREBASE_SERVICE_ACCOUNT_JSON' => appchat_env('FIREBASE_SERVICE_ACCOUNT_JSON', dirname(__DIR__) . '/secure/firebase-service-account.json'),
    'GOOGLE_PLAY_PACKAGE_NAME' => appchat_env('GOOGLE_PLAY_PACKAGE_NAME', 'com.appchat.live'),
    'GOOGLE_PLAY_SERVICE_ACCOUNT_JSON' => appchat_env('GOOGLE_PLAY_SERVICE_ACCOUNT_JSON', dirname(__DIR__) . '/secure/google-play-service-account.json'),
    'APPLE_SHARED_SECRET' => appchat_env('APPLE_SHARED_SECRET', ''),
    'WITHDRAWAL_ACCOUNT_TYPES' => [
        '1' => ['id' => 1, 'name' => appchat_env('WITHDRAWAL_TYPE_1_NAME', 'PayPal'), 'icon' => appchat_env('WITHDRAWAL_TYPE_1_ICON', '')],
        '2' => ['id' => 2, 'name' => appchat_env('WITHDRAWAL_TYPE_2_NAME', 'USDT'), 'icon' => appchat_env('WITHDRAWAL_TYPE_2_ICON', '')],
        '3' => ['id' => 3, 'name' => appchat_env('WITHDRAWAL_TYPE_3_NAME', 'Bank Transfer'), 'icon' => appchat_env('WITHDRAWAL_TYPE_3_ICON', '')],
    ],
    'BUSINESS' => [
        'coins_per_100_usd' => (int) appchat_env('COINS_PER_100_USD', 1500000),
        'agency_coins_per_100_usd' => (int) appchat_env('AGENCY_COINS_PER_100_USD', 1500000),
        'diamond_coin_multiplier' => (int) appchat_env('DIAMOND_COIN_MULTIPLIER', 6),
        'gift_owner_percent' => (int) appchat_env('GIFT_OWNER_PERCENT', 50),
        'gift_app_percent' => (int) appchat_env('GIFT_APP_PERCENT', 50),
        'cash_min' => (float) appchat_env('CASH_MIN', 1),
        'cash_start' => (int) appchat_env('CASH_START_DAY', 1),
        'cash_end' => (int) appchat_env('CASH_END_DAY', 31),
        'cash_max_times' => (int) appchat_env('CASH_MAX_TIMES', 10),
        'lucky_cashback_min_percent' => 0,
        'lucky_cashback_max_percent' => 200,
        'lucky_cashback_common_cap_percent' => 50,
        'lucky_cashback_high_roll_rate' => 3,
        'default_room_seats' => 9,
        'default_seat_state' => 0,
    ],
];
