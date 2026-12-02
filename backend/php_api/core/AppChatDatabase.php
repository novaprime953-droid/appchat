<?php

namespace Core;

use PDO;
use PDOException;

class AppChatDatabase
{
    protected ?PDO $db = null;
    protected array $config;

    public function __construct(?array $config = null)
    {
        $this->config = $config ?? include __DIR__ . '/Config.php';
        $dsn = 'mysql:host=' . $this->config['SQL_HOST']
            . ';dbname=' . $this->config['SQL_DB']
            . ';charset=' . $this->config['SQL_CHARSET']
            . ';port=' . $this->config['SQL_PORT'];

        try {
            $this->db = new PDO($dsn, $this->config['SQL_USER'], $this->config['SQL_PASS'], [
                PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4; SET time_zone = "+00:00"',
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
        } catch (PDOException $e) {
        }
    }

    protected function one(string $sql, array $params = []): ?array
    {
        $rows = $this->all($sql, $params);
        return $rows[0] ?? null;
    }

    protected function all(string $sql, array $params = []): array
    {
        if (!$this->db) {
            return [];
        }
        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll();
        } catch (PDOException $e) {
            return [];
        }
    }

    protected function execute(string $sql, array $params = []): int
    {
        if (!$this->db) {
            return 0;
        }
        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            return (int) $this->db->lastInsertId();
        } catch (PDOException $e) {
            return 0;
        }
    }

    protected function updateRows(string $sql, array $params = []): int
    {
        if (!$this->db) {
            return 0;
        }
        try {
            $stmt = $this->db->prepare($sql);
            $stmt->execute($params);
            return $stmt->rowCount();
        } catch (PDOException $e) {
            return 0;
        }
    }

    protected function transaction(callable $callback): mixed
    {
        if (!$this->db) {
            return null;
        }
        try {
            $this->db->beginTransaction();
            $result = $callback($this->db);
            $this->db->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            return null;
        }
    }
}
