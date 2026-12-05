<?php

declare(strict_types=1);

namespace App\Ordering\Tests\Integration;

use App\Ordering\Entity\Order\OrderOutboxMessageEntity;
use App\Ordering\Event\Domain\Order\OrderPlacedEvent;
use App\Ordering\Message\Domain\Order\OrderDomainMessage;
use App\Ordering\Repository\Order\OutboxRepository;
use App\Ordering\Service\Messaging\Order\TransactionalEventPublisher;
use App\Ordering\Service\Outbox\Order\OutboxRelay;
use App\Ordering\Service\Outbox\OutboxProcessor;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final class OrderOutboxDeliveryRegressionTest extends TestCase
{
    private EntityManager $em;
    private OutboxRepository $repo;

    protected function setUp(): void
    {
        $cfg = ORMSetup::createAttributeMetadataConfiguration([dirname((new \ReflectionClass(OrderOutboxMessageEntity::class))->getFileName())], true);
        $cfg->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver'=>'pdo_sqlite','memory'=>true]);
        self::assertTrue($connection->getParams()['memory']);
        $this->em = new EntityManager($connection, $cfg);
        (new SchemaTool($this->em))->createSchema([$this->em->getClassMetadata(OrderOutboxMessageEntity::class)]);
        $this->repo = new OutboxRepository($this->em);
    }

    protected function tearDown(): void
    {
        $this->em->close();
        $this->em->getConnection()->close();
    }

    public function testEligibleBatchIsSelectedBeforeLimit(): void
    {
        $messages = [];
        foreach (['sent','deferred','ready-a','ready-b'] as $id) {
            $message = new OrderOutboxMessageEntity($id, OrderPlacedEvent::class, ['orderId'=>$id]);
            if ($id === 'sent') {
                $message->markSent();
            } elseif ($id === 'deferred') {
                $message->markFailed(3600);
            }
            $this->repo->add($message);
            $messages[$id] = $message;
        }
        $this->em->flush();
        $this->em->clear();
        $seen = [];
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(static function(object $event, ?string $name = null) use (&$seen): object {
            $seen[] = $event->orderId;
            return $event;
        });
        $processor = new OutboxProcessor($this->em, $dispatcher, $this->repo);
        self::assertSame(1, $processor->process(1), 'Eligible pending message must not be starved by older rows');
        self::assertSame(['ready-a'], $seen);
        self::assertSame(1, $processor->process(1));
        self::assertSame(['ready-a','ready-b'], $seen);
        self::assertSame(0, $processor->process(1));
        self::assertSame(0, $processor->process(0));
        self::assertSame([], $this->repo->pullPending(0));
        $this->em->clear();
        foreach ($messages as $key=>$message) {
            $row=$this->em->find(OrderOutboxMessageEntity::class,$message->getId());
            self::assertSame($key !== 'deferred',$row->isDispatched());
        }
        self::assertFalse($this->em->find(OrderOutboxMessageEntity::class,$messages['deferred']->getId())->isPending());
    }

    public function testPublisherAndRelayUsePersistedMessageIdentity(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $seen = [];
        $bus->method('dispatch')->willReturnCallback(static function(object $message, array $stamps = []) use (&$seen): Envelope {
            $seen[] = $message;
            return new Envelope($message);
        });
        $publisher = new TransactionalEventPublisher($this->repo,$bus);
        $id = $publisher->publish('fixture.order.placed',['orderId'=>'fixture-order']);
        self::assertSame([], $seen);
        $this->em->flush();
        $this->em->clear();
        $row=$this->em->getRepository(OrderOutboxMessageEntity::class)->findOneBy(['slug'=>$id]);
        self::assertInstanceOf(OrderOutboxMessageEntity::class,$row,'Returned identity must identify the persisted message');
        self::assertSame('fixture-order',$row->toArray()['aggregateId']);
        self::assertSame(1,(new OutboxRelay($this->em,$this->repo,$publisher,new NullLogger()))->runOnce(1));
        self::assertCount(1,$seen);
        self::assertInstanceOf(OrderDomainMessage::class,$seen[0]);
        self::assertSame($id,$seen[0]->messageId);
        self::assertSame('fixture.order.placed',$seen[0]->topic);
        self::assertSame(['orderId'=>'fixture-order'],$seen[0]->payload);
        $this->em->clear();
        self::assertTrue($this->em->getRepository(OrderOutboxMessageEntity::class)->findOneBy(['slug'=>$id])->isDispatched());
    }

    public function testFailedRelayDefersAndRetainsIdentity(): void
    {
        $bus = $this->createMock(MessageBusInterface::class);
        $seen=[];
        $bus->method('dispatch')->willReturnCallback(static function(object $message, array $stamps = []) use (&$seen): Envelope {
            $seen[]=$message;
            if (count($seen)===1) {
                throw new \RuntimeException('Synthetic transport failure');
            }
            return new Envelope($message);
        });
        $publisher=new TransactionalEventPublisher($this->repo,$bus);
        $message=new OrderOutboxMessageEntity('fixture-retry','fixture.order.placed',['orderId'=>'fixture-retry']);
        $this->repo->add($message);
        $this->em->flush();
        $id=$message->getId();
        $slug=$message->messageId();
        $relay=new OutboxRelay($this->em,$this->repo,$publisher,new NullLogger());
        self::assertSame(0,$relay->runOnce(1));
        $this->em->clear();
        $failed=$this->em->find(OrderOutboxMessageEntity::class,$id);
        self::assertSame(1,$failed->attempts());
        self::assertFalse($failed->isDispatched());
        self::assertFalse($failed->isPending());
        self::assertSame(0,$relay->runOnce(1));
        self::assertCount(1,$seen);
        // Simulate elapsed retry time in this synthetic fixture only.
        $this->em->createQuery('UPDATE '.OrderOutboxMessageEntity::class.' m SET m.availableAt = :past WHERE m.id = :id')
            ->setParameter('past',new \DateTimeImmutable('-1 hour'))->setParameter('id',$id)->execute();
        $this->em->clear();
        self::assertSame(1,$relay->runOnce(1));
        self::assertCount(2,$seen);
        self::assertSame($slug,$seen[0]->messageId);
        self::assertSame($slug,$seen[1]->messageId);
        $this->em->clear();
        $sent=$this->em->find(OrderOutboxMessageEntity::class,$id);
        self::assertTrue($sent->isDispatched());
        self::assertSame(1,$sent->attempts());
        self::assertSame(0,$relay->runOnce(1));
    }

    public function testCompatibilityPublisherWithoutAggregateIdUsesStableSlug(): void
    {
        $bus=$this->createMock(MessageBusInterface::class);
        $bus->expects(self::never())->method('dispatch');
        $publisher=new \App\Ordering\Service\Security\Order\TransactionalEventPublisher($this->repo,$bus);
        $id=$publisher->publish('fixture.no.aggregate',[]);
        $this->em->flush();
        $this->em->clear();
        $row=$this->em->getRepository(OrderOutboxMessageEntity::class)->findOneBy(['slug'=>$id]);
        self::assertInstanceOf(OrderOutboxMessageEntity::class,$row);
        self::assertSame($id,$row->toArray()['aggregateId']);
        self::assertSame($id,$row->messageId());
        self::assertSame('fixture.no.aggregate',$row->topic());
    }
}
