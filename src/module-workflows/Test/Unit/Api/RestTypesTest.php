<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\Workflows\Test\Unit\Api;

use MageOS\Workflows\Test\Unit\PackageLocator;
use PHPUnit\Framework\TestCase;

/**
 * Magento's REST API reads types from comments, not from the signature. Without
 * them, it answers "Each method must have a doc block".
 */
class RestTypesTest extends TestCase
{
    public function testEveryMethodOfTheRestDataNamesItsTypesInAComment(): void
    {
        $missing = [];
        foreach (PackageLocator::globInPackages('Api/Data/*Interface.php') as $file) {
            preg_match('/^namespace (.+);$/m', (string) file_get_contents($file), $namespace);
            $interface = new \ReflectionClass($namespace[1] . '\\' . basename($file, '.php'));
            foreach ($interface->getMethods() as $method) {
                $comment = (string) $method->getDocComment();
                if (!str_contains($comment, '@return ')) {
                    $missing[] = $interface->getShortName() . '::' . $method->getName();
                }
                foreach ($method->getParameters() as $parameter) {
                    if (!preg_match('/@param .*\$' . $parameter->getName() . '\b/', $comment)) {
                        $missing[] = $interface->getShortName() . '::' . $method->getName() . ' $' . $parameter->getName();
                    }
                }
            }
        }

        $this->assertSame([], $missing);
    }

    /**
     * Imports don't count in a comment: a class without its namespace doesn't exist for the REST API
     */
    public function testServicesNameClassesInFull(): void
    {
        $short = [];
        $configs = [
            ...PackageLocator::globInPackages('etc/webapi.xml'),
            ...(glob(PackageLocator::containerDir() . '/module-tags/etc/webapi.xml') ?: []),
        ];
        foreach ($configs as $config) {
            $services = [];
            foreach (simplexml_load_file($config)->xpath('//service') as $service) {
                $services[(string) $service['class']][(string) $service['method']] = true;
            }
            foreach (glob(dirname($config, 2) . '/Api/Data/*Interface.php') ?: [] as $file) {
                preg_match('/^namespace (.+);$/m', (string) file_get_contents($file), $namespace);
                $services[$namespace[1] . '\\' . basename($file, '.php')] = null;
            }
            foreach ($services as $name => $methods) {
                foreach ((new \ReflectionClass($name))->getMethods() as $method) {
                    if ($methods !== null && !isset($methods[$method->getName()])) {
                        continue;
                    }
                    preg_match_all('/@(?:param|return) ([A-Z]\S*)/', (string) $method->getDocComment(), $matches);
                    foreach ($matches[1] as $type) {
                        $short[] = $name . '::' . $method->getName() . ' ' . $type;
                    }
                }
            }
        }

        $this->assertSame([], $short);
    }

    public function testListsNameTheTypeOfTheirItems(): void
    {
        foreach (['Workflow', 'WorkflowExecution'] as $name) {
            $code = (string) file_get_contents(dirname(__DIR__, 3) . "/Api/{$name}RepositoryInterface.php");
            $this->assertStringContainsString("@return \\MageOS\\Workflows\\Api\\Data\\{$name}SearchResultsInterface", $code);
        }
    }
}
