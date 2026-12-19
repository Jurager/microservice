<?php

declare(strict_types=1);

namespace Jurager\Microservice\Tracing;

/**
 * Generate stable request IDs and restore IDs marked by Envoy.
 */
final class RequestId
{
    private const string VERSION = '4';

    private const int HEX_VERSION_OFFSET = 12;
    private const int HEX_VARIANT_OFFSET = 16;

    private const int UUID_VERSION_OFFSET = 14;

    private const array TRACE_MARKS = ['9', 'a', 'b'];

    /**
     * Derive a deterministic ID with the version and variant bits of a UUID v4.
     */
    public static function for(string $key): string
    {
        $hex = substr(hash('sha256', $key), 0, 32);
        $hex[self::HEX_VERSION_OFFSET] = self::VERSION;

        // Set the two highest bits of the variant digit to 10.
        $variant = hexdec($hex[self::HEX_VARIANT_OFFSET]);
        $hex[self::HEX_VARIANT_OFFSET] = dechex(($variant & 0x3) | 0x8);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split($hex, 4));
    }

    /**
     * Restore the version digit that Envoy replaces when tracing a request.
     */
    public static function original(string $requestId): string
    {
        if (strlen($requestId) !== 36) {
            return $requestId;
        }

        $version = $requestId[self::UUID_VERSION_OFFSET];

        if (in_array($version, self::TRACE_MARKS, true)) {
            $requestId[self::UUID_VERSION_OFFSET] = self::VERSION;
        }

        return $requestId;
    }
}
