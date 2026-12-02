<?php

namespace Core;

class FirebasePush
{
    public static function sendToToken(string $token, string $title, string $body, array $data = [], ?string $projectId = null, ?string $jsonPath = null): bool
    {
        $token = trim($token);
        if ($token === '' || !class_exists(\Google\Auth\Credentials\ServiceAccountCredentials::class) || !class_exists(\GuzzleHttp\Client::class)) {
            return false;
        }

        $firebase = AppConfig::firebase();
        $jsonPath = (string) ($jsonPath ?: ($firebase['service_account_json'] ?? ''));
        if ($jsonPath === '' || !is_file($jsonPath)) {
            return false;
        }

        $projectId = (string) ($projectId ?: ($firebase['project_id'] ?? ''));
        if ($projectId === '') {
            $credentialsJson = json_decode((string) file_get_contents($jsonPath), true);
            $projectId = (string) ($credentialsJson['project_id'] ?? '');
        }
        if ($projectId === '') {
            return false;
        }

        try {
            $http = new \GuzzleHttp\Client(['timeout' => 15]);
            $credentials = new \Google\Auth\Credentials\ServiceAccountCredentials(
                ['https://www.googleapis.com/auth/firebase.messaging'],
                $jsonPath
            );
            $handler = new \Google\Auth\HttpHandler\Guzzle7HttpHandler($http);
            $auth = $credentials->fetchAuthToken($handler);
            $accessToken = (string) ($auth['access_token'] ?? '');
            if ($accessToken === '') {
                return false;
            }

            $safeData = [];
            foreach ($data as $key => $value) {
                if ($value === null) {
                    continue;
                }
                $safeData[(string) $key] = is_scalar($value) ? (string) $value : json_encode($value);
            }

            $response = $http->post("https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send", [
                'headers' => [
                    'Authorization' => 'Bearer ' . $accessToken,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json',
                ],
                'http_errors' => false,
                'json' => [
                    'message' => [
                        'token' => $token,
                        'notification' => [
                            'title' => $title,
                            'body' => $body,
                        ],
                        'data' => $safeData,
                        'android' => [
                            'priority' => 'HIGH',
                        ],
                        'apns' => [
                            'payload' => [
                                'aps' => [
                                    'sound' => 'default',
                                ],
                            ],
                        ],
                    ],
                ],
            ]);

            return $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
        } catch (\Throwable $e) {
            return false;
        }
    }
}
