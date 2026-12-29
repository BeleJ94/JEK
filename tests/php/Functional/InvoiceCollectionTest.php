<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Services\ReservationService;
use App\Services\StockService;
use Tests\DatabaseTestCase;

/** Transfert de facture pour encaissement : livrée à Lubumbashi, payée à la caisse de Kinshasa. */
final class InvoiceCollectionTest extends DatabaseTestCase
{
    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    public function testInvoiceIsSentToAnotherSiteAndCollectedThere(): void
    {
        $today = date('Y-m-d');
        $opened = date('Y-m-d', strtotime('-30 days'));
        // Site 1 « Siège » (Kinshasa) et site 2 Lubumbashi, chacun avec sa caisse.
        $this->db->execute("INSERT INTO sites (id, code, name) VALUES (2, 'LSH', 'Lubumbashi')");
        $this->db->execute("INSERT INTO warehouses (id, site_id, code, name) VALUES (2, 2, 'LS', 'Dépôt Lubumbashi')");
        $account = fn (int $site, string $code): int => $this->db->insert(
            'INSERT INTO treasury_accounts (site_id, code, name, kind, opening_balance, opened_on, balance) VALUES (:s, :c, :n, \'cash\', 0, :d, 0)',
            ['s' => $site, 'c' => $code, 'n' => 'Caisse ' . $code, 'd' => $opened]
        );
        $kin = $account(1, 'KIN1');
        $lsh = $account(2, 'LSH1');

        $admin = $this->createUser('admin');
        $product = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('ART-C1', 'Ciment', 'sac', 2, 5)");
        $this->service($admin, StockService::class)->record(['type' => 'in', 'product_id' => $product, 'quantity' => '10', 'reason' => 'purchase', 'warehouse_id' => 2, 'moved_on' => $today]);
        $customer = $this->db->insert("INSERT INTO customers (name, is_active) VALUES ('Client Kinshasa', 1)");
        $reservation = $this->service($admin, ReservationService::class)->create(['customer_id' => $customer, 'product_id' => $product, 'warehouse_id' => 2, 'quantity' => '4', 'unit_price' => '5', 'reserved_on' => $today]);
        $invoice = (int) $this->value('SELECT id FROM invoices WHERE reservation_id = :r', ['r' => $reservation]);

        // Financier de Lubumbashi et caissier de Kinshasa.
        $user = function (string $email, int $site, int $account): array {
            $id = $this->createFinance([$account], $email);
            $this->db->execute('INSERT INTO user_sites (user_id, site_id) VALUES (:u, :s)', ['u' => $id, 's' => $site]);

            return [$id, $this->sessionFor($id)];
        };
        [, $lshSession] = $user('fin-lsh@test.local', 2, $lsh);
        [, $kinSession] = $user('caisse-kin@test.local', 1, $kin);

        // Avant le transfert, Kinshasa ne voit pas la facture.
        self::assertSame(404, $this->http($kinSession, 'GET', "/invoices/$invoice")->status);
        self::assertSame(0, json_decode($this->http($kinSession, 'GET', '/invoices/data?draw=1&start=0&length=10')->body, true)['recordsFiltered']);
        // Ni dans les ventes à encaisser de sa trésorerie, où la choisir est refusé.
        $sale = ['type' => 'in', 'category' => 'sale', 'reservation_id' => (string) $reservation, 'account_id' => (string) $kin, 'amount' => '2', 'moved_on' => $today];
        self::assertStringNotContainsString('data-due=', $this->http($kinSession, 'GET', '/treasury/create?type=in')->body);
        self::assertSame(422, $this->http($kinSession, 'POST', '/treasury', $sale, self::AJAX)->status);
        // Kinshasa ne peut pas confier une facture de Lubumbashi.
        self::assertSame(404, $this->http($kinSession, 'POST', "/invoices/$invoice/collect", ['account_id' => (string) $kin], self::AJAX)->status);

        // Le Financier de Lubumbashi ne la confie pas à une caisse qu'il ne tient pas : c'est la Direction.
        self::assertStringNotContainsString('Caisse KIN1', $this->http($lshSession, 'GET', "/invoices/$invoice")->body);
        self::assertSame(422, $this->http($lshSession, 'POST', "/invoices/$invoice/collect", ['account_id' => (string) $kin], self::AJAX)->status);
        $adminSession = $this->sessionFor($admin);
        $page = $this->http($adminSession, 'GET', "/invoices/$invoice")->body;
        self::assertStringContainsString('<optgroup label="Siège">', $page);
        self::assertSame(302, $this->http($adminSession, 'POST', "/invoices/$invoice/collect", ['account_id' => (string) $kin, 'note' => 'Client passe à Kinshasa'])->status);
        self::assertSame($kin, (int) $this->value('SELECT collect_account_id FROM invoices WHERE id = :id', ['id' => $invoice]));

        // Kinshasa la voit (liste « à encaisser ici », cloche), l'ouvre et l'encaisse dans sa caisse.
        $here = json_decode($this->http($kinSession, 'GET', '/invoices/data?draw=1&start=0&length=10&collect=here')->body, true);
        self::assertSame([$invoice], array_map('intval', array_column($here['data'], 'id')));
        self::assertStringContainsString('invoices_to_collect', $this->http($kinSession, 'GET', '/notifications')->body);
        $show = $this->http($kinSession, 'GET', "/invoices/$invoice");
        self::assertSame(200, $show->status);
        self::assertStringContainsString("/invoices/$invoice/collect-pay", $show->body);
        self::assertStringNotContainsString("/invoices/$invoice/collect\"", $show->body, 'Kinshasa ne re-transfère pas');
        self::assertSame(404, $this->http($kinSession, 'GET', "/reservations/$reservation")->status, 'La réservation reste au site d\'origine');
        self::assertSame(302, $this->http($kinSession, 'POST', "/invoices/$invoice/collect-pay", ['amount' => '10', 'method' => 'cash', 'paid_on' => $today])->status);
        // Le reste passe par la recette « Vente » : le compte à qui la facture est confiée est imposé.
        self::assertStringContainsString('<option value="' . $reservation . '" data-due="10.00" data-account="' . $kin . '"', $this->http($kinSession, 'GET', '/treasury/create?type=in')->body);
        $second = $account(1, 'KIN2');
        $this->db->execute('INSERT INTO user_accounts (user_id, account_id) SELECT user_id, :b FROM user_accounts WHERE account_id = :a', ['a' => $kin, 'b' => $second]);
        self::assertSame(422, $this->http($kinSession, 'POST', '/treasury', ['account_id' => (string) $second] + $sale, self::AJAX)->status);
        self::assertSame(302, $this->http($kinSession, 'POST', '/treasury', $sale)->status);
        self::assertSame(12.0, (float) $this->value('SELECT balance FROM treasury_accounts WHERE id = :id', ['id' => $kin]));
        self::assertSame(0.0, (float) $this->value('SELECT balance FROM treasury_accounts WHERE id = :id', ['id' => $lsh]));
        self::assertSame(12.0, (float) $this->value('SELECT paid_amount FROM reservations WHERE id = :id', ['id' => $reservation]));
        // Plus que le reste à payer : refusé.
        self::assertSame(422, $this->http($kinSession, 'POST', "/invoices/$invoice/collect-pay", ['amount' => '50', 'method' => 'cash', 'paid_on' => $today], self::AJAX)->status);

        // Soldes entre sites : le Siège (Kinshasa) doit 12 à Lubumbashi ; le règlement proposé est un virement prérempli.
        $adminSession = $this->sessionFor($admin);
        $page = $this->http($adminSession, 'GET', '/treasury/sites');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('Siège doit à Lubumbashi', html_entity_decode($page->body));
        self::assertStringContainsString('to_account_id=' . $lsh, html_entity_decode($page->body));
        self::assertSame(200, $this->http($adminSession, 'GET', "/treasury/create?type=transfer&account_id=$kin&to_account_id=$lsh&amount=12.00")->status);
        self::assertSame(302, $this->http($adminSession, 'POST', '/treasury', ['type' => 'transfer', 'account_id' => $kin, 'to_account_id' => $lsh, 'amount' => '12', 'moved_on' => $today])->status);
        self::assertStringContainsString(t('treasury.sites_even'), html_entity_decode($this->http($adminSession, 'GET', '/treasury/sites')->body));
        // Le caissier de Kinshasa voit aussi la page (ses sites).
        self::assertSame(200, $this->http($kinSession, 'GET', '/treasury/sites')->status);

        // Lubumbashi reprend la facture : Kinshasa ne la voit plus et ne peut plus l'encaisser.
        self::assertSame(302, $this->http($lshSession, 'POST', "/invoices/$invoice/collect", ['account_id' => ''])->status);
        self::assertSame(404, $this->http($kinSession, 'GET', "/invoices/$invoice")->status);
        self::assertSame(404, $this->http($kinSession, 'POST', "/invoices/$invoice/collect-pay", ['amount' => '1', 'method' => 'cash'], self::AJAX)->status);
        self::assertSame(2, (int) $this->value("SELECT COUNT(*) FROM activity_log WHERE entity_type = 'invoice' AND entity_id = :id AND action = 'update'", ['id' => $invoice]));
    }

    /** Une facture partielle par versement : montant, reste, contenu figé ; aucune si la facture est réglée en une fois. */
    public function testEachPartialPaymentHasItsFrozenPartialInvoice(): void
    {
        $today = date('Y-m-d');
        $year = date('Y');
        $this->db->execute("INSERT INTO treasury_accounts (site_id, code, name, kind, opening_balance, opened_on, balance) VALUES (1, 'K1', 'Caisse K1', 'cash', 0, :d, 0)", ['d' => date('Y-m-d', strtotime('-30 days'))]);
        $admin = $this->createUser('admin');
        $session = $this->sessionFor($admin);
        $product = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('ART-P1', 'Ciment', 'sac', 2, 10)");
        $this->service($admin, StockService::class)->record(['type' => 'in', 'product_id' => $product, 'quantity' => '500', 'reason' => 'purchase', 'warehouse_id' => 1, 'moved_on' => $today]);
        $customer = $this->db->insert("INSERT INTO customers (name, is_active) VALUES ('Client Partiel', 1)");
        $create = fn (array $extra = []): int => $this->service($admin, ReservationService::class)->create($extra + ['customer_id' => $customer, 'product_id' => $product, 'warehouse_id' => 1, 'quantity' => '100', 'unit_price' => '10', 'reserved_on' => $today]);

        $r = $create();
        $pay = fn (int $id, string $amount): array => json_decode($this->http($session, 'POST', "/reservations/$id/pay", ['amount' => $amount, 'method' => 'cash', 'paid_on' => $today], self::AJAX)->body, true);
        $first = $pay($r, '400');
        $payment = (int) $this->value('SELECT MIN(id) FROM reservation_payments WHERE reservation_id = :r', ['r' => $r]);
        self::assertSame("receipt-$payment", $first['document'], 'Le document s\'ouvre dès l\'enregistrement');
        $frozen = $this->row('SELECT * FROM partial_invoices WHERE payment_id = :p', ['p' => $payment]);
        self::assertSame(["FAC-$year-0001-1", '1000.00', '0.00', '400.00', '600.00'], [$frozen['reference'], $frozen['total'], $frozen['paid_before'], $frozen['amount'], $frozen['balance']]);

        $pay($r, '350');
        // Prix modifié puis solde : les documents déjà émis ne changent pas.
        $line = (int) $this->value('SELECT id FROM reservation_lines WHERE reservation_id = :r', ['r' => $r]);
        $invoice = (int) $this->value('SELECT id FROM invoices WHERE reservation_id = :r', ['r' => $r]);
        self::assertSame(302, $this->http($session, 'POST', "/invoices/$invoice", ['lines' => [$line => ['unit_price' => '9', 'discount' => '']]])->status);
        $pay($r, '150');
        self::assertSame(["FAC-$year-0001-1", "FAC-$year-0001-2", "FAC-$year-0001-3"], array_column($this->db->fetchAll('SELECT reference FROM partial_invoices WHERE reservation_id = :r ORDER BY id', ['r' => $r]), 'reference'));
        self::assertSame(['600.00', '250.00', '0.00'], array_column($this->db->fetchAll('SELECT balance FROM partial_invoices WHERE reservation_id = :r ORDER BY id', ['r' => $r]), 'balance'));
        self::assertSame($frozen, $this->row('SELECT * FROM partial_invoices WHERE payment_id = :p', ['p' => $payment]));

        foreach (["/invoices/$invoice", "/reservations/$r"] as $page) {
            preg_match('#id="documents-pdf">(.*?)</script>#s', $this->http($session, 'GET', $page)->body, $m);
            $all = json_decode(html_entity_decode($m[1]), true);
            $receipts = array_values(array_filter($all, static fn (string $key): bool => str_starts_with($key, 'receipt-'), ARRAY_FILTER_USE_KEY));
            self::assertSame([[t('receipts.received'), format_money(400)], [t('invoices.balance'), format_money(600)]], [$receipts[0]['due'], $receipts[0]['totals'][0]]);
            self::assertSame([3, []], [count($receipts), $receipts[2]['totals']]);
            $docs = array_values(array_filter($all, static fn (string $key): bool => !str_starts_with($key, 'receipt-'), ARRAY_FILTER_USE_KEY));
            self::assertSame(['partial', 'partial', 'paid'], array_column($docs, 'state'));
            self::assertSame([t('invoices.balance'), format_money(600)], $docs[0]['due']);
            self::assertCount(1, $docs[0]['payments']['rows']);
            self::assertSame(format_money(1000), $docs[1]['lines'][0]['amount'], 'Articles et prix du jour du versement');
            self::assertCount(3, $docs[2]['payments']['rows']);
            self::assertSame(t('invoices.settled'), $docs[2]['due'][0]);
        }
        // Ni la vente ni la trésorerie ne sont comptées deux fois.
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM invoices'));
        self::assertSame(900.0, (float) $this->value('SELECT balance FROM treasury_accounts'));

        // Réglée en une fois : la facture suffit. Acompte à la réservation : facture partielle.
        $full = $create();
        self::assertStringStartsWith('receipt-', $pay($full, '1000')['document']);
        self::assertSame(3, (int) $this->value('SELECT COUNT(*) FROM partial_invoices'));
        $deposit = $create(['deposit' => '200']);
        self::assertSame(['800.00', "FAC-$year-0003-1"], array_values($this->row('SELECT balance, reference FROM partial_invoices WHERE reservation_id = :r', ['r' => $deposit])));
        self::assertSame(4, (int) $this->value('SELECT COUNT(*) FROM partial_invoices'));
        // Le magasinier ne voit aucun montant.
        self::assertStringNotContainsString("FAC-$year-0001-1", $this->http($this->sessionFor($this->createUser('clerk')), 'GET', "/reservations/$r")->body);
    }

    public function testCashierSeesOnlyTheAccountsAndInvoicesOfHisCash(): void
    {
        $today = date('Y-m-d');
        $this->db->execute("INSERT INTO sites (id, code, name) VALUES (2, 'LSH', 'Lubumbashi')");
        $this->db->execute("INSERT INTO warehouses (id, site_id, code, name) VALUES (2, 2, 'LS', 'Dépôt Lubumbashi')");
        $account = fn (int $site, string $code): int => $this->db->insert(
            'INSERT INTO treasury_accounts (site_id, code, name, kind, opening_balance, opened_on, balance) VALUES (:s, :c, :n, \'cash\', 0, :d, 0)',
            ['s' => $site, 'c' => $code, 'n' => 'Caisse ' . $code, 'd' => date('Y-m-d', strtotime('-30 days'))]
        );
        $caisse1 = $account(1, 'K1');
        $caisse2 = $account(1, 'K2');
        $lsh = $account(2, 'L1');

        // La Direction relie un caissier à la Caisse 1 (site Siège) par la fiche utilisateur.
        $admin = $this->sessionFor($this->createUser('admin'));
        $cashier = $this->createUser('finance', 'caisse1@test.local');
        $form = $this->http($admin, 'GET', "/users/$cashier/edit")->body;
        self::assertStringContainsString('name="accounts[]"', $form);
        $base = ['first_name' => 'Caisse', 'last_name' => 'Un', 'email' => 'caisse1@test.local', 'role' => 'finance', 'locale' => 'fr', 'is_active' => '1', 'sites' => ['1']];
        // Un Financier a au moins une caisse.
        $none = $this->http($admin, 'POST', "/users/$cashier", $base, self::AJAX);
        self::assertSame(422, $none->status);
        self::assertArrayHasKey('accounts', json_decode($none->body, true)['errors']);
        // Une caisse hors des sites cochés : refusée.
        self::assertSame(422, $this->http($admin, 'POST', "/users/$cashier", $base + ['accounts' => [(string) $lsh]], self::AJAX)->status);
        self::assertSame(302, $this->http($admin, 'POST', "/users/$cashier", $base + ['accounts' => [(string) $caisse1]])->status);
        self::assertSame([$caisse1], array_map('intval', array_column($this->db->fetchAll('SELECT account_id FROM user_accounts WHERE user_id = :u', ['u' => $cashier]), 'account_id')));

        $session = $this->sessionFor($cashier);
        $accounts = json_decode($this->http($session, 'GET', '/treasury/accounts/data?draw=1&start=0&length=50')->body, true);
        self::assertSame(['Caisse K1'], array_column($accounts['data'], 'name'), 'Seulement sa caisse');
        self::assertSame(404, $this->http($session, 'GET', "/treasury/accounts/$caisse2")->status);
        self::assertSame(422, $this->http($session, 'POST', '/treasury', ['type' => 'in', 'account_id' => $caisse2, 'category' => 'capital', 'amount' => '5', 'moved_on' => $today, 'label' => 'x'], self::AJAX)->status);

        // Échéances : la sienne et celle sans compte, pas celle de la Caisse 2.
        foreach ([['Loyer K1', $caisse1], ['Loyer K2', $caisse2], ['Loyer commun', '']] as [$label, $to]) {
            self::assertSame(302, $this->http($admin, 'POST', '/treasury/planned', ['direction' => 'out', 'category' => 'rent', 'label' => $label, 'amount' => '30', 'due_on' => $today, 'account_id' => (string) $to, 'site_id' => '1'])->status);
        }
        $board = $this->http($session, 'GET', '/treasury')->body;
        self::assertStringContainsString('Loyer K1', $board);
        self::assertStringContainsString('Loyer commun', $board);
        self::assertStringNotContainsString('Loyer K2', $board);
        $hidden = (int) $this->value("SELECT id FROM treasury_planned WHERE label = 'Loyer K2'");
        self::assertSame(404, $this->http($session, 'POST', "/treasury/planned/$hidden/delete")->status);

        // Deux factures de Lubumbashi : l'une confiée à la Caisse 1, l'autre à la Caisse 2.
        $product = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('ART-C2', 'Ciment', 'sac', 2, 5)");
        $adminId = $this->createUser('admin');
        $this->service($adminId, StockService::class)->record(['type' => 'in', 'product_id' => $product, 'quantity' => '10', 'reason' => 'purchase', 'warehouse_id' => 2, 'moved_on' => $today]);
        $customer = $this->db->insert("INSERT INTO customers (name, is_active) VALUES ('Client', 1)");
        $invoices = [];
        foreach ([$caisse1, $caisse2] as $to) {
            $r = $this->service($adminId, ReservationService::class)->create(['customer_id' => $customer, 'product_id' => $product, 'warehouse_id' => 2, 'quantity' => '1', 'unit_price' => '5', 'reserved_on' => $today]);
            $inv = (int) $this->value('SELECT id FROM invoices WHERE reservation_id = :r', ['r' => $r]);
            self::assertSame(302, $this->http($admin, 'POST', "/invoices/$inv/collect", ['account_id' => (string) $to])->status);
            $invoices[$to] = $inv;
        }
        $list = json_decode($this->http($session, 'GET', '/invoices/data?draw=1&start=0&length=10&collect=here')->body, true);
        self::assertSame([$invoices[$caisse1]], array_map('intval', array_column($list['data'], 'id')), 'Seulement la facture confiée à sa caisse');
        self::assertSame(404, $this->http($session, 'GET', '/invoices/' . $invoices[$caisse2])->status);
        self::assertSame(404, $this->http($session, 'POST', '/invoices/' . $invoices[$caisse2] . '/collect-pay', ['amount' => '1', 'method' => 'cash'], self::AJAX)->status);
        self::assertSame(302, $this->http($session, 'POST', '/invoices/' . $invoices[$caisse1] . '/collect-pay', ['amount' => '5', 'method' => 'cash', 'paid_on' => $today])->status);
        self::assertSame(5.0, (float) $this->value('SELECT balance FROM treasury_accounts WHERE id = :id', ['id' => $caisse1]));

        // Soldes entre sites : l'encaissement de sa caisse, pas celui de la Caisse 2.
        self::assertSame(302, $this->http($admin, 'POST', '/invoices/' . $invoices[$caisse2] . '/collect-pay', ['amount' => '3', 'method' => 'cash', 'paid_on' => $today])->status);
        $sites = $this->http($session, 'GET', '/treasury/sites')->body;
        self::assertStringContainsString('Caisse K1', $sites);
        self::assertStringNotContainsString('Caisse K2', $sites);
        self::assertStringContainsString('Caisse K2', $this->http($admin, 'GET', '/treasury/sites')->body);

        // Sans caisse (compte supprimé) : aucun compte, jamais tous.
        $empty = json_decode($this->http($this->sessionFor($this->createFinance([])), 'GET', '/treasury/accounts/data?draw=1&start=0&length=50')->body, true);
        self::assertSame([], $empty['data']);
    }
}
