<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Core\HttpException;
use App\Services\ReservationService;
use App\Services\StockService;
use Tests\DatabaseTestCase;

/** Sorties conditionnées par la caisse : reçus, accords de crédit, preuve sur le bon, et demandes de sortie hors vente. */
final class ExitRequestTest extends DatabaseTestCase
{
    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    private int $admin;
    private int $product;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createUser('admin');
        $this->db->execute("INSERT INTO treasury_accounts (site_id, code, name, kind, opening_balance, opened_on, balance) VALUES (1, 'K1', 'Caisse K1', 'cash', 0, :d, 0)", ['d' => date('Y-m-d', strtotime('-30 days'))]);
        $this->product = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('ART-E1', 'Ciment', 'sac', 2, 77.77)");
        $this->service($this->admin, StockService::class)->record(['type' => 'in', 'product_id' => $this->product, 'quantity' => '20', 'reason' => 'purchase', 'warehouse_id' => 1, 'moved_on' => date('Y-m-d')]);
    }

    private function good(): float
    {
        return (float) $this->value('SELECT quantity FROM stock_levels WHERE product_id = :p AND warehouse_id = 1', ['p' => $this->product]);
    }

    private function reserve(array $more = []): int
    {
        $customer = $this->db->insert("INSERT INTO customers (name) VALUES (CONCAT('Client ', UUID_SHORT()))");

        return $this->service($this->admin, ReservationService::class)->create($more + ['customer_id' => $customer, 'product_id' => $this->product, 'warehouse_id' => 1, 'quantity' => '2', 'unit_price' => '77.77', 'reserved_on' => date('Y-m-d')]);
    }

    public function testReceiptIsNumberedSeenByTheDepotAndKeptOnTheDeliveryNote(): void
    {
        $year = date('Y');
        $r = $this->reserve();
        $admin = $this->sessionFor($this->admin);
        $clerk = $this->sessionFor($this->createUser('clerk'));
        $pay = fn (string $amount): array => json_decode($this->http($admin, 'POST', "/reservations/$r/pay", ['amount' => $amount, 'method' => 'cash'], self::AJAX)->body, true);
        $first = $pay('55.54');
        $id = (int) $this->value('SELECT id FROM reservation_payments');
        self::assertSame("receipt-$id", $first['document']);
        $page = $this->http($admin, 'GET', "/reservations/$r")->body;
        self::assertStringContainsString("REC-$year-0001", $page);
        self::assertStringContainsString("data-doc-pdf=\"receipt-$id\"", $page);

        // Le dépôt voit le reçu et la caisse, jamais le montant ; tant que ce n'est pas soldé, il ne livre pas.
        $page = $this->http($clerk, 'GET', "/reservations/$r")->body;
        self::assertStringContainsString("REC-$year-0001", $page);
        self::assertStringContainsString('Caisse K1', $page);
        self::assertDoesNotMatchRegularExpression('/55[.,]54|77[.,]77|155[.,]54|100[.,]00/', $page);
        $pay('100');

        $find = fn (string $q): array => json_decode($this->http($clerk, 'GET', '/deliveries/pending?draw=1&start=0&length=10&search%5Bvalue%5D=' . $q)->body, true);
        self::assertSame("REC-$year-0001, REC-$year-0002", $find("REC-$year-0002")['data'][0]['receipts']);
        $list = $this->http($clerk, 'GET', '/deliveries')->body;
        foreach (['data-scope="all"', 'data-scope="to_deliver"', 'data-export-table="deliveries"', 'js/deliveries.js'] as $part) {
            self::assertStringContainsString($part, $list);
        }
        self::assertSame(0, $find('REC-1999-0001')['recordsFiltered']);
        self::assertStringContainsString("REC-$year-0002", $this->http($clerk, 'GET', '/movements/create?type=out')->body);

        self::assertSame(302, $this->http($clerk, 'POST', "/reservations/$r/deliver", ['delivered_on' => date('Y-m-d')])->status);
        self::assertSame("REC-$year-0001, REC-$year-0002", $this->value('SELECT proof FROM deliveries'));
        self::assertStringContainsString("REC-$year-0002", $this->http($clerk, 'GET', '/deliveries/' . $this->value('SELECT id FROM deliveries'))->body);
    }

    public function testCreditAgreementReplacesTheReceiptAndKeepsItsNumber(): void
    {
        $number = 'ACC-' . date('Y') . '-0001';
        $r = $this->reserve(['credit' => '1']);
        $service = $this->service($this->admin, ReservationService::class);
        self::assertSame($number, $this->value('SELECT credit_reference FROM reservations WHERE id = :r', ['r' => $r]));
        $service->credit($r, ['allow' => '0']);
        $other = $this->reserve(['credit' => '1']);
        self::assertSame('ACC-' . date('Y') . '-0002', $this->value('SELECT credit_reference FROM reservations WHERE id = :r', ['r' => $other]));
        $service->credit($r, ['allow' => '1']);
        self::assertSame($number, $this->value('SELECT credit_reference FROM reservations WHERE id = :r', ['r' => $r]));
        self::assertStringContainsString($number, $this->http($this->sessionFor($this->createUser('clerk')), 'GET', "/reservations/$r")->body);
        $service->deliver($r, ['delivered_on' => date('Y-m-d')]);
        self::assertSame($number, $this->value('SELECT proof FROM deliveries WHERE reservation_id = :r', ['r' => $r]));
    }

    public function testEntryWithoutAnOrderWaitsForManagementAndAPurchaseNeedsItsOrder(): void
    {
        $clerkId = $this->createUser('clerk');
        $clerk = $this->sessionFor($clerkId);
        $admin = $this->sessionFor($this->admin);
        $ask = fn (string $reason, array $more = []): \App\Core\Response => $this->http($clerk, 'POST', '/movements', $more + ['type' => 'in', 'state' => 'good', 'warehouse_id' => '1', 'reason' => $reason, 'lines' => [$this->product => ['quantity' => '30', 'unit_cost' => '99']]], self::AJAX);

        // Le formulaire du dépôt ne propose plus l'achat et renvoie aux commandes ; envoyé quand même, il est refusé.
        $form = $this->http($clerk, 'GET', '/movements/create?type=in')->body;
        self::assertStringNotContainsString('"value":"purchase"', $form);
        self::assertStringContainsString('/purchases?status=to_receive', $form);
        self::assertStringContainsString('"value":"purchase"', $this->http($admin, 'GET', '/movements/create?type=in')->body);
        $refused = $ask('purchase');
        self::assertSame(422, $refused->status);
        self::assertArrayHasKey('reason', json_decode($refused->body, true)['errors']);
        self::assertSame([422, 422], [$ask('other')->status, $ask('return')->status], 'Sans explication');
        try {
            $this->service($clerkId, StockService::class)->record(['type' => 'in', 'product_id' => $this->product, 'quantity' => '1', 'reason' => 'production', 'warehouse_id' => 1, 'moved_on' => date('Y-m-d')]);
            self::fail('Entrée directe acceptée');
        } catch (HttpException $e) {
            self::assertSame(403, $e->status);
        }
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM stock_requests'));

        // Plus que le stock présent : normal pour une entrée. Rien n'entre avant l'accord.
        self::assertSame(200, $ask('production')->status);
        $q = $this->row('SELECT * FROM stock_requests');
        self::assertSame(['DE-' . date('Y') . '-0001', 'in'], [$q['reference'], $q['type']]);
        self::assertSame(20.0, $this->good());
        self::assertStringContainsString(t('exits.approve_in'), html_entity_decode($this->http($admin, 'GET', '/exits')->body, ENT_QUOTES | ENT_HTML5));
        self::assertSame(200, $this->http($admin, 'POST', "/exits/{$q['id']}/approve", [], self::AJAX)->status);
        self::assertSame(50.0, $this->good());
        self::assertSame(['in', 'production', '2.0000'], array_values($this->row('SELECT type, reason, unit_cost FROM stock_movements ORDER BY id DESC LIMIT 1')), 'Au coût actuel, pas à celui envoyé');
        self::assertStringStartsWith('BE-', (string) $this->value('SELECT v.reference FROM stock_vouchers v JOIN stock_requests q ON q.voucher_id = v.id'));
    }

    public function testCustomerReturnWaitsForFinanceBeforeTheDebtDecreases(): void
    {
        $r = $this->reserve(['credit' => '1']);
        $this->service($this->admin, ReservationService::class)->deliver($r, ['delivered_on' => date('Y-m-d')]);
        self::assertSame(18.0, $this->good());
        $line = (int) $this->value('SELECT id FROM reservation_lines WHERE reservation_id = :r', ['r' => $r]);
        $clerkId = $this->createUser('clerk');
        $clerk = $this->sessionFor($clerkId);
        $finance = $this->sessionFor($this->createUser('finance'));
        $send = fn (string $q, string $reason = 'Sac percé'): int => $this->http($clerk, 'POST', "/reservations/$r/return", ['reason' => $reason, 'state' => 'bad', 'returned_on' => date('Y-m-d'), 'lines' => [$line => $q]], self::AJAX)->status;
        $total = fn (): float => (float) $this->value('SELECT total FROM reservations WHERE id = :r', ['r' => $r]);

        self::assertSame([422, 422, 422, 200, 422], [$send('3'), $send('0'), $send('1', ''), $send('1'), $send('2')], 'Pas plus que le livré, moins ce qui attend déjà');
        self::assertSame([155.54, 18.0, 0], [$total(), $this->good(), (int) $this->value('SELECT COUNT(*) FROM credit_notes')], 'Rien ne change avant l\'accord');
        $id = (int) $this->value('SELECT id FROM return_requests');
        self::assertSame('DR-' . date('Y') . '-0001', $this->value('SELECT reference FROM return_requests'));

        // Le dépôt suit son retour sans montant et ne peut pas l'accorder ; le service direct lui est fermé.
        $page = $this->http($clerk, 'GET', "/reservations/$r")->body;
        self::assertStringContainsString("/returns/$id/cancel", $page);
        self::assertStringNotContainsString("/returns/$id/approve", $page);
        self::assertMatchesRegularExpression('#<td class="num nowrap">1 <span class="muted">sac</span></td>\s*<td class="num nowrap"><input#', $page, 'Reste à déclarer : 2 livrés moins 1 en attente');
        self::assertDoesNotMatchRegularExpression('/77[.,]77|155[.,]54/', $page);
        self::assertSame(403, $this->http($clerk, 'POST', "/returns/$id/approve", [], self::AJAX)->status);
        self::assertSame(403, $this->http($clerk, 'GET', '/returns')->status);
        try {
            $this->service($clerkId, ReservationService::class)->returnGoods($r, ['reason' => 'x', 'lines' => [$line => '1']]);
            self::fail('Retour direct accepté');
        } catch (HttpException $e) {
            self::assertSame(403, $e->status);
        }

        // Le Financier est prévenu, voit le montant de l'avoir, et accorde : stock et dette changent ensemble, une seule fois.
        self::assertStringContainsString('returns_pending', $this->http($finance, 'GET', '/notifications')->body);
        self::assertMatchesRegularExpression('/77[.,]77/', $this->http($finance, 'GET', '/returns')->body);
        self::assertStringContainsString("/returns/$id/approve", $this->http($finance, 'GET', "/reservations/$r")->body);
        self::assertSame(403, $this->http($finance, 'POST', "/reservations/$r/return", ['reason' => 'x', 'lines' => [$line => '1']], self::AJAX)->status, 'Le Financier ne constate pas');
        self::assertSame(200, $this->http($finance, 'POST', "/returns/$id/approve", [], self::AJAX)->status);
        self::assertSame(422, $this->http($finance, 'POST', "/returns/$id/approve", [], self::AJAX)->status);
        self::assertSame([77.77, 18.0, 1.0], [$total(), $this->good(), (float) $this->value('SELECT bad_quantity FROM stock_levels WHERE product_id = :p', ['p' => $this->product])]);
        self::assertSame(77.77, (float) $this->value('SELECT n.amount FROM credit_notes n JOIN return_requests q ON q.credit_note_id = n.id'));

        // Refus motivé, visible du dépôt ; retrait par son auteur ; la Direction enregistre directement.
        $send('1');
        $id = (int) $this->value('SELECT MAX(id) FROM return_requests');
        self::assertSame(422, $this->http($finance, 'POST', "/returns/$id/refuse", [], self::AJAX)->status);
        self::assertSame(200, $this->http($finance, 'POST', "/returns/$id/refuse", ['decision_note' => 'Hors délai'], self::AJAX)->status);
        self::assertStringContainsString('Hors délai', html_entity_decode($this->http($clerk, 'GET', "/reservations/$r")->body));
        $send('1');
        $id = (int) $this->value('SELECT MAX(id) FROM return_requests');
        self::assertSame(403, $this->http($this->sessionFor($this->createUser('clerk')), 'POST', "/returns/$id/cancel", [], self::AJAX)->status);
        self::assertSame(200, $this->http($clerk, 'POST', "/returns/$id/cancel", [], self::AJAX)->status);
        self::assertSame(['approved', 'refused', 'cancelled'], array_column($this->db->fetchAll('SELECT status FROM return_requests ORDER BY id'), 'status'));
        self::assertSame(77.77, $total());
        self::assertSame(200, $this->http($this->sessionFor($this->admin), 'POST', "/reservations/$r/return", ['reason' => 'Erreur', 'lines' => [$line => '1']], self::AJAX)->status);
        self::assertSame([0.0, 19.0], [$total(), $this->good()]);
    }

    public function testNonSaleExitWaitsForManagement(): void
    {
        $clerkId = $this->createUser('clerk');
        $clerk = $this->sessionFor($clerkId);
        $admin = $this->sessionFor($this->admin);
        $ask = fn (string $q, array $more = []): int => $this->http($clerk, 'POST', '/movements', $more + ['type' => 'out', 'state' => 'good', 'warehouse_id' => '1', 'reason' => 'consumption', 'lines' => [$this->product => ['quantity' => $q]]], self::AJAX)->status;

        // Refusées : trop, rien, motif « Autre » sans explication, motif Vente.
        self::assertSame([422, 422, 422, 422], [$ask('21'), $ask('0'), $ask('1', ['reason' => 'other']), $ask('1', ['reason' => 'sale'])]);
        self::assertSame('0', (string) $this->value('SELECT COUNT(*) FROM stock_requests'));
        try {
            $this->service($clerkId, StockService::class)->record(['type' => 'out', 'product_id' => $this->product, 'quantity' => '1', 'reason' => 'loss', 'warehouse_id' => 1, 'moved_on' => date('Y-m-d')]);
            self::fail('Sortie directe acceptée');
        } catch (HttpException $e) {
            self::assertSame(403, $e->status);
        }

        self::assertSame(200, $ask('5', ['notes' => 'Chantier du bureau']));
        self::assertSame(20.0, $this->good(), 'Rien ne sort avant l\'accord');
        $id = (int) $this->value('SELECT id FROM stock_requests');
        self::assertSame(403, $this->http($clerk, 'POST', "/exits/$id/approve", [], self::AJAX)->status);
        self::assertStringNotContainsString("/exits/$id/approve", $this->http($clerk, 'GET', '/exits')->body);
        $page = $this->http($admin, 'GET', '/exits')->body;
        self::assertStringContainsString("/exits/$id/approve", $page);
        self::assertStringContainsString('Chantier du bureau', $page);
        self::assertStringContainsString(t('notify.exits_pending', ['count' => 1]), json_encode(json_decode($this->http($admin, 'GET', '/notifications')->body, true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        // Accord : la sortie et son bon existent, une seule fois.
        self::assertSame(200, $this->http($admin, 'POST', "/exits/$id/approve", [], self::AJAX)->status);
        self::assertSame(15.0, $this->good());
        $q = $this->row('SELECT * FROM stock_requests WHERE id = :id', ['id' => $id]);
        self::assertSame('approved', $q['status']);
        self::assertSame($q['reference'], $this->value("SELECT document FROM stock_movements WHERE type = 'out' AND voucher_id = :v", ['v' => $q['voucher_id']]));
        self::assertSame(422, $this->http($admin, 'POST', "/exits/$id/approve", [], self::AJAX)->status);
        self::assertSame(15.0, $this->good());

        // Refus motivé ; retrait par son auteur seulement ; stock parti entre-temps : accord refusé.
        $ask('15');
        $id = (int) $this->value('SELECT MAX(id) FROM stock_requests');
        $this->reserve(['credit' => '1']);
        self::assertSame(422, $this->http($admin, 'POST', "/exits/$id/approve", [], self::AJAX)->status);
        self::assertSame(422, $this->http($admin, 'POST', "/exits/$id/refuse", [], self::AJAX)->status);
        self::assertSame(200, $this->http($admin, 'POST', "/exits/$id/refuse", ['decision_note' => 'Déjà réservé'], self::AJAX)->status);
        $ask('1');
        $id = (int) $this->value('SELECT MAX(id) FROM stock_requests');
        self::assertSame(403, $this->http($this->sessionFor($this->createUser('clerk')), 'POST', "/exits/$id/cancel", [], self::AJAX)->status);
        self::assertSame(200, $this->http($clerk, 'POST', "/exits/$id/cancel", [], self::AJAX)->status);
        self::assertSame(['approved', 'refused', 'cancelled'], array_column($this->db->fetchAll('SELECT status FROM stock_requests ORDER BY id'), 'status'));
        self::assertStringContainsString('Déjà réservé', $this->http($clerk, 'GET', '/exits')->body);

        // Mauvais état : même règle ; la Direction, elle, sort directement.
        $this->service($clerkId, StockService::class)->record(['type' => 'downgrade', 'product_id' => $this->product, 'quantity' => '2', 'reason' => 'damaged', 'warehouse_id' => 1, 'moved_on' => date('Y-m-d')]);
        self::assertSame(200, $ask('2', ['state' => 'bad', 'reason' => 'destruction']));
        self::assertSame(2.0, (float) $this->value('SELECT bad_quantity FROM stock_levels WHERE product_id = :p', ['p' => $this->product]));
        self::assertSame(200, $this->http($admin, 'POST', '/movements', ['type' => 'out', 'state' => 'good', 'warehouse_id' => '1', 'reason' => 'loss', 'moved_on' => date('Y-m-d'), 'lines' => [$this->product => ['quantity' => '1']]], self::AJAX)->status);
        self::assertSame(12.0, $this->good());
    }
}
