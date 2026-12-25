<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Connection;

use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Exception\NoSuchEntityException;
use MageOS\Workflows\Model\Connection\Connection;
use MageOS\Workflows\Model\Connection\ConnectionManager;
use MageOS\Workflows\Model\Connection\ConnectionTypePool;
use MageOS\Workflows\Model\Secrets\ConfigSecretsProvider;
use MageOS\Workflows\Model\Secrets\SecretKeyValidator;
use MageOS\Workflows\Test\Unit\Stub\ConnectionStoreStub;
use MageOS\Workflows\Test\Unit\Stub\StubConnectionType;
use PHPUnit\Framework\TestCase;

class ConnectionManagerTest extends TestCase
{
    private ConnectionStoreStub $store;
    private ConnectionManager $manager;

    public function setUp(): void
    {
        $this->store = new ConnectionStoreStub();
        $this->manager = new ConnectionManager(
            $this->store,
            new ConnectionTypePool(['chat' => new StubConnectionType()]),
            new SecretKeyValidator()
        );
    }

    public function testStoresWhatTheServiceAccepts(): void
    {
        $this->assertSame('My_chat', $this->manager->connect(' My chat ', 'chat', " good-1\n"));
        $this->assertSame(
            ['type' => 'chat', 'value' => 'good-1', 'details' => ['team' => 'Acme']],
            $this->store->rows['My_chat']
        );
    }

    public function testStoresNothingTheServiceRefuses(): void
    {
        $this->assertSame('Chat does not know this token.', $this->failure('new', 'chat', 'bad'));
        $this->assertSame([], $this->store->rows);

        $this->manager->connect('chat', 'chat', 'good-1');
        try {
            $this->manager->replace('chat', 'bad');
            $this->fail('A refused value must not replace a working one');
        } catch (LocalizedException $e) {
            $this->assertSame('good-1', $this->store->rows['chat']['value']);
        }
    }

    public function testRefusesUnusableInput(): void
    {
        $this->manager->connect('Taken', Connection::TYPE_KEY, 'x');
        $this->assertStringContainsString('already one', $this->failure('taken', 'chat', 'good'));
        $this->assertStringContainsString('letters, numbers', $this->failure('???', 'chat', 'good'));
        $this->assertStringContainsString('"Token" is empty', $this->failure('a', 'chat', ' '));
        $this->assertStringContainsString('no module', $this->failure('a', 'fax', 'good'));
        $this->assertStringContainsString('too long', $this->failure('a', '', str_repeat('x', 40001)));
    }

    public function testReplaceKeepsNameAndType(): void
    {
        $this->manager->connect('Chat', 'chat', 'good-1');
        $this->assertSame('', $this->manager->replace('chat', 'good-2'));
        $this->assertSame('good-2', $this->store->rows['Chat']['value']);
        $this->assertSame(['Chat'], array_keys($this->store->rows));

        $this->expectException(NoSuchEntityException::class);
        $this->manager->replace('gone', 'good');
    }

    /**
     * The channels in the workflows belong to the old team
     */
    public function testReplaceTellsThatItIsAnotherAccount(): void
    {
        $this->manager->connect('Chat', 'chat', 'good-1');
        $this->assertSame('Beta', $this->manager->replace('Chat', 'good-beta'));

        $this->manager->connect('Key', Connection::TYPE_KEY, 'x');
        $this->assertSame('', $this->manager->replace('Key', 'y'));
    }

    public function testTestsOnlyAccounts(): void
    {
        $this->manager->connect('Chat', 'chat', 'good-1');
        $this->assertSame('Chat', $this->manager->test('Chat')->getLabel());

        $this->store->rows['Chat']['value'] = 'revoked';
        $this->expectException(LocalizedException::class);
        $this->manager->test('Chat');
    }

    /**
     * {{ secrets.Chat }} in a web request would send the account's access anywhere
     */
    public function testAccountsAreNoSecretsForTexts(): void
    {
        $this->manager->connect('Chat', 'chat', 'good-1');
        $secrets = new ConfigSecretsProvider($this->store);
        $secrets->set('erp', 'x');

        $this->assertSame(['erp'], $secrets->listKeys());
        $this->assertNull($secrets->get('Chat'));
        foreach (['set' => ['chat', 'y'], 'delete' => ['Chat']] as $method => $arguments) {
            try {
                $secrets->$method(...$arguments);
                $this->fail('An account must not be changed as if it was a plain key');
            } catch (LocalizedException $e) {
                $this->assertSame('good-1', $this->store->rows['Chat']['value']);
            }
        }
    }

    private function failure(string $name, string $type, string $value): string
    {
        try {
            $this->manager->connect($name, $type, $value);
        } catch (LocalizedException $e) {
            return $e->getMessage();
        }
        return '';
    }
}
