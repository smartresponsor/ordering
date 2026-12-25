<?php

declare(strict_types=1);

namespace Tests\Unit\Order;

use App\Ordering\Entity\Order\OrderEntity;
use App\Ordering\Service\OrderManagementSurfaceContractFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Form\FormView;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class OrderManagementSurfaceContractFactoryTest extends TestCase
{
    public function testFactoryBuildsCanonicalOrderSurface(): void
    {
        $factory = new OrderManagementSurfaceContractFactory();
        $order = OrderEntity::create('USD', '99.99');

        $surface = $factory->createIndexSurface(
            [$order],
            new FormView(),
            [$order->slug() => new FormView()],
            [$order->slug() => new FormView()],
            [$order->slug() => new FormView()],
        );

        self::assertSame('order', $surface->word);
        self::assertSame('management', $surface->view);
        self::assertSame('order_management/index.html.twig', $surface->templateName());
        self::assertSame(['left.panel' => 'Create order', 'main.body' => 'Orders', 'right.panel' => 'Summary'], $surface->slotMap);

        $context = $surface->toTemplateContext();
        self::assertArrayHasKey('orders', $context);
        self::assertCount(1, $context['orders']);

        $fallback = $surface->toFallbackData();
        self::assertSame(1, $fallback['orderCount']);
        self::assertSame([$order->slug()], $fallback['orderIds']);
    }

    public function testIndexTemplateRendersCreateAndOrderForms(): void
    {
        $order = OrderEntity::create('USD', '99.99');
        $twig = new Environment(new ChainLoader([
            new FilesystemLoader(dirname(__DIR__, 3).'/templates'),
            new ArrayLoader([
                '@Interfacing/base.html.twig' => "{% block title %}{% endblock %}{% block body %}{% endblock %}",
            ]),
        ]));
        $htmlSafe = ['is_safe' => ['html']];
        $twig->addFunction(new TwigFunction('form_start', static fn (): string => '<form>', $htmlSafe));
        $twig->addFunction(new TwigFunction('form_end', static fn (): string => '</form>', $htmlSafe));
        $twig->addFunction(new TwigFunction('form_row', static function (FormView $view): string {
            $label = $view->vars['label'] ?? '';

            return '<label>'.(is_scalar($label) ? (string) $label : '').'</label>';
        }, $htmlSafe));
        $twig->addGlobal('app', new class {
            /** @return list<string> */
            public function flashes(string $type): array
            {
                return [];
            }
        });

        $html = $twig->render('order_management/index.html.twig', [
            'createForm' => $this->formView([
                'currency' => 'Currency',
                'grandTotal' => 'Grand total',
                'submit' => 'Create order',
            ]),
            'orders' => [$order],
            'paymentForms' => [$order->slug() => $this->formView([
                'amount' => 'Payment amount',
                'externalRef' => 'External reference',
                'submit' => 'Record payment',
            ])],
            'shipmentForms' => [$order->slug() => $this->formView([
                'carrier' => 'Carrier',
                'note' => 'Shipment note',
                'submit' => 'Record shipment',
            ])],
            'refundForms' => [$order->slug() => $this->formView([
                'amount' => 'Refund amount',
                'reason' => 'Refund reason',
                'submit' => 'Record refund',
            ])],
        ]);

        self::assertStringContainsString('Order Management', $html);
        self::assertStringContainsString('Create demo order', $html);
        self::assertStringContainsString('<form>', $html);
        self::assertStringContainsString('</form>', $html);
        self::assertStringContainsString('<label>Currency</label>', $html);
        self::assertStringContainsString('<label>Grand total</label>', $html);
        self::assertStringContainsString('<label>Create order</label>', $html);
        self::assertStringContainsString('<label>Payment amount</label>', $html);
        self::assertStringContainsString('<label>External reference</label>', $html);
        self::assertStringContainsString('<label>Carrier</label>', $html);
        self::assertStringContainsString('<label>Shipment note</label>', $html);
        self::assertStringContainsString('<label>Refund amount</label>', $html);
        self::assertStringContainsString('<label>Refund reason</label>', $html);
        self::assertStringContainsString('Status: DRAFT', $html);
        self::assertStringContainsString('Currency: USD', $html);
        self::assertStringContainsString('Grand: 99.99', $html);
        self::assertStringContainsString('Paid: 0.00', $html);
        self::assertStringContainsString('Refunded: 0.00', $html);
        self::assertStringContainsString('1 records', $html);
        self::assertStringNotContainsString('Load fixtures or create an order', $html);
    }

    /** @param array<string, string> $labels */
    private function formView(array $labels): FormView
    {
        $form = new FormView();
        foreach ($labels as $name => $label) {
            $child = new FormView($form);
            $child->vars['label'] = $label;
            $form->children[$name] = $child;
        }

        return $form;
    }
}
