<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Services\ReservationService;
use App\Services\StockService;
use Tests\DatabaseTestCase;

/** Trésorerie : encaissement automatique, dépense, recette, virement, clôture de caisse, rapports et droits. */
final class TreasuryFlowTest extends DatabaseTestCase
{
    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    private int $cash;
    private int $momo;
    private int $bank;
    private string $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = date('Y-m-d');
        $opened = date('Y-m-d', strtotime('-60 days'));
        $account = fn (string $code, string $kind, float $opening): int => $this->db->insert(
            'INSERT INTO treasury_accounts (site_id, code, name, kind, opening_balance, opened_on, balance) VALUES (1, :c, :n, :k, :o, :d, :o2)',
            ['c' => $code, 'n' => $code . ' test', 'k' => $kind, 'o' => $opening, 'o2' => $opening, 'd' => $opened]
        );
        $this->cash = $account('CAISSE', 'cash', 1000);
        $this->momo = $account('MOMO', 'mobile', 0);
        $this->bank = $account('BANQUE', 'bank', 0);
    }

    private function balance(int $account): float
    {
        return (float) $this->value('SELECT balance FROM treasury_accounts WHERE id = :id', ['id' => $account]);
    }

    public function testCustomerPaymentEntersTheAccountOfItsMethod(): void
    {
        $admin = $this->createUser('admin');
        $product = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('ART-T1', 'Savon', 'bidon', 2, 5)");
        $this->service($admin, StockService::class)->record(['type' => 'in', 'product_id' => $product, 'quantity' => '10', 'reason' => 'purchase', 'warehouse_id' => 1, 'moved_on' => $this->today]);
        $customer = $this->db->insert("INSERT INTO customers (name, is_active) VALUES ('Hôtel Test', 1)");
        $id = $this->service($admin, ReservationService::class)->create(['customer_id' => $customer, 'product_id' => $product, 'warehouse_id' => 1, 'quantity' => '4', 'unit_price' => '5', 'reserved_on' => $this->today]);

        $session = $this->sessionFor($admin);
        self::assertSame(302, $this->http($session, 'POST', "/reservations/$id/pay", ['amount' => '10', 'method' => 'mobile', 'paid_on' => $this->today])->status);

        $m = $this->row('SELECT account_id, type, category, amount, balance_after, reservation_id, counterpart, payment_id FROM treasury_movements');
        self::assertSame([$this->momo, 'in', 'customer_payment', '10.00', '10.00', $id, 'Hôtel Test'],
            [(int) $m['account_id'], $m['type'], $m['category'], $m['amount'], $m['balance_after'], (int) $m['reservation_id'], $m['counterpart']]);
        self::assertSame((int) $this->value('SELECT id FROM reservation_payments'), (int) $m['payment_id']);
        self::assertSame(10.0, $this->balance($this->momo));
        self::assertSame(1000.0, $this->balance($this->cash), 'Les autres comptes ne bougent pas');
    }

    public function testTreasuryIsReadPerSiteAndMoneyCanGoToAnotherSite(): void
    {
        $this->db->execute("INSERT INTO sites (id, code, name) VALUES (2, 'LSH', 'Lubumbashi')");
        $this->db->execute("INSERT INTO warehouses (id, site_id, code, name) VALUES (2, 2, 'LS', 'Dépôt Lubumbashi')");
        $admin = $this->sessionFor($this->createUser('admin'));
        // Compte créé sur le site de Lubumbashi.
        self::assertSame(302, $this->http($admin, 'POST', '/treasury/accounts', ['site_id' => '2', 'code' => 'CLSH', 'name' => 'Caisse Lubumbashi', 'kind' => 'cash', 'opening_balance' => '200', 'opened_on' => date('Y-m-d', strtotime('-60 days')), 'is_active' => '1'])->status);
        $lsh = (int) $this->value("SELECT id FROM treasury_accounts WHERE code = 'CLSH'");
        self::assertSame(2, (int) $this->value('SELECT site_id FROM treasury_accounts WHERE id = :id', ['id' => $lsh]));

        // Financier de Lubumbashi : ne voit que ses comptes et ses mouvements.
        $fin = $this->createFinance([$lsh], 'fin-lsh@test.local');
        $this->db->execute('INSERT INTO user_sites (user_id, site_id) VALUES (:u, 2)', ['u' => $fin]);
        $finSession = $this->sessionFor($fin);
        $accounts = json_decode($this->http($finSession, 'GET', '/treasury/accounts/data?draw=1&start=0&length=50')->body, true);
        self::assertSame(['Caisse Lubumbashi'], array_column($accounts['data'], 'name'));
        self::assertSame(404, $this->http($finSession, 'GET', '/treasury/accounts/' . $this->cash)->status, 'Compte du siège invisible');
        // Pas de sortie d'un compte d'un autre site.
        self::assertSame(422, $this->http($finSession, 'POST', '/treasury', ['type' => 'out', 'account_id' => $this->cash, 'category' => 'rent', 'amount' => '5', 'moved_on' => $this->today, 'label' => 'x'], self::AJAX)->status);

        // Virement vers une caisse qu'il ne tient pas : ni proposé, ni accepté ; la Direction le fait.
        $transfer = ['type' => 'transfer', 'account_id' => $lsh, 'to_account_id' => $this->bank, 'amount' => '150', 'moved_on' => $this->today];
        $own = $this->http($finSession, 'GET', '/treasury/create?type=transfer')->body;
        self::assertStringNotContainsString('Siège', $own);
        self::assertStringNotContainsString('type=transfer', $this->http($finSession, 'GET', '/treasury')->body, 'Une seule caisse : pas de bouton Virement');
        self::assertSame(422, $this->http($finSession, 'POST', '/treasury', $transfer, self::AJAX)->status);
        // Virement de Lubumbashi vers la banque du siège : accepté, chaque site voit sa ligne.
        $form = $this->http($admin, 'GET', '/treasury/create?type=transfer')->body;
        self::assertStringContainsString('<optgroup label="Siège">', $form, 'La destination propose les comptes des autres sites');
        self::assertSame(302, $this->http($admin, 'POST', '/treasury', $transfer)->status);
        self::assertSame(50.0, $this->balance($lsh));
        self::assertSame(150.0, $this->balance($this->bank));
        $journal = json_decode($this->http($finSession, 'GET', '/treasury/data?draw=1&start=0&length=50')->body, true);
        self::assertSame(['transfer_out'], array_column($journal['data'], 'type'));
        self::assertStringContainsString('Lubumbashi → Siège', $journal['data'][0]['label']);
        $all = json_decode($this->http($admin, 'GET', '/treasury/data?draw=1&start=0&length=50')->body, true);
        self::assertSame(2, $all['recordsTotal'], 'La Direction voit les deux lignes');
        // Sélecteur du haut sur le siège : seule l'entrée du siège.
        self::assertSame(302, $this->http($admin, 'POST', '/site', ['site_id' => '1'])->status);
        $siege = json_decode($this->http($admin, 'GET', '/treasury/data?draw=1&start=0&length=50')->body, true);
        self::assertSame(['transfer_in'], array_column($siege['data'], 'type'));
        self::assertSame(1, (int) $siege['data'][0]['cross_site']);

        // Paiement d'une réservation de Lubumbashi : il entre dans la caisse de Lubumbashi.
        $product = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('ART-T9', 'Savon', 'bidon', 2, 5)");
        $this->service($this->createUser('admin'), StockService::class)->record(['type' => 'in', 'product_id' => $product, 'quantity' => '10', 'reason' => 'purchase', 'warehouse_id' => 2, 'moved_on' => $this->today]);
        $customer = $this->db->insert("INSERT INTO customers (name, is_active) VALUES ('Client LSH', 1)");
        $res = $this->service($fin, ReservationService::class)->create(['customer_id' => $customer, 'product_id' => $product, 'warehouse_id' => 2, 'quantity' => '2', 'unit_price' => '5', 'reserved_on' => $this->today]);
        self::assertSame(302, $this->http($finSession, 'POST', "/reservations/$res/pay", ['amount' => '10', 'method' => 'cash', 'paid_on' => $this->today])->status);
        self::assertSame(60.0, $this->balance($lsh));
        self::assertSame(1000.0, $this->balance($this->cash));

        // Échéance sans compte : rattachée au site de l'utilisateur.
        self::assertSame(302, $this->http($finSession, 'POST', '/treasury/planned', ['direction' => 'out', 'category' => 'rent', 'label' => 'Loyer LSH', 'amount' => '30', 'due_on' => $this->today])->status);
        self::assertSame(2, (int) $this->value("SELECT site_id FROM treasury_planned WHERE label = 'Loyer LSH'"));
    }

    public function testExpenseIncomeTransferAndCashClosing(): void
    {
        $finance = $this->sessionFor($this->createFinance());
        $year = date('Y');

        // Dépense en espèces : solde 1000 → 700, numéro TR-AAAA-0001.
        $out = ['type' => 'out', 'account_id' => $this->cash, 'category' => 'transport', 'amount' => '300', 'moved_on' => $this->today, 'label' => 'Carburant camion', 'counterpart' => 'Station'];
        self::assertSame(302, $this->http($finance, 'POST', '/treasury', $out)->status);
        self::assertSame("TR-$year-0001", $this->value('SELECT reference FROM treasury_movements'));
        self::assertSame(700.0, $this->balance($this->cash));

        // Solde insuffisant, catégorie réservée, date future : refusés, rien n'est écrit.
        $refused = $this->http($finance, 'POST', '/treasury', ['amount' => '800'] + $out, self::AJAX);
        self::assertSame(422, $refused->status);
        self::assertArrayHasKey('amount', json_decode($refused->body, true)['errors']);
        self::assertSame(422, $this->http($finance, 'POST', '/treasury', ['category' => 'customer_payment'] + $out, self::AJAX)->status);
        self::assertSame(422, $this->http($finance, 'POST', '/treasury', ['moved_on' => date('Y-m-d', strtotime('+2 days'))] + $out, self::AJAX)->status);
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM treasury_movements'));

        // Recette en banque puis virement caisse → banque : deux écritures liées.
        self::assertSame(302, $this->http($finance, 'POST', '/treasury', ['type' => 'in', 'account_id' => $this->bank, 'category' => 'capital', 'amount' => '200', 'moved_on' => $this->today, 'label' => 'Apport'])->status);
        self::assertSame(302, $this->http($finance, 'POST', '/treasury', ['type' => 'transfer', 'account_id' => $this->cash, 'to_account_id' => $this->bank, 'amount' => '100', 'moved_on' => $this->today])->status);
        self::assertSame([600.0, 300.0], [$this->balance($this->cash), $this->balance($this->bank)]);
        $legs = $this->db->fetchAll("SELECT id, type, amount, linked_id FROM treasury_movements WHERE category = 'transfer' ORDER BY id");
        self::assertSame(['transfer_out', '-100.00', 'transfer_in', '100.00'], [$legs[0]['type'], $legs[0]['amount'], $legs[1]['type'], $legs[1]['amount']]);
        self::assertSame((int) $legs[0]['id'], (int) $legs[1]['linked_id']);
        self::assertSame((int) $legs[1]['id'], (int) $legs[0]['linked_id']);
        self::assertSame(422, $this->http($finance, 'POST', '/treasury', ['type' => 'transfer', 'account_id' => $this->cash, 'to_account_id' => $this->cash, 'amount' => '1', 'moved_on' => $this->today], self::AJAX)->status);

        // Journal filtré : totaux des sorties. Fiche d'un mouvement : pas de chemin de fichier.
        $data = json_decode($this->http($finance, 'GET', '/treasury/data?draw=1&direction=out&account_id=' . $this->cash)->body, true);
        self::assertSame(2, $data['recordsFiltered']);
        self::assertSame(format_money(400), $data['totals']['out']);
        $sheet = json_decode($this->http($finance, 'GET', '/treasury/movements/' . $legs[0]['id'])->body, true);
        self::assertSame('BANQUE test', $sheet['linked_account']);
        self::assertArrayNotHasKey('proof_file', $sheet);

        // Brouillard du jour : 1000 + 0 − 400 = 600. Clôture comptée 590 : écart −10 passé en ajustement.
        $book = json_decode($this->http($finance, 'GET', '/treasury/daybook?account_id=' . $this->cash . '&day=' . $this->today)->body, true);
        self::assertSame([1000.0, 0.0, 400.0, 600.0, false], [(float) $book['opening'], (float) $book['in'], (float) $book['out'], (float) $book['expected'], $book['closed']]);
        self::assertSame(422, $this->http($finance, 'POST', '/treasury/closings', ['account_id' => $this->bank, 'counted' => '300', 'closed_on' => $this->today], self::AJAX)->status, 'Seule une caisse se clôture');
        self::assertSame(302, $this->http($finance, 'POST', '/treasury/closings', ['account_id' => $this->cash, 'counted' => '590', 'closed_on' => $this->today, 'notes' => 'Pièce manquante'])->status);
        $closing = $this->row('SELECT reference, expected, counted, difference FROM cash_closings');
        self::assertSame(["CL-$year-0001", '600.00', '590.00', '-10.00'], array_values($closing));
        self::assertSame(['adjust', 'cash_difference', '-10.00'], array_values($this->row("SELECT type, category, amount FROM treasury_movements WHERE closing_id IS NOT NULL")));
        self::assertSame(590.0, $this->balance($this->cash));

        // Journée clôturée : plus de saisie à cette date sur la caisse, ni de seconde clôture ; les autres comptes restent libres.
        self::assertArrayHasKey('moved_on', json_decode($this->http($finance, 'POST', '/treasury', ['amount' => '5'] + $out, self::AJAX)->body, true)['errors']);
        self::assertSame(422, $this->http($finance, 'POST', '/treasury/closings', ['account_id' => $this->cash, 'counted' => '590', 'closed_on' => $this->today], self::AJAX)->status);
        self::assertSame(302, $this->http($finance, 'POST', '/treasury', ['account_id' => $this->bank, 'amount' => '5'] + $out)->status);

        // Rapport : relevé par compte (début, entrées, sorties, fin) et catégories, virements exclus des catégories.
        $report = $this->http($finance, 'GET', '/treasury/journal?tab=summary&from=' . $this->today . '&to=' . $this->today);
        self::assertSame(302, $this->http($finance, 'GET', '/treasury/reports')->status, 'Ancien rapport : renvoie vers la synthèse');
        self::assertSame(200, $report->status);
        self::assertStringContainsString('CAISSE test', $report->body);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*(src=|type="application\/json"))/', $report->body, 'Aucun script inline (CSP)');
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+="/', $report->body, 'Aucun gestionnaire en ligne (CSP)');
        $statement = $this->service(null, \App\Repositories\TreasuryRepository::class)->statement($this->today, $this->today);
        $cash = array_values(array_filter($statement, fn (array $a): bool => $a['id'] === $this->cash))[0];
        self::assertSame([1000.0, 0.0, 410.0, 590.0, 3], [$cash['opening'], $cash['in'], $cash['out'], $cash['closing'], $cash['count']]);
        $categories = array_column($this->service(null, \App\Repositories\TreasuryRepository::class)->byCategory($this->today, $this->today, null), 'category');
        self::assertNotContains('transfer', $categories);

        // Chaque opération est tracée dans le journal d'activité.
        self::assertSame(7, (int) $this->value("SELECT COUNT(*) FROM activity_log WHERE entity_type IN ('treasury_movement', 'cash_closing')"));
    }

    public function testAccountsAndRights(): void
    {
        $admin = $this->sessionFor($this->createUser('admin'));
        self::assertSame(302, $this->http($admin, 'POST', '/treasury/accounts', ['code' => 'EQB', 'name' => 'Equity Bank', 'kind' => 'bank', 'opening_balance' => '50', 'opened_on' => $this->today, 'is_active' => '1'])->status);
        $id = (int) $this->value("SELECT id FROM treasury_accounts WHERE code = 'EQB'");
        self::assertSame(50.0, $this->balance($id));
        self::assertSame(422, $this->http($admin, 'POST', '/treasury/accounts', ['code' => 'EQB', 'name' => 'Doublon', 'kind' => 'bank'], self::AJAX)->status, 'Code unique');
        // Nom et numéro modifiables ; la nature et le solde ne bougent pas. Un compte qui contient de l'argent ne se désactive pas.
        self::assertSame(302, $this->http($admin, 'POST', "/treasury/accounts/$id", ['code' => 'EQB', 'name' => 'Equity', 'number' => '0012', 'kind' => 'cash', 'opening_balance' => '9', 'is_active' => '1'])->status);
        self::assertSame(['Equity', '0012', 'bank', '50.00'], array_values($this->row('SELECT name, number, kind, balance FROM treasury_accounts WHERE id = :id', ['id' => $id])));
        $refused = $this->http($admin, 'POST', "/treasury/accounts/$id", ['code' => 'EQB', 'name' => 'Equity', 'is_active' => '0'], self::AJAX);
        self::assertArrayHasKey('is_active', json_decode($refused->body, true)['errors']);
        self::assertSame(302, $this->http($admin, 'POST', '/treasury/accounts/' . $this->momo, ['code' => 'MOMO', 'name' => 'Ancien Momo', 'is_active' => '0'])->status);
        self::assertSame(0, (int) $this->value('SELECT is_active FROM treasury_accounts WHERE id = :id', ['id' => $this->momo]));

        // Compte désactivé : plus de saisie.
        $finance = $this->sessionFor($this->createFinance());
        self::assertSame(422, $this->http($finance, 'POST', '/treasury', ['type' => 'in', 'account_id' => $this->momo, 'category' => 'capital', 'amount' => '5', 'moved_on' => $this->today, 'label' => 'x'], self::AJAX)->status);

        $expect = [
            'admin' => ['/treasury' => 200, '/treasury/journal' => 200, '/treasury/create' => 200, '/treasury/accounts' => 200, '/treasury/accounts/' . $this->cash => 200,
                '/treasury/closings' => 200, '/treasury/position' => 200, '/treasury/position?days=30' => 200, '/treasury/planned' => 302, '/treasury/reports' => 302, '/treasury/journal?tab=summary' => 200],
            'finance' => ['/treasury' => 200, '/treasury/create?type=transfer' => 200, '/treasury/accounts' => 200, '/treasury/accounts/' . $this->bank => 200, '/treasury/closings' => 200,
                '/treasury/planned' => 302, '/treasury/journal?tab=summary' => 200],
            'manager' => ['/treasury' => 200, '/treasury/journal' => 200, '/treasury/data?draw=1' => 200, '/treasury/create' => 403, '/treasury/accounts' => 200, '/treasury/position' => 200,
                '/treasury/planned' => 302, '/treasury/journal?tab=summary' => 200],
            'audit' => ['/treasury' => 200, '/treasury/create' => 403, '/treasury/closings' => 200, '/treasury/journal?tab=summary' => 200, '/treasury/accounts/999' => 404],
            'clerk' => ['/treasury' => 403, '/treasury/reports' => 403, '/treasury/position' => 403, '/treasury/planned' => 403],
            'viewer' => ['/treasury' => 403],
        ];
        foreach ($expect as $role => $paths) {
            $session = $this->sessionFor($role === 'finance' ? $this->createFinance() : $this->createUser($role));
            foreach ($paths as $path => $status) {
                self::assertSame($status, $this->http($session, 'GET', $path)->status, "$role $path");
            }
        }
        $manager = $this->sessionFor($this->createUser('manager'));
        self::assertSame(403, $this->http($manager, 'POST', '/treasury', ['type' => 'out', 'account_id' => $this->cash, 'category' => 'rent', 'amount' => '1', 'label' => 'x'])->status);
        self::assertSame(403, $this->http($manager, 'POST', '/treasury/planned', ['direction' => 'out', 'category' => 'rent', 'label' => 'x', 'amount' => '1', 'due_on' => $this->today])->status);
        self::assertSame(403, $this->http($this->sessionFor($this->createUser('finance')), 'POST', '/treasury/accounts', ['code' => 'X', 'name' => 'X', 'kind' => 'bank'])->status);
        foreach (['/treasury', '/treasury/journal', '/treasury/closings', '/treasury/accounts/' . $this->cash] as $page) {
            self::assertStringNotContainsString('/treasury/create', $this->http($manager, 'GET', $page)->body, "Pas de bouton de saisie en lecture seule ($page)");
        }
        self::assertStringNotContainsString('/treasury"', $this->http($this->sessionFor($this->createUser('clerk')), 'GET', '/')->body, 'Pas de menu Trésorerie pour le magasinier');
    }
    public function testCashCountScheduleAndPosition(): void
    {
        $finance = $this->sessionFor($this->createFinance());
        $yesterday = date('Y-m-d', strtotime('-1 day'));

        // Journal de caisse d'hier : une recette saisie depuis la fenêtre, retour sur la journée.
        $back = '/treasury/closings?account_id=' . $this->cash . '&day=' . $yesterday;
        $saved = $this->http($finance, 'POST', '/treasury', ['type' => 'in', 'account_id' => $this->cash, 'moved_on' => $yesterday, 'category' => 'other_income',
            'amount' => '250', 'label' => 'Vente de cartons', 'back' => $back]);
        self::assertSame(302, $saved->status);
        self::assertStringContainsString($back, (string) ($saved->headers['Location'] ?? ''));
        // Un retour hors trésorerie est ignoré (pas de redirection ouverte).
        $other = $this->http($finance, 'POST', '/treasury', ['type' => 'out', 'account_id' => $this->cash, 'moved_on' => $yesterday, 'category' => 'transport',
            'amount' => '50', 'label' => 'Taxi', 'back' => 'https://exemple.com/']);
        self::assertStringEndsWith('/treasury', (string) ($other->headers['Location'] ?? ''));

        $page = $this->http($finance, 'GET', $back)->body;
        self::assertStringContainsString('Vente de cartons', $page);
        self::assertStringContainsString('data-count-form', $page);
        self::assertStringContainsString('name="denominations[' . \App\Domain\Treasury::denominationKey(\App\Domain\Treasury::denominations(currency_code())[0]) . ']"', $page);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*(src=|type="application\/json"))/', $page, 'Aucun script inline (CSP)');

        // Comptage par billets : 10 × 100 + 10 × 20 = 1200 pour 1200 attendus (1000 + 250 − 50) ; aucun écart. Le compté saisi est ignoré.
        self::assertSame(302, $this->http($finance, 'POST', '/treasury/closings', ['account_id' => $this->cash, 'closed_on' => $yesterday,
            'denominations' => ['100' => '10', '20' => '10', '5' => '0', '10' => ''], 'counted' => '999999'])->status);
        $closing = $this->row('SELECT counted, difference, denominations FROM cash_closings');
        self::assertSame(['1200.00', '0.00'], [$closing['counted'], $closing['difference']]);
        self::assertSame(['100' => 10, '20' => 10], json_decode($closing['denominations'], true));
        self::assertSame(0, (int) $this->value("SELECT COUNT(*) FROM treasury_movements WHERE category = 'cash_difference'"));
        $closedPage = $this->http($finance, 'GET', $back)->body;
        self::assertStringNotContainsString('data-count-form', $closedPage, 'Journée clôturée : plus de comptage');
        self::assertStringNotContainsString('data-dialog-open="dlg-in"', $closedPage, 'Journée clôturée : plus de saisie');
        // Sans date, la page s'ouvre sur le premier jour non clôturé : aujourd'hui.
        self::assertStringContainsString('value="' . $this->today . '"', $this->http($finance, 'GET', '/treasury/closings')->body);

        // Échéancier : loyer mensuel sans compte, échéance dépassée ; catégorie d'un autre sens refusée.
        $due = date('Y-m-d', strtotime('-3 days'));
        self::assertSame(302, $this->http($finance, 'POST', '/treasury/planned', ['direction' => 'out', 'category' => 'rent', 'label' => 'Loyer dépôt', 'amount' => '400',
            'due_on' => $due, 'recurrence' => 'monthly'])->status);
        self::assertSame(422, $this->http($finance, 'POST', '/treasury/planned', ['direction' => 'out', 'category' => 'capital', 'label' => 'x', 'amount' => '1', 'due_on' => $this->today], self::AJAX)->status);
        self::assertSame(302, $this->http($finance, 'POST', '/treasury/planned', ['direction' => 'in', 'category' => 'capital', 'label' => 'Apport associé', 'amount' => '500',
            'due_on' => date('Y-m-d', strtotime('+2 days')), 'account_id' => $this->bank])->status);
        $rent = (int) $this->value("SELECT id FROM treasury_planned WHERE label = 'Loyer dépôt'");

        // Position sur 7 jours : loyer en retard placé aujourd'hui, sans compte ; apport sur la banque à J+2.
        $position = $this->service(null, \App\Repositories\TreasuryRepository::class)->position(7);
        self::assertCount(7, $position['days']);
        self::assertSame(-400.0, $position['unassigned']['rows']['rent'][$this->today]);
        $bank = array_values(array_filter($position['accounts'], fn (array $a): bool => $a['id'] === $this->bank))[0];
        self::assertSame(500.0, $bank['cells'][date('Y-m-d', strtotime('+2 days'))]);
        self::assertSame(round($position['opening'] - 400 + 500, 2), $position['closing']);
        $html = $this->http($finance, 'GET', '/treasury/position')->body;
        self::assertStringContainsString('data-tree-group', $html);
        self::assertStringContainsString('Loyer', $this->http($finance, 'GET', '/treasury')->body, 'Échéances sur le tableau de bord');

        // Régler le loyer depuis la caisse : mouvement réel, échéance reliée, mois suivant créé.
        self::assertSame(422, $this->http($finance, 'POST', "/treasury/planned/$rent/settle", ['moved_on' => $this->today], self::AJAX)->status, 'Compte obligatoire au règlement');
        self::assertSame(302, $this->http($finance, 'POST', "/treasury/planned/$rent/settle", ['account_id' => $this->cash, 'moved_on' => $this->today, 'amount' => '400'])->status);
        $plan = $this->row('SELECT movement_id, settled_on FROM treasury_planned WHERE id = :id', ['id' => $rent]);
        self::assertSame(['out', 'rent', '-400.00', 'Loyer dépôt'], array_values($this->row('SELECT type, category, amount, label FROM treasury_movements WHERE id = :id', ['id' => $plan['movement_id']])));
        self::assertSame($this->today, $plan['settled_on']);
        self::assertSame(\App\Domain\Treasury::nextMonth($due), $this->value("SELECT due_on FROM treasury_planned WHERE label = 'Loyer dépôt' AND movement_id IS NULL"));
        self::assertSame(422, $this->http($finance, 'POST', "/treasury/planned/$rent/settle", ['account_id' => $this->cash], self::AJAX)->status, 'Déjà réglée');
        self::assertSame(422, $this->http($finance, 'POST', "/treasury/planned/$rent/delete", [], self::AJAX)->status, 'Une échéance réglée reste');
        $next = (int) $this->value("SELECT id FROM treasury_planned WHERE label = 'Loyer dépôt' AND movement_id IS NULL");
        self::assertSame(302, $this->http($finance, 'POST', "/treasury/planned/$next/delete")->status);
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM treasury_planned WHERE id = :id', ['id' => $next]));

        // Liquidité : détail d'un jour (fenêtre du graphique) : réel = mouvements, futur = échéances et factures.
        $today = json_decode($this->http($finance, 'GET', '/treasury/day?day=' . $this->today)->body, true);
        self::assertTrue($today['real']);
        self::assertNotEmpty($today['movements']);
        $future = json_decode($this->http($finance, 'GET', '/treasury/day?day=' . date('Y-m-d', strtotime('+1 day')))->body, true);
        self::assertFalse($future['real']);
        self::assertSame([], $future['movements']);
        self::assertSame(404, $this->http($finance, 'GET', '/treasury/day?day=x')->status);

        // Répertoire des comptes (DataTables) : filtre par nature, recherche, tri par solde, totaux pour les exports.
        $dir = json_decode($this->http($finance, 'GET', '/treasury/accounts/data?draw=1&status=active&kind=cash')->body, true);
        self::assertSame(['cash'], array_values(array_unique(array_column($dir['data'], 'kind'))));
        self::assertArrayHasKey('balance', $dir['totals']);
        self::assertSame('0', (string) $dir['totals']['bank'][0], 'Banque exclue par le filtre');
        $found = json_decode($this->http($finance, 'GET', '/treasury/accounts/data?draw=1&search%5Bvalue%5D=BANQUE')->body, true);
        self::assertSame(1, $found['recordsFiltered']);
        $sorted = json_decode($this->http($finance, 'GET', '/treasury/accounts/data?draw=1&order%5B0%5D%5Bcolumn%5D=0&order%5B0%5D%5Bdir%5D=desc&columns%5B0%5D%5Bdata%5D=balance')->body, true);
        $balances = array_map('floatval', array_column($sorted['data'], 'balance'));
        $desc = $balances;
        rsort($desc);
        self::assertSame($desc, $balances, 'Tri par solde décroissant');

        // Tableau de bord : bandeau, « À traiter », cartes de comptes et données du graphique.
        $overview = $this->http($finance, 'GET', '/treasury')->body;
        self::assertStringContainsString('td-hero', $overview);
        self::assertStringContainsString('td-todo', $overview, 'Dépense sans justificatif à traiter');
        self::assertGreaterThanOrEqual(3, substr_count($overview, 'class="td-account"'));
        preg_match('#data-liquidity-data>(.*?)</script>#s', $overview, $m);
        $chart = json_decode($m[1], true);
        self::assertCount(30, $chart['real']);
        self::assertCount(15, $chart['forecast']);
        self::assertSame(500.0, (float) $chart['forecast'][1]['in'], 'Apport attendu à J+2');
        $proofs = $this->service(null, \App\Repositories\TreasuryRepository::class)->missingProofs(7);
        self::assertSame([2, 450.0], [$proofs['count'], $proofs['amount']], 'Taxi et loyer sans justificatif');
    }
}
