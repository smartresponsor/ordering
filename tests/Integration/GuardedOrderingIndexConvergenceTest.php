<?php

declare(strict_types=1);

namespace App\Ordering\Tests\Integration;

use App\Ordering\Migrations\Version20260915180000CurrentBaseline;
use App\Ordering\Migrations\Version20261205120000GuardedOrderingIndexNames;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

require_once dirname(__DIR__, 2).'/migrations/Version20260915180000CurrentBaseline.php';
require_once __DIR__.'/Version20261205120000GuardedOrderingIndexNames.php';

final class GuardedOrderingIndexConvergenceTest extends TestCase
{
    private const array PAIRS = [
        'uniq_7fd1c14757bfb971' => 'uniq_idempotency_key_key_hash',
        'uniq_363a759adf928676' => 'uniq_inventory_reservation_reservation_key',
        'uniq_9b522d46b445906b' => 'uniq_order_payment_external_ref',
        'idx_9b522d468d9f6d38' => 'idx_order_payment_order_id',
        'uniq_4bfded79989d9b62' => 'uniq_order_payment_transaction_slug',
        'uniq_5119fb57989d9b62' => 'uniq_order_refund_transaction_slug',
        'uniq_b88f75c954a1e28a' => 'uniq_order_status_code',
        'uniq_b88f75c9d17f50a6' => 'uniq_order_status_uuid',
        'uniq_b88f75c9989d9b62' => 'uniq_order_status_slug',
        'uniq_a200b27f551f0f81' => 'uniq_order_storage_order_number',
        'uniq_a200b27fd17f50a6' => 'uniq_order_storage_uuid',
        'uniq_a200b27f989d9b62' => 'uniq_order_storage_slug',
        'idx_a200b27fd7707b45' => 'idx_order_storage_status_id',
    ];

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

    private function apply(string $class = Version20261205120000GuardedOrderingIndexNames::class): void
    {
        $migration = new $class($this->db, new NullLogger());
        $migration->up($this->db->createSchemaManager()->introspectSchema());
        foreach ($migration->getSql() as $query) {
            $this->db->executeStatement($query->getStatement(), $query->getParameters(), $query->getTypes());
        }
    }

    private function index(string $name): array|false
    {
        return $this->db->fetchAssociative(
            "SELECT i.oid, t.relname AS owner, pg_catalog.pg_get_indexdef(i.oid,1,true) AS col, x.indisunique, x.indisvalid FROM pg_catalog.pg_class i JOIN pg_catalog.pg_index x ON x.indexrelid=i.oid JOIN pg_catalog.pg_class t ON t.oid=x.indrelid JOIN pg_catalog.pg_namespace n ON n.oid=i.relnamespace WHERE n.nspname='public' AND i.relname=?",
            [$name],
        );
    }

    private function reject(string $message): void
    {
        $this->db->createSavepoint('index_candidate');
        try {
            $this->apply();
            self::fail('Expected guarded convergence rejection');
        } catch (Exception $e) {
            $this->db->rollbackSavepoint('index_candidate');
            self::assertStringContainsString($message, $e->getMessage());
        }
    }

    public function testAllThirteenIndexesPreserveIdentityDefinitionAndRows(): void
    {
        $this->db->executeStatement("INSERT INTO idempotency_key (key,key_hash,created_at) VALUES ('fixture','fixture-hash',CURRENT_TIMESTAMP)");
        $before = [];
        foreach (self::PAIRS as $old => $new) {
            $before[$old] = $this->index($old);
            self::assertIsArray($before[$old]);
            self::assertFalse($this->index($new));
        }
        $this->apply();
        foreach (self::PAIRS as $old => $new) {
            self::assertFalse($this->index($old));
            self::assertSame($before[$old], $this->index($new));
        }
        self::assertSame('fixture-hash', $this->db->fetchOne("SELECT key_hash FROM idempotency_key WHERE key='fixture'"));
        $this->apply();
        foreach (self::PAIRS as $old => $new) {
            self::assertSame($before[$old], $this->index($new));
        }
    }

    public function testForeignOwnerLegacyIndexIsRejectedAtomically(): void
    {
        $this->db->executeStatement('DROP INDEX public.uniq_363a759adf928676');
        $this->db->executeStatement('CREATE TABLE public.unrelated_fixture (reservation_key VARCHAR(128) NOT NULL)');
        $this->db->executeStatement('CREATE UNIQUE INDEX uniq_363a759adf928676 ON public.unrelated_fixture(reservation_key)');
        $before = $this->index('uniq_363a759adf928676');
        $this->reject('Ordering index ownership or definition mismatch');
        self::assertSame($before, $this->index('uniq_363a759adf928676'));
        self::assertIsArray($this->index('uniq_7fd1c14757bfb971'));
        self::assertFalse($this->index('uniq_idempotency_key_key_hash'));
    }

    public function testCanonicalNameWithWrongDefinitionIsRejected(): void
    {
        $this->db->executeStatement('DROP INDEX public.uniq_363a759adf928676');
        $this->db->executeStatement('CREATE INDEX uniq_inventory_reservation_reservation_key ON public.inventory_reservation(reservation_key)');
        $this->reject('Ordering index ownership or definition mismatch');
        self::assertIsArray($this->index('uniq_7fd1c14757bfb971'));
        self::assertFalse($this->index('uniq_idempotency_key_key_hash'));
    }

    public function testDualNameCollisionRollsBackPriorRename(): void
    {
        $this->db->executeStatement('CREATE UNIQUE INDEX uniq_inventory_reservation_reservation_key ON public.inventory_reservation(reservation_key)');
        $this->reject('Ordering index collision');
        self::assertIsArray($this->index('uniq_7fd1c14757bfb971'));
        self::assertFalse($this->index('uniq_idempotency_key_key_hash'));
        self::assertIsArray($this->index('uniq_363a759adf928676'));
        self::assertIsArray($this->index('uniq_inventory_reservation_reservation_key'));
    }

    public function testMissingIndexIsRejected(): void
    {
        $this->db->executeStatement('DROP INDEX public.uniq_363a759adf928676');
        $this->reject('Ordering index missing');
        self::assertIsArray($this->index('uniq_7fd1c14757bfb971'));
        self::assertFalse($this->index('uniq_idempotency_key_key_hash'));
    }

    public function testPartialIndexCannotBeAdopted(): void
    {
        $this->db->executeStatement('DROP INDEX public.uniq_363a759adf928676');
        $this->db->executeStatement("CREATE UNIQUE INDEX uniq_363a759adf928676 ON public.inventory_reservation(reservation_key) WHERE state='active'");
        $this->reject('Ordering index ownership or definition mismatch');
        self::assertIsArray($this->index('uniq_7fd1c14757bfb971'));
        self::assertFalse($this->index('uniq_idempotency_key_key_hash'));
    }
}
