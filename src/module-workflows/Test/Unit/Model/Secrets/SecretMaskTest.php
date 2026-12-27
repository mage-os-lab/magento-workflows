<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Secrets;

use MageOS\Workflows\Model\Action\ActionResult;
use MageOS\Workflows\Model\Secrets\LogProcessor;
use MageOS\Workflows\Model\Secrets\SecretMask;
use PHPUnit\Framework\TestCase;

class SecretMaskTest extends TestCase
{
    private const KEY = 'T0k/B0n"es|x9~Zé \\<end>';

    private SecretMask $mask;

    public function setUp(): void
    {
        $this->mask = new SecretMask();
        $this->mask->remember('KEY', self::KEY);
    }

    public function testSignaturesExpireAfterTheStepAndCannotAccumulateWithoutLimit(): void
    {
        $signature = hash('sha256', '1');
        for ($i = 1; $i <= 32; ++$i) {
            $this->mask->rememberSignature(hash('sha256', (string) $i));
        }
        $this->mask->rememberSignature($signature);
        $this->assertSame('***signature***', $this->mask->hide($signature));
        try {
            $this->mask->rememberSignature(hash('sha256', '33'));
            $this->fail('Too many signatures in one step');
        } catch (\MageOS\Workflows\Model\Text\TextException $e) {
            $this->assertTrue(str_contains($e->getMessage(), '32'));
        }
        $this->mask->startStep();
        $this->assertSame($signature, $this->mask->hide($signature));
        $this->assertSame('***KEY***', $this->mask->hide(self::KEY));
    }

    public function testFindsAKeyInEveryNotation(): void
    {
        $forms = [
            self::KEY,
            strtolower('T0k/B0n"es|x9~Z') . 'é \\<end>',
            rawurlencode(self::KEY),
            urlencode(self::KEY),
            strtolower(rawurlencode(self::KEY)),
            // What Guzzle makes of it in an address
            str_replace(['%2F', '%7E'], ['/', '~'], rawurlencode(self::KEY)),
            substr((string) json_encode(self::KEY), 1, -1),
            substr((string) json_encode(self::KEY, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), 1, -1),
            htmlspecialchars(self::KEY),
            base64_encode(self::KEY),
        ];
        foreach ($forms as $form) {
            $this->assertSame(
                'cURL error 7: no connection to https://example.com/***KEY***?a=1',
                $this->mask->hide('cURL error 7: no connection to https://example.com/' . $form . '?a=1')
            );
        }
        $json = (string) json_encode(['answer' => 'It is ' . self::KEY . '!']);
        $this->assertSame(['answer' => 'It is ***KEY***!'], json_decode($this->mask->hide($json), true));
    }

    public function testFindsWhatIsLeftOfAKeyInAShortenedText(): void
    {
        $this->mask->remember('OTHER', 'example_1234567890');

        $this->assertSame('Wrong key: ***OTHER***', $this->mask->hide('Wrong key: example_123'));
        $this->assertSame(
            '{"error":"***OTHER*** (truncated...)',
            $this->mask->hide('{"error":"example_1234567 (truncated...)')
        );
        $this->assertSame("get('***OTHER***...')", $this->mask->hide("get('example_1234567...')"));
        // Another word that starts the same is no key
        $this->assertSame('example_12 is a start', $this->mask->hide('example_12 is a start'));
    }

    public function testFindsThePasswordOfALoginAndTheKeyInAnAddress(): void
    {
        $this->mask->remember('LOGIN', 'shop:pa55-w0rd');
        $this->mask->remember('HOOK', 'https://hooks.example.com/services/T0/B0/xyz');

        $this->assertSame(
            'Basic ***LOGIN*** refused, ***LOGIN*** is wrong, POST ***HOOK*** gone, hooks.example.com is fine',
            $this->mask->hide(
                'Basic ' . base64_encode('shop:pa55-w0rd') . ' refused, pa55-w0rd is wrong, '
                . 'POST /services/T0/B0/xyz gone, hooks.example.com is fine'
            )
        );
    }

    public function testLeavesTextsAloneThatHoldNoKey(): void
    {
        $this->mask->remember('PIN', '123');
        $this->mask->remember('EMPTY', '');

        $this->assertSame('Order 123 is paid', $this->mask->hide('Order 123 is paid'));
        $this->assertTrue((new SecretMask())->isEmpty());
        $this->assertSame(self::KEY, (new SecretMask())->hide(self::KEY));
    }

    public function testFindsAPrivateKeyOverManyLines(): void
    {
        $key = "-----BEGIN KEY-----\n" . implode("\n", str_split(str_repeat('aB+/9', 400), 64)) . "\n-----END KEY-----";
        $this->mask->remember('RSA', $key . "\n");

        $this->assertSame('Not a key: ***RSA***', $this->mask->hide('Not a key: ' . $key));
        $this->assertSame('{"key":"***RSA***"}', $this->mask->hide((string) json_encode(['key' => $key])));
    }

    public function testKeepsEverythingElseOfAResult(): void
    {
        $result = $this->mask->hideInResult(
            ActionResult::failure('Refused ' . self::KEY, true, ['code' => 401, 'body' => ['key' => self::KEY]])
        );

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isRetryable());
        $this->assertSame('Refused ***KEY***', $result->getError());
        $this->assertSame(['code' => 401, 'body' => ['key' => '***KEY***']], $result->getOutput());
    }

    public function testFindsAKeyThatIsANumberOrTheNameOfAField(): void
    {
        $this->mask->remember('PIN', '4711081500');

        $this->assertSame(
            ['pin' => '***PIN***', 'pins' => ['***PIN***' => true], 'exact' => '***PIN***', 'other' => 4711, 'x' => 1.5],
            $this->mask->hideIn(
                ['pin' => 4711081500, 'pins' => [4711081500 => true], 'exact' => 4711081500.0, 'other' => 4711, 'x' => 1.5]
            )
        );
    }

    public function testAResultOnlyLosesTheKeysThatTheStepHasRead(): void
    {
        $this->mask->remember('OTHER', 'info');
        $this->mask->startStep();
        $this->mask->remember('KEY AGAIN', self::KEY);

        $result = $this->mask->hideInResult(ActionResult::success(['to' => 'info@example.com', 'key' => self::KEY]));

        $this->assertSame(['to' => 'info@example.com', 'key' => '***KEY***'], $result->getOutput());
        $this->assertSame('***OTHER***@example.com', $this->mask->hide('info@example.com'));
    }

    public function testLogMessagesAndTheirExceptionsAreCleaned(): void
    {
        $harmless = new \RuntimeException('Nothing to see');
        $record = (new LogProcessor($this->mask))([
            'message' => 'Failed: ' . self::KEY,
            'context' => [
                'exception' => new \RuntimeException('Outer', 0, new \LogicException('No answer to ' . self::KEY)),
                'other' => $harmless,
                'deep' => ['key' => self::KEY],
            ],
            'channel' => 'main',
        ]);

        $this->assertSame('Failed: ***KEY***', $record['message']);
        $this->assertStringContainsString('No answer to ***KEY***', $record['context']['exception']);
        $this->assertSame($harmless, $record['context']['other']);
        $this->assertSame(['key' => '***KEY***'], $record['context']['deep']);
        $this->assertSame('main', $record['channel']);
    }
}
