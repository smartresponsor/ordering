<?php

declare(strict_types=1);

namespace App\Ordering\Tests\Unit\Order;

use App\Ordering\Entity\Order\OrderPriceAuditEntity;
use App\Pricing\DTO\PriceSelectionSnapshotDTO;
use PHPUnit\Framework\TestCase;

/** Verifies Ordering persists Pricing provenance without taking over reusable-price selection. */
final class OrderPriceAuditPricingSnapshotTest extends TestCase
{
    public function testRecordsPricingSelectionSnapshotInOrderingAuditPayload(): void
    {
        $snapshot = new PriceSelectionSnapshotDTO(
            priceSetId: 'set-order-42',
            priceSetRevision: 7,
            priceableReference: 'retail:77',
            priceId: 'price-retail-77',
            priceRevision: 3,
            priceListId: 'b2b',
            priceListRevision: 2,
            currencyCode: 'USD',
            quantity: 2,
            amountMinor: 4321,
            referenceAmountMinor: 5000,
            taxIncluded: false,
            selectedAt: new \DateTimeImmutable('2026-09-21T16:15:00+00:00'),
            context: ['channel' => 'web'],
            explanation: 'Selected deterministic retail price.',
        );

        $audit = new OrderPriceAuditEntity('ORD-42');
        $audit->recordPricingSelectionSnapshot($snapshot);

        self::assertSame([
            'priceSetId' => 'set-order-42',
            'priceSetRevision' => 7,
            'priceableReference' => 'retail:77',
            'priceId' => 'price-retail-77',
            'priceRevision' => 3,
            'priceListId' => 'b2b',
            'priceListRevision' => 2,
            'currencyCode' => 'USD',
            'quantity' => 2,
            'amountMinor' => 4321,
            'referenceAmountMinor' => 5000,
            'taxIncluded' => false,
            'selectedAt' => '2026-09-21T16:15:00+00:00',
            'context' => ['channel' => 'web'],
            'explanation' => 'Selected deterministic retail price.',
        ], $audit->pricingSelectionSnapshot());
    }

    public function testPricingSelectionSnapshotIsAbsentBeforeCapture(): void
    {
        self::assertNull((new OrderPriceAuditEntity('ORD-43'))->pricingSelectionSnapshot());
    }
}
