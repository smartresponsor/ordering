<?php

declare(strict_types=1);

namespace App\Ordering\Tests\Integration;

use App\Ordering\Entity\Order\OrderOutboxMessageEntity;
use App\Ordering\Repository\Outbox\OutboxMessageRepository;
use App\Ordering\Service\Outbox\OutboxPublisher;
use App\Ordering\Service\Security\Order\OutboxPublisher as SecurityOutboxPublisher;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class OrderOutboxReplayEligibilityTest extends TestCase
{
    private EntityManager $em;
    private OutboxMessageRepository $repository;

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
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagerForClass')->with(OrderOutboxMessageEntity::class)->willReturn($this->em);
        $this->repository = new OutboxMessageRepository($registry);
    }

    protected function tearDown(): void
    {
        $this->em->close();
        $this->em->getConnection()->close();
    }

    public function testRepositorySelectsEligibleRowsBeforeLimit(): void
    {
        $this->seed();
        self::assertSame([], iterator_to_array((function (): iterable {
            yield from $this->repository->findUnpublishedBatch(0);
        })()));
        self::assertSame([], iterator_to_array((function (): iterable {
            yield from $this->repository->findUnpublishedBatch(-1);
        })()));
        $rows = iterator_to_array($this->repository->findUnpublishedBatch(1));
        self::assertCount(1, $rows);
        self::assertSame('ready-a', $rows[0]->payload()['orderId']);
    }

    public function testBothReplayPublishersHonorDeferredMessages(): void
    {
        $ids = $this->seed();
        $seen = [];
        $bus = $this->createMock(MessageBusInterface::class);
        $bus->method('dispatch')->willReturnCallback(static function (object $message, array $stamps = []) use (&$seen): Envelope {
            $seen[] = $message->payload['orderId'];
            return new Envelope($message);
        });
        $publisher = new OutboxPublisher($this->repository, $this->em, $bus);
        $compatibility = new SecurityOutboxPublisher($this->repository, $this->em, $bus);
        self::assertSame(1, $publisher->replay(1));
        self::assertSame(['ready-a'], $seen);
        self::assertSame(1, $compatibility->replay(1));
        self::assertSame(['ready-a', 'ready-b'], $seen);
        self::assertSame(0, $publisher->replay(1));
        self::assertSame(0, $compatibility->replay(0));
        $this->em->clear();
        $deferred = $this->em->find(OrderOutboxMessageEntity::class, $ids['deferred']);
        self::assertFalse($deferred->isDispatched());
        self::assertSame(1, $deferred->attempts());
        self::assertFalse($deferred->isPending());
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
