<?php

namespace App\Libraries\Agora;

class AgoraUtil
{
    public static function packUint16(int $value): string
    {
        return pack('v', $value);
    }

    public static function unpackUint16(string &$data): int
    {
        $value = unpack('v', substr($data, 0, 2))[1];
        $data = substr($data, 2);
        return (int) $value;
    }

    public static function packInt16(int $value): string
    {
        return pack('s', $value);
    }

    public static function unpackInt16(string &$data): int
    {
        $value = unpack('s', substr($data, 0, 2))[1];
        $data = substr($data, 2);
        return (int) $value;
    }

    public static function packUint32(int $value): string
    {
        return pack('V', $value);
    }

    public static function unpackUint32(string &$data): int
    {
        $value = unpack('V', substr($data, 0, 4))[1];
        $data = substr($data, 4);
        return (int) $value;
    }

    public static function packString(string $value): string
    {
        return self::packUint16(strlen($value)) . $value;
    }

    public static function unpackString(string &$data): string
    {
        $length = self::unpackUint16($data);
        $value = substr($data, 0, $length);
        $data = substr($data, $length);
        return $value;
    }

    public static function packMapUint32(array $map): string
    {
        ksort($map);
        $data = self::packUint16(count($map));
        foreach ($map as $key => $value) {
            $data .= self::packUint16((int) $key) . self::packUint32((int) $value);
        }
        return $data;
    }

    public static function unpackMapUint32(string &$data): array
    {
        $map = [];
        $length = self::unpackUint16($data);
        for ($i = 0; $i < $length; $i++) {
            $key = self::unpackUint16($data);
            $map[$key] = self::unpackUint32($data);
        }
        return $map;
    }
}

class Service
{
    protected int $type;
    protected array $privileges = [];

    public function __construct(int $serviceType)
    {
        $this->type = $serviceType;
    }

    public function addPrivilege(int $privilege, int $expire): void
    {
        $this->privileges[$privilege] = $expire;
    }

    public function getServiceType(): int
    {
        return $this->type;
    }

    public function pack(): string
    {
        return AgoraUtil::packUint16($this->type)
            . AgoraUtil::packMapUint32($this->privileges);
    }

    public function unpack(string &$data): void
    {
        $this->privileges = AgoraUtil::unpackMapUint32($data);
    }
}

class ServiceRtc extends Service
{
    public const SERVICE_TYPE = 1;
    public const PRIVILEGE_JOIN_CHANNEL = 1;
    public const PRIVILEGE_PUBLISH_AUDIO_STREAM = 2;
    public const PRIVILEGE_PUBLISH_VIDEO_STREAM = 3;
    public const PRIVILEGE_PUBLISH_DATA_STREAM = 4;

    public string $channelName;
    public string $uid;

    public function __construct(string $channelName = '', string|int $uid = '')
    {
        parent::__construct(self::SERVICE_TYPE);
        $this->channelName = $channelName;
        $this->uid = (string) $uid;
    }

    public function pack(): string
    {
        return parent::pack()
            . AgoraUtil::packString($this->channelName)
            . AgoraUtil::packString($this->uid);
    }

    public function unpack(string &$data): void
    {
        parent::unpack($data);
        $this->channelName = AgoraUtil::unpackString($data);
        $this->uid = AgoraUtil::unpackString($data);
    }
}

class ServiceRtm extends Service
{
    public const SERVICE_TYPE = 2;
    public const PRIVILEGE_LOGIN = 1;

    public string $userId;

    public function __construct(string $userId = '')
    {
        parent::__construct(self::SERVICE_TYPE);
        $this->userId = $userId;
    }

    public function pack(): string
    {
        return parent::pack() . AgoraUtil::packString($this->userId);
    }

    public function unpack(string &$data): void
    {
        parent::unpack($data);
        $this->userId = AgoraUtil::unpackString($data);
    }
}

class AccessToken2
{
    public const VERSION = '007';
    public const VERSION_LENGTH = 3;

    public string $appCert;
    public string $appId;
    public int $expire;
    public int $issueTs;
    public int $salt;
    public array $services = [];

    public function __construct(string $appId = '', string $appCert = '', int $expire = 900)
    {
        $this->appId = $appId;
        $this->appCert = $appCert;
        $this->expire = $expire;
        $this->issueTs = time();
        $this->salt = random_int(1, 99999999);
    }

    public function addService(Service $service): void
    {
        $this->services[$service->getServiceType()] = $service;
    }

    public function build(): string
    {
        if (!self::isUuid($this->appId) || !self::isUuid($this->appCert)) {
            return '';
        }

        $signing = $this->getSign();
        $data = AgoraUtil::packString($this->appId)
            . AgoraUtil::packUint32($this->issueTs)
            . AgoraUtil::packUint32($this->expire)
            . AgoraUtil::packUint32($this->salt)
            . AgoraUtil::packUint16(count($this->services));

        ksort($this->services);
        foreach ($this->services as $service) {
            $data .= $service->pack();
        }

        $signature = hash_hmac('sha256', $data, $signing, true);
        return self::getVersion()
            . base64_encode(zlib_encode(AgoraUtil::packString($signature) . $data, ZLIB_ENCODING_DEFLATE));
    }

    public function getSign(): string
    {
        $hmac = hash_hmac('sha256', $this->appCert, AgoraUtil::packUint32($this->issueTs), true);
        return hash_hmac('sha256', $hmac, AgoraUtil::packUint32($this->salt), true);
    }

    public static function getVersion(): string
    {
        return self::VERSION;
    }

    public static function isUuid(string $value): bool
    {
        return strlen($value) === 32 && ctype_xdigit($value);
    }

    public function parse(string $token): bool
    {
        if (substr($token, 0, self::VERSION_LENGTH) !== self::getVersion()) {
            return false;
        }

        $data = zlib_decode(base64_decode(substr($token, self::VERSION_LENGTH)));
        if (!is_string($data)) {
            return false;
        }

        AgoraUtil::unpackString($data);
        $this->appId = AgoraUtil::unpackString($data);
        $this->issueTs = AgoraUtil::unpackUint32($data);
        $this->expire = AgoraUtil::unpackUint32($data);
        $this->salt = AgoraUtil::unpackUint32($data);
        $serviceCount = AgoraUtil::unpackUint16($data);

        for ($i = 0; $i < $serviceCount; $i++) {
            $serviceType = AgoraUtil::unpackUint16($data);
            if ($serviceType !== ServiceRtc::SERVICE_TYPE && $serviceType !== ServiceRtm::SERVICE_TYPE) {
                return false;
            }
            $service = $serviceType === ServiceRtc::SERVICE_TYPE ? new ServiceRtc() : new ServiceRtm();
            $service->unpack($data);
            $this->services[$serviceType] = $service;
        }

        return true;
    }
}
