<?php

declare(strict_types=1);

namespace App\Ordering\Tests\Integration;

use App\Ordering\DependencyInjection\OrderingExtension;
use App\Ordering\Repository\Order\OrderRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class OrderingPublicRepositoryRegistrationTest extends TestCase
{
    public function testPublicProfileRegistersDoctrineOrderRepository(): void
    {
        $container = new ContainerBuilder();
        (new OrderingExtension())->load([], $container);

        self::assertTrue($container->hasDefinition(OrderRepository::class));
        $definition = $container->getDefinition(OrderRepository::class);
        self::assertTrue($definition->hasTag('doctrine.repository_service'));
        self::assertTrue($definition->isAutowired());
        self::assertFalse($definition->isPublic());
    }
}
