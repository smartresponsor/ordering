<?php

declare(strict_types=1);

namespace App\Ordering\Tests\Integration;

use App\Ordering\Entity\Order\OrderAnalyticsRecordEntity;
use App\Ordering\Entity\Order\OrderEntity;
use App\Ordering\Entity\Order\OrderItemEntity;
use App\Ordering\Entity\Order\OrderOutboxMessageEntity;
use App\Ordering\Migrations\Version20260915180000CurrentBaseline;
use App\Ordering\Migrations\Version20261205130000GuardedOrderingTableNames;
use App\Ordering\Repository\Order\OutboxRepository;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once dirname(__DIR__, 2).'/migrations/Version20260915180000CurrentBaseline.php';
require_once __DIR__.'/Version20261205130000GuardedOrderingTableNames.php';

final class GuardedOrderingTableConvergenceTest extends TestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        $name = getenv('ENG28_TEST_DB_NAME');
        $cluster = getenv('ENG28_TEST_DB_CLUSTER');
        if (!is_string($name) || !preg_match('/^cmcp_test_[a-z0-9_]{3,48}$/D', $name) || !is_string($cluster) || !ctype_digit($cluster)) {
            self::markTestSkipped('Explicit private PostgreSQL sandbox identity required.');
        }
        $this->db = DriverManager::getConnection([
            'driver' => 'pdo_pgsql', 'host' => '/var/lib/console-mcp/database-sandboxes/'.$name.'/socket',
            'port' => 55432, 'dbname' => $name, 'user' => 'console-mcp',
        ]);
        self::assertSame($name, $this->db->fetchOne('SELECT current_database()'));
        self::assertSame($cluster, (string) $this->db->fetchOne('SELECT (pg_control_system()).system_identifier'));
        self::assertSame(1, (int) $this->db->fetchOne('SELECT CASE WHEN inet_server_addr() IS NULL THEN 1 ELSE 0 END'));
        self::assertSame('console-mcp', $this->db->fetchOne('SELECT current_user'));
        self::assertSame('public', $this->db->fetchOne('SELECT current_schema()'));
        self::assertSame([], $this->db->createSchemaManager()->listTableNames());
        $this->db->beginTransaction();
        $this->apply(Version20260915180000CurrentBaseline::class);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            if ($this->db->isTransactionActive()) {
                $this->db->rollBack();
            }
            $this->db->close();
        }
    }

    private function apply(string $class = Version20261205130000GuardedOrderingTableNames::class): void
    {
        $migration = new $class($this->db, new NullLogger());
        $migration->up($this->db->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $this->db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    private function oid(string $name): mixed
    {
        return $this->db->fetchOne("SELECT pg_catalog.to_regclass(pg_catalog.format('public.%I',CAST(? AS text)))::oid", [$name]);
    }

    private function objects(string $name): array
    {
        return [
            'table' => $this->oid($name),
            'sequence' => $this->db->fetchOne("SELECT pg_catalog.to_regclass(pg_catalog.pg_get_serial_sequence(pg_catalog.format('public.%I',CAST(? AS text)),'id'))::oid", [$name]),
            'indexes' => $this->db->fetchFirstColumn("SELECT indexrelid FROM pg_catalog.pg_index WHERE indrelid=pg_catalog.to_regclass(pg_catalog.format('public.%I',CAST(? AS text))) ORDER BY indexrelid", [$name]),
            'foreign_keys' => $this->db->fetchFirstColumn("SELECT oid FROM pg_catalog.pg_constraint WHERE confrelid=pg_catalog.to_regclass(pg_catalog.format('public.%I',CAST(? AS text))) AND contype='f' ORDER BY oid", [$name]),
        ];
    }

    private function entityManager(bool $candidate): EntityManager
    {
        $cfg = ORMSetup::createAttributeMetadataConfiguration([dirname((new \ReflectionClass(OrderEntity::class))->getFileName())], true);
        $cfg->enableNativeLazyObjects(true);
        $cfg->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $events = new EventManager();
        if ($candidate) {
            $events->addEventListener([Events::loadClassMetadata], new class {
                public function loadClassMetadata(LoadClassMetadataEventArgs $event): void
                {
                    $m = $event->getClassMetadata();
                    $target = match ($m->name) {
                        OrderEntity::class => 'order_record',
                        OrderOutboxMessageEntity::class => 'order_outbox_message',
                        OrderAnalyticsRecordEntity::class => 'order_analytics_record',
                        default => null,
                    };
                    if ($target !== null) {
                        $m->setPrimaryTable(['name' => $target]);
                        unset($m->table['quoted']);
                    }
                }
            });
        }
        return new EntityManager($this->db, $cfg, $events);
    }

    private function reject(string $message): void
    {
        $this->db->createSavepoint('table_candidate');
        try {
            $this->apply();
            self::fail('Expected guarded table rejection');
        } catch (Exception $e) {
            $this->db->rollbackSavepoint('table_candidate');
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testCanonicalTablesPreserveOrmRowsKeysAndSequences(): void
    {
        $em = $this->entityManager(false);
        $order = OrderEntity::create('USD', '25.50');
        $order->addItem(new OrderItemEntity('FIXTURE', 1, '25.50', 'USD'));
        $message = new OrderOutboxMessageEntity($order->slug(), 'fixture.placed', ['orderId' => $order->slug()]);
        $analytics = new OrderAnalyticsRecordEntity('fixture', $order->slug());
        foreach ([$order, $message, $analytics] as $row) {
            $em->persist($row);
        }
        $em->flush();
        $id = $order->getId();
        $mid = $message->getId();
        $slug = $order->slug();
        $messageId = $message->messageId();
        $em->clear();
        $em->close();
        $pairs = ['order' => 'order_record', 'outbox_messages' => 'order_outbox_message', 'analytics_records' => 'order_analytics_record'];
        $before = [];
        foreach ($pairs as $old => $new) {
            $before[$old] = $this->objects($old);
            self::assertNotNull($before[$old]['table']);
            self::assertNotNull($before[$old]['sequence']);
            self::assertNull($this->oid($new));
        }
        self::assertCount(7, $before['order']['foreign_keys']);
        $this->apply();
        foreach ($pairs as $old => $new) {
            self::assertNull($this->oid($old));
            self::assertSame($before[$old], $this->objects($new));
        }
        $this->apply();
        foreach ($pairs as $old => $new) {
            self::assertSame($before[$old], $this->objects($new));
        }

        $em = $this->entityManager(true);
        self::assertSame('order_record', $em->getClassMetadata(OrderEntity::class)->getTableName());
        self::assertSame('order_outbox_message', $em->getClassMetadata(OrderOutboxMessageEntity::class)->getTableName());
        self::assertSame('order_analytics_record', $em->getClassMetadata(OrderAnalyticsRecordEntity::class)->getTableName());
        $loaded = $em->find(OrderEntity::class, $id);
        self::assertSame($slug, $loaded->slug());
        self::assertSame('25.50', $loaded->getGrandTotal());
        self::assertCount(1, $loaded->getItems());
        self::assertSame('FIXTURE', $loaded->getItems()->first()->getSku());
        $pending = iterator_to_array((new OutboxRepository($em))->pullPending(1));
        self::assertCount(1, $pending);
        self::assertSame($mid, $pending[0]->getId());
        self::assertSame($messageId, $pending[0]->messageId());
        self::assertSame(['orderId' => $slug], $pending[0]->payload());
        self::assertSame($slug, $this->db->fetchOne('SELECT order_id FROM order_analytics_record'));
        $next = OrderEntity::create('USD', '10.00');
        $nextMessage = new OrderOutboxMessageEntity($next->slug(), 'fixture.next', []);
        $nextAnalytics = new OrderAnalyticsRecordEntity('next', $next->slug());
        foreach ([$next, $nextMessage, $nextAnalytics] as $row) {
            $em->persist($row);
        }
        $em->flush();
        self::assertGreaterThan($id, $next->getId());
        self::assertGreaterThan($mid, $nextMessage->getId());
        self::assertSame(2, (int) $this->db->fetchOne('SELECT count(*) FROM order_analytics_record'));
        self::assertSame(2, (int) $this->db->fetchOne('SELECT max(id) FROM order_analytics_record'));
        $em->close();
    }

    public function testLegacyOrdersAndMixedCanonicalAliasesConverge(): void
    {
        $this->db->executeStatement('ALTER TABLE public."order" RENAME TO orders');
        $this->db->executeStatement('ALTER TABLE public.analytics_records RENAME TO order_analytics_record');
        $before = $this->objects('orders');
        $this->apply();
        self::assertNull($this->oid('orders'));
        self::assertSame($before, $this->objects('order_record'));
        self::assertNotNull($this->oid('order_outbox_message'));
        self::assertNotNull($this->oid('order_analytics_record'));
    }

    public function testDualOrderAliasIsRejected(): void
    {
        $before = $this->objects('order');
        $this->db->executeStatement('CREATE TABLE public.orders (id INT PRIMARY KEY)');
        $this->reject('Ordering table alias ambiguity or absence: order_record');
        self::assertSame($before, $this->objects('order'));
        self::assertNotNull($this->oid('orders'));
        self::assertNull($this->oid('order_record'));
    }

    public function testWrongOutboxShapeRollsBackEarlierOrderRename(): void
    {
        $before = $this->objects('order');
        $this->db->executeStatement('ALTER TABLE public.outbox_messages ADD COLUMN unexpected TEXT');
        $this->reject('Ordering table column contract mismatch: outbox_messages');
        self::assertSame($before, $this->objects('order'));
        self::assertNull($this->oid('order_record'));
        self::assertNull($this->oid('order_outbox_message'));
    }

    public function testMissingUniqueKeyIsRejected(): void
    {
        $this->db->executeStatement('DROP INDEX public.uniq_order_slug');
        $this->reject('Ordering unique key mismatch: order.slug');
        self::assertNotNull($this->oid('order'));
        self::assertNull($this->oid('order_record'));
    }

    public function testMissingForeignKeyIsRejected(): void
    {
        $this->db->executeStatement('ALTER TABLE public.order_item DROP CONSTRAINT fk_52ea1f098d9f6d38');
        $this->reject('Ordering foreign key contract mismatch: order');
        self::assertNotNull($this->oid('order'));
        self::assertNull($this->oid('order_record'));
    }
}
