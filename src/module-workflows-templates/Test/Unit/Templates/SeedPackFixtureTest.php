<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTemplates\Test\Unit\Templates;

use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\AuthorizationInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Dir\Reader as ModuleDirReader;
use Magento\Framework\Module\Manager as ModuleManager;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Definition\StepNames;
use MageOS\Workflows\Model\Import\ImportResult;
use MageOS\Workflows\Model\Import\WorkflowImporter;
use MageOS\Workflows\Model\Option\EntityOptionSourceRegistry;
use MageOS\Workflows\Model\Option\OptionSourcePool;
use MageOS\Workflows\Model\Relation\RelationPool;
use MageOS\Workflows\Model\Rule\AttributeClassifier;
use MageOS\Workflows\Model\Rule\ConditionTypeResolver;
use MageOS\Workflows\Model\Template\BundledTemplateSource;
use MageOS\Workflows\Model\Template\CompatibilityChecker;
use MageOS\Workflows\Model\Template\InstallProvenance;
use MageOS\Workflows\Model\Template\ParameterEngine;
use MageOS\Workflows\Model\Template\TemplateInstaller;
use MageOS\Workflows\Model\Template\TemplateInstallRequest;
use MageOS\Workflows\Model\Trigger\SnapshotShapeProvider;
use MageOS\Workflows\Model\Validation\Check\ActionAuthorizationCheck;
use MageOS\Workflows\Model\Validation\Check\ActionCodesCheck;
use MageOS\Workflows\Model\Validation\Check\ConditionsShapeCheck;
use MageOS\Workflows\Model\Validation\Check\ConditionTypesCheck;
use MageOS\Workflows\Model\Validation\Check\FanOutAlignmentCheck;
use MageOS\Workflows\Model\Validation\Check\GraphCheck;
use MageOS\Workflows\Model\Validation\Check\ProfileCheck;
use MageOS\Workflows\Model\Validation\Check\RelationConditionsCheck;
use MageOS\Workflows\Model\Validation\Check\StructuralCheck;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Validation\ValidationSubject;
use MageOS\Workflows\Model\Validation\WorkflowValidator;
use MageOS\Workflows\Model\Variable\SecretsProviderInterface;
use MageOS\Workflows\Test\Unit\PackageLocator;
use MageOS\Workflows\Test\Unit\Stub\StubAction;
use MageOS\Workflows\Test\Unit\Stub\StubSecretReferences;
use MageOS\Workflows\Test\Unit\Stub\StubTemplateTexts;
use MageOS\Workflows\Test\Unit\Stub\StubTriggerRegistry;
use MageOS\Workflows\Test\Unit\Stub\WorkflowStub;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * What a template needs to be shown and installed, without a shop. What the
 * templates really do is tried in a shop by dev/tests/shop/templates.php.
 */
class SeedPackFixtureTest extends TestCase
{
    /** The groups of the gallery. Other packs may add more. */
    private const CATEGORIES = [
        'Sell more', 'Get paid', 'Stop risky orders', 'Ship on time', 'Look after customers', 'Handle reviews',
        'Manage stock', 'Keep products in order', 'See your numbers', 'Keep the shop tidy', 'Handle returns',
        'Sell to companies',
    ];

    /** Answers for questions without a default. "entity:..." ones get a number. */
    private const ANSWERS = [
        'email' => 'team@example.com, boss@example.com',
        'url' => 'https://example.com/hook',
        'secret' => 'signing_key',
        'string' => 'text',
        'number' => '1',
        'duration' => 'P1D',
    ];

    /** Settings that people read */
    private const TEXTS = ['subject', 'body', 'title', 'description', 'reason', 'comment', 'message', 'prompt', 'question'];

    /** The editor has words for them */
    private const NAMED_FILTERS = ['default', 'lines', 'table', 'button', 'link', 'map', 'join'];

    /** @var array<string, array<string, mixed>> */
    private array $templates = [];

    /** @var array<string, string> what a pack offers ("a:notify.email", "t:sales.order.created") => module */
    private array $modules = [];

    public function setUp(): void
    {
        foreach (glob(dirname(__DIR__, 3) . '/templates/*.json') ?: [] as $file) {
            $this->templates[basename($file, '.json')] = json_decode((string) file_get_contents($file), true);
        }
        foreach (PackageLocator::globInPackages('etc/module.xml') as $file) {
            $module = (string) simplexml_load_string((string) file_get_contents($file))->module['name'];
            $offers = [
                'a:' => ['di.xml', '/<item name="([a-z_]+\.[a-z_]+)" xsi:type="object">/'],
                't:' => ['workflow_triggers.xml', '/<trigger event="([^"]+)"/'],
            ];
            foreach ($offers as $kind => [$name, $pattern]) {
                $path = dirname($file) . '/' . $name;
                preg_match_all($pattern, is_file($path) ? (string) file_get_contents($path) : '', $matches);
                foreach ($matches[1] as $code) {
                    $this->modules[$kind . $code] ??= $module;
                }
            }
        }
        if (!PackageLocator::isRepository()) {
            // An install doesn't have every package, and no scenarios
            $this->templates = array_filter($this->templates, static fn (array $envelope): bool => !array_diff(
                $envelope['template']['requires']['modules'],
                array_keys(PackageLocator::packageRoots())
            ));
        }
    }

    public function testEveryTemplateReadsWell(): void
    {
        $this->assertTrue(count($this->templates) >= 40, 'The gallery lost templates.');
        $titles = [];
        foreach ($this->templates as $file => $envelope) {
            $template = $envelope['template'];
            $this->assertSame($file, $template['code'], "$file: the code is the name of the file");
            $this->assertTrue(preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $file) === 1, "$file: lower case and hyphens");
            $this->assertTrue(in_array($template['category'], self::CATEGORIES, true), "$file: unknown group");
            $this->assertTrue(preg_match('/^\d+\.\d+\.\d+$/', $template['version']) === 1, "$file: version");
            $this->assertTrue(strlen($template['title']) <= 60, "$file: title too long for a card");
            $this->assertTrue(strlen($template['description']) <= 160, "$file: description too long for a card");
            $this->assertSame($template['title'], $envelope['workflow']['name'], "$file: another name");
            $texts = (string) json_encode($envelope, JSON_UNESCAPED_UNICODE);
            $this->assertFalse(str_contains($texts, '—'), "$file: em dash");
            $this->assertTrue(count($template['parameters'] ?? []) <= 3, "$file: asks more than 3 questions");
            $titles[] = $template['title'];
            foreach ($envelope['workflow']['definition']['steps'] as $key => $step) {
                // "Wait 3 days" says it all
                $hasTitle = isset($envelope['workflow']['definition']['ui']['nodes'][$key]['title']);
                $this->assertTrue($hasTitle || $step['type'] === 'delay', "$file: the step $key has no title");
            }
        }
        $this->assertSame($titles, array_values(array_unique($titles)), 'Two templates have the same title.');
    }

    /**
     * Merchants change these texts. In the editor they are sentences with labels in them.
     */
    /**
     * The form shows the currency of the shop. An order for 1,500 yen isn't above 500 dollars.
     */
    public function testAmountsAreComparedInTheCurrencyOfTheShop(): void
    {
        foreach ($this->templates as $file => $envelope) {
            foreach ($envelope['template']['parameters'] ?? [] as $parameter) {
                if (($parameter['kind'] ?? '') !== 'money') {
                    continue;
                }
                preg_match_all(
                    '/"attribute":"([^"]+)","operator":"[^"]+","value":"%param\.' . $parameter['key'] . '%"/',
                    stripslashes((string) json_encode($envelope['workflow'])),
                    $matches
                );
                foreach ($matches[1] as $field) {
                    $this->assertTrue(
                        str_contains($field, 'base_') || $field === 'lifetime_sales',
                        "$file: $field is in the currency of the order"
                    );
                }
            }
        }
    }

    public function testNoTextLooksLikeAProgram(): void
    {
        foreach ($this->templates as $code => $envelope) {
            foreach ($envelope['workflow']['definition']['steps'] as $key => $step) {
                $config = $step['config'] ?? [];
                $this->assertStringNotContainsString('{%', (string) json_encode($config), "$code, $key");
                if (($step['action'] ?? '') === 'notify.email') {
                    $this->assertTrue($config['with_layout'] ?? false, "$code, $key: without the design of the shop");
                    $isLower = preg_match('/^(Hello|Good \w+)[^\n]*,\n\n[a-z]/', $config['body']) === 1;
                    $this->assertFalse($isLower, "$code, $key: the first sentence starts with a small letter");
                }
                $isForPeople = ($step['action'] ?? '') !== 'notify.webhook';
                foreach ($isForPeople ? array_intersect_key($config, array_flip(self::TEXTS)) : [] as $name => $text) {
                    preg_match_all('/\{\{.*?\}\}/', $text, $values);
                    foreach ($values[0] as $value) {
                        // A SKU or a date in quotes isn't a filter
                        preg_match_all('/\|\s*(\w+)/', (string) preg_replace('/"[^"]*"|\'[^\']*\'/', '', $value), $filters);
                        $unknown = array_diff($filters[1], self::NAMED_FILTERS);
                        $this->assertSame([], array_values($unknown), "$code, $key, $name: $value");
                        $this->assertStringNotContainsString('currency_code', $value, "$code: prices have a currency");
                    }
                }
            }
        }
    }

    public function testEveryQuestionCanBeAnswered(): void
    {
        foreach ($this->templates as $code => $envelope) {
            foreach ($envelope['template']['parameters'] ?? [] as $parameter) {
                $where = $code . ', ' . $parameter['key'];
                $type = $parameter['type'];
                $isEntity = preg_match('/^entity:[a-z0-9_]+$/', $type) === 1;
                $isKnown = $isEntity || isset(self::ANSWERS[$type]) || $type === 'select';
                $this->assertTrue($isKnown, "$where: unknown type $type");
                $unknown = array_diff(array_keys($parameter), [
                    'key', 'label', 'type', 'default', 'required', 'note',
                    'min', 'max', 'step', 'kind', 'options', 'options_search',
                ]);
                $this->assertSame([], array_values($unknown), "$where: unknown settings");
                $this->assertTrue(($parameter['label'] ?? '') !== '', "$where: no label");
                $this->assertTrue(is_string($parameter['default'] ?? ''), "$where: a default is always text");
                $isLater = $type !== 'entity:coupon_rule' || !$parameter['required'];
                $this->assertTrue($isLater, "$where: a discount can be chosen later");
                foreach (['min', 'max', 'step'] as $bound) {
                    $this->assertTrue(!isset($parameter[$bound]) || $type === 'number', "$where: $bound is for numbers");
                }
            }
        }
    }

    public function testEveryTemplateSaysWhatItNeeds(): void
    {
        foreach ($this->templates as $code => $envelope) {
            $requires = $envelope['template']['requires'];
            $workflow = $envelope['workflow'];
            $steps = $workflow['definition']['steps'];
            $actions = array_values(array_unique(array_column($steps, 'action')));
            $triggers = $workflow['trigger_type'] === 'event' ? [$workflow['trigger_ref']] : [];
            foreach ($steps as $step) {
                if ($step['type'] === 'wait') {
                    $triggers[] = $step['config']['event'];
                }
            }
            $this->assertSame($actions, $requires['actions'], "$code: actions");
            $this->assertSame(array_values(array_unique($triggers)), $requires['triggers'] ?? [], "$code: triggers");
            $this->assertSame($workflow['definition']['schema'], $requires['schema'], "$code: schema");

            $needed = $workflow['trigger_type'] === 'schedule' ? ['MageOS_WorkflowsScheduler'] : [];
            if (in_array('approval', array_column($steps, 'type'), true)) {
                $needed[] = 'MageOS_WorkflowsApprovals';
            }
            // The classes of the conditions
            preg_match_all('/MageOS\\\\+(Workflows\w*)\\\\+Model/', (string) json_encode($workflow), $classes);
            foreach ($classes[1] as $package) {
                $needed[] = 'MageOS_' . $package;
            }
            foreach ([...preg_filter('/^/', 'a:', $actions), ...preg_filter('/^/', 't:', $triggers)] as $offer) {
                $this->assertArrayHasKey($offer, $this->modules, "$code: nobody offers $offer");
                $needed[] = $this->modules[$offer];
            }
            $missing = array_diff(array_unique($needed), $requires['modules'], ['MageOS_Workflows']);
            $this->assertSame([], array_values($missing), "$code: modules");
        }
    }

    public function testEveryTemplateInstalls(): void
    {
        $source = $this->source();
        $checker = $this->compatibilityChecker();
        $importer = $this->recordingImporter($this->workflowValidator());
        $installer = new TemplateInstaller(
            $source,
            $checker,
            new ParameterEngine(new OptionSourcePool(), new EntityOptionSourceRegistry()),
            $importer,
            $this->noopProvenance(),
            $this->noopSecrets(),
            new NullLogger(),
            new StubSecretReferences(),
            new StubTemplateTexts()
        );
        $listed = [];
        foreach ($source->list() as $template) {
            $listed[$template->getCode()] = $template;
        }
        $this->assertSame([], array_keys(array_diff_key($this->templates, $listed)), 'Not in the gallery');
        foreach (array_intersect_key($listed, $this->templates) as $code => $template) {
            preg_match_all('/MageOS(?:\\\\+\w+)+/', (string) json_encode($this->templates[$code]), $classes);
            foreach ($classes[0] as $class) {
                if (!class_exists((string) preg_replace('/\\\\+/', '\\\\', $class))) {
                    continue 2; // its extension isn't installed
                }
            }
            $messages = $checker->check($template)->getMessages();
            $this->assertSame([], $messages, $code . ': ' . implode(' ', $messages));

            $answers = [];
            foreach ($template->getParameters() as $parameter) {
                if (!isset($parameter['default'])) {
                    $answers[$parameter['key']] = self::ANSWERS[$parameter['type']] ?? '1';
                }
            }
            $importer->calls = [];
            $installer->install(new TemplateInstallRequest(
                $code,
                $answers,
                WorkflowInterface::STATUS_DISABLED,
                ValidationContext::MODE_ADMIN_CONTEXT,
                'test',
                []
            ));
            $envelope = (string) json_encode($importer->calls[0]['envelope']);
            $this->assertFalse(str_contains($envelope, '%param.'), "$code: an answer is missing");
            foreach ($answers as $key => $answer) {
                $this->assertTrue(
                    str_contains($envelope, trim((string) json_encode($answer), '"')),
                    "$code: asks for $key, but doesn't use it"
                );
            }
        }
    }

    /**
     * dev/tests/shop/templates.php creates matching and other records and
     * looks at what happened
     */
    public function testEveryTemplateIsTriedInAShop(): void
    {
        if (!PackageLocator::isRepository()) {
            $this->markTestSkipped('The scenarios are only in the repository.');
        }
        $scenarios = [];
        foreach (glob(dirname(__DIR__, 5) . '/dev/tests/shop/templates/*.php') ?: [] as $file) {
            $scenarios += require $file;
        }
        $this->assertSame([], array_keys(array_diff_key($this->templates, $scenarios)), 'Templates without a scenario');
        $this->assertSame([], array_keys(array_diff_key($scenarios, $this->templates)), 'Scenarios without a template');
    }

    private function source(): BundledTemplateSource
    {
        $reader = new class (dirname(__DIR__, 3)) extends ModuleDirReader {
            public function __construct(private readonly string $base)
            {
            }

            public function getModuleDir($type, $moduleName)
            {
                return $this->base;
            }
        };
        return new BundledTemplateSource($reader, ['mageos' => 'MageOS_WorkflowsTemplates']);
    }

    private function actionPool(): ActionPool
    {
        $codes = $this->offers('a:');
        return new ActionPool(array_combine($codes, array_map(
            static fn (string $code): StubAction => new StubAction($code, $code),
            $codes
        )));
    }

    private function triggerRegistry(): StubTriggerRegistry
    {
        return new StubTriggerRegistry(array_fill_keys($this->offers('t:'), []));
    }

    /**
     * @return string[]
     */
    private function offers(string $prefix): array
    {
        $keys = preg_grep('/^' . $prefix . '/', array_keys($this->modules)) ?: [];
        return array_values(array_map(static fn (string $key): string => substr($key, 2), $keys));
    }

    private function compatibilityChecker(): CompatibilityChecker
    {
        $moduleManager = new class extends ModuleManager {
            public function __construct()
            {
            }

            public function isEnabled($moduleName)
            {
                return true;
            }
        };
        $metadata = new class implements ProductMetadataInterface {
            public function getEdition()
            {
                return 'Community';
            }

            public function getVersion()
            {
                return '2.4.7';
            }

            public function getName()
            {
                return 'Mage-OS';
            }
        };
        return new CompatibilityChecker($this->actionPool(), $this->triggerRegistry(), $moduleManager, $metadata);
    }

    private function workflowValidator(): WorkflowValidator
    {
        $actions = $this->actionPool();
        return new WorkflowValidator(new StepNames($actions, new StubTriggerRegistry()), [
            new StructuralCheck(),
            new GraphCheck(),
            new ProfileCheck($actions, new AttributeClassifier(), new SnapshotShapeProvider()),
            new ActionCodesCheck($actions),
            new ActionAuthorizationCheck($actions, $this->permissiveAuthorization()),
            new ConditionsShapeCheck(),
            // No rename map: shipped templates must use the current class names
            new ConditionTypesCheck(new ConditionTypeResolver()),
            new RelationConditionsCheck(),
            new FanOutAlignmentCheck(new RelationPool([]), $this->triggerRegistry()),
        ]);
    }

    private function permissiveAuthorization(): AuthorizationInterface
    {
        return new class implements AuthorizationInterface {
            public function isAllowed($resource, $privilege = null)
            {
                return true;
            }
        };
    }

    /**
     * Checks like the real importer, but stores nothing
     */
    private function recordingImporter(WorkflowValidator $validator): WorkflowImporter
    {
        return new class ($validator) extends WorkflowImporter {
            /** @var array<int, array{envelope: array, authMode: string, status: int}> */
            public array $calls = [];

            public function __construct(private readonly WorkflowValidator $validator)
            {
            }

            public function import(array $envelope, string $authMode, int $status = 0): ImportResult
            {
                $this->calls[] = ['envelope' => $envelope, 'authMode' => $authMode, 'status' => $status];

                WorkflowImporter::assertEnvelope($envelope);

                $conditionsSerialized = $envelope['conditions_serialized'] ?? null;
                $conditionsSerialized = is_string($conditionsSerialized) ? $conditionsSerialized : null;

                $result = $this->validator->validate(
                    new ValidationSubject((string) json_encode($envelope['definition']), $conditionsSerialized),
                    new ValidationContext($authMode)
                );
                if ($result->hasErrors()) {
                    throw new LocalizedException(__(
                        'The imported workflow is invalid: %1',
                        implode(' ', array_map(
                            static fn ($m): string => rtrim($m->getMessage(), '.') . '.',
                            $result->getErrors()
                        ))
                    ));
                }

                return new ImportResult((new WorkflowStub())->setWorkflowId(1), $result);
            }
        };
    }

    private function noopProvenance(): InstallProvenance
    {
        return new class extends InstallProvenance {
            public function __construct()
            {
            }

            public function record(
                int $workflowId,
                string $templateCode,
                string $templateVersion,
                array $parameters,
                string $installedBy
            ): int {
                return 1;
            }
        };
    }

    private function noopSecrets(): SecretsProviderInterface
    {
        return new class implements SecretsProviderInterface {
            public function get(string $key): ?string
            {
                return null;
            }

            public function set(string $key, string $value): void
            {
            }

            public function delete(string $key): void
            {
            }

            public function listKeys(): array
            {
                return [];
            }
        };
    }
}
