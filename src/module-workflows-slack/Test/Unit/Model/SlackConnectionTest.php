<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsSlack\Test\Unit\Model;

use Magento\Framework\Exception\LocalizedException;
use MageOS\Workflows\Model\Connection\ServiceAnswer;
use MageOS\Workflows\Test\Unit\Stub\ArrayCache;
use MageOS\Workflows\Test\Unit\Stub\ConnectionStoreStub;
use MageOS\Workflows\Test\Unit\Stub\ServiceClientStub;
use MageOS\WorkflowsSlack\Model\ChannelOptionSource;
use MageOS\WorkflowsSlack\Model\SlackApi;
use MageOS\WorkflowsSlack\Model\SlackConnection;
use PHPUnit\Framework\TestCase;

class SlackConnectionTest extends TestCase
{
    /** @var array<int, array<string, mixed>> pages of channels */
    private array $pages = [
        [['id' => 'C2', 'name' => 'sales'], ['id' => 'C1', 'name' => 'Orders']],
        [['id' => 'C3', 'name' => 'team10'], ['id' => 'C4', 'name' => 'team9']],
    ];
    private string $error = '';
    private ServiceClientStub $client;

    public function setUp(): void
    {
        $this->client = new ServiceClientStub(function (string $method, string $url): ServiceAnswer {
            if ($this->error !== '') {
                return new ServiceAnswer(200, ['ok' => false, 'error' => $this->error, 'needed' => 'channels:read']);
            }
            if (str_contains($url, 'auth.test')) {
                return new ServiceAnswer(200, ['ok' => true, 'team' => 'Acme', 'user' => 'bot', 'team_id' => 'T1']);
            }
            $page = str_contains($url, 'cursor=next') ? 1 : 0;
            return new ServiceAnswer(200, [
                'ok' => true,
                'channels' => $this->pages[$page],
                'response_metadata' => ['next_cursor' => $page === 0 ? 'next' : ''],
            ]);
        });
    }

    public function testChecksTheTokenBeforeItIsStored(): void
    {
        $connection = new SlackConnection(new SlackApi($this->client));
        $this->assertSame(['team' => 'Acme', 'user' => 'bot'], $connection->check('xoxb-1'));
        $this->assertSame('Workspace Acme, writes as bot', $connection->describe(['team' => 'Acme', 'user' => 'bot']));
        $this->assertSame('', $connection->describe([]), 'An account from before says nothing');

        $this->assertStringContainsString('starts with xoxb-', $this->failure($connection, 'xoxp-1'));
        $this->error = 'invalid_auth';
        $this->assertStringContainsString('accept the token', $this->failure($connection, 'xoxb-1'));
        $this->error = 'missing_scope';
        $this->assertStringContainsString('"channels:read"', $this->failure($connection, 'xoxb-1'));
    }

    public function testListsTheChannelsOfAllPages(): void
    {
        $source = $this->source(['Team' => 'Acme']);

        $this->assertSame(
            ['Team/C1' => '#Orders', 'Team/C2' => '#sales', 'Team/C4' => '#team9', 'Team/C3' => '#team10'],
            array_column($source->fetch(), 'label', 'value')
        );
        $this->assertSame(['Team/C2'], array_column($source->fetch('#sal'), 'value'));
        $this->assertCount(2, $this->client->requests);
        $this->assertTrue($source->hasValue('Team/C3'));
        $this->assertFalse($source->hasValue('Team/C9'));
    }

    public function testNamesTheWorkspaceWhenThereAreSeveral(): void
    {
        $labels = array_column($this->source(['A' => 'Acme', 'B' => 'Beta'])->fetch('orders'), 'label', 'value');

        $this->assertSame(['A/C1' => '#Orders (Acme)', 'B/C1' => '#Orders (Beta)'], $labels);
    }

    public function testSaysWhatIsMissing(): void
    {
        $this->assertStringContainsString('Connect Slack first', $this->source([])->fetch()[0]['label']);

        $this->error = 'token_revoked';
        $hint = $this->source(['Team' => 'Acme'])->fetch()[0];
        $this->assertSame('', $hint['value']);
        $this->assertStringContainsString('Team: Slack doesn\'t accept the token', $hint['label']);
    }

    public function testPagesThatShowASettingDontAskSlack(): void
    {
        $this->assertSame([], $this->source(['Team' => 'Acme'])->all());
        $this->assertSame([], $this->client->requests);
    }

    /**
     * @param array<string, string> $teams connection => team
     */
    private function source(array $teams): ChannelOptionSource
    {
        $store = new ConnectionStoreStub();
        foreach ($teams as $name => $team) {
            $store->save($name, 'slack', 'xoxb-1', ['team' => $team]);
        }
        return new ChannelOptionSource(new SlackApi($this->client), $store, new ArrayCache());
    }

    private function failure(SlackConnection $connection, string $token): string
    {
        try {
            $connection->check($token);
        } catch (LocalizedException $e) {
            return $e->getMessage();
        }
        return '';
    }
}
