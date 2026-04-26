<?php

declare(strict_types=1);

namespace Adis\Utils;

final class GuidHelper
{
    /**
     * 바이너리 GUID를 16진수 문자열로 변환
     */
    public static function unpackGuid(string $packedGuid): string
    {
        $unpacked = unpack('H*', $packedGuid);
        return $unpacked[1];
    }

    /**
     * 16진수 문자열 GUID를 바이너리로 변환
     */
    public static function packGuid(string $hexGuid): string
    {
        return pack('H*', $hexGuid);
    }

    /**
     * GUID가 유효한 형식인지 검증
     */
    public static function isValidGuid(string $guid): bool
    {
        return preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $guid) === 1;
    }

    /**
     * GUID를 표준 형식으로 포맷팅
     */
    public static function formatGuid(string $guid): string
    {
        $guid = strtolower($guid);

        if (strlen($guid) === 32) {
            // 32자리 연속 문자열을 하이픈으로 분리
            return substr($guid, 0, 8) . '-' .
                   substr($guid, 8, 4) . '-' .
                   substr($guid, 12, 4) . '-' .
                   substr($guid, 16, 4) . '-' .
                   substr($guid, 20, 12);
        }

        return $guid;
    }

    /**
     * 랜덤 GUID 생성 (테스트용)
     */
    public static function generateRandomGuid(): string
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0x0fff) | 0x4000,
            mt_rand(0, 0x3fff) | 0x8000,
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff),
            mt_rand(0, 0xffff)
        );
    }
}