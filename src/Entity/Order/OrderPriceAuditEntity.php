<?php

declare(strict_types=1);

namespace App\Ordering\Entity\Order;

use App\Objecting\EntityTrait\Embeddable\ObjectAuditEmbeddableTrait;
use App\Objecting\EntityTrait\Embeddable\ObjectIdentityEmbeddableTrait;
use App\Objecting\EntityTrait\Embeddable\ObjectSoftDeleteEmbeddableTrait;
use App\Ordering\Repository\Order\OrderPriceAuditRepository;
use App\Pricing\DTO\PriceSelectionSnapshotDTO;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: OrderPriceAuditRepository::class)]
#[ORM\Table(name: 'order_price_audit')]
class OrderPriceAuditEntity
{
    use ObjectIdentityEmbeddableTrait;
    use ObjectAuditEmbeddableTrait;
    use ObjectSoftDeleteEmbeddableTrait;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(name: 'order_number', type: 'string', length: 100, nullable: true)]
    private ?string $orderNumber = null;

    #[ORM\Column(name: 'currency', type: 'string', length: 3, nullable: true)]
    private ?string $currency = null;

    #[ORM\Column(name: 'subtotal', type: 'decimal', precision: 12, scale: 2, options: ['default' => '0.00'])]
    private string $subtotal = '0.00';

    #[ORM\Column(name: 'discount_total', type: 'decimal', precision: 12, scale: 2, options: ['default' => '0.00'])]
    private string $discountTotal = '0.00';

    #[ORM\Column(name: 'tax_total', type: 'decimal', precision: 12, scale: 2, options: ['default' => '0.00'])]
    private string $taxTotal = '0.00';

    #[ORM\Column(name: 'grand_total', type: 'decimal', precision: 12, scale: 2, options: ['default' => '0.00'])]
    private string $grandTotal = '0.00';

    #[ORM\Column(name: 'payload', type: 'json', nullable: true)]
    private ?array $payload = null;

    public function __construct(?string $orderNumber = null)
    {
        $this->initializeObjectIdentity(objectSlug: $orderNumber);
        $this->initializeObjectAudit();
        $this->initializeObjectSoftDelete();
        $this->orderNumber = $orderNumber;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    /** Records immutable Pricing provenance beside Ordering-owned monetary snapshots. */
    public function recordPricingSelectionSnapshot(PriceSelectionSnapshotDTO $snapshot): void
    {
        $payload = $this->payload ?? [];
        $payload['pricingSelection'] = [
            'priceSetId' => $snapshot->priceSetId,
            'priceSetRevision' => $snapshot->priceSetRevision,
            'priceableReference' => $snapshot->priceableReference,
            'priceId' => $snapshot->priceId,
            'priceRevision' => $snapshot->priceRevision,
            'priceListId' => $snapshot->priceListId,
            'priceListRevision' => $snapshot->priceListRevision,
            'currencyCode' => $snapshot->currencyCode,
            'quantity' => $snapshot->quantity,
            'amountMinor' => $snapshot->amountMinor,
            'referenceAmountMinor' => $snapshot->referenceAmountMinor,
            'taxIncluded' => $snapshot->taxIncluded,
            'selectedAt' => $snapshot->selectedAt->format(\DateTimeInterface::ATOM),
            'context' => $snapshot->context,
            'explanation' => $snapshot->explanation,
        ];
        $this->payload = $payload;
    }

    /** @return array<string, mixed>|null */
    public function pricingSelectionSnapshot(): ?array
    {
        $snapshot = $this->payload['pricingSelection'] ?? null;
        if (!is_array($snapshot)) {
            return null;
        }

        $normalized = [];
        foreach ($snapshot as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }
}
