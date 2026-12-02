<?php

namespace App\Admin;

use Core\AppChatDatabase;
use PDO;

class AdminRepository extends AppChatDatabase
{
    private const AGENCY_MEMBER_ROLES = [5, 9];

    public function fetchOne(string $sql, array $params = []): ?array
    {
        return $this->one($sql, $params);
    }

    public function fetchAll(string $sql, array $params = []): array
    {
        return $this->all($sql, $params);
    }

    public function insert(string $sql, array $params = []): int
    {
        return $this->execute($sql, $params);
    }

    public function update(string $sql, array $params = []): int
    {
        return $this->updateRows($sql, $params);
    }

    public function tx(callable $callback): mixed
    {
        return $this->transaction($callback);
    }

    public function utcNow(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    public function saveAdminProfile(int $adminId, array $fields, string $expectedPasswordHash): void
    {
        if (!$this->db) {
            throw new \RuntimeException('Unable to save your profile. Please try again.');
        }
        // Use strict PDO operations here: the general helpers swallow SQL errors.
        $this->db->beginTransaction();
        try {
            $stmt = $this->db->prepare('SELECT password_hash FROM admin_users WHERE id = :id AND state = 9 FOR UPDATE');
            $stmt->execute([':id' => $adminId]);
            $row = $stmt->fetch();
            if (!$row || ($expectedPasswordHash && !hash_equals((string) $row['password_hash'], $expectedPasswordHash))) {
                throw new \RuntimeException('Your account changed. Reload the page and try again.');
            }
            $sets = ['updated_at = :updated_at'];
            $params = [':id' => $adminId, ':updated_at' => $this->utcNow()];
            foreach (['name', 'profile_image', 'password_hash'] as $field) {
                if (array_key_exists($field, $fields)) {
                    $sets[] = "`$field` = :$field";
                    $params[":$field"] = $fields[$field];
                }
            }
            $stmt = $this->db->prepare('UPDATE admin_users SET ' . implode(', ', $sets) . ' WHERE id = :id');
            $stmt->execute($params);
            $this->db->commit();
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) $this->db->rollBack();
            if ($e instanceof \PDOException) {
                error_log('Admin profile update failed: ' . $e->getMessage());
                throw new \RuntimeException('Unable to save your profile. Please try again.', 0, $e);
            }
            throw $e;
        }
    }

    public function hasAdminSchema(): bool
    {
        return (bool) $this->fetchOne(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "admin_users" LIMIT 1'
        );
    }

    public function tableExists(string $table): bool
    {
        return (bool) $this->fetchOne(
            'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table LIMIT 1',
            [':table' => $table]
        );
    }

    public function count(string $sql, array $params = []): int
    {
        return (int) ($this->fetchOne($sql, $params)['c'] ?? 0);
    }

    public function safeLimit(int $limit, int $max = 100): int
    {
        return max(1, min($max, $limit));
    }

    public function paginateParams(): array
    {
        $page = max(1, (int) ($_GET['p'] ?? 1));
        $limit = $this->safeLimit((int) ($_GET['limit'] ?? 25));
        return [$page, $limit, ($page - 1) * $limit];
    }

    public function updateById(string $table, int $id, array $fields, array $allowed): int
    {
        $sets = [];
        $params = [':id' => $id];
        foreach ($fields as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            $sets[] = "`$key` = :$key";
            $params[":$key"] = $value;
        }
        if (!$sets) {
            return 0;
        }
        if ($this->columnExists($table, 'updated_at')) {
            $sets[] = 'updated_at = :updated_at';
            $params[':updated_at'] = $this->utcNow();
        }
        return $this->update("UPDATE `$table` SET " . implode(', ', $sets) . ' WHERE id = :id', $params);
    }

    public function columnExists(string $table, string $column): bool
    {
        return (bool) $this->fetchOne(
            'SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :table AND COLUMN_NAME = :column LIMIT 1',
            [':table' => $table, ':column' => $column]
        );
    }

    public function invalidateUserCache(int|array $uids): void
    {
        foreach ((array) $uids as $uid) {
            $uid = (int) $uid;
            if ($uid <= 0) {
                continue;
            }
            try {
                (new \Core\RedisManager())->delete("user:$uid:full_data");
            } catch (\Throwable) {
            }
        }
    }

    public function ensureRocketLevelColumns(): void
    {
        if (!$this->tableExists('rocket_levels')) {
            throw new \RuntimeException('rocket_levels table is missing.');
        }
        if (!$this->columnExists('rocket_levels', 'icon')) {
            $this->update('ALTER TABLE rocket_levels ADD COLUMN icon VARCHAR(500) NULL AFTER score');
        }
        if (!$this->columnExists('rocket_levels', 'global')) {
            $after = $this->columnExists('rocket_levels', 'icon') ? 'icon' : 'score';
            $this->update('ALTER TABLE rocket_levels ADD COLUMN `global` VARCHAR(500) NULL AFTER `' . $after . '`');
        }
        if (!$this->columnExists('rocket_levels', 'icon_anim')) {
            $this->update('ALTER TABLE rocket_levels ADD COLUMN icon_anim VARCHAR(500) NULL AFTER anim');
        }
    }

    public function applyCommentState(int $commentId, int $newState): array
    {
        if (!$this->db) {
            throw new \RuntimeException('Database connection unavailable.');
        }
        $now = $this->utcNow();
        try {
            $this->db->beginTransaction();
            $stmt = $this->db->prepare('SELECT id, post_id, state FROM comments WHERE id = :id LIMIT 1 FOR UPDATE');
            $stmt->execute([':id' => $commentId]);
            $comment = $stmt->fetch();
            if (!$comment) {
                throw new \RuntimeException('Comment not found.');
            }

            $oldState = (int) $comment['state'];
            $postId = (int) $comment['post_id'];
            $delta = 0;
            if ($oldState !== $newState) {
                $stmt = $this->db->prepare('UPDATE comments SET state = :state, updated_at = :updated_at WHERE id = :id');
                $stmt->execute([
                    ':state' => $newState,
                    ':updated_at' => $now,
                    ':id' => $commentId,
                ]);

                $wasActive = $oldState === 9;
                $isActive = $newState === 9;
                if ($wasActive !== $isActive) {
                    $delta = $isActive ? 1 : -1;
                    $sql = $delta > 0
                        ? 'UPDATE posts SET comment_count = comment_count + 1, updated_at = :updated_at WHERE id = :post_id'
                        : 'UPDATE posts SET comment_count = GREATEST(0, comment_count - 1), updated_at = :updated_at WHERE id = :post_id';
                    $stmt = $this->db->prepare($sql);
                    $stmt->execute([
                        ':updated_at' => $now,
                        ':post_id' => $postId,
                    ]);
                }
            }

            $this->db->commit();
            return [
                'comment_id' => $commentId,
                'post_id' => $postId,
                'old_state' => $oldState,
                'new_state' => $newState,
                'changed' => $oldState !== $newState,
                'count_delta' => $delta,
            ];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function recountPostCommentCount(int $postId): int
    {
        $count = $this->count('SELECT COUNT(*) c FROM comments WHERE post_id = :post_id AND state = 9', [':post_id' => $postId]);
        $this->update('UPDATE posts SET comment_count = :comment_count, updated_at = :updated_at WHERE id = :post_id', [
            ':comment_count' => $count,
            ':updated_at' => $this->utcNow(),
            ':post_id' => $postId,
        ]);
        return $count;
    }

    public function processWithdrawalRequest(int $requestId, int $newStatus): array
    {
        if (!$this->db) {
            throw new \RuntimeException('Database connection unavailable.');
        }
        if (!in_array($newStatus, [2, 9], true)) {
            throw new \RuntimeException('Withdrawal requests can only be approved or rejected.');
        }

        $now = $this->utcNow();
        try {
            $this->db->beginTransaction();

            $stmt = $this->db->prepare('SELECT * FROM recharge_requests WHERE id = :id LIMIT 1 FOR UPDATE');
            $stmt->execute([':id' => $requestId]);
            $request = $stmt->fetch();
            if (!$request) {
                throw new \RuntimeException('Withdrawal request not found.');
            }

            $oldStatus = (int) ($request['status'] ?? 1);
            $uid = (int) ($request['uid'] ?? 0);
            $amount = (int) ($request['amount'] ?? 0);
            if ($uid <= 0 || $amount <= 0) {
                throw new \RuntimeException('Withdrawal request has invalid user or amount.');
            }
            if ($oldStatus !== 1) {
                throw new \RuntimeException('Withdrawal request has already been processed.');
            }
            if (!empty($request['recharge_agency_id']) && $newStatus === 9) {
                throw new \RuntimeException('This withdrawal must be marked delivered by its recharge agency owner.');
            }

            if ($newStatus === 9) {
                $stmt = $this->db->prepare('SELECT id, dollar_earnings FROM users WHERE id = :uid LIMIT 1 FOR UPDATE');
                $stmt->execute([':uid' => $uid]);
                $user = $stmt->fetch();
                if (!$user) {
                    throw new \RuntimeException('Withdrawal user not found.');
                }
                if ((float) ($user['dollar_earnings'] ?? 0) + 0.00000001 < $amount) {
                    throw new \RuntimeException('Insufficient dollar balance for withdrawal.');
                }

                $stmt = $this->db->prepare('UPDATE users SET dollar_earnings = dollar_earnings - :amount, updated_at = :updated_at WHERE id = :uid AND dollar_earnings >= :amount_check');
                $stmt->execute([
                    ':amount' => $amount,
                    ':amount_check' => $amount,
                    ':updated_at' => $now,
                    ':uid' => $uid,
                ]);
                if ($stmt->rowCount() !== 1) {
                    throw new \RuntimeException('Insufficient dollar balance for withdrawal.');
                }

                $meta = json_encode([
                    'withdrawal_request_id' => $requestId,
                    'request_currency' => (string) ($request['currency'] ?? ''),
                    'request_note' => (string) ($request['note'] ?? ''),
                ], JSON_UNESCAPED_SLASHES);
                $amountDelta = -$amount;
                if ($this->columnExists('wallet_transactions', 'withdrawal_request_id') && $this->fetchOne('SELECT id FROM wallet_transactions WHERE withdrawal_request_id=:id', [':id' => $requestId])) {
                    $stmt = $this->db->prepare('UPDATE wallet_transactions SET amount=:amount,amount_decimal=:amount_decimal,status=9 WHERE withdrawal_request_id=:id AND status=1');
                    $stmt->execute([':amount' => $amountDelta, ':amount_decimal' => $amountDelta, ':id' => $requestId]);
                    if ($stmt->rowCount() !== 1) throw new \RuntimeException('Withdrawal ledger was already processed.');
                } elseif ($this->columnExists('wallet_transactions', 'meta') && $this->columnExists('wallet_transactions', 'amount_decimal')) {
                    $stmt = $this->db->prepare('INSERT INTO wallet_transactions (uid, currency, amount, amount_decimal, type, status, meta, created_at) VALUES (:uid, "dollars", :amount, :amount_decimal, "withdrawal_approval", 9, :meta, :created_at)');
                    $stmt->execute([
                        ':uid' => $uid,
                        ':amount' => $amountDelta,
                        ':amount_decimal' => $amountDelta,
                        ':meta' => $meta,
                        ':created_at' => $now,
                    ]);
                } elseif ($this->columnExists('wallet_transactions', 'meta')) {
                    $stmt = $this->db->prepare('INSERT INTO wallet_transactions (uid, currency, amount, type, status, meta, created_at) VALUES (:uid, "dollars", :amount, "withdrawal_approval", 9, :meta, :created_at)');
                    $stmt->execute([
                        ':uid' => $uid,
                        ':amount' => $amountDelta,
                        ':meta' => $meta,
                        ':created_at' => $now,
                    ]);
                } else {
                    $stmt = $this->db->prepare('INSERT INTO wallet_transactions (uid, currency, amount, type, status, created_at) VALUES (:uid, "dollars", :amount, "withdrawal_approval", 9, :created_at)');
                    $stmt->execute([
                        ':uid' => $uid,
                        ':amount' => $amountDelta,
                        ':created_at' => $now,
                    ]);
                }
            }

            if ($newStatus === 2 && $this->columnExists('wallet_transactions', 'withdrawal_request_id')) {
                $stmt = $this->db->prepare('UPDATE wallet_transactions SET status=2 WHERE withdrawal_request_id=? AND status=1');
                $stmt->execute([$requestId]);
            }
            $stmt = $this->db->prepare('UPDATE recharge_requests SET status = :status, processed_at = :processed_at, updated_at = :updated_at WHERE id = :id AND status = 1');
            $stmt->execute([
                ':status' => $newStatus,
                ':processed_at' => $now,
                ':updated_at' => $now,
                ':id' => $requestId,
            ]);
            if ($stmt->rowCount() !== 1) {
                throw new \RuntimeException('Withdrawal request has already been processed.');
            }

            $this->db->commit();
            $this->invalidateUserCache($uid);
            return [
                'request_id' => $requestId,
                'uid' => $uid,
                'amount' => $amount,
                'balance_field' => 'dollar_earnings',
                'old_status' => $oldStatus,
                'status' => $newStatus,
                'wallet_logged' => $newStatus === 9,
            ];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function closeRoomPermanently(int $roomId): array
    {
        if (!$this->db) {
            throw new \RuntimeException('Database connection unavailable.');
        }
        if ($roomId <= 0) {
            throw new \RuntimeException('Invalid room id.');
        }

        try {
            $this->db->beginTransaction();

            $stmt = $this->db->prepare('SELECT * FROM rooms WHERE id = :id LIMIT 1 FOR UPDATE');
            $stmt->execute([':id' => $roomId]);
            $room = $stmt->fetch();
            if (!$room) {
                throw new \RuntimeException('Room not found.');
            }
            if ((int) ($room['state'] ?? 0) !== 9) {
                throw new \RuntimeException('Only active rooms can be closed.');
            }

            $ownerUid = (int) ($room['uid'] ?? 0);
            $userUids = [$ownerUid];

            $stmt = $this->db->prepare('SELECT uid FROM room_members WHERE rid = :rid');
            $stmt->execute([':rid' => $roomId]);
            foreach ($stmt->fetchAll() as $row) {
                $userUids[] = (int) ($row['uid'] ?? 0);
            }

            $stmt = $this->db->prepare('SELECT uid FROM room_seats WHERE rid = :rid AND uid IS NOT NULL');
            $stmt->execute([':rid' => $roomId]);
            foreach ($stmt->fetchAll() as $row) {
                $userUids[] = (int) ($row['uid'] ?? 0);
            }

            if ($this->tableExists('room_red_box_claims') && $this->tableExists('room_red_boxes')) {
                $stmt = $this->db->prepare('DELETE FROM room_red_box_claims WHERE box_id IN (SELECT id FROM room_red_boxes WHERE rid = :rid)');
                $stmt->execute([':rid' => $roomId]);
            }
            if ($this->tableExists('room_red_boxes')) {
                $stmt = $this->db->prepare('DELETE FROM room_red_boxes WHERE rid = :rid');
                $stmt->execute([':rid' => $roomId]);
            }
            if ($this->tableExists('room_seat_requests')) {
                $stmt = $this->db->prepare('DELETE FROM room_seat_requests WHERE rid = :rid');
                $stmt->execute([':rid' => $roomId]);
            }

            $stmt = $this->db->prepare('DELETE FROM room_seats WHERE rid = :rid');
            $stmt->execute([':rid' => $roomId]);

            $stmt = $this->db->prepare('DELETE FROM room_members WHERE rid = :rid');
            $stmt->execute([':rid' => $roomId]);

            if ($this->columnExists('users', 'online_rid')) {
                $stmt = $this->db->prepare('UPDATE users SET online_rid = 0, updated_at = :updated_at WHERE online_rid = :rid');
                $stmt->execute([':updated_at' => $this->utcNow(), ':rid' => $roomId]);
            }

            $stmt = $this->db->prepare('DELETE FROM rooms WHERE id = :id');
            $stmt->execute([':id' => $roomId]);
            if ($stmt->rowCount() !== 1) {
                throw new \RuntimeException('Room delete failed.');
            }

            $this->db->commit();

            $userUids = array_values(array_unique(array_filter(array_map('intval', $userUids))));
            return [
                'room_id' => $roomId,
                'owner_uid' => $ownerUid,
                'user_uids' => $userUids,
            ];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function saveAgency(array $fields): int
    {
        if (!$this->db) {
            throw new \RuntimeException('Database connection unavailable.');
        }
        $id = (int) ($fields['id'] ?? 0);
        $uid = (int) ($fields['uid'] ?? 0);
        $name = trim((string) ($fields['name'] ?? ''));
        if ($name === '') {
            throw new \RuntimeException('Agency name is required.');
        }
        $now = $this->utcNow();
        try {
            $this->db->beginTransaction();
            if ($id > 0) {
                $agency = $this->lockedAgency($id);
                if (!$agency) {
                    throw new \RuntimeException('Agency not found.');
                }
                if ((int) ($fields['state'] ?? $agency['state']) === 0 && $this->activeAgencyMemberCount($id) > 0) {
                    throw new \RuntimeException('Remove active members before deleting this agency.');
                }
                $stmt = $this->db->prepare('UPDATE agencies SET name = :name, icon = :icon, badge = :badge, notice = :notice, description = :description, percentage = :percentage, level = :level, state = :state, updated_at = :updated_at WHERE id = :id');
                $stmt->execute([
                    ':name' => $name,
                    ':icon' => $fields['icon'] ?? null,
                    ':badge' => $fields['badge'] ?? null,
                    ':notice' => $fields['notice'] ?? null,
                    ':description' => $fields['description'] ?? null,
                    ':percentage' => (float) ($fields['percentage'] ?? 0),
                    ':level' => (int) ($fields['level'] ?? 0),
                    ':state' => (int) ($fields['state'] ?? 9),
                    ':updated_at' => $now,
                    ':id' => $id,
                ]);
                $this->db->commit();
                return $id;
            }

            $this->assertUserExists($uid);
            $this->assertUserCanJoinAgency($uid, 0);
            $stmt = $this->db->prepare('INSERT INTO agencies (uid, name, icon, badge, notice, description, percentage, balance, income, level, state, created_at, updated_at) VALUES (:uid, :name, :icon, :badge, :notice, :description, :percentage, 0, 0, :level, :state, :created_at, :updated_at)');
            $stmt->execute([
                ':uid' => $uid,
                ':name' => $name,
                ':icon' => $fields['icon'] ?? null,
                ':badge' => $fields['badge'] ?? null,
                ':notice' => $fields['notice'] ?? null,
                ':description' => $fields['description'] ?? null,
                ':percentage' => (float) ($fields['percentage'] ?? 0),
                ':level' => (int) ($fields['level'] ?? 0),
                ':state' => (int) ($fields['state'] ?? 9),
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
            $id = (int) $this->db->lastInsertId();
            $this->upsertAgencyMember($id, $uid, 9, 9, $now);
            $this->db->commit();
            $this->invalidateUserCache($uid);
            return $id;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function changeAgencyOwner(int $agencyId, int $newOwnerUid): array
    {
        if (!$this->db) {
            throw new \RuntimeException('Database connection unavailable.');
        }
        $now = $this->utcNow();
        try {
            $this->db->beginTransaction();
            $agency = $this->lockedAgency($agencyId);
            if (!$agency || (int) $agency['state'] === 0) {
                throw new \RuntimeException('Agency not found.');
            }
            $oldOwnerUid = (int) $agency['uid'];
            $this->assertUserExists($newOwnerUid);
            $this->assertUserCanJoinAgency($newOwnerUid, $agencyId);
            $this->upsertAgencyMember($agencyId, $newOwnerUid, 9, 9, $now);
            if ($oldOwnerUid !== $newOwnerUid) {
                $stmt = $this->db->prepare('UPDATE agency_members SET role = 5 WHERE agency_id = :agency_id AND uid = :uid AND state = 9');
                $stmt->execute([':agency_id' => $agencyId, ':uid' => $oldOwnerUid]);
            }
            $stmt = $this->db->prepare('UPDATE agencies SET uid = :uid, updated_at = :updated_at WHERE id = :id');
            $stmt->execute([':uid' => $newOwnerUid, ':updated_at' => $now, ':id' => $agencyId]);
            $this->db->commit();
            $this->invalidateUserCache([$oldOwnerUid, $newOwnerUid]);
            return ['old_owner_uid' => $oldOwnerUid, 'new_owner_uid' => $newOwnerUid];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function addAgencyMember(int $agencyId, int $uid, int $role, int $state): int
    {
        if (!$this->db) {
            throw new \RuntimeException('Database connection unavailable.');
        }
        $role = $this->validateAgencyMemberRole($role);
        $now = $this->utcNow();
        try {
            $this->db->beginTransaction();
            $agency = $this->lockedAgency($agencyId);
            if (!$agency || (int) $agency['state'] === 0) {
                throw new \RuntimeException('Agency not found.');
            }
            $this->assertUserExists($uid);
            $stmt = $this->db->prepare('SELECT id, state FROM agency_members WHERE agency_id = :agency_id AND uid = :uid LIMIT 1 FOR UPDATE');
            $stmt->execute([':agency_id' => $agencyId, ':uid' => $uid]);
            $existing = $stmt->fetch();
            if ($existing && (int) $existing['state'] === 9 && $state === 9) {
                throw new \RuntimeException('User is already an active member of this agency.');
            }
            if ($state === 9) {
                $this->assertUserCanJoinAgency($uid, $agencyId);
            }
            $memberId = $this->upsertAgencyMember($agencyId, $uid, $role, $state, $now);
            $this->db->commit();
            $this->invalidateUserCache($uid);
            return $memberId;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function updateAgencyMember(int $memberId, int $role, int $state): array
    {
        if (!$this->db) {
            throw new \RuntimeException('Database connection unavailable.');
        }
        $role = $this->validateAgencyMemberRole($role);
        try {
            $this->db->beginTransaction();
            $member = $this->lockedAgencyMember($memberId);
            if (!$member) {
                throw new \RuntimeException('Agency member not found.');
            }
            $agency = $this->lockedAgency((int) $member['agency_id']);
            if (!$agency) {
                throw new \RuntimeException('Agency not found.');
            }
            if ((int) $agency['uid'] === (int) $member['uid'] && $state !== 9) {
                throw new \RuntimeException('Change agency owner before removing the current owner.');
            }
            if ($state === 9) {
                $this->assertUserCanJoinAgency((int) $member['uid'], (int) $member['agency_id']);
            }
            $stmt = $this->db->prepare('UPDATE agency_members SET role = :role, state = :state WHERE id = :id');
            $stmt->execute([':role' => $role, ':state' => $state, ':id' => $memberId]);
            $this->db->commit();
            $this->invalidateUserCache((int) $member['uid']);
            return ['agency_id' => (int) $member['agency_id'], 'uid' => (int) $member['uid']];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function removeAgencyMember(int $memberId): array
    {
        if (!$this->db) {
            throw new \RuntimeException('Database connection unavailable.');
        }
        try {
            $this->db->beginTransaction();
            $member = $this->lockedAgencyMember($memberId);
            if (!$member) {
                throw new \RuntimeException('Agency member not found.');
            }
            $agency = $this->lockedAgency((int) $member['agency_id']);
            if (!$agency) {
                throw new \RuntimeException('Agency not found.');
            }
            if ((int) $agency['uid'] === (int) $member['uid']) {
                throw new \RuntimeException('Change agency owner before removing the current owner.');
            }
            $stmt = $this->db->prepare('UPDATE agency_members SET state = 0 WHERE id = :id');
            $stmt->execute([':id' => $memberId]);
            $this->db->commit();
            $this->invalidateUserCache((int) $member['uid']);
            return ['agency_id' => (int) $member['agency_id'], 'uid' => (int) $member['uid']];
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function deleteAgency(int $agencyId): void
    {
        if (!$this->db) {
            throw new \RuntimeException('Database connection unavailable.');
        }
        try {
            $this->db->beginTransaction();
            $agency = $this->lockedAgency($agencyId);
            if (!$agency) {
                throw new \RuntimeException('Agency not found.');
            }
            $memberUids = $this->agencyMemberUids($agencyId);
            $stmt = $this->db->prepare('UPDATE agencies SET state = 0, updated_at = :updated_at WHERE id = :id');
            $stmt->execute([':updated_at' => $this->utcNow(), ':id' => $agencyId]);
            $stmt = $this->db->prepare('UPDATE agency_members SET state = 0 WHERE agency_id = :agency_id');
            $stmt->execute([':agency_id' => $agencyId]);
            $this->db->commit();
            $this->invalidateUserCache($memberUids);
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $e;
        }
    }

    public function pdo(): ?PDO
    {
        return $this->db;
    }

    private function lockedAgency(int $agencyId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM agencies WHERE id = :id LIMIT 1 FOR UPDATE');
        $stmt->execute([':id' => $agencyId]);
        return $stmt->fetch() ?: null;
    }

    private function lockedAgencyMember(int $memberId): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM agency_members WHERE id = :id LIMIT 1 FOR UPDATE');
        $stmt->execute([':id' => $memberId]);
        return $stmt->fetch() ?: null;
    }

    private function assertUserExists(int $uid): void
    {
        $stmt = $this->db->prepare('SELECT id FROM users WHERE id = :id AND state != 0 LIMIT 1');
        $stmt->execute([':id' => $uid]);
        if (!$stmt->fetch()) {
            throw new \RuntimeException('User not found or inactive.');
        }
    }

    private function assertUserCanJoinAgency(int $uid, int $agencyId): void
    {
        $stmt = $this->db->prepare('SELECT am.agency_id, a.name FROM agency_members am INNER JOIN agencies a ON a.id = am.agency_id WHERE am.uid = :uid AND am.state = 9 AND a.state != 0 AND am.agency_id != :agency_id LIMIT 1');
        $stmt->execute([':uid' => $uid, ':agency_id' => $agencyId]);
        $existing = $stmt->fetch();
        if ($existing) {
            throw new \RuntimeException('User already belongs to another active agency: ' . (string) $existing['name']);
        }
    }

    private function upsertAgencyMember(int $agencyId, int $uid, int $role, int $state, string $now): int
    {
        $role = $this->validateAgencyMemberRole($role);
        $stmt = $this->db->prepare('SELECT id FROM agency_members WHERE agency_id = :agency_id AND uid = :uid LIMIT 1 FOR UPDATE');
        $stmt->execute([':agency_id' => $agencyId, ':uid' => $uid]);
        $existing = $stmt->fetch();
        if ($existing) {
            $stmt = $this->db->prepare('UPDATE agency_members SET role = :role, state = :state, joined_at = IF(state = 9, joined_at, :joined_at) WHERE id = :id');
            $stmt->execute([':role' => $role, ':state' => $state, ':joined_at' => $now, ':id' => (int) $existing['id']]);
            return (int) $existing['id'];
        }
        $stmt = $this->db->prepare('INSERT INTO agency_members (agency_id, uid, role, state, joined_at) VALUES (:agency_id, :uid, :role, :state, :joined_at)');
        $stmt->execute([':agency_id' => $agencyId, ':uid' => $uid, ':role' => $role, ':state' => $state, ':joined_at' => $now]);
        return (int) $this->db->lastInsertId();
    }

    private function validateAgencyMemberRole(int $role): int
    {
        if (!in_array($role, self::AGENCY_MEMBER_ROLES, true)) {
            throw new \RuntimeException('Invalid agency member role.');
        }
        return $role;
    }

    private function activeAgencyMemberCount(int $agencyId): int
    {
        $stmt = $this->db->prepare('SELECT COUNT(*) c FROM agency_members WHERE agency_id = :agency_id AND state = 9');
        $stmt->execute([':agency_id' => $agencyId]);
        return (int) ($stmt->fetch()['c'] ?? 0);
    }

    private function agencyMemberUids(int $agencyId): array
    {
        $stmt = $this->db->prepare('SELECT uid FROM agency_members WHERE agency_id = :agency_id');
        $stmt->execute([':agency_id' => $agencyId]);
        return array_map(fn($row) => (int) $row['uid'], $stmt->fetchAll());
    }
}

