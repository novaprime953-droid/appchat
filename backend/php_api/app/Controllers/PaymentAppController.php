<?php

namespace App\Controllers;

class PaymentAppController extends AppChatController
{
    public function index(bool $isPost, array $rs, array $user): array
    {
        $packages = $this->all('SELECT * FROM recharge_packages WHERE state = 9 ORDER BY sort_order ASC');
        $plans = array_map(fn($p) => [
            'id' => (int) $p['id'],
            'name' => $p['name'],
            'name_en' => $p['name'],
            'coin' => (int) ($p['coins'] ?? 0),
            'coins' => (int) ($p['coins'] ?? 0),
            'diamond' => (int) ($p['diamonds'] ?? 0),
            'money' => (float) ($p['usd_price'] ?? 0),
            'usd_price' => (float) ($p['usd_price'] ?? 0),
            'type' => 1,
            'product_id' => $p['android_product_id'] ?? $p['product_id'],
            'android_product_id' => $p['android_product_id'] ?? $p['product_id'],
            'ios_product_id' => $p['ios_product_id'] ?? $p['product_id'],
            'state' => (int) $p['state'],
        ], $packages);
        return $this->ok($rs, ['packages' => $packages, 'plans' => $plans, 'recharge_open' => 1]);
    }

    public function pay(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $provider = strtolower((string) ($_POST['provider'] ?? $_POST['type'] ?? 'google'));
        $productId = (string) ($_POST['product_id'] ?? $_POST['android_product_id'] ?? '');
        $token = (string) ($_POST['token'] ?? $_POST['purchaseToken'] ?? '');
        if ($uid <= 0 || $productId === '' || $token === '') {
            return $this->fail($rs, 'invalid_request');
        }
        $package = $this->one('SELECT * FROM recharge_packages
            WHERE state = 9 AND (product_id = :product_id OR android_product_id = :product_id OR ios_product_id = :product_id)
            LIMIT 1', [':product_id' => $productId]);
        if (!$package) {
            return $this->fail($rs, 'no_charge_rule');
        }
        $tokenHash = hash('sha256', $provider . ':' . $token);
        $existing = $this->one('SELECT * FROM payment_logs WHERE provider = :provider AND token_hash = :token_hash ORDER BY id DESC LIMIT 1', [
            ':provider' => $provider,
            ':token_hash' => $tokenHash,
        ]);
        if ($existing && (int) $existing['status'] === 9) {
            return $this->fail($rs, 'repeated_charge');
        }
        if ($existing && (int) $existing['uid'] !== $uid) {
            return $this->fail($rs, 'repeated_charge');
        }
        $amount = (int) ($package['coins'] ?? 0);
        $paymentId = (int) ($existing['id'] ?? 0);
        if ($paymentId <= 0) {
            $paymentId = $this->execute('INSERT INTO payment_logs
                (uid, provider, product_id, token, token_hash, amount, currency, status, raw_payload, created_at, updated_at)
                VALUES (:uid, :provider, :product_id, :token, :token_hash, :amount, "coins", 1, :raw, :created_at, :updated_at)', [
                ':uid' => $uid,
                ':provider' => $provider,
                ':product_id' => $productId,
                ':token' => $token,
                ':token_hash' => $tokenHash,
                ':amount' => $amount,
                ':raw' => json_encode($_POST),
                ':created_at' => $this->now(),
                ':updated_at' => $this->now(),
            ]);
        }

        $verified = match ($provider) {
            'google', 'android', 'google_play' => $this->verifyGooglePurchase($token, (string) ($package['android_product_id'] ?: $package['product_id'] ?: $productId)),
            'apple', 'ios', 'app_store' => $this->verifyApplePurchase($token, (string) ($package['ios_product_id'] ?: $package['product_id'] ?: $productId)),
            default => ['err' => 'no_platform'],
        };
        if (isset($verified['err'])) {
            $this->updateRows('UPDATE payment_logs SET status = 0, error_text = :error_text, updated_at = :updated_at WHERE id = :id', [
                ':error_text' => (string) $verified['err'],
                ':updated_at' => $this->now(),
                ':id' => $paymentId,
            ]);
            return $this->fail($rs, (string) $verified['err']);
        }

        $orderId = (string) ($verified['orderId'] ?? '');
        if ($orderId === '') {
            $this->updateRows('UPDATE payment_logs SET status = 0, error_text = "invalid_payment_order", updated_at = :updated_at WHERE id = :id', [
                ':updated_at' => $this->now(),
                ':id' => $paymentId,
            ]);
            return $this->fail($rs, 'invalid_payment_order');
        }
        $credited = $this->transaction(function () use ($uid, $paymentId, $provider, $orderId, $package, $verified) {
            $already = $this->one('SELECT id FROM payment_logs WHERE provider = :provider AND order_id = :order_id AND status = 9 AND id != :id LIMIT 1 FOR UPDATE', [
                ':provider' => $provider,
                ':order_id' => $orderId,
                ':id' => $paymentId,
            ]);
            if ($already) {
                return ['error' => 'repeated_charge'];
            }
            $current = $this->one('SELECT status FROM payment_logs WHERE id = :id LIMIT 1 FOR UPDATE', [':id' => $paymentId]);
            if ((int) ($current['status'] ?? 0) === 9) {
                return ['error' => 'repeated_charge'];
            }
            $coins = (int) ($package['coins'] ?? 0);
            $diamonds = (int) ($package['diamonds'] ?? 0);
            $walletType = in_array($provider, ['apple', 'ios', 'app_store'], true) ? 'apple_recharge' : 'google_recharge';
            $storeProductId = in_array($provider, ['apple', 'ios', 'app_store'], true)
                ? ($package['ios_product_id'] ?: $package['product_id'])
                : ($package['android_product_id'] ?: $package['product_id']);
            $this->updateRows('UPDATE users
                SET coins = coins + :coins,
                    diamond = diamond + :diamonds
                WHERE id = :uid', [
                ':coins' => $coins,
                ':diamonds' => $diamonds,
                ':uid' => $uid,
            ]);
            $this->execute('INSERT INTO wallet_transactions (uid, currency, amount, type, status, meta, created_at)
                VALUES (:uid, "coins", :amount, :type, 9, :meta, :created_at)', [
                ':uid' => $uid,
                ':amount' => $coins,
                ':type' => $walletType,
                ':meta' => json_encode(['payment_id' => $paymentId, 'order_id' => $orderId, 'product_id' => $storeProductId]),
                ':created_at' => $this->now(),
            ]);
            if ($diamonds > 0) {
                $this->execute('INSERT INTO wallet_transactions (uid, currency, amount, type, status, meta, created_at)
                    VALUES (:uid, "diamond", :amount, :type, 9, :meta, :created_at)', [
                    ':uid' => $uid,
                    ':amount' => $diamonds,
                    ':type' => $walletType,
                    ':meta' => json_encode(['payment_id' => $paymentId, 'order_id' => $orderId]),
                    ':created_at' => $this->now(),
                ]);
            }
            $this->updateRows('UPDATE payment_logs
                SET order_id = :order_id,
                    status = 9,
                    credited_coins = :coins,
                    credited_diamonds = :diamonds,
                    raw_payload = :raw_payload,
                    verified_at = :verified_at,
                    updated_at = :updated_at
                WHERE id = :id', [
                ':order_id' => $orderId,
                ':coins' => $coins,
                ':diamonds' => $diamonds,
                ':raw_payload' => json_encode($verified),
                ':verified_at' => $this->now(),
                ':updated_at' => $this->now(),
                ':id' => $paymentId,
            ]);
            return ['coins' => $coins, 'diamonds' => $diamonds];
        });
        if (!$credited || isset($credited['error'])) {
            $this->updateRows('UPDATE payment_logs SET status = 0, order_id = :order_id, error_text = :error_text, updated_at = :updated_at WHERE id = :id', [
                ':order_id' => $orderId,
                ':error_text' => (string) ($credited['error'] ?? 'payment_failed'),
                ':updated_at' => $this->now(),
                ':id' => $paymentId,
            ]);
            return $this->fail($rs, $credited['error'] ?? 'payment_failed');
        }
        $this->addUserLevelPoints($uid, 'charge', (int) $credited['coins']);
        $this->invalidateUserCache($uid);
        $u = $this->findUser($uid);
        return $this->ok($rs, [
            'id' => $paymentId,
            'order_id' => $orderId,
            'coins' => (int) ($u['coins'] ?? 0),
            'diamond' => (int) ($u['diamond'] ?? 0),
            'user' => $this->publicUser($u),
        ]);
    }

    private function verifyGooglePurchase(string $purchaseToken, string $productId): array
    {
        if (!class_exists(\Google\Auth\Credentials\ServiceAccountCredentials::class) || !class_exists(\GuzzleHttp\Client::class)) {
            return ['err' => 'google_auth_client_missing'];
        }
        $packageName = (string) $this->appSetting('google_play_package_name', $this->config['GOOGLE_PLAY_PACKAGE_NAME'] ?? '');
        $jsonPath = (string) $this->appSetting('google_play_service_account_json', $this->config['GOOGLE_PLAY_SERVICE_ACCOUNT_JSON'] ?? '');
        if ($packageName === '' || str_starts_with($packageName, 'CHANGE_ME')) {
            return ['err' => 'google_package_not_configured'];
        }
        if ($jsonPath === '' || !is_file($jsonPath)) {
            return ['err' => 'google_service_account_not_configured'];
        }
        try {
            $http = new \GuzzleHttp\Client(['timeout' => 20]);
            $credentials = new \Google\Auth\Credentials\ServiceAccountCredentials(
                ['https://www.googleapis.com/auth/androidpublisher'],
                $jsonPath
            );
            $handler = new \Google\Auth\HttpHandler\Guzzle7HttpHandler($http);
            $token = $credentials->fetchAuthToken($handler);
            $accessToken = (string) ($token['access_token'] ?? '');
            if ($accessToken === '') {
                return ['err' => 'google_access_token_failed'];
            }
            $url = sprintf(
                'https://androidpublisher.googleapis.com/androidpublisher/v3/applications/%s/purchases/products/%s/tokens/%s',
                rawurlencode($packageName),
                rawurlencode($productId),
                rawurlencode($purchaseToken)
            );
            $response = $http->get($url, [
                'headers' => [
                    'Authorization' => 'Bearer ' . $accessToken,
                    'Accept' => 'application/json',
                ],
                'http_errors' => false,
            ]);
            $body = json_decode((string) $response->getBody(), true);
            if ($response->getStatusCode() !== 200) {
                $message = is_array($body) ? (string) ($body['error']['message'] ?? '') : '';
                return ['err' => $message !== '' ? $message : 'google_verification_failed'];
            }
            if (is_array($body) && (int) ($body['purchaseState'] ?? 0) === 0 && !empty($body['orderId'])) {
                return [
                    'orderId' => (string) $body['orderId'],
                    'kind' => (string) ($body['kind'] ?? ''),
                    'productId' => $productId,
                    'purchaseState' => (int) ($body['purchaseState'] ?? 0),
                    'consumptionState' => $body['consumptionState'] ?? null,
                    'acknowledgementState' => $body['acknowledgementState'] ?? null,
                    'purchaseTimeMillis' => $body['purchaseTimeMillis'] ?? null,
                    'raw' => $body,
                ];
            }
            return ['err' => 'google_purchase_not_valid'];
        } catch (\Throwable $e) {
            return ['err' => $e->getMessage()];
        }
    }

    private function verifyApplePurchase(string $receiptData, string $productId): array
    {
        if (!class_exists(\GuzzleHttp\Client::class)) {
            return ['err' => 'http_client_missing'];
        }
        if ($productId === '') {
            return ['err' => 'apple_product_not_configured'];
        }

        $sharedSecret = (string) $this->appSetting('apple_shared_secret', $this->config['APPLE_SHARED_SECRET'] ?? '');
        $request = [
            'receipt-data' => $receiptData,
            'exclude-old-transactions' => true,
        ];
        if ($sharedSecret !== '' && !str_starts_with($sharedSecret, 'CHANGE_ME')) {
            $request['password'] = $sharedSecret;
        }

        try {
            $production = 'https://buy.itunes.apple.com/verifyReceipt';
            $sandbox = 'https://sandbox.itunes.apple.com/verifyReceipt';
            $response = $this->postAppleReceipt($production, $request);
            if ((int) ($response['status'] ?? -1) === 21007) {
                $response = $this->postAppleReceipt($sandbox, $request);
            } elseif ((int) ($response['status'] ?? -1) === 21008) {
                $response = $this->postAppleReceipt($production, $request);
            }

            if ((int) ($response['status'] ?? -1) !== 0) {
                return ['err' => 'apple_verification_failed'];
            }

            $transactions = [];
            if (isset($response['latest_receipt_info']) && is_array($response['latest_receipt_info'])) {
                $transactions = array_merge($transactions, $response['latest_receipt_info']);
            }
            if (isset($response['receipt']['in_app']) && is_array($response['receipt']['in_app'])) {
                $transactions = array_merge($transactions, $response['receipt']['in_app']);
            }

            foreach ($transactions as $transaction) {
                if (!is_array($transaction)) {
                    continue;
                }
                if ((string) ($transaction['product_id'] ?? '') !== $productId) {
                    continue;
                }
                if (!empty($transaction['cancellation_date'])) {
                    continue;
                }

                $transactionId = (string) ($transaction['transaction_id'] ?? '');
                if ($transactionId === '') {
                    continue;
                }

                return [
                    'orderId' => $transactionId,
                    'kind' => 'apple.verifyReceipt',
                    'productId' => $productId,
                    'originalTransactionId' => (string) ($transaction['original_transaction_id'] ?? ''),
                    'purchaseDateMs' => $transaction['purchase_date_ms'] ?? null,
                    'environment' => (string) ($response['environment'] ?? ''),
                    'raw' => [
                        'status' => $response['status'] ?? null,
                        'environment' => $response['environment'] ?? null,
                        'transaction' => $transaction,
                    ],
                ];
            }

            return ['err' => 'apple_purchase_not_valid'];
        } catch (\Throwable $e) {
            return ['err' => 'apple_verification_failed'];
        }
    }

    private function postAppleReceipt(string $url, array $request): array
    {
        $http = new \GuzzleHttp\Client(['timeout' => 20]);
        $response = $http->post($url, [
            'json' => $request,
            'headers' => [
                'Accept' => 'application/json',
            ],
            'http_errors' => false,
        ]);
        $body = json_decode((string) $response->getBody(), true);
        return is_array($body) ? $body : ['status' => -1];
    }

    public function userLog(bool $isPost, array $rs, array $user): array
    {
        $rows = $this->all('SELECT * FROM payment_logs WHERE uid = :uid ORDER BY id DESC', [':uid' => $this->uid($user)]);
        return $this->ok($rs, ['list' => array_map(fn($r) => [
            'id' => (int) $r['id'],
            'money' => (float) ($r['amount'] ?? 0),
            'coins' => (float) ($r['amount'] ?? 0),
            'status' => (int) ($r['status'] ?? 1),
            'type' => (string) ($r['provider'] ?? 'google'),
            'date' => $r['created_at'] ?? null,
            'created_at' => $r['created_at'] ?? null,
            'product_id' => $r['product_id'] ?? null,
            'order_id' => $r['order_id'] ?? null,
        ], $rows)]);
    }
}
