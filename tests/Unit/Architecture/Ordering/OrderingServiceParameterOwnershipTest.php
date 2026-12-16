<?php

declare(strict_types=1);

namespace App\Ordering\Tests\Unit\Architecture\Ordering;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class OrderingServiceParameterOwnershipTest extends TestCase
{
    public function testServiceImportsStayWithinInstalledPackage(): void
    {
        $root = dirname(__DIR__, 4);
        $configuration = Yaml::parseFile($root.'/config/services.yaml', Yaml::PARSE_CUSTOM_TAGS);
        self::assertNotEmpty($configuration['imports']);

        foreach ($configuration['imports'] as $import) {
            $resource = $import['resource'];
            $resolved = realpath($root.'/config/'.$resource);
            self::assertNotFalse($resolved, sprintf('Missing service import "%s".', $resource));
            self::assertStringStartsWith($root.DIRECTORY_SEPARATOR, $resolved);
        }
    }

    public function testOrderingDoesNotOverrideCrudingRuntimePolicy(): void
    {
        $configuration = Yaml::parseFile(dirname(__DIR__, 4).'/config/services.yaml', Yaml::PARSE_CUSTOM_TAGS);
        self::assertIsArray($configuration);

        foreach (array_keys($configuration['parameters'] ?? []) as $parameter) {
            self::assertFalse(
                str_starts_with((string) $parameter, 'cruding.'),
                sprintf('Cruding owns its configuration parameter "%s".', $parameter),
            );
        }
    }
}
