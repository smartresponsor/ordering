<?php

declare(strict_types=1);

namespace App\Ordering\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260923225500CanonicalOrderingIndexNames extends AbstractMigration
{
    /** @var array<string, string> */
    private const array INDEX_RENAMES = [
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

    public function getDescription(): string
    {
        return 'Replace Ordering hash-derived unique and foreign-key index names with deterministic semantic names.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform,
            'Ordering canonical index-name migration supports PostgreSQL only.',
        );

        foreach (self::INDEX_RENAMES as $legacy => $canonical) {
            $this->renameIndex($legacy, $canonical);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'Deterministic Ordering index naming is intentionally irreversible.',
        );
    }

    private function renameIndex(string $legacy, string $canonical): void
    {
        $this->addSql(sprintf(
            <<<'SQL'
DO $$
BEGIN
    IF to_regclass('public.%1$s') IS NOT NULL AND to_regclass('public.%2$s') IS NULL THEN
        EXECUTE 'ALTER INDEX %1$s RENAME TO %2$s';
    ELSIF to_regclass('public.%1$s') IS NOT NULL AND to_regclass('public.%2$s') IS NOT NULL THEN
        RAISE EXCEPTION 'Both legacy index %1$s and canonical index %2$s exist; manual reconciliation is required.';
    END IF;
END
$$
SQL,
            $legacy,
            $canonical,
        ));
    }
}

