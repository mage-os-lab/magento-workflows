<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Integration\Console;

use Magento\Framework\App\Area;
use Magento\Framework\App\State;
use Magento\Framework\Exception\LocalizedException;
use Magento\TestFramework\Helper\Bootstrap;
use MageOS\Workflows\Console\Command\ImportCommand;
use MageOS\Workflows\Console\Command\RunCommand;
use MageOS\Workflows\Console\Command\TemplateInstallCommand;
use MageOS\Workflows\Model\DryRun\DryRunService;
use MageOS\Workflows\Model\Import\WorkflowImporter;
use MageOS\Workflows\Model\Template\InstallTemplatePatch;
use MageOS\Workflows\Model\Template\TemplateInstaller;
use MageOS\Workflows\Test\Integration\_files\WorkflowEngineTestTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * bin/magento starts without an area, and then a customer with an address can't be loaded
 *
 * @magentoDbIsolation enabled
 */
class CommandAreaTest extends TestCase
{
    use WorkflowEngineTestTrait;

    private State $state;

    private ?string $areaBefore;

    protected function setUp(): void
    {
        $this->state = Bootstrap::getObjectManager()->get(State::class);
        $this->areaBefore = $this->state->getAreaCode();
        $this->state->setAreaCode(null);
    }

    protected function tearDown(): void
    {
        $this->state->setAreaCode($this->areaBefore);
    }

    public function testImport(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'workflow');
        file_put_contents($file, '{}');
        $this->execute(ImportCommand::class, 'workflowImporter', WorkflowImporter::class, 'import', ['file' => $file]);
        unlink($file);
    }

    public function testTemplate(): void
    {
        $this->execute(
            TemplateInstallCommand::class,
            'templateInstaller',
            TemplateInstaller::class,
            'install',
            ['code' => 'birthday-coupon']
        );
    }

    public function testTemplateFromADataPatch(): void
    {
        $installer = $this->expectArea(TemplateInstaller::class, 'install');
        $this->expectException(LocalizedException::class);
        $this->om()->create(InstallTemplatePatch::class, ['templateInstaller' => $installer])->forTemplate('any');
    }

    public function testPreview(): void
    {
        $workflowId = $this->createWorkflow(['definition' => ['schema' => 4, 'entry' => 's1', 'steps' => ['s1' => [
            'type' => 'action',
            'action' => 'notify.admin',
            'config' => ['title' => 'New order'],
            'next' => null,
        ]]]])->getWorkflowId();
        $this->expectException(LocalizedException::class);
        $this->execute(
            RunCommand::class,
            'dryRunService',
            DryRunService::class,
            'run',
            ['workflow_id' => (string) $workflowId, '--entity-id' => '1', '--dry-run' => true]
        );
    }

    /**
     * @param array<string, mixed> $input
     */
    private function execute(string $command, string $argument, string $service, string $method, array $input): void
    {
        (new CommandTester(
            $this->om()->create($command, [$argument => $this->expectArea($service, $method)])
        ))->execute($input);
    }

    private function expectArea(string $service, string $method): object
    {
        $mock = $this->createMock($service);
        $mock->expects($this->once())->method($method)->willReturnCallback(function (): never {
            $this->assertSame(Area::AREA_GLOBAL, $this->state->getAreaCode());
            throw new LocalizedException(__('That\'s all the test needs to know'));
        });

        return $mock;
    }
}
