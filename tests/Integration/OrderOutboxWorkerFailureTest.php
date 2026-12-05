<?php

declare(strict_types=1);

namespace App\Ordering\Tests\Integration;

use App\Ordering\Entity\Order\OrderOutboxMessageEntity;
use App\Ordering\Message\Outbox\OrderOutboxDispatchedMessage;
use App\Ordering\MessageHandler\Outbox\OrderOutboxDispatchedMessageHandler;
use App\Ordering\Repository\Order\OutboxRepository;
use App\Ordering\Service\Outbox\OutboxMessengerDispatcher;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageRetriedEvent;
use Symfony\Component\Messenger\EventListener\SendFailedMessageForRetryListener;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Retry\MultiplierRetryStrategy;
use Symfony\Component\Messenger\Stamp\DelayStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\SentToFailureTransportStamp;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Yaml\Yaml;

final class OrderOutboxWorkerFailureTest extends TestCase
{
    public static function retryBudgets(): iterable
    {
        yield 'immediate failure transport' => [0];
        yield 'two delayed retries then failure transport' => [2];
    }

    #[DataProvider('retryBudgets')]
    public function testActualWorkerRejectsAndPreservesFailedEnvelope(int $maxRetries): void
    {
        $config = Yaml::parseFile(dirname(__DIR__, 2).'/config/packages/messenger.yaml')['framework']['messenger'];
        self::assertSame('in-memory://', $config['transports']['async']);
        self::assertSame('in-memory://', $config['transports']['failed']);
        self::assertSame('failed', $config['failure_transport']);
        self::assertSame('async', $config['routing'][OrderOutboxDispatchedMessage::class]);

        $handler = new OrderOutboxDispatchedMessageHandler();
        $attribute = (new \ReflectionClass($handler))->getAttributes(AsMessageHandler::class)[0]->newInstance();
        self::assertSame('async', $attribute->fromTransport);

        $clock = new MockClock('2026-01-01T00:00:00+00:00');
        $async = new InMemoryTransport(new PhpSerializer(), $clock);
        $failed = new InMemoryTransport(new PhpSerializer(), $clock);
        $events = new EventDispatcher();
        $logger = new NullLogger();
        $senders = new ServiceLocator(['async' => static fn () => $async]);
        $retry = new ServiceLocator(['async' => static fn () => new MultiplierRetryStrategy($maxRetries, 10, 2, 0, 0)]);
        $failureSenders = new ServiceLocator(['async' => static fn () => $failed]);
        $events->addSubscriber(new SendFailedMessageForRetryListener($senders, $retry, $logger, $events));
        $events->addSubscriber(new SendFailedMessageToFailureTransportListener($failureSenders, $logger, ['async' => 'failed']));
        $events->addSubscriber(new StopWorkerOnMessageLimitListener($maxRetries + 1));

        $failures = [];
        $retries = [];
        $events->addListener(WorkerMessageFailedEvent::class, static function (WorkerMessageFailedEvent $event) use (&$failures): void {
            $failures[] = [$event->getReceiverName(), $event->willRetry(), $event->getThrowable()->getMessage()];
        }, -200);
        $events->addListener(WorkerMessageRetriedEvent::class, static function (WorkerMessageRetriedEvent $event) use (&$retries): void {
            $envelope = $event->getEnvelope();
            $retries[] = [RedeliveryStamp::getRetryCountFromEnvelope($envelope), $envelope->last(DelayStamp::class)->getDelay()];
        });

        $bus = new MessageBus([
            new SendMessageMiddleware(new SendersLocator([OrderOutboxDispatchedMessage::class => [$config['routing'][OrderOutboxDispatchedMessage::class]]], $senders), $events),
            new HandleMessageMiddleware(new HandlersLocator([
                OrderOutboxDispatchedMessage::class => [new HandlerDescriptor($handler(...), ['from_transport' => $attribute->fromTransport])],
            ])),
        ]);

        $orm = ORMSetup::createAttributeMetadataConfiguration([dirname((new \ReflectionClass(OrderOutboxMessageEntity::class))->getFileName())], true);
        $orm->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        self::assertTrue($connection->getParams()['memory']);
        $em = new EntityManager($connection, $orm);
        try {
            (new SchemaTool($em))->createSchema([$em->getClassMetadata(OrderOutboxMessageEntity::class)]);
            $topic = 'fixture.order.worker';
            $payload = ['orderId' => 'fixture-worker', 'nested' => ['sequence' => 1]];
            $row = new OrderOutboxMessageEntity('fixture-worker', $topic, $payload);
            $em->persist($row);
            $em->flush();
            $id = $row->getId();
            $em->clear();

            $dispatcher = new OutboxMessengerDispatcher($em, $bus, new OutboxRepository($em));
            self::assertSame(1, $dispatcher->dispatchPending(1));
            self::assertCount(1, $async->getSent());
            self::assertCount(0, $failed->getSent());
            $em->clear();
            self::assertTrue($em->find(OrderOutboxMessageEntity::class, $id)->isDispatched());

            (new Worker(['async' => $async], $bus, $events, $logger, clock: $clock))->run(['sleep' => 10000, 'time_limit' => 3]);

            self::assertCount($maxRetries + 1, $failures);
            self::assertCount($maxRetries + 1, $async->getSent());
            self::assertCount($maxRetries + 1, $async->getRejected());
            self::assertCount(0, $async->getAcknowledged());
            self::assertCount(0, $async->get());
            self::assertCount(1, $failed->getSent());
            self::assertSame($maxRetries === 2 ? [[1, 10], [2, 20]] : [], $retries);
            foreach ($failures as $index => [$receiver, $willRetry, $error]) {
                self::assertSame('async', $receiver);
                self::assertSame($index < $maxRetries, $willRetry);
                self::assertStringContainsString('Outbox dispatch failed for topic "fixture.order.worker".', $error);
            }
            $dead = $failed->getSent()[0];
            self::assertSame('async', $dead->last(SentToFailureTransportStamp::class)->getOriginalReceiverName());
            self::assertInstanceOf(OrderOutboxDispatchedMessage::class, $dead->getMessage());
            self::assertSame($topic, $dead->getMessage()->topic);
            self::assertSame($payload, $dead->getMessage()->payload);
            self::assertSame(0, $dispatcher->dispatchPending(1));
            self::assertCount(1, $failed->getSent());
        } finally {
            $em->close();
            $connection->close();
        }
    }
}
