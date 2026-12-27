<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Model\Secrets;

use Magento\Framework\Exception\AuthorizationException;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use MageOS\Workflows\Test\Unit\Stub\StubSecretReferences;
use PHPUnit\Framework\TestCase;

class SecretReferencesTest extends TestCase
{
    private const ERROR = 'Step "%s" uses a stored key. Only people with the permission "Manage Connections, '
        . 'Passwords and Keys" can change it.';

    /**
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function workflow(array $config, ?string $conditions = null, ?string $next = null, string $id = 'a'): array
    {
        return [
            'trigger_type' => 'event',
            'trigger_ref' => 'sales.order.created',
            'entity_type' => 'sales_order',
            'conditions_serialized' => $conditions,
            'definition' => (string) json_encode([
                'steps' => [
                    $id => ['type' => 'action', 'action' => 'web', 'config' => $config, 'next' => $next],
                    'z' => ['type' => 'action', 'action' => 'other', 'config' => ['text' => 'Hi'], 'next' => null],
                ],
                'ui' => ['nodes' => [$id => ['title' => 'Tell the ERP']]],
            ]),
        ];
    }

    /**
     * What somebody without the permission hears, '' when the change is fine
     */
    private function getError(array $workflow, array ...$known): string
    {
        $action = new class ('web', 'Send Web Request') extends StubAction {
            public function getConfigForm(): array
            {
                return [
                    ['name' => 'login', 'type' => 'secret', 'stores' => 'name'],
                    ['name' => 'sign_with', 'type' => 'secret'],
                ];
            }
        };
        try {
            (new StubSecretReferences(false, ['web' => $action]))->assertMayChange($workflow, ...$known);
            return '';
        } catch (AuthorizationException $e) {
            return $e->getMessage();
        }
    }

    public function testFindsKeysInTextsAndFieldsAndConditions(): void
    {
        $conditions = '{"conditions":[{"value":"{{ s\u0065crets.api }}"}]}';
        foreach ([
            ['body' => 'x {{ "a" | append: secrets.erp.key-2 }}'],
            ['headers' => [['value' => '{% if secrets.api %}y{% endif %}']]],
            ['body' => '{{ "a" | append: "}}" | append: secrets.api }}'],
            ['body' => '{% if "%}" != secrets.api %}y{% endif %}'],
            ['login' => 'my_login'],
            ['sign_with' => '{{ secrets.hmac }}'],
            ['conditions_serialized' => $conditions],
            ['conditions_serialized' => "\n " . $conditions],
            ['body' => '{"{{ secrets.api }}": 1}'],
            ['body' => '{"a": "{{ secrets.api }}", "a": "the last one counts"}'],
        ] as $config) {
            $this->assertSame(sprintf(self::ERROR, 'Tell the ERP'), $this->getError($this->workflow($config)));
        }
        $this->assertStringContainsString('The start of', $this->getError($this->workflow([], $conditions)));
    }

    public function testOtherTextsAreNoKeys(): void
    {
        $this->assertSame('', $this->getError($this->workflow([
            'body' => 'Our secrets.api is safe. {{ trigger.secrets.x }}',
            'login' => '',
            'sign_with' => 'typed in before keys were stored',
        ], 'not json')));
    }

    public function testAStepWithAKeyStaysAsItIs(): void
    {
        $config = ['url' => 'https://erp.test', 'token' => '{{ secrets.api }}', 'retry' => true, 'note' => ''];
        $stored = $this->workflow($config);

        $reordered = ['retry' => '1', 'token' => '{{ secrets.api }}', 'url' => 'https://erp.test'];
        $moved = $this->workflow($reordered, null, 'z');
        $this->assertSame('', $this->getError($moved, $stored), 'moved, nothing else');
        $this->assertSame('', $this->getError($this->workflow([]), $stored), 'the key is gone');

        $error = sprintf(self::ERROR, 'Tell the ERP');
        $this->assertSame($error, $this->getError($this->workflow(['url' => 'https://x.test'] + $config), $stored));
        $this->assertSame($error, $this->getError($this->workflow(['retry' => false] + $config), $stored));
        $copy = json_decode($stored['definition'], true);
        $copy['steps']['b'] = ['type' => 'action', 'action' => 'web', 'config' => ['body' => '{{ secrets.api }}']];
        $this->assertSame(
            sprintf(self::ERROR, 'Send Web Request'),
            $this->getError(['definition' => (string) json_encode($copy)] + $stored, $stored),
            'another step with the same key'
        );
    }

    public function testNamesAStepWithoutATitleAsTheEditorDoes(): void
    {
        foreach (['branch' => 'Check a condition', 'foreach' => 'Repeat for each item'] as $type => $name) {
            $step = ['type' => $type, 'conditions_serialized' => '{"value":"{{ secrets.api }}"}'];
            $this->assertSame(
                sprintf(self::ERROR, $name),
                $this->getError(['definition' => (string) json_encode(['steps' => ['s3' => $step]])])
            );
        }
    }

    public function testAStartWithAKeyStaysAsItIs(): void
    {
        $stored = $this->workflow([], '{"value":"{{ secrets.api }}"}');

        $this->assertSame('', $this->getError(['name' => 'New'] + $stored, $stored));
        $changes = ['conditions_serialized' => '{"value":"{{ secrets.api }}!"}', 'trigger_ref' => 'x'];
        foreach ($changes as $field => $value) {
            $this->assertSame(
                'The start of this workflow uses a stored key. Only people with the permission "Manage Connections, '
                . 'Passwords and Keys" can change it.',
                $this->getError([$field => $value] + $stored, $stored)
            );
        }
    }

    public function testWhatIsInTheDraftIsKnown(): void
    {
        $draft = $this->workflow(['token' => '{{ secrets.api }}']);

        $this->assertSame('', $this->getError($draft, $this->workflow([]), $draft));
    }

    public function testNobodyIsAskedOnTheCommandLine(): void
    {
        $command = new StubSecretReferences(false, [], ValidationContext::MODE_SYSTEM);
        $command->assertMayStore();
        $command->assertMayChange($this->workflow(['token' => '{{ secrets.api }}']));

        $this->expectException(AuthorizationException::class);
        (new StubSecretReferences(false))->assertMayStore();
    }
}
