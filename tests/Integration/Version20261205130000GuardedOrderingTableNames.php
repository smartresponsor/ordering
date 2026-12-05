<?php

declare(strict_types=1);

namespace App\Ordering\Migrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Non-discovered candidate: table names only. Index/sequence identities are retained. */
final class Version20261205130000GuardedOrderingTableNames extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Converge Ordering table aliases without replacing data, keys or identity sequences.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform, 'PostgreSQL only.');
        $this->addSql(<<<'SQL'
DO $ordering$
DECLARE
    r record;
    source_name text;
    source_oid oid;
    aliases text[];
    actual_columns text[];
    sequence_oid oid;
    key_column text;
    fk_owners text[];
BEGIN
    PERFORM pg_catalog.set_config('lock_timeout','2s',true);
    FOR r IN SELECT * FROM (VALUES
        ('order_record', ARRAY['order','orders','order_record'],
            ARRAY['id:integer:true:d','slug:uuid:true:','number:character varying(64):true:','currency:character varying(3):true:','grand_total:numeric(12,2):true:','paid_total:numeric(12,2):true:','refunded_total:numeric(12,2):true:','subtotal:numeric(12,2):true:','discount_total:numeric(12,2):true:','tax_total:numeric(12,2):true:','status:character varying(32):true:','customer_id:character varying(64):false:','vendor_id:character varying(64):false:','tracking_code:character varying(64):false:','created_at:timestamp(0) without time zone:true:','updated_at:timestamp(0) without time zone:true:'],
            ARRAY['slug','number']),
        ('order_outbox_message', ARRAY['outbox_messages','order_outbox_message'],
            ARRAY['id:integer:true:d','slug:uuid:true:','aggregate_id:character varying(64):true:','event_type:character varying(128):true:','payload:text:true:','occurred_at:timestamp(0) without time zone:true:','dispatched:boolean:true:','dispatched_at:timestamp(0) without time zone:false:','attempts:integer:true:','available_at:timestamp(0) without time zone:false:'],
            ARRAY['slug']),
        ('order_analytics_record', ARRAY['analytics_records','order_analytics_record'],
            ARRAY['id:integer:true:d','type:character varying(64):true:','order_id:character varying(64):true:'],
            ARRAY[]::text[])
    ) AS v(target_name, accepted_names, expected_columns, unique_columns)
    LOOP
        SELECT array_agg(c.relname::text ORDER BY c.relname) INTO aliases
        FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid=c.relnamespace
        WHERE n.nspname='public' AND c.relname=ANY(r.accepted_names);
        IF COALESCE(cardinality(aliases),0)<>1 THEN
            RAISE EXCEPTION 'Ordering table alias ambiguity or absence: %', r.target_name;
        END IF;
        source_name := aliases[1];
        source_oid := pg_catalog.to_regclass(pg_catalog.format('public.%I',source_name))::oid;
        IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_class c WHERE c.oid=source_oid
            AND c.relkind='r' AND NOT c.relispartition AND c.relowner=(SELECT oid FROM pg_catalog.pg_roles WHERE rolname=current_user))
        THEN RAISE EXCEPTION 'Ordering table owner or kind mismatch: %',source_name; END IF;
        EXECUTE pg_catalog.format('LOCK TABLE public.%I IN ACCESS EXCLUSIVE MODE',source_name);
        IF source_oid IS DISTINCT FROM pg_catalog.to_regclass(pg_catalog.format('public.%I',source_name))::oid
            OR (SELECT count(*) FROM pg_catalog.pg_class c JOIN pg_catalog.pg_namespace n ON n.oid=c.relnamespace
                WHERE n.nspname='public' AND c.relname=ANY(r.accepted_names))<>1
        THEN RAISE EXCEPTION 'Ordering table changed during admission: %',source_name; END IF;
        IF EXISTS (SELECT 1 FROM pg_catalog.pg_inherits WHERE inhrelid=source_oid OR inhparent=source_oid)
        THEN RAISE EXCEPTION 'Ordering table inheritance unsupported: %',source_name; END IF;
        SELECT array_agg(a.attname::text||':'||pg_catalog.format_type(a.atttypid,a.atttypmod)||':'||a.attnotnull::text||':'||a.attidentity::text ORDER BY a.attname)
        INTO actual_columns FROM pg_catalog.pg_attribute a
        WHERE a.attrelid=source_oid AND a.attnum>0 AND NOT a.attisdropped;
        IF actual_columns IS DISTINCT FROM ARRAY(SELECT unnest(r.expected_columns) AS col ORDER BY col)
        THEN RAISE EXCEPTION 'Ordering table column contract mismatch: %',source_name; END IF;
        IF NOT EXISTS (SELECT 1 FROM pg_catalog.pg_constraint k JOIN pg_catalog.pg_attribute a ON a.attrelid=k.conrelid AND a.attnum=k.conkey[1]
            WHERE k.conrelid=source_oid AND k.contype='p' AND cardinality(k.conkey)=1 AND a.attname='id' AND k.convalidated)
        THEN RAISE EXCEPTION 'Ordering primary key mismatch: %',source_name; END IF;
        sequence_oid := pg_catalog.to_regclass(pg_catalog.pg_get_serial_sequence(pg_catalog.format('public.%I',source_name),'id'))::oid;
        IF sequence_oid IS NULL OR NOT EXISTS (
            SELECT 1 FROM pg_catalog.pg_depend d JOIN pg_catalog.pg_attribute a ON a.attrelid=d.refobjid AND a.attnum=d.refobjsubid
            JOIN pg_catalog.pg_class s ON s.oid=d.objid
            WHERE d.classid='pg_catalog.pg_class'::regclass AND d.refclassid='pg_catalog.pg_class'::regclass
              AND d.objid=sequence_oid AND d.refobjid=source_oid AND d.deptype='i' AND a.attname='id' AND s.relkind='S')
        THEN RAISE EXCEPTION 'Ordering identity sequence mismatch: %',source_name; END IF;
        FOREACH key_column IN ARRAY r.unique_columns LOOP
            IF NOT EXISTS (
                SELECT 1 FROM pg_catalog.pg_index i JOIN pg_catalog.pg_class ix ON ix.oid=i.indexrelid
                JOIN pg_catalog.pg_am am ON am.oid=ix.relam
                JOIN pg_catalog.pg_attribute a ON a.attrelid=i.indrelid AND a.attnum=i.indkey[0]
                JOIN pg_catalog.pg_opclass op ON op.oid=i.indclass[0]
                WHERE i.indrelid=source_oid AND a.attname=key_column AND i.indisunique
                AND i.indisvalid AND i.indisready AND i.indislive AND i.indnkeyatts=1 AND i.indnatts=1
                AND NOT i.indnullsnotdistinct AND i.indpred IS NULL AND i.indexprs IS NULL
                AND am.amname='btree' AND op.opcdefault AND i.indcollation[0]=a.attcollation AND i.indoption[0]=0)
            THEN RAISE EXCEPTION 'Ordering unique key mismatch: %.%',source_name,key_column; END IF;
        END LOOP;
        IF r.target_name='order_record' THEN
            SELECT array_agg(t.relname::text ORDER BY t.relname) INTO fk_owners
            FROM pg_catalog.pg_constraint k JOIN pg_catalog.pg_class t ON t.oid=k.conrelid
            JOIN pg_catalog.pg_namespace n ON n.oid=t.relnamespace
            JOIN pg_catalog.pg_attribute a ON a.attrelid=k.conrelid AND a.attnum=k.conkey[1]
            JOIN pg_catalog.pg_attribute b ON b.attrelid=k.confrelid AND b.attnum=k.confkey[1]
            WHERE k.confrelid=source_oid AND k.contype='f' AND k.convalidated AND n.nspname='public'
            AND cardinality(k.conkey)=1 AND cardinality(k.confkey)=1 AND a.attname='order_id' AND b.attname='id'
            AND k.confdeltype='c';
            IF fk_owners IS DISTINCT FROM ARRAY['order_dispute','order_item','order_log','order_payment','order_refund','order_shipment','order_status_history']
                OR (SELECT count(*) FROM pg_catalog.pg_constraint WHERE confrelid=source_oid AND contype='f')<>7
            THEN RAISE EXCEPTION 'Ordering foreign key contract mismatch: %',source_name; END IF;
        ELSIF EXISTS (SELECT 1 FROM pg_catalog.pg_constraint WHERE confrelid=source_oid AND contype='f')
        THEN RAISE EXCEPTION 'Unexpected Ordering foreign key reference: %',source_name; END IF;
        IF source_name<>r.target_name THEN
            EXECUTE pg_catalog.format('ALTER TABLE public.%I RENAME TO %I',source_name,r.target_name);
        END IF;
    END LOOP;
END
$ordering$;
SQL);
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Use separately qualified rollback or restore procedure.');
    }
}
