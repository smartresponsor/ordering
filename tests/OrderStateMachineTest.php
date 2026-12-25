<?php

declare(strict_types=1);

namespace Tests;

use App\Ordering\Entity\Order\OrderEntity;
use App\Ordering\Event\Domain\Order\OrderStatusChanged;
use App\Ordering\Service\State\Order\OrderStateMachine;
use App\Ordering\ServiceInterface\Webhook\Order\WebhookDispatcherInterface;
use App\Ordering\Webhook\NoopWebhookDispatcher;
use PHPUnit\Framework\TestCase;

final class RecordingWebhookDispatcher implements WebhookDispatcherInterface
{
    /** @var list<object> */
    public array $events = [];

    public function dispatch(object $event): void
    {
        $this->events[] = $event;
    }
}

final class OrderStateMachineTest extends TestCase
{
    public function testHappyFlow(): void
    {
        $dispatcher = new RecordingWebhookDispatcher();
        $stateMachine = new OrderStateMachine($dispatcher);
        $order = OrderEntity::create('USD', '10.00');

        $stateMachine->place($order);
        $stateMachine->confirm($order);
        $stateMachine->fulfill($order);
        $stateMachine->close($order);

        self::assertSame('completed', $order->status());
        self::assertNull($order->id());
        self::assertCount(4, $dispatcher->events);
        $transitions = [];
        foreach ($dispatcher->events as $event) {
            self::assertInstanceOf(OrderStatusChanged::class, $event);
            self::assertNull($event->orderId);
            $transitions[] = [$event->fromStatus, $event->toStatus];
        }
        self::assertSame([
            ['draft', 'placed'],
            ['placed', 'paid'],
            ['paid', 'shipped'],
            ['shipped', 'completed'],
        ], $transitions);
        self::assertSame(7, (new OrderStatusChanged(7, 'placed', 'paid'))->orderId);
    }

    public function testInvalidTransitionThrows(): void
    {
        $stateMachine = new OrderStateMachine(new NoopWebhookDispatcher());
        $order = OrderEntity::create('USD', '10.00');

        $this->expectException(\InvalidArgumentException::class);
        $stateMachine->confirm($order);
    }
}
