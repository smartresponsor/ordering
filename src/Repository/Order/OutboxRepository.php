<?php

declare(strict_types=1);

namespace App\Ordering\Repository\Order;

use App\Ordering\Entity\Order\OrderOutboxMessageEntity;
use App\Ordering\RepositoryInterface\Order\OutboxRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;

final class OutboxRepository implements OutboxRepositoryInterface
{
    public function __construct(private readonly EntityManagerInterface $em)
    {
    }

    public function add(OrderOutboxMessageEntity $message): void
    {
        $this->em->persist($message);
    }

    public function pullPending(int $limit): iterable
    {
        if ($limit <= 0) {
            return [];
        }

        return $this->em->getRepository(OrderOutboxMessageEntity::class)
            ->createQueryBuilder('m')
            ->andWhere('m.dispatched = false')
            ->andWhere('m.availableAt IS NULL OR m.availableAt <= :now')
            ->setParameter('now', new \DateTimeImmutable())
            ->orderBy('m.occurredAt', 'ASC')
            ->addOrderBy('m.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->toIterable();
    }

    public function markSent(OrderOutboxMessageEntity $message): void
    {
        $message->markSent();
    }

    public function markFailed(OrderOutboxMessageEntity $message, int $delaySeconds = 0): void
    {
        $message->markFailed($delaySeconds);
    }
}
