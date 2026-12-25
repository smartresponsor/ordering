<?php

declare(strict_types=1);

namespace App\Ordering\Tests\Integration;

use App\Ordering\Message\OrderEventMessage;
use App\Ordering\MessageHandler\OrderEventMessageHandler;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Messenger\EventListener\SendFailedMessageToFailureTransportListener;
use Symfony\Component\Messenger\EventListener\StopWorkerOnMessageLimitListener;
use Symfony\Component\Messenger\Handler\HandlerDescriptor;
use Symfony\Component\Messenger\Handler\HandlersLocator;
use Symfony\Component\Messenger\MessageBus;
use Symfony\Component\Messenger\Middleware\HandleMessageMiddleware;
use Symfony\Component\Messenger\Middleware\SendMessageMiddleware;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Messenger\Transport\Sender\SendersLocator;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;
use Symfony\Component\Messenger\Worker;
use Symfony\Component\Yaml\Yaml;

/**
 * The routed outbox handler always throws and is already covered with zero acknowledgements.
 * This handler returns after dispatching a real event, so the worker can acknowledge it.
 */
final class OrderEventMessageWorkerAcknowledgementTest extends TestCase
{
    public function testActualWorkerAcknowledgesCompletedEventHandler(): void
    {
        $parsed = Yaml::parseFile(dirname(__DIR__, 2).'/config/packages/test/messenger.yaml');
        self::assertIsArray($parsed);
        $framework = $parsed['framework'] ?? null;
        self::assertIsArray($framework);
        $messenger = $framework['messenger'] ?? null;
        self::assertIsArray($messenger);
        $transports = $messenger['transports'] ?? null;
        self::assertIsArray($transports);
        $asyncTransport = $transports['async'] ?? null;
        $failedTransport = $transports['failed'] ?? null;
        self::assertIsArray($asyncTransport);
        self::assertIsArray($failedTransport);
        self::assertSame('in-memory://', $asyncTransport['dsn'] ?? null);
        self::assertSame('in-memory://', $failedTransport['dsn'] ?? null);
        self::assertSame('failed', $messenger['failure_transport'] ?? null);
        $routing = $messenger['routing'] ?? null;
        self::assertIsArray($routing);
        self::assertSame('async', $routing[OrderEventMessage::class] ?? null);

        $seen = [];
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(OrderEventMessageWorkerProbeEvent::class, static function (OrderEventMessageWorkerProbeEvent $event) use (&$seen): void {
            $seen[] = $event->orderId;
        });
        $handler = new OrderEventMessageHandler($dispatcher);

        $clock = new MockClock('2026-01-01T00:00:00+00:00');
        $async = new InMemoryTransport(new PhpSerializer(), $clock);
        $failed = new InMemoryTransport(new PhpSerializer(), $clock);
        $events = new EventDispatcher();
        $logger = new NullLogger();
        $senders = new ServiceLocator(['async' => static fn () => $async]);
        $failureSenders = new ServiceLocator(['async' => static fn () => $failed]);
        $events->addSubscriber(new SendFailedMessageToFailureTransportListener($failureSenders, $logger, ['async' => 'failed']));
        $events->addSubscriber(new StopWorkerOnMessageLimitListener(1));

        $bus = new MessageBus([
            new SendMessageMiddleware(new SendersLocator([
                OrderEventMessage::class => ['async'],
            ], $senders), $events),
            new HandleMessageMiddleware(new HandlersLocator([
                OrderEventMessage::class => [new HandlerDescriptor($handler(...))],
            ])),
        ]);

        $bus->dispatch(new OrderEventMessage(OrderEventMessageWorkerProbeEvent::class, 'order-ack-1'));
        self::assertSame([], $seen);
        self::assertCount(1, $async->getSent());
        self::assertCount(0, $async->getAcknowledged());
        self::assertCount(0, $failed->getSent());

        (new Worker(['async' => $async], $bus, $events, $logger, clock: $clock))->run(['sleep' => 10000, 'time_limit' => 3]);

        self::assertSame(['order-ack-1'], $seen);
        self::assertCount(1, $async->getAcknowledged());
        self::assertCount(0, $async->getRejected());
        self::assertCount(0, $async->get());
        self::assertCount(0, $failed->getSent());
        self::assertCount(1, $async->getSent());
    }
}

final class OrderEventMessageWorkerProbeEvent
{
    public function __construct(public string $orderId)
    {
    }
}
