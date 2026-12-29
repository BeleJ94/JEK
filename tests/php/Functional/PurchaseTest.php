<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Services\PurchaseService;
use Tests\DatabaseTestCase;

/** Commandes fournisseurs : commande, réceptions partielles, paiement en trésorerie, clôture, accès. */
final class PurchaseTest extends DatabaseTestCase
{
    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    public function testOrderIsReceivedInPartsAndPaid(): void
    {
        $today = date('Y-m-d');
        $admin = $this->createUser('admin');
        $supplier = $this->db->insert("INSERT INTO suppliers (name, is_active) VALUES ('Cimenterie', 1)");
        $cement = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('ART-P1', 'Ciment', 'sac', 2, 5)");
        $iron = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('ART-P2', 'Fer', 'barre', 3, 6)");
        $cash = $this->db->insert(
            "INSERT INTO treasury_accounts (site_id, code, name, kind, opening_balance, opened_on, balance) VALUES (1, 'C1', 'Caisse', 'cash', 1000, :d, 1000)",
            ['d' => date('Y-m-d', strtotime('-30 days'))]
        );

        $id = $this->service($admin, PurchaseService::class)->create([
            'supplier_id' => $supplier, 'warehouse_id' => 1, 'ordered_on' => $today, 'expected_on' => $today,
            'lines' => [$cement => ['quantity' => '10', 'unit_cost' => '4'], $iron => ['quantity' => '5', 'unit_cost' => '7']],
        ]);
        $order = $this->db->fetchOne('SELECT * FROM purchase_orders WHERE id = :id', ['id' => $id]);
        self::assertSame('open', $order['status']);
        self::assertSame(75.0, (float) $order['total']);
        self::assertStringStartsWith('CF-', $order['reference']);
        $line = fn (int $p): int => (int) $this->value('SELECT id FROM purchase_order_lines WHERE order_id = :o AND product_id = :p', ['o' => $id, 'p' => $p]);

        // Le magasinier réceptionne une partie : entrée en bon état, au coût de la commande, sur un bon d'entrée.
        $clerk = $this->createUser('clerk');
        $clerkSession = $this->sessionFor($clerk);
        $page = $this->http($clerkSession, 'GET', "/purchases/$id");
        self::assertSame(200, $page->status);
        self::assertStringContainsString('po-receive', $page->body);
        $over = $this->http($clerkSession, 'POST', "/purchases/$id/receive", ['received_on' => $today, 'lines' => [$line($cement) => '11']], self::AJAX);
        self::assertSame(422, $over->status, 'Pas plus que le reste à recevoir');
        self::assertSame(422, $this->http($clerkSession, 'POST', "/purchases/$id/receive", ['received_on' => $today, 'lines' => [$line($cement) => '0']], self::AJAX)->status);
        self::assertSame(302, $this->http($clerkSession, 'POST', "/purchases/$id/receive", ['received_on' => $today, 'document' => 'BL-9', 'lines' => [$line($cement) => '6']])->status);
        self::assertSame(6.0, (float) $this->value('SELECT SUM(quantity) FROM stock_movements WHERE product_id = :p', ['p' => $cement]));
        self::assertSame(4.0, (float) $this->value('SELECT unit_cost FROM stock_movements WHERE product_id = :p', ['p' => $cement]));
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM purchase_receipts WHERE order_id = :o AND voucher_id IS NOT NULL', ['o' => $id]));
        $order = $this->db->fetchOne('SELECT * FROM purchase_orders WHERE id = :id', ['id' => $id]);
        self::assertSame('partial', $order['status']);
        // Fiche et liste fournisseurs : la dette (valeur reçue non payée).
        $adminSession = $this->sessionFor($admin);
        self::assertStringContainsString('Reste dû à ce fournisseur', html_entity_decode($this->http($adminSession, 'GET', "/suppliers/$supplier/edit")->body));
        $list = json_decode($this->http($adminSession, 'GET', '/suppliers/data?draw=1&start=0&length=10')->body, true);
        self::assertSame(24.0, (float) $list['data'][0]['due']);
        // Fiche article : la commande en cours, avec le reste à recevoir.
        $card = $this->http($clerkSession, 'GET', "/products/$cement")->body;
        self::assertStringContainsString("/purchases/$id", $card);
        self::assertStringContainsString('Commandes en cours', $card);
        self::assertSame(24.0, (float) $order['received_value']);
        // Aucun montant dans les données du magasinier.
        $json = json_decode($this->http($clerkSession, 'GET', '/purchases/data?draw=1&start=0&length=10')->body, true);
        self::assertSame(1, $json['recordsFiltered']);
        self::assertArrayNotHasKey('total', $json['data'][0]);
        // Le magasinier ne paie pas, ne clôture pas, ne commande pas.
        self::assertSame(403, $this->http($clerkSession, 'POST', "/purchases/$id/pay", ['account_id' => (string) $cash, 'amount' => '10'], self::AJAX)->status);
        self::assertSame(403, $this->http($clerkSession, 'POST', "/purchases/$id/close", ['reason' => 'x'], self::AJAX)->status);
        self::assertSame(403, $this->http($clerkSession, 'GET', '/purchases/create')->status);

        // Le financier paie une avance, plafonnée au total commandé.
        $finance = $this->sessionFor($this->createFinance());
        self::assertSame(422, $this->http($finance, 'POST', "/purchases/$id/pay", ['account_id' => (string) $cash, 'amount' => '80', 'moved_on' => $today], self::AJAX)->status);
        self::assertSame(302, $this->http($finance, 'POST', "/purchases/$id/pay", ['account_id' => (string) $cash, 'amount' => '30', 'moved_on' => $today])->status);
        self::assertStringContainsString('Autre caisse', $this->http($this->sessionFor($this->createFinance([])), 'GET', "/purchases/$id")->body, 'Caisse d\'un autre : non nommée');
        self::assertSame(970.0, (float) $this->value('SELECT balance FROM treasury_accounts WHERE id = :id', ['id' => $cash]));
        self::assertSame(30.0, (float) $this->value('SELECT ABS(amount) FROM treasury_movements WHERE purchase_order_id = :o', ['o' => $id]));
        self::assertSame(403, $this->http($finance, 'POST', "/purchases/$id/receive", ['received_on' => $today, 'lines' => [$line($iron) => '1']], self::AJAX)->status);

        // Le reste arrive : commande reçue ; le paiement est alors plafonné à la valeur reçue.
        self::assertSame(302, $this->http($clerkSession, 'POST', "/purchases/$id/receive", ['received_on' => $today, 'lines' => [$line($cement) => '4', $line($iron) => '5']])->status);
        $order = $this->db->fetchOne('SELECT * FROM purchase_orders WHERE id = :id', ['id' => $id]);
        self::assertSame('received', $order['status']);
        self::assertSame(75.0, (float) $order['received_value']);
        self::assertSame(422, $this->http($clerkSession, 'POST', "/purchases/$id/receive", ['received_on' => $today, 'lines' => [$line($iron) => '1']], self::AJAX)->status);
        self::assertSame(422, $this->http($finance, 'POST', "/purchases/$id/pay", ['account_id' => (string) $cash, 'amount' => '46', 'moved_on' => $today], self::AJAX)->status);
        self::assertSame(302, $this->http($finance, 'POST', "/purchases/$id/pay", ['account_id' => (string) $cash, 'amount' => '45', 'moved_on' => $today])->status);
        self::assertSame(75.0, (float) $this->value('SELECT paid_amount FROM purchase_orders WHERE id = :id', ['id' => $id]));
        $due = json_decode($this->http($finance, 'GET', '/purchases/data?draw=1&start=0&length=10&due=yes')->body, true);
        self::assertSame(0, $due['recordsFiltered']);
    }

    public function testOrderIsCancelledOrClosedAndStaysInItsSite(): void
    {
        $today = date('Y-m-d');
        $admin = $this->createUser('admin');
        $supplier = $this->db->insert("INSERT INTO suppliers (name, is_active) VALUES ('Quincaillerie', 1)");
        $product = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('ART-P3', 'Clous', 'kg', 1, 2)");
        $this->db->execute("INSERT INTO sites (id, code, name) VALUES (2, 'LSH', 'Lubumbashi')");
        $this->db->execute("INSERT INTO warehouses (id, site_id, code, name) VALUES (2, 2, 'LS', 'Dépôt Lubumbashi')");
        $service = $this->service($admin, PurchaseService::class);
        $order = fn (int $warehouse): int => $service->create([
            'supplier_id' => $supplier, 'warehouse_id' => $warehouse, 'ordered_on' => $today,
            'lines' => [$product => ['quantity' => '10', 'unit_cost' => '1']],
        ]);
        $a = $order(1);
        $b = $order(1);
        $lsh = $order(2);
        $session = $this->sessionFor($admin);

        // Annulation d'une commande ouverte ; on ne réceptionne plus une commande annulée.
        self::assertSame(422, $this->http($session, 'POST', "/purchases/$a/close", ['reason' => ''], self::AJAX)->status);
        self::assertSame(302, $this->http($session, 'POST', "/purchases/$a/close", ['reason' => 'Erreur'])->status);
        self::assertSame('cancelled', $this->value('SELECT status FROM purchase_orders WHERE id = :id', ['id' => $a]));
        $lineA = (int) $this->value('SELECT id FROM purchase_order_lines WHERE order_id = :o', ['o' => $a]);
        self::assertSame(422, $this->http($session, 'POST', "/purchases/$a/receive", ['received_on' => $today, 'lines' => [$lineA => '1']], self::AJAX)->status);

        // Clôture d'une commande en partie reçue.
        $lineB = (int) $this->value('SELECT id FROM purchase_order_lines WHERE order_id = :o', ['o' => $b]);
        self::assertSame(302, $this->http($session, 'POST', "/purchases/$b/receive", ['received_on' => $today, 'lines' => [$lineB => '3']])->status);
        self::assertSame(302, $this->http($session, 'POST', "/purchases/$b/close", ['reason' => 'Rupture fournisseur'])->status);
        self::assertSame('closed', $this->value('SELECT status FROM purchase_orders WHERE id = :id', ['id' => $b]));

        // Un gestionnaire du site 1 ne voit pas la commande de Lubumbashi.
        $manager = $this->createUser('manager');
        $this->db->execute('INSERT INTO user_sites (user_id, site_id) VALUES (:u, 1)', ['u' => $manager]);
        $managerSession = $this->sessionFor($manager);
        self::assertSame(404, $this->http($managerSession, 'GET', "/purchases/$lsh")->status);
        self::assertSame(2, json_decode($this->http($managerSession, 'GET', '/purchases/data?draw=1&start=0&length=10')->body, true)['recordsFiltered']);
        self::assertSame(200, $this->http($managerSession, 'GET', '/purchases')->status);
        self::assertSame(200, $this->http($managerSession, 'GET', '/purchases/create')->status);
        self::assertSame(200, $this->http($managerSession, 'GET', "/purchases/$b")->status);
    }
}
