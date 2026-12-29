<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Services\ReservationService;
use App\Services\StockService;
use Tests\DatabaseTestCase;

/** Impression : format et message par caisse et par dépôt, repris par les documents ; réglage réservé à la Direction. */
final class PrintSettingsTest extends DatabaseTestCase
{
    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    public function testFormatFollowsTheCashDeskAndTheWarehouse(): void
    {
        $today = date('Y-m-d');
        $admin = $this->createUser('admin');
        $cash = $this->db->insert("INSERT INTO treasury_accounts (site_id, code, name, kind, opening_balance, opened_on, balance) VALUES (1, 'CP', 'Caisse P', 'cash', 0, :d, 0)", ['d' => date('Y-m-d', strtotime('-9 days'))]);
        $product = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('ART-P', 'Savon', 'bidon', 2, 5)");
        $this->service($admin, StockService::class)->record(['type' => 'in', 'product_id' => $product, 'quantity' => '10', 'reason' => 'purchase', 'warehouse_id' => 1, 'moved_on' => $today]);
        $customer = $this->db->insert("INSERT INTO customers (name, is_active) VALUES ('Client P', 1)");
        $id = $this->service($admin, ReservationService::class)->create(['customer_id' => $customer, 'product_id' => $product, 'warehouse_id' => 1, 'quantity' => '4', 'unit_price' => '5', 'reserved_on' => $today]);
        $direction = $this->sessionFor($admin);
        $finance = $this->sessionFor($this->createFinance([$cash], 'fin-print@test.local'));
        self::assertSame(302, $this->http($finance, 'POST', "/reservations/$id/pay", ['amount' => '20', 'paid_on' => $today])->status);
        $payment = (int) $this->value('SELECT id FROM reservation_payments');
        self::assertSame(302, $this->http($direction, 'POST', "/reservations/$id/deliver", ['delivered_on' => $today])->status);
        $invoice = (int) $this->value('SELECT id FROM invoices');
        $docs = function (array|object $session, string $path, string $block): array {
            self::assertSame(1, preg_match('~id="' . $block . '">(.*?)</script>~s', $this->http($session, 'GET', $path)->body, $m));

            return json_decode($m[1], true);
        };

        // Sans réglage : A4, comme avant.
        self::assertSame('a4', $docs($finance, "/invoices/$invoice", 'documents-pdf')["receipt-$payment"]['print']['format']);

        // Réservé à la Direction ; valeur inconnue refusée.
        $items = ['items' => ['account' => [$cash => ['format' => '80', 'message' => ' Merci ', 'auto' => '1']], 'warehouse' => [1 => ['format' => '58', 'message' => '']]]];
        self::assertSame(403, $this->http($finance, 'GET', '/settings/printing')->status);
        self::assertSame(403, $this->http($finance, 'POST', '/settings/printing', $items, self::AJAX)->status);
        self::assertSame(422, $this->http($direction, 'POST', '/settings/printing', ['items' => ['account' => [$cash => ['format' => 'a5']]]], self::AJAX)->status);
        self::assertSame(422, $this->http($direction, 'POST', '/settings/printing', ['items' => ['account' => [$cash => ['format' => '80', 'message' => str_repeat('x', 201)]]]], self::AJAX)->status);
        self::assertSame(200, $this->http($direction, 'POST', '/settings/printing', $items, self::AJAX)->status);
        self::assertSame(2, (int) $this->value("SELECT COUNT(*) FROM activity_log WHERE entity_type = 'settings'"));
        $page = $this->http($direction, 'GET', '/settings/printing');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('value="Merci"', $page->body);
        self::assertStringContainsString('REC-0000', $page->body);

        // Reçu : la caisse ; bon de livraison : le dépôt ; facture : la caisse du Financier, le dépôt pour la Direction.
        $mine = $docs($finance, "/invoices/$invoice", 'documents-pdf');
        self::assertSame(['80', 'Merci', true], [$mine["receipt-$payment"]['print']['format'], $mine["receipt-$payment"]['print']['message'], $mine["receipt-$payment"]['print']['auto']]);
        $delivery = (int) $this->value('SELECT id FROM deliveries');
        self::assertSame('58', $mine["delivery-$delivery"]['print']['format']);
        self::assertSame('80', $docs($finance, "/invoices/$invoice", 'invoice-pdf')['print']['format']);
        self::assertSame('58', $docs($direction, "/invoices/$invoice", 'invoice-pdf')['print']['format']);
        self::assertSame('80', $docs($direction, "/reservations/$id", 'documents-pdf')["receipt-$payment"]['print']['format']);
        self::assertSame('58', $docs($direction, "/deliveries/$delivery", 'documents-pdf')['delivery']['print']['format']);
    }
}
