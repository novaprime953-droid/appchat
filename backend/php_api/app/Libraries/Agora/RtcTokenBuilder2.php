<?php

namespace App\Libraries\Agora;

class RtcTokenBuilder2
{
    public const ROLE_PUBLISHER = 1;
    public const ROLE_SUBSCRIBER = 2;

    public static function buildTokenWithUid(
        string $appId,
        string $appCertificate,
        string $channelName,
        int $uid,
        int $role,
        int $tokenExpire,
        int $privilegeExpire = 0
    ): string {
        return self::buildTokenWithUserAccount(
            $appId,
            $appCertificate,
            $channelName,
            (string) $uid,
            $role,
            $tokenExpire,
            $privilegeExpire
        );
    }

    public static function buildTokenWithUserAccount(
        string $appId,
        string $appCertificate,
        string $channelName,
        string $account,
        int $role,
        int $tokenExpire,
        int $privilegeExpire = 0
    ): string {
        $token = new AccessToken2($appId, $appCertificate, $tokenExpire);
        $serviceRtc = new ServiceRtc($channelName, $account);
        $serviceRtc->addPrivilege(ServiceRtc::PRIVILEGE_JOIN_CHANNEL, $privilegeExpire);

        if ($role === self::ROLE_PUBLISHER) {
            $serviceRtc->addPrivilege(ServiceRtc::PRIVILEGE_PUBLISH_AUDIO_STREAM, $privilegeExpire);
            $serviceRtc->addPrivilege(ServiceRtc::PRIVILEGE_PUBLISH_VIDEO_STREAM, $privilegeExpire);
            $serviceRtc->addPrivilege(ServiceRtc::PRIVILEGE_PUBLISH_DATA_STREAM, $privilegeExpire);
        }

        $token->addService($serviceRtc);
        return $token->build();
    }

    public static function buildTokenWithUidAndPrivilege(
        string $appId,
        string $appCertificate,
        string $channelName,
        int $uid,
        int $tokenExpire,
        int $joinChannelPrivilegeExpire,
        int $pubAudioPrivilegeExpire,
        int $pubVideoPrivilegeExpire,
        int $pubDataStreamPrivilegeExpire
    ): string {
        return self::buildTokenWithUserAccountAndPrivilege(
            $appId,
            $appCertificate,
            $channelName,
            (string) $uid,
            $tokenExpire,
            $joinChannelPrivilegeExpire,
            $pubAudioPrivilegeExpire,
            $pubVideoPrivilegeExpire,
            $pubDataStreamPrivilegeExpire
        );
    }

    public static function buildTokenWithUserAccountAndPrivilege(
        string $appId,
        string $appCertificate,
        string $channelName,
        string $account,
        int $tokenExpire,
        int $joinChannelPrivilegeExpire,
        int $pubAudioPrivilegeExpire,
        int $pubVideoPrivilegeExpire,
        int $pubDataStreamPrivilegeExpire
    ): string {
        $token = new AccessToken2($appId, $appCertificate, $tokenExpire);
        $serviceRtc = new ServiceRtc($channelName, $account);
        $serviceRtc->addPrivilege(ServiceRtc::PRIVILEGE_JOIN_CHANNEL, $joinChannelPrivilegeExpire);
        $serviceRtc->addPrivilege(ServiceRtc::PRIVILEGE_PUBLISH_AUDIO_STREAM, $pubAudioPrivilegeExpire);
        $serviceRtc->addPrivilege(ServiceRtc::PRIVILEGE_PUBLISH_VIDEO_STREAM, $pubVideoPrivilegeExpire);
        $serviceRtc->addPrivilege(ServiceRtc::PRIVILEGE_PUBLISH_DATA_STREAM, $pubDataStreamPrivilegeExpire);
        $token->addService($serviceRtc);
        return $token->build();
    }
}
