<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebhook\Model;

/**
 * Standard Webhooks v1. The signed string uses the original body bytes, without re-encoding JSON.
 */
class Signature
{
    private const MAX_SKEW = 300;

    public static function key(string $secret): ?string
    {
        if (!str_starts_with($secret, 'whsec_')) {
            return null;
        }
        $encoded = substr($secret, 6);
        $key = base64_decode($encoded, true);
        if ($key === false || strlen($key) < 24 || strlen($key) > 64 || base64_encode($key) !== $encoded) {
            return null;
        }
        return $key;
    }

    /**
     * Accept any matching v1 signature so the sender can overlap keys during rotation.
     */
    public static function matches(
        string $secret,
        string $id,
        string $timestamp,
        string $body,
        string $signatures,
        int $now
    ): bool {
        $key = self::key($secret);
        if ($key === null || !preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $id)
            || !preg_match('/\A[1-9][0-9]{0,10}\z/', $timestamp) || abs($now - (int) $timestamp) > self::MAX_SKEW
            || $signatures === '' || strlen($signatures) > 1024
        ) {
            return false;
        }
        $expected = 'v1,' . base64_encode(hash_hmac('sha256', $id . '.' . $timestamp . '.' . $body, $key, true));
        foreach (explode(' ', $signatures) as $candidate) {
            if (hash_equals($expected, $candidate)) {
                return true;
            }
        }
        return false;
    }
}
