<?php

declare(strict_types=1);

namespace App\Ordering\Tests\Integration;

use App\Ordering\Entity\Order\OrderEntity;
use App\Ordering\Entity\Order\OrderItemEntity;
use App\Ordering\Entity\Order\OrderOutboxMessageEntity;
use App\Ordering\Entity\Order\OrderPaymentAllocationEntity;
use App\Ordering\Entity\Order\OrderPaymentEntity;
use App\Ordering\Entity\Order\OrderRefundEntity;
use App\Ordering\Entity\Order\OrderShipmentEntity;
use App\Ordering\Entity\Order\OrderShipmentItemEntity;
use App\Ordering\Entity\Order\OrderStatusEntity;
use App\Ordering\Entity\Order\OrderStatusHistoryEntity;
use App\Ordering\Entity\Order\OrderStorageEntity;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;

final class OrderTerminalStatePersistenceTest extends TestCase
{
    private EntityManager $em;

    protected function setUp(): void
    {
        $config = ORMSetup::createAttributeMetadataConfiguration(
            [dirname((new \ReflectionClass(OrderEntity::class))->getFileName())],
            true,
        );
        $config->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        self::assertTrue($connection->getParams()['memory']);
        $this->em = new EntityManager($connection, $config);
        $classes = [
            OrderEntity::class,
            OrderItemEntity::class,
            OrderPaymentEntity::class,
            OrderPaymentAllocationEntity::class,
            OrderRefundEntity::class,
            OrderShipmentEntity::class,
            OrderShipmentItemEntity::class,
            OrderStatusHistoryEntity::class,
            OrderStorageEntity::class,
            OrderStatusEntity::class,
            OrderOutboxMessageEntity::class,
        ];
        (new SchemaTool($this->em))->createSchema(array_map($this->em->getClassMetadata(...), $classes));
    }

    protected function tearDown(): void
    {
        $this->em->close();
        $this->em->getConnection()->close();
    }

    public function testCancelledAndRefundedOrdersRejectMarkingWrites(): void
    {
        $cancelled = OrderEntity::create('USD', '10.00');
        $cancelled->cancel();
        $this->em->persist($cancelled);
        $this->em->flush();
        $cancelledId = $cancelled->getId();
        $this->em->clear();

        $reloaded = $this->em->find(OrderEntity::class, $cancelledId);
        self::assertInstanceOf(OrderEntity::class, $reloaded);
        self::assertSame('cancelled', $reloaded->getStatus());
        $historyAfterCancel = $this->historyCount();

        try {
            $reloaded->setStatus('paid');
            self::fail('setStatus must reject a transition out of cancelled');
        } catch (\DomainException $exception) {
            self::assertSame('Invalid lifecycle transition from "cancelled" to "paid".', $exception->getMessage());
        }
        self::assertSame('cancelled', $reloaded->getStatus());

        try {
            $reloaded->setMarking('paid');
            self::fail('setMarking must reject a transition out of cancelled');
        } catch (\DomainException $exception) {
            self::assertSame('Invalid lifecycle transition from "cancelled" to "paid".', $exception->getMessage());
        }

        $reloaded->setMarking('cancelled');
        $this->em->flush();
        $this->em->clear();

        $stillCancelled = $this->em->find(OrderEntity::class, $cancelledId);
        self::assertInstanceOf(OrderEntity::class, $stillCancelled);
        self::assertSame('cancelled', $stillCancelled->getStatus());
        self::assertSame($historyAfterCancel, $this->historyCount());

        $refunded = OrderEntity::create('USD', '12.00');
        foreach (['placed', 'paid', 'shipped', 'returned', 'refunded'] as $status) {
            $refunded->setStatus($status);
        }
        $this->em->persist($refunded);
        $this->em->flush();
        $refundedId = $refunded->getId();
        $historyAfterRefund = $this->historyCount();
        $this->em->clear();

        $loadedRefund = $this->em->find(OrderEntity::class, $refundedId);
        self::assertInstanceOf(OrderEntity::class, $loadedRefund);
        self::assertSame('refunded', $loadedRefund->getStatus());

        try {
            $loadedRefund->setMarking('completed');
            self::fail('setMarking must reject a transition out of refunded');
        } catch (\DomainException $exception) {
            self::assertSame('Invalid lifecycle transition from "refunded" to "completed".', $exception->getMessage());
        }

        $this->em->flush();
        $this->em->clear();
        $stillRefunded = $this->em->find(OrderEntity::class, $refundedId);
        self::assertInstanceOf(OrderEntity::class, $stillRefunded);
        self::assertSame('refunded', $stillRefunded->getStatus());
        self::assertSame($historyAfterRefund, $this->historyCount());
        self::assertSame('cancelled', $this->em->find(OrderEntity::class, $cancelledId)?->getStatus());
    }

    public function testPaddedTerminalAliasesStayCanonicalAndClosed(): void
    {
        $cancelled = OrderEntity::create('USD', '10.00');
        $cancelled->cancel();
        $this->em->persist($cancelled);
        $this->em->flush();
        $cancelledId = $cancelled->getId();
        $this->em->clear();

        $reloaded = $this->em->find(OrderEntity::class, $cancelledId);
        self::assertInstanceOf(OrderEntity::class, $reloaded);
        $historyAfterCancel = $this->historyCount();

        $reloaded->setMarking(' CANCELLED ');
        self::assertSame('cancelled', $reloaded->getStatus());
        try {
            $reloaded->setMarking('paid');
            self::fail('a padded cancelled alias must not reopen through setMarking');
        } catch (\DomainException $exception) {
            self::assertSame('Invalid lifecycle transition from "cancelled" to "paid".', $exception->getMessage());
        }
        self::assertSame('cancelled', $reloaded->getStatus());

        $reloaded->setStatus(' CANCELLED ');
        $reloaded->setMarking('cancelled');
        self::assertSame('cancelled', $reloaded->getStatus());
        self::assertSame($historyAfterCancel, $this->historyCount());
        try {
            $reloaded->setStatus(' PAID ');
            self::fail('a padded paid alias must not reopen a cancelled order');
        } catch (\DomainException $exception) {
            self::assertSame('Invalid lifecycle transition from "cancelled" to "paid".', $exception->getMessage());
        }

        $this->em->flush();
        $this->em->clear();
        $closed = $this->em->find(OrderEntity::class, $cancelledId);
        self::assertInstanceOf(OrderEntity::class, $closed);
        self::assertSame('cancelled', $closed->getStatus());
        self::assertSame($historyAfterCancel, $this->historyCount());

        $entered = OrderEntity::create('USD', '11.00');
        $entered->setStatus(' CANCELLED ');
        $entered->setMarking(' CANCELLED ');
        $this->em->persist($entered);
        $this->em->flush();
        $enteredId = $entered->getId();
        $this->em->clear();
        $loadedEntered = $this->em->find(OrderEntity::class, $enteredId);
        self::assertInstanceOf(OrderEntity::class, $loadedEntered);
        self::assertSame('cancelled', $loadedEntered->getStatus());
        try {
            $loadedEntered->setMarking('paid');
            self::fail('a noncanonical terminal write must not reopen');
        } catch (\DomainException $exception) {
            self::assertSame('Invalid lifecycle transition from "cancelled" to "paid".', $exception->getMessage());
        }

        $refunded = OrderEntity::create('USD', '12.00');
        foreach (['placed', 'paid', 'shipped', 'returned', 'refunded'] as $status) {
            $refunded->setStatus($status);
        }
        $this->em->persist($refunded);
        $this->em->flush();
        $refundedId = $refunded->getId();
        $historyAfterRefund = $this->historyCount();
        $this->em->clear();

        $loadedRefund = $this->em->find(OrderEntity::class, $refundedId);
        self::assertInstanceOf(OrderEntity::class, $loadedRefund);
        $loadedRefund->setMarking(' REFUNDED ');
        self::assertSame('refunded', $loadedRefund->getStatus());
        try {
            $loadedRefund->setMarking('completed');
            self::fail('a padded refunded alias must not reopen through setMarking');
        } catch (\DomainException $exception) {
            self::assertSame('Invalid lifecycle transition from "refunded" to "completed".', $exception->getMessage());
        }
        self::assertSame('refunded', $loadedRefund->getStatus());

        $loadedRefund->setStatus("\tRefunded\n");
        $loadedRefund->setMarking('refunded');
        self::assertSame('refunded', $loadedRefund->getStatus());
        self::assertSame($historyAfterRefund, $this->historyCount());
        try {
            $loadedRefund->setStatus(' COMPLETED ');
            self::fail('a padded completed alias must not reopen a refunded order');
        } catch (\DomainException $exception) {
            self::assertSame('Invalid lifecycle transition from "refunded" to "completed".', $exception->getMessage());
        }

        $this->em->flush();
        $this->em->clear();
        $closedRefund = $this->em->find(OrderEntity::class, $refundedId);
        self::assertInstanceOf(OrderEntity::class, $closedRefund);
        self::assertSame('refunded', $closedRefund->getStatus());
        self::assertSame($historyAfterRefund, $this->historyCount());
    }

    private function historyCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM order_status_history');
    }
}
