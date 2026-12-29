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
