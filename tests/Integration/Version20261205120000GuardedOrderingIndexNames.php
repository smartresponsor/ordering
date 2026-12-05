<?php

declare(strict_types=1);

namespace App\Ordering\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Non-discovered reconciliation candidate. Promote with coordinated ORM mappings
 * only after production schema authority and deployment admission are established.
 */
final class Version20261205120000GuardedOrderingIndexNames extends AbstractMigration
{
    /** @var array<string, array{string, string, string, bool}> */
    private const array RENAMES = [
        'uniq_7fd1c14757bfb971' => ['uniq_idempotency_key_key_hash', 'idempotency_key', 'key_hash', true],
        'uniq_363a759adf928676' => ['uniq_inventory_reservation_reservation_key', 'inventory_reservation', 'reservation_key', true],
        'uniq_9b522d46b445906b' => ['uniq_order_payment_external_ref', 'order_payment', 'external_ref', true],
        'idx_9b522d468d9f6d38' => ['idx_order_payment_order_id', 'order_payment', 'order_id', false],
        'uniq_4bfded79989d9b62' => ['uniq_order_payment_transaction_slug', 'order_payment_transaction', 'slug', true],
        'uniq_5119fb57989d9b62' => ['uniq_order_refund_transaction_slug', 'order_refund_transaction', 'slug', true],
        'uniq_b88f75c954a1e28a' => ['uniq_order_status_code', 'order_status', 'order_status_code', true],
        'uniq_b88f75c9d17f50a6' => ['uniq_order_status_uuid', 'order_status', 'uuid', true],
        'uniq_b88f75c9989d9b62' => ['uniq_order_status_slug', 'order_status', 'slug', true],
        'uniq_a200b27f551f0f81' => ['uniq_order_storage_order_number', 'order_storage', 'order_number', true],
        'uniq_a200b27fd17f50a6' => ['uniq_order_storage_uuid', 'order_storage', 'uuid', true],
        'uniq_a200b27f989d9b62' => ['uniq_order_storage_slug', 'order_storage', 'slug', true],
        'idx_a200b27fd7707b45' => ['idx_order_storage_status_id', 'order_storage', 'order_status_id', false],
    ];

    public function getDescription(): string
    {
        return 'Guarded Ordering-owned index convergence; validates exact index structure before renaming.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL only.');

        $rows = [];
        foreach (self::RENAMES as $legacy => [$target, $table, $column, $unique]) {
            $rows[] = sprintf("('%s','%s','%s','%s',%s)", $legacy, $target, $table, $column, $unique ? 'true' : 'false');
        }
        $values = implode(",\n        ", $rows);
        $sql = <<<'SQL'
DO $ordering$
DECLARE
    r record;
    old_oid oid;
    new_oid oid;
    chosen_oid oid;
    owner_oid oid;
BEGIN
    -- Fail closed on concurrent schema change; acquire locks in a fixed order.
    LOCK TABLE public.idempotency_key, public.inventory_reservation,
        public.order_payment, public.order_payment_transaction,
        public.order_refund_transaction, public.order_status, public.order_storage
        IN ACCESS EXCLUSIVE MODE;

    FOR r IN SELECT * FROM (VALUES
        __VALUES__
    ) AS v(legacy_name, canonical_name, owner_name, column_name, unique_required)
    LOOP
        SELECT c.oid INTO owner_oid
        FROM pg_catalog.pg_class c
        JOIN pg_catalog.pg_namespace n ON n.oid=c.relnamespace
        WHERE n.nspname='public' AND c.relname=r.owner_name
          AND c.relkind='r' AND NOT c.relispartition;
        IF owner_oid IS NULL THEN
            RAISE EXCEPTION 'Ordering owner table missing or unsupported: %', r.owner_name;
        END IF;

        SELECT pg_catalog.to_regclass(pg_catalog.format('public.%I', r.legacy_name))::oid INTO old_oid;
        SELECT pg_catalog.to_regclass(pg_catalog.format('public.%I', r.canonical_name))::oid INTO new_oid;

        IF old_oid IS NOT NULL AND new_oid IS NOT NULL THEN
            RAISE EXCEPTION 'Ordering index collision: % and %', r.legacy_name, r.canonical_name;
        END IF;
        chosen_oid := COALESCE(old_oid,new_oid);
        IF chosen_oid IS NULL THEN
            RAISE EXCEPTION 'Ordering index missing: % or %', r.legacy_name, r.canonical_name;
        END IF;

        IF NOT EXISTS (
            SELECT 1
            FROM pg_catalog.pg_index i
            JOIN pg_catalog.pg_class ix ON ix.oid=i.indexrelid
            JOIN pg_catalog.pg_am am ON am.oid=ix.relam
            JOIN pg_catalog.pg_attribute a ON a.attrelid=i.indrelid AND a.attnum=i.indkey[0]
            JOIN pg_catalog.pg_opclass op ON op.oid=i.indclass[0]
            WHERE i.indexrelid=chosen_oid AND i.indrelid=owner_oid
              AND ix.relkind='i' AND am.amname='btree'
              AND i.indisunique=r.unique_required AND i.indisvalid AND i.indisready AND i.indislive
              AND NOT i.indisprimary AND NOT i.indisexclusion AND NOT i.indnullsnotdistinct
              AND i.indnatts=1 AND i.indnkeyatts=1
              AND i.indpred IS NULL AND i.indexprs IS NULL
              AND i.indoption[0]=0 AND op.opcdefault
              AND i.indcollation[0]=a.attcollation
              AND a.attname=r.column_name AND NOT a.attisdropped
              AND NOT EXISTS (SELECT 1 FROM pg_catalog.pg_constraint k WHERE k.conindid=i.indexrelid)
        ) THEN
            RAISE EXCEPTION 'Ordering index ownership or definition mismatch: %', COALESCE(r.legacy_name, r.canonical_name);
        END IF;

        IF old_oid IS NOT NULL THEN
            EXECUTE pg_catalog.format('ALTER INDEX public.%I RENAME TO %I', r.legacy_name, r.canonical_name);
        END IF;
    END LOOP;
END
$ordering$;
SQL;
        $this->addSql(str_replace('__VALUES__', $values, $sql));
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Use separately qualified rollback or restore procedure.');
    }
}
