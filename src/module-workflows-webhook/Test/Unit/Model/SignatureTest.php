<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsWebhook\Test\Unit\Model;

use MageOS\WorkflowsWebhook\Model\Signature;
use PHPUnit\Framework\TestCase;

class SignatureTest extends TestCase
{
    public function testTheHeaderTimestampDeliveryIdAndBodyAreAllRequired(): void
    {
        $key = random_bytes(32);
        $secret = 'whsec_' . base64_encode($key);
        $body = '{"type": "sent"}';
        $id = 'msg_57';
        $now = 1700000000;
        $signature = 'v1,' . base64_encode(hash_hmac('sha256', "msg_57.1700000000.$body", $key, true));

        self::assertTrue(Signature::matches($secret, $id, (string) $now, $body, 'v1,old ' . $signature, $now));
        self::assertTrue(Signature::matches($secret, $id, (string) $now, $body, $signature, $now + 300));
        self::assertFalse(Signature::matches($secret, $id, (string) $now, $body, $signature, $now + 301));
        self::assertFalse(Signature::matches($secret, $id, (string) $now, $body, $signature, $now - 301));
        self::assertFalse(Signature::matches($secret, $id, (string) $now, $body . ' ', $signature, $now));
        self::assertFalse(Signature::matches($secret, 'msg_58', (string) $now, $body, $signature, $now));
        self::assertFalse(Signature::matches($secret, $id, (string) ($now - 1), $body, $signature, $now));
        self::assertFalse(Signature::matches($secret, $id, (string) $now, $body, substr($signature, 3), $now));
    }

    public function testTheEnvelopeDelimitersAndKeyEncodingAreUnambiguous(): void
    {
        foreach ([24, 32, 64] as $bytes) {
            $key = random_bytes($bytes);
            self::assertSame($key, Signature::key('whsec_' . base64_encode($key)));
        }
        foreach (['', 'not-base64', base64_encode(random_bytes(23)), base64_encode(random_bytes(65))] as $bad) {
            self::assertNull(Signature::key('whsec_' . $bad));
        }
        $key = random_bytes(32);
        self::assertNull(Signature::key(base64_encode($key)));
        self::assertNull(Signature::key('whsec_ ' . base64_encode($key)));
        foreach (['', 'a.b', 'a b', str_repeat('a', 129)] as $id) {
            $signature = 'v1,' . base64_encode(hash_hmac('sha256', $id . '.1700000000.{}', $key, true));
            self::assertFalse(Signature::matches(
                'whsec_' . base64_encode($key),
                $id,
                '1700000000',
                '{}',
                $signature,
                1700000000
            ));
        }
    }
}
