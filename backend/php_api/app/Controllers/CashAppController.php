<?php

namespace App\Controllers;

class CashAppController extends AppChatController
{
    public function index(bool $isPost, array $rs, array $user): array
    {
        $u = $this->findUser($this->uid($user));
        $business = $this->config['BUSINESS'] ?? [];
        $business['diamond_coin_multiplier'] = (float) $this->business('diamond_coin_multiplier', 6.0);
        $diamonds = (int) ($u['diamond'] ?? 0);
        $coins = (int) ($u['coins'] ?? 0);
        $dollars = (float) ($u['dollar_earnings'] ?? 0);
        $exchangeRate = (int) ($business['coins_per_100_usd'] ?? 1500000) / 100;
        return $this->ok($rs, [
            'coins' => $coins,
            'diamond' => $diamonds,
            'votes' => $diamonds,
            'total' => round($dollars, 8),
            'dollar' => round($dollars, 8),
            'dollar_earnings' => round($dollars, 8),
            'cash_min' => (float) ($business['cash_min'] ?? 1),
            'cash_rate' => $exchangeRate,
            'exchange_rate' => $exchangeRate,
            'diamond_rate' => $business['diamond_coin_multiplier'],
            'cash_start' => (int) ($business['cash_start'] ?? 1),
            'cash_end' => (int) ($business['cash_end'] ?? 31),
            'cash_max_times' => (int) ($business['cash_max_times'] ?? 10),
            'you_cash_count' => (int) ($this->one('SELECT COUNT(*) c FROM recharge_requests WHERE uid = :uid AND created_at >= DATE_FORMAT(UTC_TIMESTAMP(), "%Y-%m-01")', [':uid' => $this->uid($user)])['c'] ?? 0),
            'game_exchange_rate' => (int) ($business['game_exchange_rate'] ?? 0),
            'types' => $this->withdrawalAccountTypes(),
            'business' => $business,
        ]);
    }

    public function sendCoins(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $to = (int) ($_POST['to_uid'] ?? $_POST['touid'] ?? $_POST['uid'] ?? 0);
        $coins = max(1, (int) ($_POST['coins'] ?? $_POST['amount'] ?? 0));
        if ($uid <= 0 || $to <= 0 || $to === $uid) {
            return $this->fail($rs, 'no_user');
        }
        $dollarCost = $this->coinsToDollars($coins);
        if ($dollarCost <= 0) {
            return $this->fail($rs, 'invalid_rate');
        }
        $result = $this->transaction(function () use ($uid, $to, $coins, $dollarCost) {
            $firstUid = min($uid, $to);
            $secondUid = max($uid, $to);
            $lockedUsers = $this->all('SELECT id, dollar_earnings, coins FROM users WHERE id IN (:first_uid, :second_uid) ORDER BY id ASC FOR UPDATE', [
                ':first_uid' => $firstUid,
                ':second_uid' => $secondUid,
            ]);
            $lockedById = [];
            foreach ($lockedUsers as $lockedUser) {
                $lockedById[(int) $lockedUser['id']] = $lockedUser;
            }
            $sender = $lockedById[$uid] ?? null;
            $receiver = $lockedById[$to] ?? null;
            if (!$sender || !$receiver) {
                return ['error' => 'no_user'];
            }
            if ((float) ($sender['dollar_earnings'] ?? 0) + 0.00000001 < $dollarCost) {
                return ['error' => 'not_enough_money'];
            }
            $debited = $this->updateRows('UPDATE users
                SET dollar_earnings = dollar_earnings - :cost, updated_at = :updated_at
                WHERE id = :uid AND dollar_earnings >= :cost_check', [
                ':cost' => $dollarCost,
                ':cost_check' => $dollarCost,
                ':updated_at' => $this->now(),
                ':uid' => $uid,
            ]);
            if ($debited <= 0) {
                return ['error' => 'not_enough_money'];
            }
            $this->updateRows('UPDATE users SET coins = coins + :coins, updated_at = :updated_at WHERE id = :uid', [
                ':coins' => $coins,
                ':updated_at' => $this->now(),
                ':uid' => $to,
            ]);
            $this->execute('INSERT INTO wallet_transactions (uid, target_uid, currency, amount, amount_decimal, type, status, meta, created_at)
                VALUES (:uid, :target, "dollars", :amount, :amount_decimal, "transfer_send", 9, :meta, :created_at)', [
                ':uid' => $uid,
                ':target' => $to,
                ':amount' => $coins,
                ':amount_decimal' => $dollarCost,
                ':meta' => json_encode(['credited_coins' => $coins]),
                ':created_at' => $this->now(),
            ]);
            $this->execute('INSERT INTO wallet_transactions (uid, target_uid, currency, amount, amount_decimal, type, status, meta, created_at)
                VALUES (:uid, :target, "coins", :amount, NULL, "transfer_receive", 9, :meta, :created_at)', [
                ':uid' => $to,
                ':target' => $uid,
                ':amount' => $coins,
                ':meta' => json_encode(['debited_dollars' => $dollarCost]),
                ':created_at' => $this->now(),
            ]);
            $senderAfter = $this->one('SELECT dollar_earnings, coins FROM users WHERE id = :uid LIMIT 1', [':uid' => $uid]);
            $receiverAfter = $this->one('SELECT coins FROM users WHERE id = :uid LIMIT 1', [':uid' => $to]);
            return [
                'sender_dollar_earnings' => (float) ($senderAfter['dollar_earnings'] ?? 0),
                'sender_coins' => (int) ($senderAfter['coins'] ?? 0),
                'receiver_coins' => (int) ($receiverAfter['coins'] ?? 0),
            ];
        });
        if (!$result || isset($result['error'])) {
            return $this->fail($rs, $result['error'] ?? 'transfer_failed');
        }
        $this->invalidateUserCache([$uid, $to]);
        $this->publishSocket('user', 'updateUserData', [
            'coins' => $result['receiver_coins'],
        ], $to);
        $data = $this->index($isPost, $rs, $user);
        $data['data']['dollar'] = $result['sender_dollar_earnings'];
        $data['data']['dollar_earnings'] = $result['sender_dollar_earnings'];
        $data['data']['sender_coins'] = $result['sender_coins'];
        $data['data']['receiver_coins'] = $result['receiver_coins'];
        $data['data']['sent_coins'] = $coins;
        $data['data']['dollar_cost'] = $dollarCost;
        return $data;
    }

    private function coinsToDollars(int $coins): float
    {
        if ($coins <= 0) {
            return 0.0;
        }
        $coinsPer100 = (float) $this->business('coins_per_100_usd', 1500000);
        if ($coinsPer100 <= 0) {
            return 0.0;
        }
        return round(($coins / $coinsPer100) * 100, 8);
    }

    public function exchangeDiamond(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $diamonds = max(1, (int) ($_POST['diamond'] ?? $_POST['amount'] ?? 0));
        $rate = (float) $this->business('diamond_coin_multiplier', 6.0);
        if (!is_finite($rate) || $rate <= 0) return $this->fail($rs, 'invalid_rate');
        // Coin balances contain whole coins; match the app's conversion preview.
        $coins = (int) round($diamonds * $rate);
        if ($coins < 1) return $this->fail($rs, 'invalid_amount');
        $u = $this->findUser($uid);
        if (!$u || (int) $u['diamond'] < $diamonds) return $this->fail($rs, 'not_enough_diamond');
        $this->updateRows('UPDATE users SET diamond = diamond - :d, coins = coins + :c WHERE id = :uid', [':d' => $diamonds, ':c' => $coins, ':uid' => $uid]);
        $this->invalidateUserCache($uid);
        return $this->index($isPost, $rs, $user);
    }

    public function add_request(bool $isPost, array $rs, array $user): array
    {
        $uid = $this->uid($user);
        $rawAmount = $_POST['amount'] ?? $_POST['money'] ?? null;
        $amount = (is_string($rawAmount) || is_int($rawAmount))
            ? filter_var($rawAmount, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        if ($amount === false) {
            return $this->fail($rs, 'invalid_amount');
        }
        if ($uid <= 0) {
            return $this->fail($rs, 'no_user');
        }
        $accountId = (int) ($_POST['accountId'] ?? $_POST['account_id'] ?? 0);
        $rawAgency = $_POST['recharge_agency_id'] ?? $_POST['agencyId'] ?? $_POST['agency_id'] ?? 0;
        if ((!is_int($rawAgency) && !is_string($rawAgency)) || !preg_match('/^(?:0|[1-9][0-9]{0,14})$/D', (string) $rawAgency)) return $this->fail($rs, 'agency_not_found');
        $agencyId = (int) $rawAgency;
        $result = $this->transaction(function (\PDO $db) use ($uid, $amount, $accountId, $agencyId) {
            if ($agencyId > 0) {
                $stmt = $db->prepare('SELECT id FROM recharge_agencies WHERE id=? AND state=9 FOR UPDATE');
                $stmt->execute([$agencyId]);
                if (!$stmt->fetchColumn()) return ['error' => 'agency_not_found'];
                $stmt = $db->prepare('SELECT id FROM cash_accounts WHERE id=? AND uid=?');
                $stmt->execute([$accountId, $uid]);
                if (!$stmt->fetchColumn()) return ['error' => 'invalid_account'];
            }
            // Read current earnings, bypassing caches, and hold the user lock until insertion.
            // Compare in SQL to preserve the precision of the DECIMAL balance.
            $stmt = $db->prepare('SELECT id, dollar_earnings >= CAST(:amount AS DECIMAL(20,0)) AS has_balance FROM users WHERE id = :uid LIMIT 1 FOR UPDATE');
            $stmt->execute([':amount' => $amount, ':uid' => $uid]);
            $currentUser = $stmt->fetch(\PDO::FETCH_ASSOC);
            if (!$currentUser) {
                return ['error' => 'no_user'];
            }
            if (!(bool) $currentUser['has_balance']) {
                return ['error' => 'not_enough_money'];
            }

            // Approval still rechecks and deducts earnings; creation does not debit the wallet.
            $stmt = $db->prepare('INSERT INTO recharge_requests (uid, recharge_agency_id, currency, amount, status, note, created_at, updated_at) VALUES (:uid, :agency_id, :currency, :amount, 1, :note, :created_at, :updated_at)');
            $stmt->execute([
                ':uid' => $uid,
                ':agency_id' => $agencyId ?: null,
                ':currency' => 'dollars',
                ':amount' => $amount,
                ':note' => $agencyId > 0 ? 'account:' . $accountId : (string) ($_POST['note'] ?? ($accountId > 0 ? 'account:' . $accountId : '')),
                ':created_at' => $this->now(),
                ':updated_at' => $this->now(),
            ]);
            $id = (int) $db->lastInsertId();
            if ($id <= 0) {
                throw new \RuntimeException('Withdrawal request was not created.');
            }
            // Pending ledger entries have zero delta; earnings are debited at delivery.
            $stmt = $db->prepare('INSERT INTO wallet_transactions (uid,recharge_agency_id,withdrawal_request_id,currency,amount,amount_decimal,type,status,created_at) VALUES (?,?,?,\'dollars\',0,0,\'withdrawal_request\',1,UTC_TIMESTAMP())');
            $stmt->execute([$uid, $agencyId ?: null, $id]);
            return ['id' => $id];
        });
        if (!$result || isset($result['error'])) {
            return $this->fail($rs, $result['error'] ?? 'withdrawal_request_failed');
        }
        $data = $this->index($isPost, $rs, $user);
        $payload = $data['data'] ?? [];
        $payload['id'] = $result['id'];
        $payload['created'] = true;
        return $this->ok($rs, $payload);
    }

    public function my_cash_accounts(bool $isPost, array $rs, array $user): array
    {
        return $this->ok($rs, ['list' => array_map(fn($r) => $this->cashAccountPayload($r), $this->all('SELECT * FROM cash_accounts WHERE uid = :uid', [':uid' => $this->uid($user)]))]);
    }

    public function charge_agency(bool $isPost, array $rs, array $user): array
    {
        return $this->ok($rs, ['list' => $this->all('SELECT id,uid,name,country_code,phone,image AS icon, CONCAT("+",country_code,phone) AS description FROM recharge_agencies WHERE state=9 ORDER BY id')]);
    }

    public function agency_dashboard(bool $isPost, array $rs, array $user): array
    {
        try {
            if (!$this->db) throw new \RuntimeException('database_unavailable');
            $agency = (new \App\Services\RechargeAgencyService($this->db))->owned($this->uid($user));
            $requests = $this->all('SELECT rr.*, u.name AS user_name, ca.name AS account_name, ca.account AS account_number, ca.type AS account_type FROM recharge_requests rr LEFT JOIN users u ON u.id=rr.uid LEFT JOIN cash_accounts ca ON ca.id=CAST(REPLACE(rr.note,"account:","") AS UNSIGNED) AND ca.uid=rr.uid WHERE rr.recharge_agency_id=:id AND rr.status=1 ORDER BY rr.id DESC', [':id' => $agency['id']]);
            return $this->ok($rs, ['agency' => $agency, 'requests' => $requests]);
        } catch (\RuntimeException $e) {
            return $this->fail($rs, $e instanceof \PDOException ? 'agency_operation_failed' : $e->getMessage());
        }
    }

    public function agency_send_coins(bool $isPost, array $rs, array $user): array
    {
        try {
            if (!$isPost || !$this->db) throw new \RuntimeException('invalid_request');
            $result = (new \App\Services\RechargeAgencyService($this->db))->sendCoins($this->uid($user), (int) ($_POST['recipient_id'] ?? 0), $_POST['coins'] ?? '', (string) ($_POST['operation_key'] ?? ''));
            $this->invalidateUserCache($result['recipient_id']);
            $recipient = $this->one('SELECT coins FROM users WHERE id=:id', [':id' => $result['recipient_id']]);
            $this->publishSocket('user', 'updateUserData', ['coins' => (int) $recipient['coins']], $result['recipient_id']);
            return $this->agency_dashboard($isPost, $rs, $user);
        } catch (\RuntimeException $e) {
            return $this->fail($rs, $e instanceof \PDOException ? 'agency_operation_failed' : $e->getMessage());
        }
    }

    public function agency_deliver(bool $isPost, array $rs, array $user): array
    {
        try {
            if (!$isPost || !$this->db) throw new \RuntimeException('invalid_request');
            $result = (new \App\Services\RechargeAgencyService($this->db))->deliver($this->uid($user), (int) ($_POST['request_id'] ?? 0));
            $this->invalidateUserCache($result['user_id']);
            return $this->agency_dashboard($isPost, $rs, $user);
        } catch (\RuntimeException $e) {
            return $this->fail($rs, $e instanceof \PDOException ? 'agency_operation_failed' : $e->getMessage());
        }
    }

    public function cash_request_list(bool $isPost, array $rs, array $user): array
    {
        return $this->ok($rs, ['list' => array_map(fn($r) => $this->cashRequestPayload($r), $this->all('SELECT rr.*, ca.type AS account_type, ca.name AS account_name, ca.account AS account_number FROM recharge_requests rr LEFT JOIN cash_accounts ca ON ca.id = CAST(REPLACE(rr.note, "account:", "") AS UNSIGNED) AND ca.uid=rr.uid WHERE rr.uid = :uid ORDER BY rr.id DESC', [':uid' => $this->uid($user)]))]);
    }

    public function add_cash_account(bool $isPost, array $rs, array $user): array
    {
        $id = $this->execute('INSERT INTO cash_accounts (uid, type, name, account, created_at) VALUES (:uid, :type, :name, :account, :created_at)', [':uid' => $this->uid($user), ':type' => (string) ($_POST['type'] ?? ''), ':name' => (string) ($_POST['name'] ?? ''), ':account' => (string) ($_POST['account'] ?? ''), ':created_at' => $this->now()]);
        $row = $this->one('SELECT * FROM cash_accounts WHERE id = :id', [':id' => $id]);
        return $this->ok($rs, ['id' => $id, 'account' => $this->cashAccountPayload($row)]);
    }
    
    public function delete_cash_account(bool $isPost, array $rs, array $user): array
    {
        $this->updateRows('DELETE FROM cash_accounts WHERE id = :id AND uid = :uid', [':id' => (int) ($_POST['id'] ?? 0), ':uid' => $this->uid($user)]);
        return $this->ok($rs, ['deleted' => true]);
    }

    private function withdrawalAccountTypes(): array
    {
        return $this->config['WITHDRAWAL_ACCOUNT_TYPES'] ?? [];
    }

    private function cashAccountPayload(?array $row): array
    {
        if (!$row) return [];
        return [
            'id' => (int) $row['id'],
            'uid' => (int) $row['uid'],
            'type' => (int) $row['type'],
            'account_bank' => (string) ($row['name'] ?? ''),
            'name' => (string) ($row['name'] ?? ''),
            'account' => (string) ($row['account'] ?? ''),
            'create_at' => $row['created_at'] ?? null,
            'created_at' => $row['created_at'] ?? null,
        ];
    }

    private function cashRequestPayload(array $row): array
    {
        $agency = !empty($row['recharge_agency_id'])
            ? $this->one('SELECT id,name,image AS icon,country_code,phone FROM recharge_agencies WHERE id=:id', [':id' => $row['recharge_agency_id']]) : null;
        return [
            'id' => (int) $row['id'],
            'uid' => (int) $row['uid'],
            'money' => (float) ($row['amount'] ?? 0),
            'votes' => (int) ($row['amount'] ?? 0),
            'status' => (int) ($row['status'] ?? 1),
            'type' => (int) ($row['account_type'] ?? 0),
            'account_bank' => (string) ($row['account_name'] ?? ''),
            'account' => (string) ($row['account_number'] ?? ''),
            'recharge_agency_id' => (int) ($row['recharge_agency_id'] ?? 0),
            'recharge_agency' => $agency,
            'name' => (string) ($row['account_name'] ?? ''),
            'created_at' => $row['created_at'] ?? null,
        ];
    }
}
