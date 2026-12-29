<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\ReservationService;
use App\Services\StockService;
use Tests\DatabaseTestCase;

/** Prix de vente et coûts d'achat fixés en francs ou en euros ; le dollar reste la base des totaux. */
final class PriceCurrencyTest extends DatabaseTestCase
{
    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    private int $admin;
    private string $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = date('Y-m-d');
        $this->admin = $this->createUser('admin');
        $this->db->insert("INSERT INTO exchange_rates (currency, rate, effective_on) VALUES ('CDF', 2800, :d)", ['d' => date('Y-m-d', strtotime('-20 days'))]);
    }

    private function product(array $extra = []): int
    {
        static $n = 0;
        $n++;

        return $this->service($this->admin, ProductService::class)->create($extra + ['sku' => "PX-$n", 'name' => "Savon $n", 'unit' => 'pièce', 'price' => '500', 'price_currency' => 'CDF', 'is_active' => '1']);
    }

    private function stock(int $product, string $quantity = '1000', array $extra = []): int
    {
        return $this->service($this->admin, StockService::class)->record($extra + ['type' => 'in', 'product_id' => $product, 'quantity' => $quantity, 'reason' => 'purchase', 'warehouse_id' => 1, 'moved_on' => $this->today]);
    }

    private function customer(): int
    {
        return $this->db->insert("INSERT INTO customers (name, is_active) VALUES ('Client', 1)");
    }

    private function newRate(int $rate): void
    {
        self::assertSame(302, $this->http($this->sessionFor($this->admin), 'POST', '/settings/rates', ['currency' => 'CDF', 'rate' => (string) $rate, 'effective_on' => $this->today])->status);
    }

    private static function text(string $html): string
    {
        return (string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace(['\u00a0', '<'], [' ', ' <'], $html)), ENT_QUOTES));
    }

    public function testPriceInFrancsStaysFixedAndItsDollarValueFollowsTheRate(): void
    {
        $id = $this->product();
        $price = fn (): array => array_values($this->row('SELECT price, price_currency, price_amount FROM products WHERE id = :id', ['id' => $id]));
        self::assertSame(['0.178571', 'CDF', '500.00'], $price());
        $usd = $this->product(['price' => '4.10', 'price_currency' => 'USD']);
        $this->newRate(2500);
        self::assertSame(['0.200000', 'CDF', '500.00'], $price());
        self::assertSame('4.100000', $this->value('SELECT price FROM products WHERE id = :id', ['id' => $usd]));

        // Modifié sans dire la monnaie : elle ne change pas. En dollars : plus de prix en francs.
        $service = $this->service($this->admin, ProductService::class);
        $service->update($id, ['sku' => 'PX-A', 'name' => 'Savon', 'unit' => 'pièce', 'price' => '1000', 'is_active' => '1']);
        self::assertSame(['0.400000', 'CDF', '1000.00'], $price());
        $page = self::text($this->http($this->sessionFor($this->admin), 'GET', "/products/$id")->body);
        self::assertStringContainsString('1 000 FC = 0,40 $', $page);
        self::assertStringContainsString('name="price_currency"', $this->http($this->sessionFor($this->admin), 'GET', "/products/$id/edit")->body);
        $service->update($id, ['sku' => 'PX-A', 'name' => 'Savon', 'unit' => 'pièce', 'price' => '2', 'price_currency' => 'USD', 'is_active' => '1']);
        self::assertSame(['2.000000', 'USD', null], $price());
        // Euro sans taux : refusé.
        self::assertSame(422, $this->http($this->sessionFor($this->admin), 'POST', "/products/$id", ['name' => 'Savon', 'unit' => 'pièce', 'price' => '2', 'price_currency' => 'EUR', 'is_active' => '1'], self::AJAX)->status);
        // Coût en francs : gardé en dollars, au taux du jour.
        self::assertSame('2.0000', $this->value('SELECT cost FROM products WHERE id = :id', ['id' => $this->product(['cost' => '5000', 'cost_currency' => 'CDF'])]));
        self::assertSame('5.0000', $this->value('SELECT cost FROM products WHERE id = :id', ['id' => $this->product(['cost' => '5'])]));
    }

    public function testInvoiceFreezesPriceAndRate(): void
    {
        $this->db->insert("INSERT INTO treasury_accounts (site_id, code, name, kind, currency, opening_balance, opened_on, balance) VALUES (1, 'KCDF', 'Caisse FC', 'cash', 'CDF', 0, :d, 0)", ['d' => date('Y-m-d', strtotime('-30 days'))]);
        $product = $this->product();
        $this->stock($product);
        $customer = $this->customer();
        $service = $this->service($this->admin, ReservationService::class);
        $session = $this->sessionFor($this->admin);
        $form = $this->http($session, 'GET', "/reservations/create?product_id=$product")->body;
        self::assertStringContainsString('"price_amount":500', $form);

        // 100 × 500 FC = 50 000 FC = 17,86 $, et non 18 $ ; le client paie exactement 50 000 FC.
        $id = $service->create(['customer_id' => $customer, 'warehouse_id' => 1, 'reserved_on' => $this->today, 'lines' => [$product => ['quantity' => '100']]]);
        self::assertSame('17.86', $this->value('SELECT total FROM reservations WHERE id = :id', ['id' => $id]));
        $line = fn (int $r): array => array_values($this->row('SELECT unit_price, price_currency, price_amount, price_rate FROM reservation_lines WHERE reservation_id = :r', ['r' => $r]));
        self::assertSame(['0.178571', 'CDF', '500.00', '2800.000000'], $line($id));
        $invoice = (int) $this->value('SELECT id FROM invoices WHERE reservation_id = :r', ['r' => $id]);
        $page = self::text($this->http($session, 'GET', "/invoices/$invoice")->body);
        self::assertStringContainsString('500 FC 1 $ = 2 800 FC', $page);
        self::assertStringContainsString('Au taux de la facture 50 000 FC', $page);
        $service->pay($id, ['currency' => 'CDF', 'method' => 'cash']);
        self::assertSame('50000.00', $this->value("SELECT balance FROM treasury_accounts WHERE code = 'KCDF'"));
        self::assertNotNull($this->value('SELECT paid_on FROM reservations WHERE id = :id', ['id' => $id]));

        // Nouveau taux : la facture ne bouge pas ; corriger son prix garde son taux.
        $this->newRate(2500);
        self::assertSame(['0.178571', 'CDF', '500.00', '2800.000000'], $line($id));
        $lineId = (int) $this->value('SELECT id FROM reservation_lines WHERE reservation_id = :r', ['r' => $id]);
        self::assertSame(302, $this->http($session, 'POST', "/invoices/$invoice", ['lines' => [$lineId => ['unit_price' => '560', 'discount' => '']]])->status);
        self::assertSame(['0.200000', 'CDF', '560.00', '2800.000000'], $line($id));
        self::assertSame('20.00', $this->value('SELECT total FROM reservations WHERE id = :id', ['id' => $id]));

        // Prix saisi dans la monnaie choisie ; sans monnaie, en dollars. Avant le premier taux : refusé.
        $service = $this->service($this->admin, ReservationService::class);
        $sale = fn (array $l, string $day): int => $service->create(['customer_id' => $customer, 'warehouse_id' => 1, 'reserved_on' => $day, 'lines' => [$product => $l + ['quantity' => '1']]]);
        self::assertSame(['1.000000', 'CDF', '2500.00', '2500.000000'], $line($sale(['unit_price' => '2500', 'price_currency' => 'CDF'], $this->today)));
        self::assertSame(['3.000000', 'USD', null, null], $line($sale(['unit_price' => '3'], $this->today)));
        $this->expectException(\App\Core\ValidationException::class);
        $sale([], date('Y-m-d', strtotime('-40 days')));
    }

    public function testCostsInFrancs(): void
    {
        $session = $this->sessionFor($this->admin);
        $product = $this->product();
        $supplier = $this->db->insert("INSERT INTO suppliers (name, is_active) VALUES ('Usine', 1)");
        $id = $this->service($this->admin, PurchaseService::class)->create(['supplier_id' => $supplier, 'warehouse_id' => 1, 'ordered_on' => $this->today, 'currency' => 'CDF',
            'lines' => [$product => ['quantity' => '100', 'unit_cost' => '280']]]);
        self::assertSame(['10.00', 'CDF', '2800.000000'], array_values($this->row('SELECT total, currency, rate FROM purchase_orders WHERE id = :id', ['id' => $id])));
        // Reçue après un changement de taux : au coût de la commande.
        $this->newRate(2500);
        $line = (int) $this->value('SELECT id FROM purchase_order_lines WHERE order_id = :o', ['o' => $id]);
        self::assertSame(302, $this->http($session, 'POST', "/purchases/$id/receive", ['received_on' => $this->today, 'lines' => [$line => '100']])->status);
        self::assertSame('0.1000', $this->value('SELECT cost FROM products WHERE id = :id', ['id' => $product]));
        self::assertSame('10.00', $this->value('SELECT received_value FROM purchase_orders WHERE id = :id', ['id' => $id]));
        $page = self::text($this->http($session, 'GET', "/purchases/$id")->body);
        self::assertStringContainsString('280 FC', $page);
        self::assertStringContainsString('1 $ = 2 800 FC 28 000 FC', $page);

        // Entrée directe à 750 FC (0,30 $) : coût moyen (100 × 0,10 + 100 × 0,30) / 200 = 0,20 $.
        $movement = $this->stock($product, '100', ['unit_cost' => '750', 'cost_currency' => 'CDF']);
        self::assertSame(['0.3000', 'CDF', '750.0000'], array_values($this->row('SELECT unit_cost, cost_currency, cost_amount FROM stock_movements WHERE id = :id', ['id' => $movement])));
        self::assertSame('0.2000', $this->value('SELECT cost FROM products WHERE id = :id', ['id' => $product]));
        self::assertStringContainsString('750 FC', self::text($this->http($session, 'GET', '/vouchers/' . $this->value('SELECT voucher_id FROM stock_movements WHERE id = :id', ['id' => $movement]))->body));

        // Le magasinier ne voit ni prix ni coût, dans aucune monnaie.
        $clerk = $this->sessionFor($this->createUser('clerk'));
        foreach (['/products/data?draw=1&start=0&length=10', '/movements/data?draw=1&start=0&length=10', "/products/$product/summary"] as $path) {
            $json = $this->http($clerk, 'GET', $path);
            self::assertSame(200, $json->status, $path);
            self::assertDoesNotMatchRegularExpression('/"(price|cost)_(amount|currency)"/', $json->body, $path);
        }
        $this->customer();
        foreach (['/movements/create', '/purchases/create', '/products/create', "/reservations/create?product_id=$product"] as $path) {
            self::assertStringContainsString('data-fx-rates', $this->http($session, 'GET', $path)->body, $path);
        }
    }
}
