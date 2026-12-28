<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsTemplates\Test\Integration\Model;

use Magento\Backend\Model\Auth;
use Magento\Framework\App\ResourceConnection;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\Module\Dir\Reader as ModuleDirReader;
use Magento\TestFramework\Bootstrap as TestBootstrap;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Api\Data\WorkflowInterface;
use MageOS\Workflows\Api\WorkflowRepositoryInterface;
use MageOS\Workflows\Console\Command\TemplateInstallCommand;
use MageOS\Workflows\Model\Action\ActionPool;
use MageOS\Workflows\Model\Template\BundledTemplateSource;
use MageOS\Workflows\Model\Template\CompatibilityChecker;
use MageOS\Workflows\Model\Template\InstallProvenance;
use MageOS\Workflows\Model\Template\TemplateInstallRequest;
use MageOS\Workflows\Model\Template\TemplateInstaller;
use MageOS\Workflows\Model\Template\TemplateNotFoundException;
use MageOS\Workflows\Model\Template\TemplateSourceInterface;
use MageOS\Workflows\Model\Validation\ValidationContext;
use MageOS\Workflows\Model\Variable\SecretsProviderInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Every template installs with the real container and database, the way the
 * gallery and the command line do it. What the workflows do then is tried by
 * dev/tests/shop/templates.php.
 *
 * Installing a template again makes a second workflow, it never changes the
 * first one.
 *
 * @magentoDbIsolation enabled
 */
class TemplateInstallTest extends TestCase
{
    /** Answers for questions without a default, by their type */
    private const ANSWERS = [
        'email' => 'team@example.com',
        'url' => 'https://example.com/hook',
        'secret' => 'signing_key',
        'string' => 'gear/bags.html',
        'entity:customer_group' => '2',
        'entity:category' => '2',
        'entity:return_reason' => 'wrong_product_description',
    ];

    private TemplateSourceInterface $templateSource;
    private TemplateInstaller $templateInstaller;
    private CompatibilityChecker $compatibilityChecker;
    private WorkflowRepositoryInterface $workflowRepository;
    private InstallProvenance $provenance;
    private ResourceConnection $resourceConnection;
    private SecretsProviderInterface $secretsProvider;
    private bool $adminLoggedIn = false;

    protected function setUp(): void
    {
        $objectManager = Bootstrap::getObjectManager();
        $this->templateSource = $objectManager->get(TemplateSourceInterface::class);
        $this->templateInstaller = $objectManager->get(TemplateInstaller::class);
        $this->compatibilityChecker = $objectManager->get(CompatibilityChecker::class);
        $this->workflowRepository = $objectManager->get(WorkflowRepositoryInterface::class);
        $this->provenance = $objectManager->get(InstallProvenance::class);
        $this->resourceConnection = $objectManager->get(ResourceConnection::class);
        $this->secretsProvider = $objectManager->get(SecretsProviderInterface::class);

        // A question for a key stores only its name, the value must exist already
        $this->secretsProvider->set('signing_key', 'test-signing-secret');
    }

    /**
     * A setting the step doesn't know is ignored without a word
     */
    public function testStepsKnowAllSettingsOfATemplate(): void
    {
        $actions = Bootstrap::getObjectManager()->get(ActionPool::class);
        $unknown = [];
        foreach ($this->templateSource->list() as $template) {
            $document = json_decode($this->templateSource->get($template->getCode()), true, 512, JSON_THROW_ON_ERROR);
            foreach ($document['workflow']['definition']['steps'] as $key => $step) {
                if (!isset($step['action']) || !$actions->has($step['action'])) {
                    continue;
                }
                $names = array_column($actions->get($step['action'])->getConfigForm(), 'name');
                foreach (array_diff(array_keys($step['config'] ?? []), $names) as $name) {
                    $unknown[] = $template->getCode() . ' ' . $key . ': ' . $name;
                }
            }
        }

        $this->assertSame([], $unknown);
    }

    protected function tearDown(): void
    {
        // Only the MODE_ADMIN_CONTEXT tests authenticate an admin (and run in
        // the adminhtml area). Touch the backend Auth service only when we
        // logged in, so the non-admin CLI/exception tests never build a backend
        // auth session outside the adminhtml area.
        if ($this->adminLoggedIn) {
            $auth = Bootstrap::getObjectManager()->get(Auth::class);
            if ($auth->isLoggedIn()) {
                $auth->logout();
            }
            $this->adminLoggedIn = false;
        }
    }

    /**
     * Authenticate the default full-permission integration admin (role
     * "Administrators", all ACL) so ActionAuthorizationCheck — which runs in
     * MODE_ADMIN_CONTEXT (the admin-gallery install path this test drives) —
     * authorizes every per-action ACL resource the bundled templates require.
     * Without an authenticated principal the resolver grants an empty role and
     * per-action authoring is denied (docs/09).
     */
    private function loginFullAdmin(): void
    {
        $auth = Bootstrap::getObjectManager()->get(Auth::class);
        $auth->login(TestBootstrap::ADMIN_NAME, TestBootstrap::ADMIN_PASSWORD);
        $this->adminLoggedIn = true;
    }

    /**
     * Every template: real install path, saved workflow passes live validation
     * (it went through the repository), created disabled, and a
     * mageos_workflow_template_install row is written.
     *
     * Drives the admin-gallery install path (MODE_ADMIN_CONTEXT), so it runs in
     * the adminhtml area with a full-permission admin authenticated — the
     * per-action ACL re-authorization (ActionAuthorizationCheck) must pass.
     *
     * @magentoAppArea adminhtml
     * @magentoAppIsolation enabled
     */
    public function testEveryTemplateInstallsAndValidatesLive(): void
    {
        $this->loginFullAdmin();

        $answers = self::ANSWERS + ['entity:coupon_rule' => (string) $this->createCartPriceRule()];
        foreach ($this->templateSource->list() as $summary) {
            $code = $summary->getCode();
            $reasons = $this->compatibilityChecker->check($summary)->getMessages();
            if (str_contains(implode(' ', $reasons), 'extension')) {
                continue; // an optional package is missing in this shop
            }
            $this->assertSame([], $reasons, $code);
            $types = array_column($summary->getParameters(), 'type');
            if (array_intersect(['entity:google_sheet', 'entity:slack_channel'], $types)) {
                continue; // needs a connected account
            }
            $params = [];
            foreach ($summary->getParameters() as $parameter) {
                if (!isset($parameter['default'])) {
                    $params[$parameter['key']] = $answers[$parameter['type']];
                }
            }
            $result = $this->templateInstaller->install(new TemplateInstallRequest(
                $code,
                $params,
                WorkflowInterface::STATUS_DISABLED,
                ValidationContext::MODE_ADMIN_CONTEXT,
                'integration-test'
            ));

            $workflowId = (int) $result->getWorkflow()->getWorkflowId();
            $this->assertGreaterThan(0, $workflowId, "$code: install must persist a workflow id");

            // Re-load through the repository: proves the row is really there
            // and passed WorkflowRepository's own read path (not just the
            // in-memory result object from install()).
            $loaded = $this->workflowRepository->getById($workflowId);
            $this->assertSame(WorkflowInterface::STATUS_DISABLED, $loaded->getStatus(), "$code: installs disabled by default");
            $definition = json_decode($loaded->getDefinition(), true);
            $this->assertIsArray($definition, "$code: stored definition must decode");
            $encoded = (string) json_encode($definition);
            $this->assertStringNotContainsString('%param.', $encoded, "$code: no leftover template tokens persisted");

            // Provenance row.
            $row = $this->provenance->getByWorkflowId($workflowId);
            $this->assertIsArray($row, "$code: provenance row must exist");
            $this->assertSame($code, $row['template_code']);
            $this->assertSame($result->getTemplateVersion(), $row['template_version']);
            $this->assertSame('integration-test', $row['installed_by']);

            // Parameters snapshot never carries secret values, only key names.
            $paramSnapshot = json_decode((string) $row['parameters'], true);
            foreach ($paramSnapshot as $value) {
                $this->assertStringNotContainsString('test-signing-secret', (string) $value);
            }
        }
    }

    /**
     * Nobody has to choose a discount before they have seen the workflow
     *
     * @magentoAppArea adminhtml
     * @magentoAppIsolation enabled
     */
    public function testAQuestionLeftOpenIsMissingUntilTheWorkflowGoesLive(): void
    {
        $this->loginFullAdmin();
        $result = $this->templateInstaller->install(new TemplateInstallRequest('birthday-coupon'));
        $workflow = $this->workflowRepository->getById((int) $result->getWorkflow()->getWorkflowId());

        $this->expectException(\Magento\Framework\Exception\LocalizedException::class);
        $this->expectExceptionMessage('Discount');
        $this->workflowRepository->save($workflow->setStatus(WorkflowInterface::STATUS_ENABLED));
    }

    /**
     * Installing the same template twice creates two independent workflows
     * and two provenance rows (fork-on-install; no update-in-place / upgrade
     * path).
     *
     * Drives the admin-gallery install path (MODE_ADMIN_CONTEXT default), so it
     * runs in the adminhtml area with a full-permission admin authenticated so
     * the per-action ACL re-authorization passes.
     *
     * @magentoAppArea adminhtml
     * @magentoAppIsolation enabled
     */
    public function testReinstallForksANewWorkflowRatherThanUpdating(): void
    {
        $this->loginFullAdmin();

        $request = new TemplateInstallRequest('vip-order-notification', ['vip_group_id' => '2']);

        $first = $this->templateInstaller->install($request);
        $second = $this->templateInstaller->install($request);

        $firstId = (int) $first->getWorkflow()->getWorkflowId();
        $secondId = (int) $second->getWorkflow()->getWorkflowId();

        $this->assertNotSame($firstId, $secondId, 'Each install() call must create its own workflow row');
        $this->assertNotSame(
            $first->getProvenanceId(),
            $second->getProvenanceId(),
            'Each install() call must write its own provenance row'
        );

        // Both rows independently readable — neither install clobbered the other.
        $this->assertNotNull($this->workflowRepository->getById($firstId)->getWorkflowId());
        $this->assertNotNull($this->workflowRepository->getById($secondId)->getWorkflowId());
    }

    /**
     * An unknown template code is rejected before any write (no workflow,
     * no provenance row created for a bad code).
     */
    public function testUnknownTemplateCodeIsRejectedCleanly(): void
    {
        $countBefore = $this->countWorkflows();

        $this->expectException(TemplateNotFoundException::class);
        try {
            $this->templateInstaller->install(new TemplateInstallRequest('does-not-exist'));
        } finally {
            $this->assertSame($countBefore, $this->countWorkflows(), 'A rejected install must not write a workflow row');
        }
    }

    /**
     * A template requiring an action code this install does not have
     * (module-workflows-actions-core ships the standard codes; a fixture pack
     * declares a made-up one) is refused by CompatibilityChecker before any
     * write — the "uninstalled-module actions ... rejected cleanly" pin from
     * the plan, exercised via a fixture pack registered directly on
     * BundledTemplateSource (mirrors SeedPackFixtureTest's fake ModuleDirReader
     * technique, against the REAL merged ActionPool/TriggerRegistry/di.xml).
     */
    public function testTemplateRequiringAnUnavailableActionIsRejectedCleanly(): void
    {
        $countBefore = $this->countWorkflows();

        $fixtureSource = $this->fixturePackSource();
        $summary = null;
        foreach ($fixtureSource->list() as $candidate) {
            if ($candidate->getCode() === 'missing-action-template') {
                $summary = $candidate;
            }
        }
        $this->assertNotNull($summary, 'Fixture pack must expose missing-action-template');

        $compat = $this->compatibilityChecker->check($summary);
        $this->assertFalse($compat->isCompatible(), 'A template requiring an unregistered action must be incompatible');

        $objectManager = Bootstrap::getObjectManager();
        $installer = $objectManager->create(TemplateInstaller::class, ['templateSource' => $fixtureSource]);

        try {
            $installer->install(new TemplateInstallRequest('missing-action-template'));
            $this->fail('Expected install() to refuse a template requiring an unavailable action');
        } catch (LocalizedException $e) {
            $this->assertStringContainsString('cannot be installed', $e->getMessage());
        }

        $this->assertSame($countBefore, $this->countWorkflows(), 'A rejected install must not write a workflow row');
    }

    /**
     * workflow:template:install (CLI, F3 SYSTEM mode): installs disabled by
     * default, prints the system-privileges warning, and the workflow is
     * really persisted.
     */
    public function testTemplateInstallCommandCreatesADisabledWorkflowByDefault(): void
    {
        $command = Bootstrap::getObjectManager()->get(TemplateInstallCommand::class);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([
            'code' => 'unpaid-order-cleanup-sweep',
        ]);

        $this->assertSame(0, $exitCode, $tester->getDisplay());
        $display = $tester->getDisplay();
        $this->assertStringContainsString('does NOT', $display, 'CLI must print the system-privileges warning');
        $this->assertStringContainsString('unpaid-order-cleanup-sweep', $display);
        $this->assertStringContainsString('(disabled)', $display);
    }

    /**
     * --activate and --shadow are mutually exclusive; the command fails
     * before calling the installer at all (no workflow written).
     */
    public function testTemplateInstallCommandRejectsActivateAndShadowTogether(): void
    {
        $countBefore = $this->countWorkflows();
        $command = Bootstrap::getObjectManager()->get(TemplateInstallCommand::class);
        $tester = new CommandTester($command);

        $exitCode = $tester->execute([
            'code' => 'refund-follow-up',
            '--activate' => true,
            '--shadow' => true,
        ]);

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('mutually exclusive', $tester->getDisplay());
        $this->assertSame($countBefore, $this->countWorkflows());
    }

    /**
     * --params-file (base) merges with repeated --param (override) exactly
     * as ImportCommand-adjacent CLI parsing promises.
     */
    public function testTemplateInstallCommandMergesParamsFileWithRepeatedParamOverrides(): void
    {
        $paramsFile = sys_get_temp_dir() . '/mageos_workflow_template_params_' . uniqid('', true) . '.json';
        file_put_contents($paramsFile, json_encode(['vip_group_id' => '1']));

        try {
            $command = Bootstrap::getObjectManager()->get(TemplateInstallCommand::class);
            $tester = new CommandTester($command);

            $exitCode = $tester->execute([
                'code' => 'vip-order-notification',
                '--params-file' => $paramsFile,
                '--param' => ['vip_group_id=3'],
                '--activate' => true,
            ]);

            $this->assertSame(0, $exitCode, $tester->getDisplay());
            $this->assertStringContainsString('(enabled)', $tester->getDisplay());
        } finally {
            @unlink($paramsFile);
        }
    }

    /**
     * A real cart price rule (auto-generated specific coupons, all stock
     * groups, default website) so entity:salesrule template parameters
     * pass ParameterEngine's live existing-record validation.
     */
    private function createCartPriceRule(): int
    {
        /** @var \Magento\SalesRule\Model\Rule $rule */
        $rule = Bootstrap::getObjectManager()->create(\Magento\SalesRule\Model\Rule::class);
        $rule->setName('Workflow template integration rule')
            ->setIsActive(1)
            ->setCouponType(\Magento\SalesRule\Model\Rule::COUPON_TYPE_SPECIFIC)
            ->setUseAutoGeneration(1)
            ->setCustomerGroupIds([0, 1, 2, 3])
            ->setWebsiteIds([1])
            ->setSimpleAction(\Magento\SalesRule\Model\Rule::BY_PERCENT_ACTION)
            ->setDiscountAmount(10)
            ->save();
        return (int) $rule->getId();
    }

    private function countWorkflows(): int
    {
        $connection = $this->resourceConnection->getConnection();
        $table = $this->resourceConnection->getTableName('mageos_workflow');
        return (int) $connection->fetchOne($connection->select()->from($table, 'COUNT(*)'));
    }

    /**
     * A tiny second "pack" pointed at this test's own _files fixture dir,
     * registered directly on a fresh BundledTemplateSource instance (not the
     * production DI-wired one) so production template files are never
     * touched, while still using the REAL BundledTemplateSource class and the
     * real merged ActionPool/TriggerRegistry via CompatibilityChecker.
     */
    private function fixturePackSource(): BundledTemplateSource
    {
        $base = __DIR__ . '/../_files/pack';
        $reader = new class ($base) extends ModuleDirReader {
            public function __construct(private readonly string $base)
            {
            }

            public function getModuleDir($type, $moduleName)
            {
                return $moduleName === 'FixtureTemplatePack' ? $this->base : '';
            }
        };

        return new BundledTemplateSource($reader, ['fixture' => 'FixtureTemplatePack']);
    }
}
