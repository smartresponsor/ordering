<?php

declare(strict_types=1);

namespace App\Ordering\Service\Outbox;

use App\Ordering\RepositoryInterface\Order\OutboxRepositoryInterface;
use App\Ordering\Message\Outbox\OrderOutboxDispatchedMessage;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Exception\ExceptionInterface;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class OutboxMessengerDispatcher
{
    public function __construct(
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private OutboxRepositoryInterface $outbox,
    ) {
    }

    /**
     * @throws ExceptionInterface
     * @throws \JsonException
     */
    public function dispatchPending(int $limit = 100): int
    {
        if ($limit <= 0) {
            return 0;
        }

        $messages = $this->outbox->pullPending($limit);
        $count = 0;

        foreach ($messages as $message) {
            $payload = $message->payload();
            $this->bus->dispatch(new OrderOutboxDispatchedMessage($message->getEventType(), $payload));
            $message->markDispatched();
            ++$count;
        }

        $this->em->flush();

        return $count;
    }
}
