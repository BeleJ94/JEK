<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Repositories\TreasuryRepository;
use App\Services\PurchaseService;
use App\Services\ReservationService;
use App\Services\StockService;
use Tests\DatabaseTestCase;

/** Caisses en francs et en euros : paiements des clients, dépenses, change, clôture, totaux en dollars. */
final class CurrencyAccountTest extends DatabaseTestCase
{
    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    private int $admin;
    private int $usd;
    private int $cdf;
    private string $today;
    private string $yesterday;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = date('Y-m-d');
        $this->yesterday = date('Y-m-d', strtotime('-1 day'));
        $this->admin = $this->createUser('admin');
        $this->rate('CDF', 2800, date('Y-m-d', strtotime('-20 days')));
        $this->usd = $this->account('KUSD', 'USD', 1000);
        $this->cdf = $this->account('KCDF', 'CDF', 0);
    }

    private function rate(string $currency, float $rate, string $day): void
    {
        $this->db->insert('INSERT INTO exchange_rates (currency, rate, effective_on) VALUES (:c, :r, :d)', ['c' => $currency, 'r' => $rate, 'd' => $day]);
    }

    private function account(string $code, string $currency, float $opening): int
    {
        return $this->db->insert('INSERT INTO treasury_accounts (site_id, code, name, kind, currency, opening_balance, opened_on, balance) VALUES (1, :c, :n, \'cash\', :cur, :o, :d, :o2)',
            ['c' => $code, 'n' => 'Caisse ' . $code, 'cur' => $currency, 'o' => $opening, 'o2' => $opening, 'd' => date('Y-m-d', strtotime('-30 days'))]);
    }

    private function balance(int $account): float
    {
        return (float) $this->value('SELECT balance FROM treasury_accounts WHERE id = :id', ['id' => $account]);
    }

    /** Vente de $total dollars. */
    private function sale(string $total, array $extra = []): int
    {
        static $n = 0;
        $n++;
        $product = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES (:s, 'Savon', 'bidon', 1, 5)", ['s' => "CUR-$n"]);
        $this->service($this->admin, StockService::class)->record(['type' => 'in', 'product_id' => $product, 'quantity' => '10', 'reason' => 'purchase', 'warehouse_id' => 1, 'moved_on' => $this->yesterday]);
        $customer = $this->db->insert('INSERT INTO customers (name, is_active) VALUES (:n, 1)', ['n' => "Client $n"]);

        return $this->service($this->admin, ReservationService::class)->create($extra + ['customer_id' => $customer, 'product_id' => $product, 'warehouse_id' => 1, 'quantity' => '1', 'unit_price' => $total, 'reserved_on' => $this->yesterday]);
    }

    private static function text(string $html): string
    {
        return (string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES));
    }

    public function testInvoicePaidInFrancsAndDollars(): void
    {
        $session = $this->sessionFor($this->admin);
        $id = $this->sale('100');
        $page = $this->http($session, 'GET', "/reservations/$id")->body;
        self::assertStringContainsString('<option value="CDF"', $page);
        self::assertStringNotContainsString('<option value="EUR"', $page, 'Pas de caisse en euros');

        // 140 000 FC à 2 800 = 50 $ : la caisse reçoit des francs, la facture baisse en dollars.
        self::assertSame(302, $this->http($session, 'POST', "/reservations/$id/pay", ['amount' => '140 000', 'currency' => 'CDF', 'method' => 'cash', 'paid_on' => $this->today])->status);
        self::assertSame([140000.0, 1000.0], [$this->balance($this->cdf), $this->balance($this->usd)]);
        self::assertSame('50.00', $this->value('SELECT paid_amount FROM reservations WHERE id = :id', ['id' => $id]));
        self::assertSame(['50.00', 'CDF', '140000.00', '2800.000000'], array_values($this->row('SELECT amount, currency, received, rate FROM reservation_payments')));
        self::assertSame(['140000.00', '50.00', '2800.000000'], array_values($this->row('SELECT amount, amount_usd, rate FROM treasury_movements')));

        // Un nouveau taux ne change pas le versement déjà fait, seulement le suivant.
        $this->rate('CDF', 2500, $this->today);
        $page = self::text($this->http($session, 'GET', "/reservations/$id")->body);
        self::assertStringContainsString('140 000 FC · 1 $ = 2 800 FC', $page);
        // Trop : refusé, avec le maximum dans les deux monnaies. Caisse absente en euros : refusé.
        $refused = $this->http($session, 'POST', "/reservations/$id/pay", ['amount' => '130000', 'currency' => 'CDF', 'paid_on' => $this->today], self::AJAX);
        self::assertSame(422, $refused->status);
        self::assertStringContainsString('125 000 FC', self::text(json_encode(json_decode($refused->body, true)['errors'], JSON_UNESCAPED_UNICODE)));
        $this->rate('EUR', 1.25, $this->today);
        self::assertSame(422, $this->http($session, 'POST', "/reservations/$id/pay", ['amount' => '8', 'currency' => 'EUR', 'paid_on' => $this->today], self::AJAX)->status);
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM reservation_payments'), 'Un refus n\'enregistre rien');

        // Même facture : 20 $ en dollars, puis le reste (30 $) en francs au nouveau taux.
        $this->http($session, 'POST', "/reservations/$id/pay", ['amount' => '20', 'method' => 'cash', 'paid_on' => $this->today]);
        $this->http($session, 'POST', "/reservations/$id/pay", ['currency' => 'CDF', 'method' => 'cash', 'paid_on' => $this->today]);
        self::assertSame([215000.0, 1020.0], [$this->balance($this->cdf), $this->balance($this->usd)]);
        self::assertNotNull($this->value('SELECT paid_on FROM reservations WHERE id = :id', ['id' => $id]));

        // Documents : somme remise et taux.
        $invoice = (int) $this->value('SELECT id FROM invoices WHERE reservation_id = :r', ['r' => $id]);
        $page = self::text(str_replace('\u00a0', ' ', $this->http($session, 'GET', "/invoices/$invoice")->body));
        self::assertStringContainsString('75 000 FC · 1 $ = 2 500 FC', $page);
    }

    public function testRoundingSettlesTheInvoiceAndDepositCanBeInFrancs(): void
    {
        $session = $this->sessionFor($this->admin);
        // 3,33 $ = 9 324 FC ; le client donne 9 350 FC (3,34 $) : la facture est soldée, la caisse garde les 9 350.
        $id = $this->sale('3.33');
        self::assertSame(302, $this->http($session, 'POST', "/reservations/$id/pay", ['amount' => '9350', 'currency' => 'CDF', 'paid_on' => $this->today])->status);
        self::assertSame('3.33', $this->value('SELECT paid_amount FROM reservations WHERE id = :id', ['id' => $id]));
        self::assertSame(9350.0, $this->balance($this->cdf));
        // Quelques francs ne règlent rien.
        $id = $this->sale('10');
        self::assertSame(422, $this->http($session, 'POST', "/reservations/$id/pay", ['amount' => '5', 'currency' => 'CDF', 'paid_on' => $this->today], self::AJAX)->status);
        // Avant le premier taux : refusé.
        self::assertSame(422, $this->http($session, 'POST', "/reservations/$id/pay", ['amount' => '2800', 'currency' => 'CDF', 'paid_on' => date('Y-m-d', strtotime('-25 days'))], self::AJAX)->status);
        // Acompte en francs, puis vente payée en totalité en francs.
        $id = $this->sale('10', ['deposit' => '14000', 'deposit_currency' => 'CDF']);
        self::assertSame('5.00', $this->value('SELECT paid_amount FROM reservations WHERE id = :id', ['id' => $id]));
        $this->sale('10', ['paid' => '1', 'deposit_currency' => 'CDF']);
        self::assertSame(9350.0 + 14000 + 28000, $this->balance($this->cdf));
    }

    public function testSupplierPaidInFrancs(): void
    {
        $session = $this->sessionFor($this->admin);
        $this->db->execute('UPDATE treasury_accounts SET balance = 500000, opening_balance = 500000 WHERE id = :id', ['id' => $this->cdf]);
        $supplier = $this->db->insert("INSERT INTO suppliers (name, is_active) VALUES ('Cimenterie', 1)");
        $product = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('CUR-P', 'Ciment', 'sac', 2, 5)");
        $id = $this->service($this->admin, PurchaseService::class)->create(['supplier_id' => $supplier, 'warehouse_id' => 1, 'ordered_on' => $this->today, 'expected_on' => $this->today,
            'lines' => [$product => ['quantity' => '10', 'unit_cost' => '10']]]);
        $pay = fn (string $amount): int => $this->http($session, 'POST', "/purchases/$id/pay", ['account_id' => (string) $this->cdf, 'amount' => $amount, 'moved_on' => $this->today], self::AJAX)->status;

        self::assertSame(422, $pay('300000'), 'Plus que le total de la commande (280 000 FC)');
        self::assertSame(302, $pay('140000'));
        self::assertSame(360000.0, $this->balance($this->cdf));
        self::assertSame('50.00', $this->value('SELECT paid_amount FROM purchase_orders WHERE id = :id', ['id' => $id]));
        self::assertSame(['-140000.00', '-50.00', '2800.000000'], array_values($this->row('SELECT amount, amount_usd, rate FROM treasury_movements')));
        self::assertStringContainsString('140 000 FC · 1 $ = 2 800 FC', self::text($this->http($session, 'GET', "/purchases/$id")->body));
    }

    public function testExpenseExchangeAndTotalsInDollars(): void
    {
        $session = $this->sessionFor($this->admin);
        $post = fn (array $body): int => $this->http($session, 'POST', '/treasury', $body + ['moved_on' => $this->today], self::AJAX)->status;
        // Change : 100 $ contre 285 000 FC (taux du bureau de change : 2 850).
        $exchange = ['type' => 'transfer', 'account_id' => $this->usd, 'to_account_id' => $this->cdf, 'amount' => '100'];
        self::assertSame(422, $post($exchange + ['received' => '28500']), 'Un zéro oublié est refusé');
        self::assertSame(200, $post($exchange + ['received' => '285000']));
        self::assertSame([900.0, 285000.0], [$this->balance($this->usd), $this->balance($this->cdf)]);
        self::assertSame([['-100.00', '-100.00', null], ['285000.00', '100.00', '2850.000000']],
            array_map('array_values', $this->db->fetchAll('SELECT amount, amount_usd, rate FROM treasury_movements ORDER BY id')));
        // Dans l'autre sens, sans somme saisie : au taux du jour.
        self::assertSame(200, $post(['type' => 'transfer', 'account_id' => $this->cdf, 'to_account_id' => $this->usd, 'amount' => '28000']));
        self::assertSame([910.0, 257000.0], [$this->balance($this->usd), $this->balance($this->cdf)]);

        // Dépense en francs ; solde insuffisant annoncé en francs.
        $rent = ['type' => 'out', 'account_id' => $this->cdf, 'category' => 'rent', 'label' => 'Loyer'];
        self::assertSame(200, $post($rent + ['amount' => '56000']));
        self::assertSame('-20.00', $this->value("SELECT amount_usd FROM treasury_movements WHERE category = 'rent'"));
        $refused = $this->http($session, 'POST', '/treasury', $rent + ['amount' => '900000', 'moved_on' => $this->today], self::AJAX);
        self::assertStringContainsString('201 000 FC', self::text(json_encode(json_decode($refused->body, true)['errors'], JSON_UNESCAPED_UNICODE)));

        // Totaux en dollars : 910 + 201 000 / 2 800 = 981,79 ; un compte se lit dans sa monnaie.
        $get = fn (string $path): array => json_decode($this->http($session, 'GET', $path)->body, true);
        $accounts = $get('/treasury/accounts/data?draw=1&start=0&length=50');
        self::assertSame('981,79 $', self::text($accounts['totals']['balance']));
        self::assertSame('20,00 $', self::text($get('/treasury/data?draw=1&start=0&length=50&category=rent')['totals']['out']));
        self::assertSame('56 000 FC', self::text($get("/treasury/data?draw=1&start=0&length=50&category=rent&account_id={$this->cdf}")['totals']['out']));
        $repo = $this->service($this->admin, TreasuryRepository::class);
        $daily = $repo->dailyBalances(5);
        self::assertSame(981.79, end($daily)['balance']);
        self::assertSame(1000.0, $daily[0]['balance']);
        $position = $repo->position(7);
        self::assertSame([981.79, 1000.0], [round($position['closing'], 2), $position['opening']]);

        // Le taux change : le solde vaut plus de dollars, les opérations gardent leur valeur ; l'écart de change est montré.
        $this->rate('CDF', 2000, $this->today);
        self::assertSame('1 010,50 $', self::text($get('/treasury/accounts/data?draw=1&start=0&length=50')['totals']['balance']));
        self::assertSame('20,00 $', self::text($get('/treasury/data?draw=1&start=0&length=50&category=rent')['totals']['out']));
        self::assertStringContainsString('Écart de change : +30,50 $', self::text($this->http($session, 'GET', '/treasury/journal?tab=summary')->body));
        foreach (['/treasury', '/treasury/position', '/treasury/journal?tab=summary&account_id=' . $this->cdf, '/treasury/accounts', '/treasury/accounts/' . $this->cdf, '/treasury/sites', '/settings/accounts',
            '/treasury/create?type=transfer', '/treasury/create?type=out&account_id=' . $this->cdf, '/treasury/closings?account_id=' . $this->cdf, '/treasury/day?day=' . $this->today] as $path) {
            self::assertSame(200, $this->http($session, 'GET', $path)->status, $path);
        }
        self::assertStringContainsString('201 000 FC', self::text($this->http($session, 'GET', '/treasury/accounts/' . $this->cdf)->body));
    }

    public function testClosingCountsTheNotesOfTheAccount(): void
    {
        $session = $this->sessionFor($this->admin);
        $account = $this->account('K2', 'CDF', 50000);
        $page = $this->http($session, 'GET', "/treasury/closings?account_id=$account")->body;
        self::assertStringContainsString('denominations[20000]', $page);
        self::assertStringNotContainsString('denominations[0.25]', $page);
        // 2 × 20 000 + 9 × 1 000 = 49 000 FC : il manque 1 000 FC.
        self::assertSame(302, $this->http($session, 'POST', '/treasury/closings', ['account_id' => $account, 'closed_on' => $this->today, 'denominations' => ['20000' => '2', '1000' => '9'], 'notes' => 'Manquant'])->status);
        self::assertSame(['49000.00', '-1000.00'], array_values($this->row('SELECT counted, difference FROM cash_closings')));
        self::assertSame(['-1000.00', '-0.36'], array_values($this->row('SELECT amount, amount_usd FROM treasury_movements')));
        self::assertSame(49000.0, $this->balance($account));
    }

    public function testAccountCurrencyIsFixedAndPlannedItemsAreConverted(): void
    {
        $session = $this->sessionFor($this->admin);
        $new = ['site_id' => '1', 'code' => 'eur1', 'name' => 'Banque euros', 'kind' => 'bank', 'currency' => 'EUR', 'opening_balance' => '100', 'opened_on' => $this->yesterday, 'is_active' => '1'];
        self::assertSame(422, $this->http($session, 'POST', '/treasury/accounts', $new, self::AJAX)->status, 'Pas encore de taux en euros');
        $this->rate('EUR', 1.25, $this->yesterday);
        self::assertSame(200, $this->http($session, 'POST', '/treasury/accounts', $new, self::AJAX)->status);
        $eur = (int) $this->value("SELECT id FROM treasury_accounts WHERE code = 'EUR1' AND currency = 'EUR'");
        self::assertSame(422, $this->http($session, 'POST', "/treasury/accounts/$eur", ['currency' => 'USD'] + $new, self::AJAX)->status);

        // Échéance de 280 000 FC, réglée depuis la caisse en dollars : 100 $.
        $plan = ['direction' => 'out', 'category' => 'rent', 'label' => 'Loyer', 'amount' => '280000', 'currency' => 'CDF', 'due_on' => $this->today];
        self::assertSame(422, $this->http($session, 'POST', '/treasury/planned', $plan + ['account_id' => $this->usd], self::AJAX)->status, 'La monnaie doit être celle du compte');
        self::assertSame(200, $this->http($session, 'POST', '/treasury/planned', $plan, self::AJAX)->status);
        self::assertSame(100.0, $this->service($this->admin, TreasuryRepository::class)->openPlanned($this->today)[0]['amount_usd']);
        $id = (int) $this->value('SELECT id FROM treasury_planned');
        self::assertSame(200, $this->http($session, 'POST', "/treasury/planned/$id/settle", ['account_id' => $this->usd, 'moved_on' => $this->today], self::AJAX)->status);
        self::assertSame(900.0, $this->balance($this->usd));
    }

    /** Ce que le client doit payer dans chaque monnaie, et ce qui manque pour encaisser dans les autres. */
    public function testCustomerAmountIsSimulatedInEveryCurrency(): void
    {
        $session = $this->sessionFor($this->admin);
        $id = $this->sale('100');
        $invoice = (int) $this->value('SELECT id FROM invoices WHERE reservation_id = :r', ['r' => $id]);
        $page = $this->http($session, 'GET', "/reservations/$id")->body;
        self::assertStringContainsString('data-fx-pick="CDF"', $page);
        self::assertStringNotContainsString('data-fx-pick="EUR"', $page);
        self::assertStringContainsString('280 000 FC 1 $ = 2 800 FC', self::text($page));
        self::assertStringContainsString(t('fx.no_rate'), $page);
        self::assertStringContainsString(t('fx.fix_rate'), $page);

        // Taux en euros saisi : le montant s'affiche, mais il manque la caisse ; la créer ouvre le choix.
        $this->rate('EUR', 1.25, $this->today);
        $page = $this->http($session, 'GET', "/invoices/$invoice")->body;
        $text = self::text($page);
        self::assertStringContainsString('80,00 € ' . t('fx.fix_account'), $text);
        self::assertStringContainsString(t('fx.no_account', ['currency' => '€']), $page);
        self::assertStringContainsString(t('fx.equivalents', ['day' => format_date($this->today)]), $text);
        $this->account('KEUR', 'EUR', 0);
        self::assertStringContainsString('data-fx-pick="EUR"', $this->http($session, 'GET', "/reservations/$id")->body);
        self::assertStringContainsString('data-fx-pick="EUR"', $this->http($session, 'GET', '/reservations/create')->body);

        // Financier de la seule caisse en dollars : il annonce le prix en francs, mais ne l'encaisse pas, sans lien réservé à la Direction.
        $finance = $this->sessionFor($this->createFinance([$this->usd], 'fin-sim@test.local'));
        $page = $this->http($finance, 'GET', "/reservations/$id")->body;
        self::assertStringContainsString(t('fx.not_mine', ['currency' => 'FC']), $page);
        self::assertStringNotContainsString('data-fx-pick', $page);
        self::assertStringNotContainsString(t('fx.fix_user'), self::text($page));

        // La somme annoncée règle exactement la facture ; soldée, elle n'affiche plus d'équivalent.
        self::assertSame(302, $this->http($session, 'POST', "/reservations/$id/pay", ['amount' => '80', 'currency' => 'EUR', 'method' => 'cash', 'paid_on' => $this->today])->status);
        $page = $this->http($session, 'GET', "/invoices/$invoice")->body;
        self::assertStringNotContainsString(t('fx.equivalents', ['day' => format_date($this->today)]), self::text($page));
        self::assertStringContainsString('"equivalents":null', $page);
    }

    /** Trésorerie, recette « Vente » : encaisse une réservation dans le compte choisi, comme sur sa fiche. */
    public function testSaleIncomePaysTheReservation(): void
    {
        $id = $this->sale('100');
        $paid = $this->sale('10');
        $invoice = (int) $this->value('SELECT id FROM invoices WHERE reservation_id = :r', ['r' => $id]);
        $fin = $this->sessionFor($this->createFinance([$this->usd, $this->cdf], 'fin-sale@test.local'));
        $sale = fn (array $extra): array => $extra + ['type' => 'in', 'category' => 'sale', 'reservation_id' => (string) $id, 'account_id' => (string) $this->usd, 'amount' => '40', 'moved_on' => $this->today];

        $form = $this->http($fin, 'GET', '/treasury/create?type=in')->body;
        self::assertStringContainsString('type=in', $this->http($fin, 'GET', '/treasury')->body, 'Bouton Recette du tableau de bord');
        self::assertStringContainsString('<option value="sale"', $form);
        self::assertMatchesRegularExpression('/<option value="' . $id . '" data-due="100.00" data-account=""/', $form);
        self::assertStringNotContainsString('<option value="sale"', $this->http($fin, 'GET', '/treasury/create?type=out')->body);

        // Saisies refusées, sur le bon champ : rien n'est enregistré.
        $error = function (array $extra) use ($fin, $sale): array {
            $r = $this->http($fin, 'POST', '/treasury', $sale($extra), self::AJAX);
            self::assertSame(422, $r->status);

            return array_keys(json_decode($r->body, true)['errors']);
        };
        self::assertSame(['reservation_id'], $error(['reservation_id' => '']));
        self::assertSame(['reservation_id'], $error(['reservation_id' => '999999']));
        self::assertSame(['amount'], $error(['amount' => '150']));
        self::assertSame(['amount'], $error(['amount' => '']));
        self::assertSame(['moved_on'], $error(['moved_on' => date('Y-m-d', strtotime('+1 day'))]));
        $other = $this->account('AUTRE', 'USD', 0);
        self::assertSame(['account_id'], $error(['account_id' => (string) $other]), 'Caisse que je ne tiens pas');
        self::assertSame(['category'], $error(['category' => 'customer_payment', 'label' => 'x']), 'Le paiement client ne se saisit pas sans réservation');
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM reservation_payments'));

        // Une partie en dollars : dette, reçu, facture partielle, et retour sur la facture.
        $r = $this->http($fin, 'POST', '/treasury', $sale(['document' => 'BRD-7']));
        self::assertSame(302, $r->status);
        self::assertStringEndsWith("/invoices/$invoice#receipt-" . $this->value('SELECT MAX(id) FROM reservation_payments'), $r->headers['Location'], 'La facture s\'ouvre sur le reçu');
        self::assertSame(1040.0, $this->balance($this->usd));
        self::assertSame('40.00', $this->value('SELECT paid_amount FROM reservations WHERE id = :i', ['i' => $id]));
        $p = $this->row('SELECT method, reference, receipt FROM reservation_payments');
        self::assertSame(['cash', 'BRD-7'], [$p['method'], $p['reference']]);
        self::assertStringStartsWith('REC-', $p['receipt']);
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM partial_invoices'));
        self::assertStringContainsString($p['receipt'], $this->http($fin, 'GET', "/invoices/$invoice")->body);

        // Le reste en francs : réglée, elle quitte la liste.
        self::assertSame(302, $this->http($fin, 'POST', '/treasury', $sale(['account_id' => (string) $this->cdf, 'amount' => '168000']))->status);
        self::assertSame(168000.0, $this->balance($this->cdf));
        self::assertNotNull($this->value('SELECT paid_on FROM reservations WHERE id = :i', ['i' => $id]));
        self::assertSame(['customer_payment'], array_values(array_unique(array_column($this->db->fetchAll('SELECT category FROM treasury_movements'), 'category'))));
        $form = $this->http($fin, 'GET', '/treasury/create?type=in')->body;
        self::assertStringNotContainsString('<option value="' . $id . '" data-due', $form);
        self::assertStringContainsString('<option value="' . $paid . '" data-due="10.00"', $form);

        // Les autres rôles n'encaissent pas.
        self::assertSame(403, $this->http($this->sessionFor($this->createUser('clerk')), 'POST', '/treasury', $sale([]), self::AJAX)->status);
    }

    public function testFinancierOnlyReceivesInHisOwnCurrencies(): void
    {
        $id = $this->sale('100');
        $dollarsOnly = $this->sessionFor($this->createFinance([$this->usd], 'fin-usd@test.local'));
        self::assertStringNotContainsString('<option value="CDF"', $this->http($dollarsOnly, 'GET', "/reservations/$id")->body);
        self::assertSame(422, $this->http($dollarsOnly, 'POST', "/reservations/$id/pay", ['amount' => '2800', 'currency' => 'CDF', 'paid_on' => $this->today], self::AJAX)->status);
        $both = $this->sessionFor($this->createFinance([$this->usd, $this->cdf], 'fin-both@test.local'));
        self::assertSame(302, $this->http($both, 'POST', "/reservations/$id/pay", ['amount' => '2800', 'currency' => 'CDF', 'paid_on' => $this->today])->status);
        self::assertSame(2800.0, $this->balance($this->cdf));

        // Facture confiée à la caisse en francs : elle se paie en francs, sans choix de monnaie.
        $invoice = (int) $this->value('SELECT id FROM invoices WHERE reservation_id = :r', ['r' => $id]);
        $this->http($both, 'POST', "/invoices/$invoice/collect", ['account_id' => (string) $this->cdf]);
        $page = $this->http($both, 'GET', "/invoices/$invoice")->body;
        self::assertStringContainsString('data-fx-code="CDF"', $page);
        self::assertSame(422, $this->http($both, 'POST', "/invoices/$invoice/collect-pay", ['amount' => '10', 'currency' => 'USD', 'paid_on' => $this->today], self::AJAX)->status);
        self::assertSame(302, $this->http($both, 'POST', "/invoices/$invoice/collect-pay", ['paid_on' => $this->today])->status);
        self::assertSame(280000.0, $this->balance($this->cdf));
    }
}
