<?php
namespace Core;

use Exception;
use Predis\Client as PredisClient;

class RedisManager
{
    private mixed $redis;
    private bool $usesPredis = false;
    private string $encryptionKey = "wedfrAlihSKey522366extrachars123";
    /**
     * Constructor: Initializes the Redis connection.
     *
     * @param string $host The Redis server host.
     * @param int $port The Redis server port.
     * @param bool $useSSL Whether to use SSL for the connection.
     * @throws Exception If connection fails.
     */
    public function __construct(string $host = '', int $port = 0, bool $useSSL = false, string $password = '')
    {
        try {
            $config = include __DIR__ . '/Config.php';
            $host = $host !== '' ? $host : (string) ($config['REDIS_HOST'] ?? '127.0.0.1');
            $port = $port > 0 ? $port : (int) ($config['REDIS_PORT'] ?? 6379);
            $password = $password !== '' ? $password : (string) ($config['REDIS_PASSWORD'] ?? '');
            if (class_exists('Redis')) {
                $this->redis = new \Redis();
                if ($useSSL) {
                    $this->redis->connect($host, $port, 0, null, 0, 0, ['stream' => ['verify_peer' => false]]);
                } else {
                    $this->redis->connect($host, $port);
                }
                if ($password !== '') {
                    $this->redis->auth($password);
                }
                return;
            }

            $params = [
                'scheme' => $useSSL ? 'tls' : 'tcp',
                'host' => $host,
                'port' => $port,
            ];
            if ($password !== '') {
                $params['password'] = $password;
            }
            $this->redis = new PredisClient($params);
            $this->redis->connect();
            $this->usesPredis = true;
        } catch (\Throwable $e) {
            throw new Exception(message: "Failed to connect to Redis: " . $e->getMessage());
        }
    }
    protected function encrypt($data)
    {
        return $data;
        /*
        $iv = random_bytes(openssl_cipher_iv_length('aes-256-cbc'));
        $encrypted = openssl_encrypt($data, 'aes-256-cbc', $this->encryptionKey, 0, $iv);
        return base64_encode("$iv$encrypted");
        */
    }

    protected function decrypt($data)
    {
        return $data;
        /*
        $data = base64_decode($data);
        $iv_length = openssl_cipher_iv_length('aes-256-cbc');
        $iv = substr($data, 0, $iv_length);
        $encryptedData = substr($data, $iv_length);
        return openssl_decrypt($encryptedData, 'aes-256-cbc', $this->encryptionKey, 0, $iv);
        */
    }

    /**
     * Set a value in Redis.
     *
     * @param string $key The key name.
     * @param mixed $value The value to store.
     * @param int|null $ttl Time-to-live in seconds.
     * @return bool True on success, false on failure.
     */
    public function set(string $key, $value, ?int $ttl = null): bool
    {
        $value = $this->setEncryptionValue($value);
        if ($ttl) {
            return (bool) ($this->usesPredis
                ? $this->redis->setex($key, $ttl, $value)
                : $this->redis->set($key, $value, $ttl));
        }

        return (bool) $this->redis->set($key, $value);
    }

    public function getRedis()
    {
        return $this->redis;
    }

    public function setEncryptionValue($value)
    {
        return $this->encrypt((is_array($value) || is_object($value)) ? json_encode($value) : $value);
    }

    public function getEncryptionValue($value)
    {
        $val = null;
        $decoded = null;
        if (is_array($value)) {
            $val = $value;
            $decoded = $value;
        } 
        else if($value == null){}
        else if (!is_object($value)) {
            $decoded = json_decode($this->decrypt($value), true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $val = $decoded;
            }
        }
        return $val;
    }

    /**
     * Get a value from Redis.
     *
     * @param string $key The key name.
     * @return mixed The value, or null if not found.
     */
    public function get(string $key)
    {
        $value = $this->redis->get($key);
        return $this->getEncryptionValue($value);
    }

    /**
     * Delete a key from Redis.
     *
     * @param string $key The key name.
     * @return int The number of keys deleted.
     */
    public function delete(string $key): int
    {
        return $this->redis->del($key);
    }

    /**
     * Check if a key exists in Redis.
     *
     * @param string $key The key name.
     * @return bool True if the key exists, false otherwise.
     */
    public function exists(string $key): bool
    {
        return $this->redis->exists($key) > 0;
    }

    /**
     * Publish a message to a Redis channel.
     *
     * @param string $channel The channel name.
     * @param array $message The message to publish.
     */
    public function publish(string $channel, string $event, ?array $message = null, ?int $id = null,?int $rid = null): void
    {
        $this->redis->publish("update", json_encode([
            'channel' => $channel,
            "event" => $event,
            "msg" => $message,
            'id' => $id,
            'rid' => $rid,
        ]));
    }

    /**
     * Subscribe to a Redis channel.
     *
     * @param array $channels The channels to subscribe to.
     * @param callable $callback The callback function to handle received messages.
     */
    public function subscribe(array $channels, callable $callback): void
    {
        $this->redis->subscribe($channels, function ($channel, $message) use ($callback) {
            $decodedMessage = $this->getEncryptionValue($message);
            $callback($channel, $decodedMessage);
        });
    }

    /**
     * Set an expiry time for a Redis key.
     *
     * @param string $key The key name.
     * @param int $seconds The number of seconds until the key expires.
     * @return bool True on success, false on failure.
     */
    public function setExpiry(string $key, int $seconds): bool
    {
        return $this->redis->expire($key, $seconds);
    }

    /**
     * Get the remaining time-to-live (TTL) for a Redis key.
     *
     * @param string $key The key name.
     * @return int The TTL in seconds, or -1 if no TTL is set.
     */
    public function getTTL(string $key): int
    {
        return $this->redis->ttl($key);
    }

    // ===================== Hash operations =====================

    /**
     * Set a field in a hash.
     *
     * @param string $key The hash name.
     * @param string $field The field to set.
     * @param mixed $value The value to set.
     * @return bool True on success, false on failure.
     */
    public function hSet(string $key, string $field, $value)
    {
        $val = $this->setEncryptionValue($value);
        return $this->redis->hSet($key, $field, $val);
    }

    public function hIncrBy(
        string $key,
        string $field,
        int $value
    ) {
        return $this->redis->hIncrBy($key, $field, $value);
    }

    public function hScan(string $key, string $field, string $kk, string $limit)
    {
        return $this->getEncryptionValue($this->redis->hScan($key, $field, $kk, $limit));
    }

    /**
     * Get a field from a hash.
     *
     * @param string $key The hash name.
     * @param string $field The field to retrieve.
     * @return mixed The value of the field, or null if not found.
     */
    public function hGet(string $key, string $field)
    {
        return $this->getEncryptionValue($this->redis->hGet($key, $field));
    }

    /**
     * Get all fields and values in a hash.
     *
     * @param string $key The hash name.
     * @return array The hash as an associative array.
     */
    public function hGetAll(string $key): array
    {
        return $this->redis->hGetAll($key);
    }

    /**
     * Delete a field from a hash.
     *
     * @param string $key The hash name.
     * @param string $field The field to delete.
     * @return int The number of fields deleted.
     */
    public function hDel(string $key, string $field): int
    {
        return $this->redis->hDel($key, $field);
    }

    public function multi(int $value = 1)
    {
        return $this->redis->multi();
    }

    public function exec()
    {
        return $this->redis->exec();
    }

    // ===================== List operations =====================

    /**
     * Pop a value from a Redis list (left side).
     *
     * @param string $key The list name.
     * @return mixed The popped value, or null if the list is empty.
     */
    public function lPop(string $key)
    {
        return $this->redis->lPop($key);
    }

    // ===================== Set operations =====================

    /**
     * Add a member to a Redis set.
     *
     * @param string $key The set name.
     * @param mixed $value The value to add.
     * @return int The number of elements added to the set (not including all the elements already present).
     */
    public function sAdd(string $key, $value)
    {
        return $this->redis->sAdd($key, $value);
    }

    public function sDel(string $key, $value)
    {
        return $this->redis->sRem($key, $value);
    }
    public function sCard(string $key)
    {
        return $this->redis->sCard($key);
    }

    /**
     * Get all members of a Redis set.
     *
     * @param string $key The set name.
     * @return array The set as an array of values.
     */
    public function sMembers(string $key, int $start, int $limit)
    {
        $arr = $this->redis->sMembers($key);
        if ($arr === false) {
            return [];
        }
        return array_slice($arr, $start, $limit);
    }

    // ===================== Sorted Set operations =====================

    /**
     * Add a member to a Redis sorted set.
     *
     * @param string $key The sorted set name.
     * @param float $score The score of the member.
     * @param mixed $value The value to add.
     * @return bool True on success, false on failure.
     */
    public function zAdd(string $key, float $score, $value): bool
    {
        return $this->redis->zAdd($key, $score, $this->setEncryptionValue($value));
    }

    /**
     * Get all members of a Redis sorted set with scores.
     *
     * @param string $key The sorted set name.
     * @return array The sorted set as an associative array.
     */
    public function zRangeWithScores(string $key): array
    {
        return $this->redis->zRange($key, 0, -1, true);
    }
}
