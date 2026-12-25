<?php

namespace App;

use SensitiveParameter;

/**
 * Signatures as in Standard Webhooks (https://www.standardwebhooks.com).
 */
final class WebhookSignature
{
    private const int TOLERANCE_SECONDS = 300;

    public static function newSecret(): string
    {
        return 'whsec_'.base64_encode(random_bytes(32));
    }

    public static function sign(#[SensitiveParameter] string $secret, string $id, string $timestamp, string $body): string
    {
        $key = base64_decode(substr($secret, strlen('whsec_')));

        return 'v1,'.base64_encode(hash_hmac('sha256', "$id.$timestamp.$body", $key, binary: true));
    }

    /**
     * @param  string  $signatures  One or more, separated by spaces: a sender that changes its secret signs with both.
     */
    public static function isValid(#[SensitiveParameter] string $secret, string $id, string $timestamp, string $body, string $signatures): bool
    {
        // A timestamp that is not a number counts as 0, which is too old.
        if (abs(now()->getTimestamp() - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        $expected = self::sign($secret, $id, $timestamp, $body);

        return array_any(explode(' ', $signatures), fn (string $signature): bool => hash_equals($expected, $signature));
    }
}
