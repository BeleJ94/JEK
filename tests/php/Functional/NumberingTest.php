<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Services\ReservationService;
use App\Services\StockService;
use Tests\DatabaseTestCase;

/** Préfixe de site sur les numéros : réglage, compteur par site, anciens numéros inchangés. */
final class NumberingTest extends DatabaseTestCase
{
    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    public function testDocumentsCarryTheSiteCodeOnceEnabled(): void
    {
        $today = date('Y-m-d');
        $year = date('Y');
        $admin = $this->createUser('admin');
        $session = $this->sessionFor($admin);
        $this->db->execute("INSERT INTO warehouses (id, site_id, code, name) VALUES (2, 1, 'D2', 'Dépôt 2')");
        // Code de site : lettres et chiffres seulement.
        self::assertSame(422, $this->http($session, 'POST', '/settings/sites', ['code' => 'L-SH', 'name' => 'Lubumbashi', 'is_active' => '1'], self::AJAX)->status);
        self::assertSame(302, $this->http($session, 'POST', '/settings/sites', ['code' => 'lsh', 'name' => 'Lubumbashi', 'is_active' => '1'])->status);
        $lsh = (int) $this->value("SELECT id FROM sites WHERE code = 'LSH'");
        $this->db->execute('UPDATE warehouses SET site_id = :s WHERE id = 2', ['s' => $lsh]);

        $product = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('ART-N1', 'Savon', 'pièce', 2, 5)");
        $stock = fn (int $warehouse) => $this->service($admin, StockService::class)->record(['type' => 'in', 'product_id' => $product, 'quantity' => '10', 'reason' => 'purchase', 'warehouse_id' => $warehouse, 'moved_on' => $today]);
        $customer = $this->db->insert("INSERT INTO customers (name, is_active) VALUES ('Client', 1)");
        $reserve = fn (int $warehouse): int => $this->service($admin, ReservationService::class)->create(['customer_id' => $customer, 'product_id' => $product, 'warehouse_id' => $warehouse, 'quantity' => '1', 'unit_price' => '5', 'reserved_on' => $today]);
        $ref = fn (string $table): string => (string) $this->value("SELECT reference FROM $table ORDER BY id DESC LIMIT 1");

        // Réglage inactif : numérotation habituelle.
        $stock(1);
        self::assertSame("BE-$year-0001", $ref('stock_vouchers'));
        $reserve(1);
        self::assertSame("FAC-$year-0001", $ref('invoices'));

        // Réglage actif (Paramètres) : code du site et compteur par site.
        self::assertStringContainsString('name="site_prefix"', $this->http($session, 'GET', '/settings/sites')->body);
        self::assertSame(302, $this->http($session, 'POST', '/settings/numbering', ['site_prefix' => '1'])->status);
        $stock(2);
        self::assertSame('MV-LSH-' . date('Ym') . '-0001', $ref('stock_movements'));
        self::assertSame("BE-LSH-$year-0001", $ref('stock_vouchers'));
        $reserve(2);
        self::assertSame("RES-LSH-$year-0001", $ref('reservations'));
        self::assertSame("FAC-LSH-$year-0001", $ref('invoices'));
        $reserve(1);
        self::assertSame("FAC-SIEGE-$year-0001", $ref('invoices'), 'Compteur propre au site');
        $reserve(2);
        self::assertSame("FAC-LSH-$year-0002", $ref('invoices'));
        self::assertSame("FAC-$year-0001", (string) $this->value('SELECT reference FROM invoices ORDER BY id LIMIT 1'), 'Ancien numéro inchangé');
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM activity_log WHERE entity_type = 'settings'"));

        // Réglage retiré : on reprend la série sans préfixe.
        self::assertSame(302, $this->http($session, 'POST', '/settings/numbering', ['site_prefix' => '0'])->status);
        $reserve(2);
        self::assertSame("FAC-$year-0002", $ref('invoices'));
    }
}
