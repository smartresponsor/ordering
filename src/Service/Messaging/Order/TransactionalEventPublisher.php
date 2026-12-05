<?php

declare(strict_types=1);
/**
 * Copyright (c) 2025 Oleksandr Tishchenko / Marketing America Corp
 * Author: Oleksandr Tishchenko <dev@smartresponsor.com>
 * Owner: Marketing America Corp.
 */

namespace App\Ordering\Service\Messaging\Order;

use App\Ordering\Entity\Order\OrderOutboxMessageEntity;
use App\Ordering\Message\Domain\Order\OrderDomainMessage;
use App\Ordering\RepositoryInterface\Order\OutboxRepositoryInterface;
use App\Ordering\ServiceInterface\Messaging\Order\TransactionalEventPublisherInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class TransactionalEventPublisher implements TransactionalEventPublisherInterface
{
    public function __construct(
        private OutboxRepositoryInterface $outbox,
        private MessageBusInterface $bus,
    ) {
    }

    public function publish(string $topic, array $payload): string
    {
        $aggregateId = $payload['orderId'] ?? $payload['aggregateId'] ?? $payload['id'] ?? null;
        $message = (is_string($aggregateId) && '' !== trim($aggregateId)) || is_int($aggregateId)
            ? new OrderOutboxMessageEntity($aggregateId, $topic, $payload)
            : new OrderOutboxMessageEntity($topic, $payload);

        $this->outbox->add($message);

        return $message->messageId();
    }

    public function relay(OrderOutboxMessageEntity $m): void
    {
        $this->bus->dispatch(new OrderDomainMessage($m->messageId(), $m->topic(), $m->payload()));
    }
}
