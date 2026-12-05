<?php

declare(strict_types=1);

namespace App\Ordering\Tests\Integration;

use App\Ordering\Entity\Order\OrderOutboxMessageEntity;
use App\Ordering\Repository\Order\OutboxRepository;
use App\Ordering\Service\Outbox\OutboxMessengerDispatcher;
use App\Ordering\Service\Security\Order\OutboxMessengerDispatcher as SecurityDispatcher;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class OrderOutboxDispatcherEligibilityTest extends TestCase
{
    private EntityManager $em;

    protected function setUp(): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration(
            [dirname((new \ReflectionClass(OrderOutboxMessageEntity::class))->getFileName())],
            true,
        );
        $config->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        self::assertTrue($connection->getParams()['memory']);
        $this->em = new EntityManager($connection, $config);
        (new SchemaTool($this->em))->createSchema([$this->em->getClassMetadata(OrderOutboxMessageEntity::class)]);
    }

    protected function tearDown(): void
    {
        $this->em->close();
        $this->em->getConnection()->close();
    }

    public function testCanonicalDispatcherHonorsEligibility(): void
    {
        $this->assertDispatcherEligibility(OutboxMessengerDispatcher::class);
    }

    public function testCompatibilityDispatcherHonorsEligibility(): void
    {
        $this->assertDispatcherEligibility(SecurityDispatcher::class);
    }

    private function assertDispatcherEligibility(string $class): void
    {
        $ids = $this->seed();
        $seen = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message, array $stamps = []) use (&$seen): Envelope {
            $seen[] = $message->payload['orderId'];
            return new Envelope($message);
        });
        $dispatcher = new $class($this->em, $bus, new OutboxRepository($this->em));
        self::assertSame(1, $dispatcher->dispatchPending(1));
        self::assertSame(['ready-a'], $seen);
        self::assertSame(0, $dispatcher->dispatchPending(0));
        self::assertSame(0, $dispatcher->dispatchPending(-1));
        self::assertSame(['ready-a'], $seen);
        self::assertSame(1, $dispatcher->dispatchPending(1));
        self::assertSame(['ready-a', 'ready-b'], $seen);
        self::assertSame(0, $dispatcher->dispatchPending(1));
        $this->em->clear();
        $deferred = $this->em->find(OrderOutboxMessageEntity::class, $ids['deferred']);
        self::assertFalse($deferred->isDispatched());
        self::assertSame(1, $deferred->attempts());
        self::assertFalse($deferred->isPending());
        self::assertTrue($this->em->find(OrderOutboxMessageEntity::class, $ids['sent'])->isDispatched());
        self::assertTrue($this->em->find(OrderOutboxMessageEntity::class, $ids['ready-a'])->isDispatched());
        self::assertTrue($this->em->find(OrderOutboxMessageEntity::class, $ids['ready-b'])->isDispatched());
    }

    private function seed(): array
    {
        $messages = [];
        foreach (['sent', 'deferred', 'ready-a', 'ready-b'] as $id) {
            $message = new OrderOutboxMessageEntity($id, 'fixture.order', ['orderId' => $id]);
            if ('sent' === $id) {
                $message->markSent();
            } elseif ('deferred' === $id) {
                $message->markFailed(3600);
            }
            $this->em->persist($message);
            $messages[$id] = $message;
        }
        $this->em->flush();
        $ids = array_map(static fn (OrderOutboxMessageEntity $message): int => $message->getId(), $messages);
        $this->em->clear();

        return $ids;
    }
}
