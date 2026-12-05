<?php

declare(strict_types=1);

namespace App\Ordering\Tests\Integration;

use App\Ordering\Entity\Order\{OrderEntity,OrderItemEntity,OrderPaymentEntity,OrderPaymentAllocationEntity,OrderRefundEntity,OrderShipmentEntity,OrderShipmentItemEntity,OrderStatusHistoryEntity,OrderStorageEntity,OrderStatusEntity,OrderOutboxMessageEntity};
use App\Ordering\Service\Order\OrderCreationService;
use App\Ordering\Service\Outbox\OutboxWriter;
use App\Ordering\Service\Tx\TransactionMiddleware;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\{EntityManager,ORMSetup};
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
final class OrderTransactionPersistenceRegressionTest extends TestCase {
 private EntityManager $em;
 protected function setUp():void {
  $cfg=ORMSetup::createAttributeMetadataConfiguration([dirname((new \ReflectionClass(OrderEntity::class))->getFileName())],true);
  $cfg->enableNativeLazyObjects(true);
  $conn=DriverManager::getConnection(['driver'=>'pdo_sqlite','memory'=>true]);
  self::assertTrue($conn->getParams()['memory']);
  $this->em=new EntityManager($conn,$cfg);
  $classes=[OrderEntity::class,OrderItemEntity::class,OrderPaymentEntity::class,OrderPaymentAllocationEntity::class,OrderRefundEntity::class,OrderShipmentEntity::class,OrderShipmentItemEntity::class,OrderStatusHistoryEntity::class,OrderStorageEntity::class,OrderStatusEntity::class,OrderOutboxMessageEntity::class];
  (new SchemaTool($this->em))->createSchema(array_map($this->em->getClassMetadata(...),$classes));
 }
 protected function tearDown():void {$this->em->close();$this->em->getConnection()->close();}
 private function countOrders():int{return (int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM "order"');}
 private function countOutbox():int{return (int)$this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM outbox_messages');}
 public function testPersistReloadAndOutbox():void {
  $em=$this->em;$tx=new TransactionMiddleware($em);
  $o=$tx->run(function($em){
   $o=(new OrderCreationService($em))->create('fixture-customer','fixture-vendor','USD','25.50');
   $o->addItem(new OrderItemEntity('FIXTURE',1,'25.50','USD'));
   (new OutboxWriter($em))->store('fixture.order.placed',['orderId'=>$o->slug()]);
   return $o;
  });
  $id=$o->getId();$slug=$o->slug();$em->clear();
  $loaded=$em->find(OrderEntity::class,$id);
  self::assertSame($slug,$loaded->slug());
  self::assertSame('fixture-customer',$loaded->getCustomerId());
  self::assertSame('fixture-vendor',$loaded->getVendorId());
  self::assertSame('placed',$loaded->getStatus());
  self::assertSame(0,bccomp('25.50',$loaded->getGrandTotal(),2));
  self::assertCount(1,$loaded->getItems());
  self::assertSame('FIXTURE',$loaded->getItems()->first()->getSku());
  self::assertSame(1,$this->countOrders());
  self::assertSame(1,$this->countOutbox());
  self::assertFalse($em->getConnection()->isTransactionActive());
 }
 public function testRollbackDoesNotLeakPendingUnitOfWork():void {
  $em=$this->em;
  try {
   (new TransactionMiddleware($em))->run(function($em){
    $o=OrderEntity::create('USD','10.00');$o->place();$em->persist($o);
    (new OutboxWriter($em))->store('fixture.rollback',['orderId'=>$o->slug()]);
    throw new \RuntimeException('synthetic rollback');
   });
   self::fail('Expected exception');
  } catch(\RuntimeException $e){self::assertSame('synthetic rollback',$e->getMessage());}
  self::assertSame(0,$this->countOrders());
  self::assertSame(0,$this->countOutbox());
  self::assertFalse($em->getConnection()->isTransactionActive());
  // A later unrelated flush must not commit the failed transaction's pending objects.
  self::assertFalse($em->isOpen(),'Failed unit of work must be closed');
  self::assertSame([0,0],[$this->countOrders(),$this->countOutbox()],'Failed transaction objects must not survive in the unit of work');
 }
}
