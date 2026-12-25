<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Services\DataResetService;
use App\Services\ReservationService;
use App\Services\StockService;
use Tests\DatabaseTestCase;

/** Administration → Réinitialisation : dépendances, confirmation, effacement partiel ou total, accès. */
final class DataResetTest extends DatabaseTestCase
{
    public function testDependenciesAreAlwaysIncluded(): void
    {
        self::assertSame(['stock', 'sales', 'purchases', 'transfers', 'products', 'categories'], DataResetService::closure(['categories']));
        self::assertSame(['sales', 'customers'], DataResetService::closure(['customers']));
        self::assertSame(['sales', 'treasury', 'accounts'], DataResetService::closure(['accounts']));
        self::assertSame(['stock', 'sales', 'purchases', 'transfers', 'treasury', 'accounts', 'sites'], DataResetService::closure(['sites']));
        self::assertSame(['users'], DataResetService::closure(['users']));
        self::assertSame(['activity'], DataResetService::closure(['activity', 'inconnu']));
    }

    public function testSalesOnlyThenEverything(): void
    {
        $today = date('Y-m-d');
        $admin = $this->createUser('admin');
        $session = $this->sessionFor($admin);
        $product = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('ART-R1', 'Ciment', 'sac', 2, 5)");
        $this->service($admin, StockService::class)->record(['type' => 'in', 'product_id' => $product, 'quantity' => '10', 'reason' => 'purchase', 'warehouse_id' => 1, 'moved_on' => $today]);
        $customer = $this->db->insert("INSERT INTO customers (name, is_active) VALUES ('Client R', 1)");
        $account = $this->db->insert("INSERT INTO treasury_accounts (site_id, code, name, kind, opening_balance, opened_on, balance) VALUES (1, 'R1', 'Caisse', 'cash', 100, :d, 100)", ['d' => $today]);
        $this->service($admin, ReservationService::class)->create(['customer_id' => $customer, 'product_id' => $product, 'warehouse_id' => 1, 'quantity' => '4', 'unit_price' => '5', 'reserved_on' => $today]);
        $this->db->execute("INSERT INTO treasury_movements (reference, account_id, type, category, amount, balance_after, moved_on, label, created_by) VALUES ('TRS-R-1', :a, 'in', 'other', 50, 150, :d, 'Apport', :u)", ['a' => $account, 'd' => $today, 'u' => $admin]);
        $this->db->execute('UPDATE treasury_accounts SET balance = 150 WHERE id = :a', ['a' => $account]);
        self::assertSame(4.0, (float) $this->value('SELECT reserved_quantity FROM stock_levels WHERE product_id = :p', ['p' => $product]));

        // La page : cartes et compteurs.
        $page = $this->http($session, 'GET', '/settings/reset');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('data-dr-card="sales"', $page->body);

        // Mauvais mot de passe ou mot de confirmation : rien n'est effacé.
        $bad = $this->http($session, 'POST', '/settings/reset', ['blocks' => ['sales'], 'password' => 'faux', 'confirm' => t('reset.confirm_word')]);
        self::assertSame(422, $bad->status);
        $bad = $this->http($session, 'POST', '/settings/reset', ['blocks' => ['sales'], 'password' => self::PASSWORD, 'confirm' => 'oui']);
        self::assertSame(422, $bad->status);
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM reservations'));

        // Ventes seules : le stock physique reste, la réservation est libérée, la trésorerie hors ventes reste.
        $ok = $this->http($session, 'POST', '/settings/reset', ['blocks' => ['sales'], 'password' => self::PASSWORD, 'confirm' => mb_strtolower(t('reset.confirm_word'))]);
        self::assertSame(200, $ok->status);
        self::assertStringContainsString(t('reset.done'), $ok->body);
        foreach (['reservations', 'invoices', 'reservation_lines'] as $t) {
            self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM $t"), $t);
        }
        self::assertSame(10.0, (float) $this->value('SELECT quantity FROM stock_levels WHERE product_id = :p', ['p' => $product]));
        self::assertSame(0.0, (float) $this->value('SELECT reserved_quantity FROM stock_levels WHERE product_id = :p', ['p' => $product]));
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM customers'));
        self::assertSame(150.0, (float) $this->value('SELECT balance FROM treasury_accounts WHERE id = :a', ['a' => $account]));
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM activity_log WHERE action = 'delete' AND entity_type = 'settings'"));

        // Tout : il ne reste que les comptes Direction et les réglages ; la trace de l'opération est au journal.
        $clerk = $this->createUser('clerk');
        $this->db->execute('INSERT INTO user_sites (user_id, site_id) VALUES (:u, 1)', ['u' => $clerk]);
        $admins = (int) $this->value("SELECT COUNT(*) FROM users WHERE role = 'admin'");
        $this->http($session, 'POST', '/settings/reset', ['blocks' => [...DataResetService::TRANSACTIONS, ...DataResetService::REFERENCES], 'password' => self::PASSWORD, 'confirm' => t('reset.confirm_word')]);
        foreach (['products', 'customers', 'stock_movements', 'stock_levels', 'stock_vouchers', 'treasury_movements', 'treasury_accounts', 'categories', 'suppliers'] as $t) {
            self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM $t"), $t);
        }
        self::assertSame($admins, (int) $this->value('SELECT COUNT(*) FROM users'));
        self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM users WHERE role <> 'admin'"));
        foreach (['sites', 'warehouses', 'user_sites'] as $t) {
            self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM $t"), $t);
        }
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM activity_log'));
        // Le logiciel reste utilisable sans site ni dépôt : on recrée depuis les paramètres ou l'import.
        foreach (['/', '/settings/sites', '/settings/warehouses', '/settings/accounts', '/settings/import', '/products', '/products/create', '/movements/create', '/reservations/create', '/purchases/create', '/treasury', '/users', '/users/create'] as $path) {
            self::assertLessThan(500, $this->http($session, 'GET', $path)->status, $path);
        }
        $this->http($session, 'POST', '/settings/sites', ['code' => 'NEW', 'name' => 'Nouveau site']);
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM sites WHERE code = 'NEW'"));
    }

    public function testOnlyTheDirectionCanReset(): void
    {
        foreach (['manager', 'finance', 'audit', 'clerk'] as $role) {
            $session = $this->sessionFor($this->createUser($role));
            self::assertSame(403, $this->http($session, 'GET', '/settings/reset')->status, $role);
            self::assertSame(403, $this->http($session, 'POST', '/settings/reset', ['blocks' => ['activity'], 'password' => self::PASSWORD, 'confirm' => 'RÉINITIALISER'])->status, $role);
        }
        $admin = $this->sessionFor($this->createUser('admin'));
        self::assertSame(404, $this->http($admin, 'GET', '/settings/reset/backup/autre-fichier')->status);
    }
}
