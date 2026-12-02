<?php

namespace App\Services;

use PDO;
use RuntimeException;

/** Balances here belong to the cash agency, never to its owner's wallet. */
class RechargeAgencyService
{
    public function __construct(private PDO $db) {}

    private function query(string $sql, array $params = []): \PDOStatement
    {
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt;
    }

    private function tx(callable $operation): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $operation();
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            throw $e;
        }
    }

    public static function positiveInteger(mixed $value): int
    {
        if (!is_string($value) && !is_int($value)) throw new RuntimeException('invalid_amount');
        if (!preg_match('/^[1-9][0-9]{0,14}$/D', (string) $value)) throw new RuntimeException('invalid_amount');
        return (int) $value;
    }

    public function owned(int $uid, bool $lock = false): array
    {
        $row = $this->query('SELECT a.* FROM recharge_agencies a INNER JOIN users u ON u.recharge_agency_id = a.id AND u.id = a.uid WHERE a.uid = ?' . ($lock ? ' FOR UPDATE' : ''), [$uid])->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('agency_not_owned');
        return $row;
    }

    public function save(array $input): array
    {
        $id = (int) ($input['id'] ?? 0);
        $uid = self::positiveInteger($input['uid'] ?? '');
        $name = trim((string) ($input['name'] ?? ''));
        $code = ltrim(trim((string) ($input['country_code'] ?? '')), '+');
        $phone = trim((string) ($input['phone'] ?? ''));
        $image = trim((string) ($input['image'] ?? ''));
        $state = (int) ($input['state'] ?? 9);
        if ($name === '' || mb_strlen($name) > 120 || !preg_match('/^[1-9][0-9]{0,3}$/D', $code)
            || !preg_match('/^[1-9][0-9]{3,13}$/D', $phone) || strlen($code . $phone) > 15 || strlen($code . $phone) < 7
            || !filter_var($image, FILTER_VALIDATE_URL) || !in_array(strtolower((string) parse_url($image, PHP_URL_SCHEME)), ['https', 'http'], true)
            || strlen($image) > 500 || !in_array($state, [9, 3], true)) {
            throw new RuntimeException('Enter a name, country calling code, phone without its leading local zero, image URL and valid state.');
        }
        return $this->tx(function () use ($id, $uid, $name, $code, $phone, $image, $state) {
            $old = $id ? $this->query('SELECT * FROM recharge_agencies WHERE id = ? FOR UPDATE', [$id])->fetch(PDO::FETCH_ASSOC) : null;
            if ($id && !$old) throw new RuntimeException('agency_not_found');
            $owner = $this->query('SELECT id, recharge_agency_id FROM users WHERE id = ? FOR UPDATE', [$uid])->fetch(PDO::FETCH_ASSOC);
            if (!$owner) throw new RuntimeException('no_user');
            if ((int) $owner['recharge_agency_id'] > 0 && (int) $owner['recharge_agency_id'] !== $id) throw new RuntimeException('User already owns a recharge agency.');
            if ($id) {
                $this->query('UPDATE recharge_agencies SET uid=?, name=?, country_code=?, phone=?, image=?, state=?, updated_at=UTC_TIMESTAMP() WHERE id=?', [$uid, $name, $code, $phone, $image, $state, $id]);
                $this->query('UPDATE users SET recharge_agency_id=NULL WHERE recharge_agency_id=? AND id<>?', [$id, $uid]);
            } else {
                $this->query('INSERT INTO recharge_agencies (uid,name,country_code,phone,image,state,created_at) VALUES (?,?,?,?,?,?,UTC_TIMESTAMP())', [$uid, $name, $code, $phone, $image, $state]);
                $id = (int) $this->db->lastInsertId();
            }
            $this->query('UPDATE users SET recharge_agency_id=? WHERE id=?', [$id, $uid]);
            return ['id' => $id, 'uids' => array_unique([$uid, (int) ($old['uid'] ?? $uid)])];
        });
    }

    private function operationKey(string $key): void
    {
        if (!preg_match('/^[a-zA-Z0-9_-]{16,100}$/D', $key)) throw new RuntimeException('invalid_operation_key');
    }

    private function replay(int $id, string $key, string $type, string $amount, ?int $target, int $actor): bool
    {
        $row = $this->query('SELECT * FROM recharge_agency_logs WHERE agency_id=? AND operation_key=?', [$id, $key])->fetch(PDO::FETCH_ASSOC);
        if (!$row) return false;
        // Compare decimals in SQL, without converting money to floating point.
        $same = $this->query('SELECT id FROM recharge_agency_logs WHERE id=? AND type=? AND amount=CAST(? AS DECIMAL(23,8)) AND COALESCE(target_uid,0)=? AND actor_id=?', [$row['id'], $type, $amount, $target ?? 0, $actor])->fetchColumn();
        if (!$same) throw new RuntimeException('operation_conflict');
        return true;
    }

    private function log(int $id, string $type, string $currency, string $amount, int $actor, string $key, ?int $target = null, ?int $request = null): void
    {
        $this->query('INSERT INTO recharge_agency_logs (agency_id,type,currency,amount,actor_id,operation_key,target_uid,withdrawal_request_id,coins_balance,usd_balance,created_at) SELECT id,?,?,?,?,?,?,?,coins_balance,usd_balance,UTC_TIMESTAMP() FROM recharge_agencies WHERE id=?', [$type, $currency, $amount, $actor, $key, $target, $request, $id]);
    }

    public function adminPayment(int $id, int $admin, string $type, mixed $amount, string $key): void
    {
        $this->operationKey($key);
        if ($type === 'admin_coins') {
            $amount = (string) self::positiveInteger($amount);
        } elseif ($type === 'admin_usd') {
            if (!is_string($amount) || !preg_match('/^(?:0|[1-9][0-9]{0,9})(?:\.[0-9]{1,2})?$/D', $amount) || !preg_match('/[1-9]/', $amount)) throw new RuntimeException('invalid_amount');
        } else {
            throw new RuntimeException('invalid_operation');
        }
        $this->tx(function () use ($id, $admin, $type, $amount, $key) {
            if (!$this->query('SELECT id FROM recharge_agencies WHERE id=? FOR UPDATE', [$id])->fetchColumn()) throw new RuntimeException('agency_not_found');
            if ($this->replay($id, $key, $type, $type === 'admin_usd' ? '-' . $amount : $amount, null, $admin)) return;
            if ($type === 'admin_coins') {
                $this->query('UPDATE recharge_agencies SET coins_balance=coins_balance+?,updated_at=UTC_TIMESTAMP() WHERE id=?', [$amount, $id]);
            } else {
                if ($this->query('UPDATE recharge_agencies SET usd_balance=usd_balance-?,updated_at=UTC_TIMESTAMP() WHERE id=? AND usd_balance>=?', [$amount, $id, $amount])->rowCount() !== 1) throw new RuntimeException('not_enough_agency_usd');
            }
            $this->log($id, $type, $type === 'admin_coins' ? 'coins' : 'USD', $type === 'admin_coins' ? $amount : '-' . $amount, $admin, $key);
        });
    }

    public function sendCoins(int $uid, int $target, mixed $amount, string $key): array
    {
        $amount = (string) self::positiveInteger($amount);
        $this->operationKey($key);
        return $this->tx(function () use ($uid, $target, $amount, $key) {
            $agency = $this->owned($uid, true);
            $id = (int) $agency['id'];
            if ($this->replay($id, $key, 'user_coins', '-' . $amount, $target, $uid)) return ['recipient_id' => $target];
            if (!$this->query('SELECT id FROM users WHERE id=? FOR UPDATE', [$target])->fetchColumn()) throw new RuntimeException('no_user');
            if ($this->query('UPDATE recharge_agencies SET coins_balance=coins_balance-?,updated_at=UTC_TIMESTAMP() WHERE id=? AND coins_balance>=?', [$amount, $id, $amount])->rowCount() !== 1) throw new RuntimeException('not_enough_agency_coins');
            $this->query('UPDATE users SET coins=coins+?,updated_at=UTC_TIMESTAMP() WHERE id=?', [$amount, $target]);
            $this->query('INSERT INTO wallet_transactions (uid,target_uid,recharge_agency_id,currency,amount,type,status,created_at) VALUES (?,?,?,\'coins\',?,\'agency_coins_receive\',9,UTC_TIMESTAMP())', [$target, $uid, $id, $amount]);
            $this->log($id, 'user_coins', 'coins', '-' . $amount, $uid, $key, $target);
            return ['recipient_id' => $target];
        });
    }

    public function deliver(int $uid, int $requestId): array
    {
        return $this->tx(function () use ($uid, $requestId) {
            $agency = $this->owned($uid, true);
            $id = (int) $agency['id'];
            $request = $this->query('SELECT * FROM recharge_requests WHERE id=? AND recharge_agency_id=? FOR UPDATE', [$requestId, $id])->fetch(PDO::FETCH_ASSOC);
            if (!$request) throw new RuntimeException('withdrawal_not_found');
            if ((int) $request['status'] === 9 && $this->query('SELECT id FROM recharge_agency_logs WHERE agency_id=? AND withdrawal_request_id=? AND type=\'withdrawal_delivered\'', [$id, $requestId])->fetchColumn()) return ['user_id' => (int) $request['uid']];
            if ((int) $request['status'] !== 1) throw new RuntimeException('withdrawal_already_processed');
            $amount = (string) self::positiveInteger($request['amount']);
            $target = (int) $request['uid'];
            if ($this->query('UPDATE users SET dollar_earnings=dollar_earnings-?,updated_at=UTC_TIMESTAMP() WHERE id=? AND dollar_earnings>=?', [$amount, $target, $amount])->rowCount() !== 1) throw new RuntimeException('not_enough_money');
            $this->query('UPDATE recharge_agencies SET usd_balance=usd_balance+?,updated_at=UTC_TIMESTAMP() WHERE id=?', [$amount, $id]);
            $this->query('UPDATE recharge_requests SET status=9,processed_at=UTC_TIMESTAMP(),updated_at=UTC_TIMESTAMP() WHERE id=?', [$requestId]);
            if ($this->query('UPDATE wallet_transactions SET status=9,amount=-?,amount_decimal=-? WHERE withdrawal_request_id=? AND recharge_agency_id=? AND type=\'withdrawal_request\' AND status=1', [$amount, $amount, $requestId, $id])->rowCount() !== 1) throw new RuntimeException('withdrawal_ledger_missing');
            $this->log($id, 'withdrawal_delivered', 'USD', $amount, $uid, 'withdrawal_' . $requestId, $target, $requestId);
            return ['user_id' => $target];
        });
    }
}
