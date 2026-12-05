<?php

declare(strict_types=1);

namespace App\Ordering\Tests\Integration;

use App\Objecting\Embeddable\ObjectIdentityEmbeddable;
use App\Objecting\Listener\Doctrine\ObjectIdentityDoctrineMetadataListener;
use App\Ordering\Entity\Order\OrderPriceAuditEntity;
use App\Pricing\DTO\PriceSelectionSnapshotDTO;
use Doctrine\Common\EventManager;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\Mapping\Driver\MappingDriverChain;
use PHPUnit\Framework\TestCase;

final class OrderPriceAuditPricingPersistenceTest extends TestCase
{
    public function testHistoricalSelectionSurvivesDoctrineRoundTripWithoutOverwritingOtherAuditData(): void
    {
        $configuration = ORMSetup::createAttributeMetadataConfiguration([], true);
        $configuration->enableNativeLazyObjects(true);
        $driver = new MappingDriverChain();
        $driver->addDriver(ORMSetup::createAttributeMetadataConfiguration([dirname((new \ReflectionClass(OrderPriceAuditEntity::class))->getFileName())], true)->getMetadataDriverImpl(), 'App\Ordering\Entity');
        $driver->addDriver(ORMSetup::createAttributeMetadataConfiguration([dirname((new \ReflectionClass(ObjectIdentityEmbeddable::class))->getFileName())], true)->getMetadataDriverImpl(), 'App\Objecting\Embeddable');
        $configuration->setMetadataDriverImpl($driver);
        $events = new EventManager();
        $events->addEventListener([\Doctrine\ORM\Events::loadClassMetadata], new ObjectIdentityDoctrineMetadataListener());
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $em = new EntityManager($connection, $configuration, $events);

        try {
            self::assertTrue($connection->getParams()['memory']);
            $metadata = $em->getClassMetadata(OrderPriceAuditEntity::class);
            self::assertSame('order_price_audit', $metadata->getTableName());
            (new SchemaTool($em))->createSchema([$metadata]);

            $audit = new OrderPriceAuditEntity('ORD-HISTORY-FIXTURE');
            self::assertNull($audit->pricingSelectionSnapshot());
            $uuid = $audit->getObjectUuid();
            $em->persist($audit);
            $em->flush();
            $id = $audit->getId();
            self::assertNotNull($id);
            $em->clear();

            $connection->update('order_price_audit', ['payload' => json_encode(['existingAudit' => ['source' => 'fixture']], JSON_THROW_ON_ERROR)], ['id' => $id]);
            $loaded = $em->find(OrderPriceAuditEntity::class, $id);
            self::assertInstanceOf(OrderPriceAuditEntity::class, $loaded);
            self::assertNull($loaded->pricingSelectionSnapshot());
            $snapshot = new PriceSelectionSnapshotDTO(
                priceSetId: 'set-fixture',
                priceSetRevision: 7,
                priceableReference: 'retail:77',
                priceId: 'price-fixture',
                priceRevision: 3,
                priceListId: null,
                priceListRevision: null,
                currencyCode: 'USD',
                quantity: 2,
                amountMinor: 4321,
                referenceAmountMinor: null,
                taxIncluded: false,
                selectedAt: new \DateTimeImmutable('2026-09-21T16:15:00+00:00'),
                context: ['channel' => 'web'],
                explanation: 'Historical fixture selection.',
            );
            $loaded->recordPricingSelectionSnapshot($snapshot);
            $expected = $loaded->pricingSelectionSnapshot();
            self::assertCount(15, $expected);
            self::assertSame(4321, $expected['amountMinor']);
            self::assertNull($expected['priceListId']);
            self::assertSame('2026-09-21T16:15:00+00:00', $expected['selectedAt']);
            $em->flush();
            $em->clear();

            $reloaded = $em->find(OrderPriceAuditEntity::class, $id);
            self::assertInstanceOf(OrderPriceAuditEntity::class, $reloaded);
            self::assertSame($uuid, $reloaded->getObjectUuid());
            self::assertSame($expected, $reloaded->pricingSelectionSnapshot());
            $raw = $connection->fetchAssociative('SELECT payload, currency, subtotal, discount_total, tax_total, grand_total FROM order_price_audit WHERE id = ?', [$id]);
            self::assertIsArray($raw);
            $payload = json_decode((string) $raw['payload'], true, flags: JSON_THROW_ON_ERROR);
            self::assertSame(['source' => 'fixture'], $payload['existingAudit']);
            self::assertSame($expected, $payload['pricingSelection']);
            self::assertNull($raw['currency']);
            foreach (['subtotal', 'discount_total', 'tax_total', 'grand_total'] as $field) {
                self::assertSame(0.0, (float) $raw[$field]);
            }
        } finally {
            $em->close();
            $connection->close();
        }
    }
}
