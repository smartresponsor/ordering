<?php

declare(strict_types=1);

namespace App\Ordering\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20260923090500CanonicalOrderingTableNames extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rename plural/unowned Ordering tables to singular component-owned canonical names and normalize schema object names.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform,
            'Ordering canonical table-name migration supports PostgreSQL only.',
        );

        if ($this->renameTable($schema, 'orders', 'order_record')) {
            $this->addSql('ALTER SEQUENCE IF EXISTS orders_id_seq RENAME TO order_record_id_seq');
            $this->addSql('ALTER TABLE order_record RENAME CONSTRAINT orders_pkey TO order_record_pkey');
            $this->renameIndex('uniq_placement_order_slug', 'uniq_order_record_slug');
            $this->renameIndex('uniq_placement_order_number', 'uniq_order_record_number');
        }

        if ($this->renameTable($schema, 'outbox_messages', 'order_outbox_message')) {
            $this->addSql('ALTER SEQUENCE IF EXISTS outbox_messages_id_seq RENAME TO order_outbox_message_id_seq');
            $this->addSql('ALTER TABLE order_outbox_message RENAME CONSTRAINT outbox_messages_pkey TO order_outbox_message_pkey');
            $this->renameIndex('uniq_24f454fe989d9b62', 'uniq_order_outbox_message_slug');
        }

        if ($this->renameTable($schema, 'analytics_records', 'order_analytics_record')) {
            $this->addSql('ALTER SEQUENCE IF EXISTS analytics_records_id_seq RENAME TO order_analytics_record_id_seq');
            $this->addSql('ALTER TABLE order_analytics_record RENAME CONSTRAINT analytics_records_pkey TO order_analytics_record_pkey');
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException(
            'Canonical Ordering table ownership and singular naming convergence is intentionally irreversible.',
        );
    }

    private function renameTable(Schema $schema, string $legacy, string $canonical): bool
    {
        $legacyExists = $schema->hasTable($legacy);
        $canonicalExists = $schema->hasTable($canonical);

        $this->abortIf(
            $legacyExists && $canonicalExists,
            sprintf('Both legacy table %s and canonical table %s exist; manual reconciliation is required.', $legacy, $canonical),
        );

        if (!$legacyExists) {
            return false;
        }

        $this->addSql(sprintf('ALTER TABLE %s RENAME TO %s', $legacy, $canonical));

        return true;
    }

    private function renameIndex(string $legacy, string $canonical): void
    {
        $this->addSql(sprintf('ALTER INDEX IF EXISTS %s RENAME TO %s', $legacy, $canonical));
    }
}

