<?php

declare(strict_types=1);

namespace App\Ordering\Repository\Outbox;

use App\Ordering\Entity\Order\OrderOutboxMessageEntity;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<OrderOutboxMessageEntity>
 */
final class OutboxMessageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, OrderOutboxMessageEntity::class);
    }

    /** @return iterable<OrderOutboxMessageEntity> */
    public function findUnpublishedBatch(int $limit = 100): iterable
    {
        if ($limit <= 0) {
            return [];
        }

        return $this->createQueryBuilder('o')
            ->andWhere('o.dispatched = false')
            ->andWhere('o.availableAt IS NULL OR o.availableAt <= :now')
            ->setParameter('now', new \DateTimeImmutable())
            ->orderBy('o.occurredAt', 'ASC')
            ->addOrderBy('o.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->toIterable();
    }
}
