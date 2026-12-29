<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Core\HttpException;
use App\Core\ValidationException;
use App\Services\ReservationService;
use App\Services\StockService;
use Tests\DatabaseTestCase;

/** État de la marchandise (bon / mauvais), réservations des clients et rapports. */
final class ReservationReportTest extends DatabaseTestCase
{
    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    private int $admin;
    private int $customer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createUser('admin', 'admin@test.local');
        $this->customer = $this->db->insert("INSERT INTO customers (name, phone) VALUES ('Maison Kalala', '0970 000 002')");
    }

    private function product(array $fields = []): int
    {
        return $this->db->insert(
            'INSERT INTO products (sku, name, unit, cost, price, alert_threshold) VALUES (:sku, :name, :unit, :cost, :price, :alert_threshold)',
            $fields + ['sku' => 'ART-' . bin2hex(random_bytes(3)), 'name' => 'Savon 1 L', 'unit' => 'bidon', 'cost' => 2, 'price' => 5, 'alert_threshold' => 0]
        );
    }

    private function move(array $input, ?int $userId = null): int
    {
        return $this->service($userId ?? $this->admin, StockService::class)->record($input + ['warehouse_id' => 1, 'moved_on' => date('Y-m-d')]);
    }

    private function reserve(int $product, string $quantity, array $more = []): int
    {
        return $this->service($this->admin, ReservationService::class)->create($more + [
            'customer_id' => $this->customer, 'product_id' => $product, 'warehouse_id' => 1, 'quantity' => $quantity, 'reserved_on' => date('Y-m-d'),
        ]);
    }

    /** @return array{0: float, 1: float, 2: float} bon état, réservé, mauvais état */
    private function levels(int $product): array
    {
        $row = $this->row('SELECT quantity, reserved_quantity, bad_quantity FROM stock_levels WHERE product_id = :p AND warehouse_id = 1', ['p' => $product]);

        return [(float) ($row['quantity'] ?? 0), (float) ($row['reserved_quantity'] ?? 0), (float) ($row['bad_quantity'] ?? 0)];
    }

    public function testDemandRankingCountsDeliveriesNetOfReturnsAndClassifiesItems(): void
    {
        $service = $this->service($this->admin, ReservationService::class);
        $today = date('Y-m-d');
        $soap = $this->product(['name' => 'Savon']);
        $rice = $this->product(['name' => 'Riz']);
        $salt = $this->product(['name' => 'Sel']);
        foreach ([$soap, $rice, $salt] as $p) {
            $this->move(['type' => 'in', 'product_id' => $p, 'quantity' => '100', 'reason' => 'purchase']);
        }
        // Savon : 90 livrés puis 5 rendus = 85 ; riz : 15 livrés ; sel : rien. Une sortie « consommation » ne compte pas.
        $id = $service->create(['customer_id' => $this->customer, 'warehouse_id' => 1, 'reserved_on' => $today, 'lines' => [$soap => ['quantity' => '90'], $rice => ['quantity' => '15']], 'credit' => '1']);
        $service->deliver($id, ['delivered_on' => $today]);
        $soapLine = (int) $this->value('SELECT id FROM reservation_lines WHERE reservation_id = :id AND product_id = :p', ['id' => $id, 'p' => $soap]);
        $service->returnGoods($id, ['reason' => 'Abîmé', 'state' => 'good', 'returned_on' => $today, 'lines' => [$soapLine => '5']]);
        $this->move(['type' => 'out', 'product_id' => $salt, 'quantity' => '30', 'reason' => 'consumption']);

        $json = $this->json('/products/demand?draw=1&period=30');
        $rows = array_column($json['data'], null, 'id');
        self::assertEquals(85, $rows[$soap]['sold'], 'Livré moins les retours');
        self::assertEquals(15, $rows[$rice]['sold']);
        self::assertEquals(0, $rows[$salt]['sold'], 'La consommation n\'est pas une vente');
        // 85 / 100 = 85 % : le savon commence à 0 % (forte) ; le riz commence à 85 % (moyenne) ; le sel n'a rien vendu (faible).
        self::assertSame(['high', 'medium', 'low'], [$rows[$soap]['class'], $rows[$rice]['class'], $rows[$salt]['class']]);
        self::assertSame([1, 2, 3], [$rows[$soap]['rank'], $rows[$rice]['rank'], $rows[$salt]['rank']]);
        self::assertSame('new', $rows[$soap]['trend'], 'Aucune vente sur la période précédente');
        self::assertCount(12, $rows[$soap]['months']);
        self::assertEquals(85, end($rows[$soap]['months']));
        self::assertSame('1', $json['totals']['high']);

        // Filtres de classe et de tendance, tri par quantité croissante, accès en lecture pour la Consultation.
        $low = $this->json('/products/demand?draw=1&period=30&demand_class=low', $this->createUser('viewer'));
        self::assertSame([$salt], array_column($low['data'], 'id'));
        self::assertSame('3', (string) $low['recordsTotal']);
        $none = $this->json('/products/demand?draw=1&trend=none');
        self::assertSame([$salt], array_column($none['data'], 'id'));
        $asc = $this->json('/products/demand?draw=1&columns[0][data]=sold&order[0][column]=0&order[0][dir]=asc');
        self::assertSame([$salt, $rice, $soap], array_column($asc['data'], 'id'));
    }

    public function testProductSummaryForTheDetailWindowHidesCostsWithoutTheRight(): void
    {
        $soap = $this->product(['name' => 'Savon', 'cost' => 2]);
        $this->move(['type' => 'in', 'product_id' => $soap, 'quantity' => '10', 'reason' => 'purchase', 'unit_cost' => '2']);

        $admin = $this->json("/products/$soap/summary");
        self::assertSame('Savon', $admin['product']['name']);
        self::assertArrayHasKey('cost', $admin['product']);
        self::assertCount(1, $admin['movements']);
        self::assertNotEmpty($admin['levels']);

        $viewer = $this->json("/products/$soap/summary", $this->createUser('viewer'));
        self::assertArrayNotHasKey('cost', $viewer['product'], 'Coût masqué sans costs.view');
        self::assertArrayNotHasKey('unit_cost', $viewer['movements'][0]);
        self::assertSame(404, $this->http($this->sessionFor($this->admin), 'GET', '/products/999999/summary')->status);
    }

    public function testVoucherLinesForTheDetailWindowShowCostsOnlyOnReceiptsWithTheRight(): void
    {
        $soap = $this->product(['name' => 'Savon']);
        $this->move(['type' => 'in', 'product_id' => $soap, 'quantity' => '10', 'reason' => 'purchase', 'unit_cost' => '2.5']);
        $voucher = (int) $this->value('SELECT voucher_id FROM stock_movements WHERE product_id = :p', ['p' => $soap]);

        $admin = $this->json("/vouchers/$voucher/lines");
        self::assertTrue($admin['costs']);
        self::assertSame('Savon', $admin['lines'][0]['product_name']);
        self::assertArrayHasKey('unit_cost', $admin['lines'][0]);

        $clerk = $this->json("/vouchers/$voucher/lines", $this->createUser('clerk'));
        self::assertFalse($clerk['costs']);
        self::assertArrayNotHasKey('unit_cost', $clerk['lines'][0], 'Coût masqué sans costs.view');
    }

    private function json(string $path, ?int $userId = null): array
    {
        return json_decode($this->http($this->sessionFor($userId ?? $this->admin), 'GET', $path)->body, true);
    }

    public function testGoodsMoveBetweenGoodAndBadConditionAndBadGoodsAreNeverSold(): void
    {
        $product = $this->product();
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '20', 'reason' => 'purchase']);

        // Déclassement : le stock physique ne change pas, la marchandise quitte le vendable.
        $id = $this->move(['type' => 'downgrade', 'product_id' => $product, 'quantity' => '4', 'reason' => 'damaged']);
        self::assertSame([16.0, 0.0, 4.0], $this->levels($product));
        self::assertSame(['downgrade', 'bad', 'damaged', '4.000', '4.000'], array_values($this->row('SELECT type, state, reason, quantity, balance_after FROM stock_movements WHERE id = :id', ['id' => $id])));

        // On ne peut pas déclasser plus que le bon état, ni sortir du mauvais état en vente.
        foreach ([
            ['type' => 'downgrade', 'product_id' => $product, 'quantity' => '17', 'reason' => 'damaged'],
            ['type' => 'out', 'state' => 'bad', 'product_id' => $product, 'quantity' => '1', 'reason' => 'sale'],
            ['type' => 'out', 'state' => 'bad', 'product_id' => $product, 'quantity' => '5', 'reason' => 'destruction'],
            ['type' => 'restore', 'product_id' => $product, 'quantity' => '5', 'reason' => 'repaired'],
        ] as $bad) {
            try {
                $this->move($bad);
                self::fail('Mouvement refusé attendu : ' . json_encode($bad));
            } catch (ValidationException) {
                self::assertSame([16.0, 0.0, 4.0], $this->levels($product));
            }
        }

        // Le mauvais état sort en destruction ; une partie est remise en bon état.
        $this->move(['type' => 'out', 'state' => 'bad', 'product_id' => $product, 'quantity' => '1', 'reason' => 'destruction']);
        $this->move(['type' => 'restore', 'product_id' => $product, 'quantity' => '2', 'reason' => 'repaired']);
        self::assertSame([18.0, 0.0, 1.0], $this->levels($product));

        // Inventaire du mauvais état seulement : le bon état n'est pas touché.
        $this->move(['type' => 'adjust', 'state' => 'bad', 'product_id' => $product, 'counted' => '3']);
        self::assertSame([18.0, 0.0, 3.0], $this->levels($product));

        // La valeur du stock additionne le bon et le mauvais état ; les deux sont aussi donnés à part.
        $row = $this->json('/products/data?draw=1')['data'][0];
        self::assertSame(['18.000', '3.000', 42.0, 6.0], [$row['quantity'], $row['bad_quantity'], (float) $row['value'], (float) $row['bad_value']]);
        self::assertSame(36.0, (float) $row['good_value']);
        $seen = json_decode($this->http($this->sessionFor($this->createUser('clerk')), 'GET', '/products/data?draw=1')->body, true)['data'][0];
        self::assertSame([], array_intersect(['cost', 'value', 'good_value', 'bad_value'], array_keys($seen)), 'Aucune valeur pour le magasinier');
        $admin = $this->sessionFor($this->createUser('admin'));
        foreach (['/', '/products'] as $page) {
            $text = (string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $this->http($admin, 'GET', $page)->body))));
            self::assertStringContainsString('Valeur du stock 42,00 $ Bon état 36,00 $ Mauvais état 6,00 $', $text, $page);
        }
        self::assertSame(1, $this->json('/movements/data?draw=1&state=bad')['recordsFiltered'] - 3, 'Déclassement, destruction, remise en état, inventaire');

        // Le magasinier déclasse, mais ne remet pas en bon état.
        $clerk = $this->createUser('clerk');
        $this->move(['type' => 'downgrade', 'product_id' => $product, 'quantity' => '1', 'reason' => 'expired'], $clerk);
        $this->expectException(HttpException::class);
        $this->move(['type' => 'restore', 'product_id' => $product, 'quantity' => '1', 'reason' => 'repaired'], $clerk);
    }

    public function testAReservationHoldsStockUntilItIsDeliveredOrCancelled(): void
    {
        $product = $this->product();
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '10', 'reason' => 'purchase']);

        $first = $this->reserve($product, '6');
        $r = $this->row('SELECT * FROM reservations WHERE id = :id', ['id' => $first]);
        self::assertSame(['RES-' . date('Y') . '-0001', 'open', null, '30.00'], [$r['reference'], $r['status'], $r['paid_on'], $r['total']]);
        self::assertSame('5.000000', $this->value('SELECT unit_price FROM reservation_lines WHERE reservation_id = :id', ['id' => $first]), 'Prix de vente de l\'article par défaut');
        self::assertSame([10.0, 6.0, 0.0], $this->levels($product), 'Réserver ne sort rien du stock');

        // Ce qui est retenu n'est plus disponible : ni pour un autre client, ni pour une sortie, un transfert ou un déclassement.
        try {
            $this->reserve($product, '5');
            self::fail('Réservation au-delà du non réservé acceptée');
        } catch (ValidationException $e) {
            self::assertStringContainsString('4 bidon', $e->errors['quantity']);
        }
        $second = $this->db->insert("INSERT INTO warehouses (site_id, code, name) VALUES (1, 'MG', 'Magasin')");
        foreach ([
            ['type' => 'out', 'quantity' => '5', 'reason' => 'consumption'],
            ['type' => 'transfer', 'quantity' => '5', 'to_warehouse_id' => $second],
            ['type' => 'downgrade', 'quantity' => '5', 'reason' => 'damaged'],
            ['type' => 'adjust', 'counted' => '5'],
        ] as $bad) {
            try {
                $this->move($bad + ['product_id' => $product]);
                self::fail('Mouvement sur de la marchandise réservée accepté : ' . json_encode($bad));
            } catch (ValidationException) {
                self::assertSame([10.0, 6.0, 0.0], $this->levels($product));
            }
        }
        $this->move(['type' => 'out', 'product_id' => $product, 'quantity' => '4', 'reason' => 'consumption']);
        self::assertSame([6.0, 6.0, 0.0], $this->levels($product));

        // Paiement noté une seule fois.
        $service = $this->service($this->admin, ReservationService::class);
        $service->pay($first, ['paid_on' => date('Y-m-d')]);
        self::assertSame(date('Y-m-d'), $this->value('SELECT paid_on FROM reservations WHERE id = :id', ['id' => $first]));
        try {
            $service->pay($first, ['paid_on' => date('Y-m-d')]);
            self::fail('Paiement noté deux fois');
        } catch (ValidationException) {
        }

        // Livraison : la sortie de stock est enregistrée avec la référence de la réservation.
        $service->deliver($first, ['delivered_on' => date('Y-m-d')]);
        self::assertSame([0.0, 0.0, 0.0], $this->levels($product));
        $r = $this->row('SELECT * FROM reservations WHERE id = :id', ['id' => $first]);
        $movement = $this->row("SELECT type, state, reason, quantity, document FROM stock_movements WHERE document = :r AND type = 'out'", ['r' => $r['reference']]);
        self::assertSame(['delivered', 'out', 'good', 'sale', '6.000', $r['reference']], [$r['status'], ...array_values($movement)]);
        foreach (['deliver' => ['delivered_on' => date('Y-m-d')], 'cancel' => ['cancel_reason' => 'Erreur']] as $action => $input) {
            try {
                $service->$action($first, $input);
                self::fail("Action « $action » acceptée sur une réservation livrée");
            } catch (ValidationException) {
            }
        }

        // Annulation : la marchandise redevient disponible, sans mouvement de stock.
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '3', 'reason' => 'purchase']);
        $other = $this->reserve($product, '3', ['unit_price' => '7,5', 'paid' => '1']);
        self::assertSame(['22.50', '22.50', date('Y-m-d')], array_values($this->row('SELECT total, paid_amount, paid_on FROM reservations WHERE id = :id', ['id' => $other])));
        $moves = (int) $this->value('SELECT COUNT(*) FROM stock_movements');
        $service->cancel($other, ['cancel_reason' => 'Le client renonce']);
        self::assertSame([3.0, 0.0, 0.0], $this->levels($product));
        self::assertSame(['cancelled', $moves], [$this->value('SELECT status FROM reservations WHERE id = :id', ['id' => $other]), (int) $this->value('SELECT COUNT(*) FROM stock_movements')]);
        self::assertSame(3, (int) $this->value("SELECT COUNT(*) FROM activity_log WHERE entity_type = 'reservation' AND entity_id = :id", ['id' => $first]), 'Création, paiement, livraison');
    }

    public function testAReservationWithSeveralItemsIsDeliveredAndPaidInPartsThenInvoicedOnce(): void
    {
        $soap = $this->product(['sku' => 'SAV-1', 'price' => 10]);
        $sponge = $this->product(['sku' => 'EPO-1', 'name' => 'Éponge', 'unit' => 'pièce', 'price' => 2]);
        $this->move(['type' => 'in', 'product_id' => $soap, 'quantity' => '10', 'reason' => 'purchase']);
        $this->move(['type' => 'in', 'product_id' => $sponge, 'quantity' => '50', 'reason' => 'purchase']);
        $service = $this->service($this->admin, ReservationService::class);
        $today = date('Y-m-d');
        // TVA réglée par article : le savon à 16 %, l'éponge sans TVA.
        $this->db->execute('UPDATE products SET tax_enabled = 1, tax_rate = 16 WHERE id = :id', ['id' => $soap]);
        $header = ['customer_id' => $this->customer, 'warehouse_id' => 1, 'reserved_on' => $today, 'customer_ref' => 'BC-77'];

        // Tout ou rien : une ligne au-delà du disponible refuse la réservation entière, l'article est nommé.
        try {
            $service->create($header + ['lines' => [$soap => ['quantity' => '4'], $sponge => ['quantity' => '51']]]);
            self::fail('Réservation au-delà du disponible acceptée');
        } catch (ValidationException $e) {
            self::assertStringContainsString('Éponge', $e->errors['lines']);
            self::assertSame([[10.0, 0.0, 0.0], [50.0, 0.0, 0.0]], [$this->levels($soap), $this->levels($sponge)]);
            self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM reservations'));
        }
        try {
            $service->create($header + ['lines' => []]);
            self::fail('Réservation sans article acceptée');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('lines', $e->errors);
        }

        // 4 × 10 avec 10 % de remise = 36, TVA 16 % = 5,76 ; 20 × 2 = 40 sans TVA ; TTC 81,76. Acompte de 30.
        $id = $service->create($header + [
            'lines' => [$soap => ['quantity' => '4', 'discount' => '10'], $sponge => ['quantity' => '20', 'unit_price' => '2']],
            'deposit' => '30', 'deposit_method' => 'mobile', 'deposit_reference' => 'MP-1',
        ]);
        $r = $this->row('SELECT total, paid_amount, paid_on, customer_ref, status FROM reservations WHERE id = :id', ['id' => $id]);
        self::assertSame(['81.76', '30.00', null, 'BC-77', 'open'], array_values($r));
        self::assertSame(['16.00', '0.00'], array_column($this->db->fetchAll('SELECT tax_rate FROM reservation_lines WHERE reservation_id = :id ORDER BY product_id', ['id' => $id]), 'tax_rate'), 'Taux de l\'article figé sur la ligne');
        // Changer la TVA de l'article ensuite ne touche pas la réservation enregistrée.
        $this->db->execute('UPDATE products SET tax_enabled = 0 WHERE id = :id', ['id' => $soap]);
        self::assertSame([[10.0, 4.0, 0.0], [50.0, 20.0, 0.0]], [$this->levels($soap), $this->levels($sponge)]);
        self::assertSame(['mobile', 'MP-1', '30.00'], array_values($this->row('SELECT method, reference, amount FROM reservation_payments WHERE reservation_id = :id', ['id' => $id])));
        $lines = $this->db->fetchAll('SELECT id, product_id FROM reservation_lines WHERE reservation_id = :id ORDER BY id', ['id' => $id]);
        $line = array_column($lines, 'id', 'product_id');

        self::assertSame(['FAC-' . date('Y') . '-0001', $today], array_values($this->row('SELECT reference, invoiced_on FROM invoices WHERE reservation_id = :id', ['id' => $id])), 'La facture naît avec la réservation');
        // Livraison partielle : 1 savon, aucune éponge. La retenue ne baisse que de ce qui est sorti.
        $service->credit($id, ['allow' => '1']); // acompte seulement : le Financier autorise
        $service->deliver($id, ['delivered_on' => $today, 'lines' => [$line[$soap] => '1', $line[$sponge] => '0']]);
        self::assertSame([[9.0, 3.0, 0.0], [50.0, 20.0, 0.0]], [$this->levels($soap), $this->levels($sponge)]);
        self::assertSame('open', $this->value('SELECT status FROM reservations WHERE id = :id', ['id' => $id]));
        foreach ([[$line[$soap] => '4'], [$line[$soap] => 'x'], [$line[$soap] => '0', $line[$sponge] => '']] as $bad) {
            try {
                $service->deliver($id, ['lines' => $bad]);
                self::fail('Livraison refusée attendue : ' . json_encode($bad));
            } catch (ValidationException $e) {
                self::assertArrayHasKey('lines', $e->errors);
            }
        }
        // Entamée, elle ne s'annule plus.
        try {
            $service->cancel($id, ['cancel_reason' => 'Le client renonce']);
            self::fail('Annulation d\'une réservation entamée acceptée');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('cancel_reason', $e->errors);
        }

        // Versements : jamais plus que le reste ; soldée au dernier.
        try {
            $service->pay($id, ['amount' => '51.77']);
            self::fail('Versement supérieur au reste accepté');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('amount', $e->errors);
        }
        $service->pay($id, ['amount' => '20', 'method' => 'cash']);
        self::assertSame(['50.00', null], array_values($this->row('SELECT paid_amount, paid_on FROM reservations WHERE id = :id', ['id' => $id])));

        // Facture : créée d'office avec la réservation, une seule, numérotée, pour le total de la réservation.
        $invoice = (int) $this->value('SELECT id FROM invoices WHERE reservation_id = :id', ['id' => $id]);
        self::assertSame('FAC-' . date('Y') . '-0001', $this->value('SELECT reference FROM invoices WHERE id = :id', ['id' => $invoice]));
        try {
            $service->invoice($id, []);
            self::fail('Deuxième facture acceptée');
        } catch (ValidationException) {
            self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM invoices'));
        }
        $list = $this->json('/invoices/data?draw=1&payment=unpaid');
        self::assertSame([1, '81.76', '50.00', '31.76'], [$list['recordsFiltered'], $list['data'][0]['total'], $list['data'][0]['paid_amount'], $list['data'][0]['balance']]);
        $session = $this->sessionFor($this->admin);
        $sheet = $this->http($session, 'GET', "/invoices/$invoice")->body;
        self::assertStringContainsString('id="invoice-pdf"', $sheet);
        self::assertStringContainsString('BC-77', $sheet);
        self::assertStringContainsString('TVA 16 %', $sheet);
        self::assertStringContainsString("/reservations/$id/pay", $sheet);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*(src=|type="application\/json"))/', $sheet, 'Aucun script inline (CSP)');
        self::assertSame(200, $this->http($session, 'GET', '/invoices')->status);
        self::assertSame(200, $this->http($this->sessionFor($this->createUser('viewer')), 'GET', "/invoices/$invoice")->status);
        self::assertSame(403, $this->http($this->sessionFor($this->createUser('viewer', 'v2@test.local')), 'POST', "/reservations/$id/invoice", [])->status);

        // Solde sans montant : le reste. Puis tout le reste est livré : réservation livrée, rien de retenu.
        $service->pay($id, ['method' => 'bank', 'reference' => 'VIR-9']);
        self::assertSame(['81.76', $today], array_values($this->row('SELECT paid_amount, paid_on FROM reservations WHERE id = :id', ['id' => $id])));
        self::assertSame(3, (int) $this->value('SELECT COUNT(*) FROM reservation_payments WHERE reservation_id = :id', ['id' => $id]));
        self::assertSame(0, $this->json('/invoices/data?draw=1&payment=unpaid')['recordsFiltered']);
        // Tableau de bord, clic sur « Encaissé » : factures payées dans l'intervalle.
        self::assertSame(1, $this->json('/invoices/data?draw=1&paid_from=' . $today . '&paid_to=' . $today)['recordsFiltered']);
        self::assertSame(0, $this->json('/invoices/data?draw=1&paid_from=2000-01-01&paid_to=2000-01-31')['recordsFiltered']);
        $service->deliver($id, ['delivered_on' => $today]);
        self::assertSame('delivered', $this->value('SELECT status FROM reservations WHERE id = :id', ['id' => $id]));
        self::assertSame([[6.0, 0.0, 0.0], [30.0, 0.0, 0.0]], [$this->levels($soap), $this->levels($sponge)]);
        self::assertSame(3, (int) $this->value("SELECT COUNT(*) FROM stock_movements WHERE type = 'out' AND reason = 'sale'"), 'Une sortie par article et par livraison');

        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM invoices'), 'La deuxième livraison ne refacture pas');

        // Une vente ne se saisit pas comme mouvement manuel : elle passe par la réservation.
        foreach ([['reason' => 'sale'], ['reason' => 'sale', 'document' => 'FAC-1']] as $manual) {
            try {
                $this->move($manual + ['type' => 'out', 'product_id' => $sponge, 'quantity' => '1']);
                self::fail('Sortie « vente » manuelle acceptée');
            } catch (ValidationException $e) {
                self::assertArrayHasKey('reason', $e->errors);
            }
        }
        // Sans motif, une sortie manuelle n'est pas une vente.
        $out = $this->move(['type' => 'out', 'product_id' => $sponge, 'quantity' => '1']);
        self::assertSame('consumption', $this->value('SELECT reason FROM stock_movements WHERE id = :id', ['id' => $out]));

        // Compte client : tout est calculé depuis les réservations, factures et versements.
        $account = $this->http($session, 'GET', '/customers/' . $this->customer);
        self::assertSame(200, $account->status);
        self::assertStringContainsString('/invoices/data?customer_id=' . $this->customer, $account->body);
        self::assertStringContainsString('VIR-9', $account->body);
        self::assertSame('0.00', $this->json('/customers/data?draw=1')['data'][0]['balance']);
        self::assertSame(403, $this->http($this->sessionFor($this->createUser('viewer', 'v3@test.local')), 'GET', '/customers/' . $this->customer)->status);

        // La liste donne une ligne par article, les totaux se comptent par réservation.
        $rows = $this->json('/reservations/data?draw=1');
        self::assertSame([1, '1'], [$rows['recordsFiltered'], $rows['totals']['count']]);
        $row = $rows['data'][0];
        self::assertSame([2, 'Savon 1 L, Éponge', '81.76', '0.00', '100', 'FAC-' . date('Y') . '-0001'], [(int) $row['items'], $row['articles'], $row['total'], $row['balance'], $row['delivered_pct'], $row['invoice_reference']]);
        self::assertSame(1, $this->json('/reservations/data?draw=1&search[value]=ponge')['recordsFiltered'], 'Recherche par nom d\'article');
        self::assertSame(1, $this->json('/reservations/data?draw=1&product_id=' . $sponge)['recordsFiltered']);
        self::assertSame(0, $this->json('/reservations/data?draw=1&search[value]=introuvable')['recordsFiltered']);
        // Le détail par article reste disponible pour les rapports : une ligne par article réservé.
        self::assertSame(2, $this->json('/reservations/lines?draw=1')['recordsFiltered']);
        self::assertStringContainsString('FAC-', $this->http($session, 'GET', "/reservations/$id")->body);
    }

    public function testEachDeliveryHasItsNoteAndACustomerReturnCreatesACreditNote(): void
    {
        $soap = $this->product(['sku' => 'SAV-1', 'price' => 10]);
        $this->db->execute('UPDATE products SET tax_enabled = 1, tax_rate = 16 WHERE id = :id', ['id' => $soap]);
        $this->move(['type' => 'in', 'product_id' => $soap, 'quantity' => '10', 'reason' => 'purchase']);
        $service = $this->service($this->admin, ReservationService::class);
        $today = date('Y-m-d');
        $year = date('Y');
        // 4 × 10 = 40 hors taxe, 46,40 TTC, payés d'avance.
        $id = $service->create(['customer_id' => $this->customer, 'warehouse_id' => 1, 'reserved_on' => $today, 'lines' => [$soap => ['quantity' => '4']], 'deposit' => '46.40']);
        $line = (int) $this->value('SELECT id FROM reservation_lines WHERE reservation_id = :id', ['id' => $id]);

        // Rien de livré : rien à retourner.
        try {
            $service->returnGoods($id, ['reason' => 'Erreur', 'lines' => [$line => '1']]);
            self::fail('Retour avant livraison accepté');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('lines', $e->errors);
        }

        // Deux remises, deux bons de livraison numérotés, une seule facture.
        $service->deliver($id, ['delivered_on' => $today, 'lines' => [$line => '3']]);
        $service->deliver($id, ['delivered_on' => $today]);
        $notes = $this->db->fetchAll('SELECT d.reference, x.quantity FROM deliveries d JOIN delivery_lines x ON x.delivery_id = d.id WHERE d.reservation_id = :id ORDER BY d.id', ['id' => $id]);
        self::assertSame([["BL-$year-0001", '3.000'], ["BL-$year-0002", '1.000']], array_map('array_values', $notes));
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM invoices WHERE reservation_id = :id', ['id' => $id]));
        self::assertSame([6.0, 0.0, 0.0], $this->levels($soap));

        // Retour refusé : plus que le livré, quantité invalide, rien de saisi, motif absent.
        foreach ([['reason' => 'Abîmé', 'lines' => [$line => '5']], ['reason' => 'Abîmé', 'lines' => [$line => 'x']], ['reason' => 'Abîmé', 'lines' => [$line => '']], ['lines' => [$line => '1']]] as $bad) {
            try {
                $service->returnGoods($id, $bad);
                self::fail('Retour refusé attendu : ' . json_encode($bad));
            } catch (ValidationException) {
                self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM credit_notes'));
            }
        }

        // 2 bidons reviennent abîmés : ils rentrent en mauvais état, l'avoir vaut 2 × 11,60 et le client a trop payé.
        $credit = $service->returnGoods($id, ['returned_on' => $today, 'reason' => 'Bidons percés', 'state' => 'bad', 'lines' => [$line => '2']]);
        self::assertSame(["AV-$year-0001", '23.20', 'Bidons percés'], array_values($this->row('SELECT reference, amount, reason FROM credit_notes WHERE id = :id', ['id' => $credit])));
        self::assertSame([6.0, 0.0, 2.0], $this->levels($soap));
        self::assertSame(['23.20', '46.40', 'delivered'], array_values($this->row('SELECT total, paid_amount, status FROM reservations WHERE id = :id', ['id' => $id])));
        self::assertSame(['in', 'bad', 'return', '2.000'], array_values($this->row('SELECT type, state, reason, quantity FROM stock_movements WHERE document = :d', ['d' => "AV-$year-0001"])));
        try {
            $service->returnGoods($id, ['reason' => 'Encore', 'lines' => [$line => '3']]);
            self::fail('Retour au-delà du livré non retourné accepté');
        } catch (ValidationException $e) {
            self::assertStringContainsString('2 bidon', $e->errors['lines']);
        }

        // Fiches : bons, avoir, PDF et trop-perçu à rembourser ; la facture ne compte plus que 2 bidons.
        $session = $this->sessionFor($this->admin);
        $sheet = $this->http($session, 'GET', "/reservations/$id")->body;
        foreach (["BL-$year-0002", "AV-$year-0001", 'id="documents-pdf"', 'data-doc-pdf="delivery-', 'data-doc-pdf="credit-', 'À rembourser au client', "/reservations/$id/return"] as $text) {
            self::assertStringContainsString($text, $sheet);
        }
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*(src=|type="application\/json"))/', $sheet, 'Aucun script inline (CSP)');
        $invoice = (int) $this->value('SELECT id FROM invoices WHERE reservation_id = :id', ['id' => $id]);
        $page = $this->http($session, 'GET', "/invoices/$invoice")->body;
        self::assertStringContainsString("AV-$year-0001", $page);
        self::assertStringContainsString('dont 2 bidon retourné(s)', $page);
        $row = $this->json('/invoices/data?draw=1')['data'][0];
        self::assertSame(['23.20', '-23.20'], [$row['total'], $row['balance']]);
        self::assertSame('-23.20', $this->json('/customers/data?draw=1')['data'][0]['balance']);

        // Le reste revient en bon état : de nouveau vendable, plus rien de facturé.
        $service->returnGoods($id, ['reason' => 'Commande annulée par le client', 'lines' => [$line => '2']]);
        self::assertSame([8.0, 0.0, 2.0], $this->levels($soap));
        self::assertSame('0.00', $this->value('SELECT total FROM reservations WHERE id = :id', ['id' => $id]));
        self::assertSame("AV-$year-0002", $this->value('SELECT reference FROM credit_notes ORDER BY id DESC LIMIT 1'));
        self::assertSame(403, $this->http($this->sessionFor($this->createUser('viewer')), 'POST', "/reservations/$id/return", ['reason' => 'x'])->status);
    }

    public function testTheInvoiceIsBornWithTheReservationCanBeRepricedAndPaidBeforeDelivery(): void
    {
        $soap = $this->product(['sku' => 'SAV-1', 'price' => 10]);
        $this->db->execute('UPDATE products SET tax_enabled = 1, tax_rate = 16 WHERE id = :id', ['id' => $soap]);
        $sponge = $this->product(['sku' => 'EPO-1', 'name' => 'Éponge', 'unit' => 'pièce', 'price' => 2]);
        foreach ([$soap, $sponge] as $product) {
            $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '50', 'reason' => 'purchase']);
        }
        $session = $this->sessionFor($this->admin);
        $today = date('Y-m-d');

        // Réservation par l'écran : la facture existe aussitôt, datée du jour, échéance à 30 jours.
        $saved = $this->http($session, 'POST', '/reservations', ['customer_id' => $this->customer, 'warehouse_id' => 1, 'reserved_on' => $today,
            'lines' => [$soap => ['quantity' => '5', 'unit_price' => '10', 'discount' => ''], $sponge => ['quantity' => '10', 'unit_price' => '2', 'discount' => '']]]);
        self::assertSame(302, $saved->status);
        $id = (int) $this->value('SELECT id FROM reservations');
        $invoice = $this->row('SELECT id, reference, invoiced_on, due_on FROM invoices WHERE reservation_id = :id', ['id' => $id]);
        self::assertSame(['FAC-' . date('Y') . '-0001', $today, date('Y-m-d', strtotime('+30 days'))], [$invoice['reference'], $invoice['invoiced_on'], $invoice['due_on']]);
        self::assertSame('78.00', $this->value('SELECT total FROM reservations WHERE id = :id', ['id' => $id]), '5 × 10 + 16 % = 58 ; 10 × 2 = 20');

        // Paiement complet avant toute livraison : soldée, rien n'est sorti du stock.
        self::assertSame(302, $this->http($session, 'POST', "/reservations/$id/pay", ['amount' => '78', 'method' => 'bank', 'invoice_id' => $invoice['id']])->status);
        self::assertSame(['78.00', $today, 'open'], array_values($this->row('SELECT paid_amount, paid_on, status FROM reservations WHERE id = :id', ['id' => $id])));
        self::assertSame([50.0, 5.0, 0.0], $this->levels($soap));
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM deliveries'));

        // Facture modifiable : prix du savon porté à 12, remise de 50 % sur les éponges. 5 × 12 + 16 % = 69,60 ; 10 × 2 − 50 % = 10.
        $page = $this->http($session, 'GET', '/invoices/' . $invoice['id'])->body;
        self::assertStringContainsString('name="lines[', $page);
        $lines = array_column($this->db->fetchAll('SELECT id, product_id FROM reservation_lines WHERE reservation_id = :id', ['id' => $id]), 'id', 'product_id');
        $edit = fn (array $input, array $headers = []) => $this->http($session, 'POST', '/invoices/' . $invoice['id'], ['lines' => $input], $headers);
        self::assertSame(302, $edit([$lines[$soap] => ['unit_price' => '12', 'discount' => ''], $lines[$sponge] => ['unit_price' => '2', 'discount' => '50']])->status);
        self::assertSame(['79.60', '78.00', null], array_values($this->row('SELECT total, paid_amount, paid_on FROM reservations WHERE id = :id', ['id' => $id])), 'Le payé ne couvre plus le total : de nouveau à payer');
        self::assertSame([['12.000000', '0.00'], ['2.000000', '50.00']], array_map('array_values', $this->db->fetchAll('SELECT unit_price, discount FROM reservation_lines WHERE reservation_id = :id ORDER BY product_id', ['id' => $id])));
        self::assertSame([50.0, 5.0, 0.0], $this->levels($soap), 'Modifier la facture ne touche pas au stock');
        self::assertStringContainsString('SAV-1', (string) $this->value("SELECT after_data FROM activity_log WHERE entity_type = 'reservation' AND entity_id = :id ORDER BY id DESC LIMIT 1", ['id' => $id]), 'Changement tracé au journal');

        // Refus : rien de changé, montant invalide ; le lecteur ne modifie pas.
        self::assertSame(422, $edit([$lines[$soap] => ['unit_price' => '12', 'discount' => ''], $lines[$sponge] => ['unit_price' => '2', 'discount' => '50']], self::AJAX)->status);
        self::assertSame(422, $edit([$lines[$soap] => ['unit_price' => '-1']], self::AJAX)->status);
        self::assertSame(422, $edit([$lines[$soap] => ['unit_price' => '12', 'discount' => '120']], self::AJAX)->status);
        self::assertSame(403, $this->http($this->sessionFor($this->createUser('viewer')), 'POST', '/invoices/' . $invoice['id'], ['lines' => []])->status);

        // Baisse du prix sous le payé : soldée, le trop-perçu apparaît.
        self::assertSame(302, $edit([$lines[$soap] => ['unit_price' => '10', 'discount' => '']])->status);
        self::assertSame(['68.00', $today], array_values($this->row('SELECT total, paid_on FROM reservations WHERE id = :id', ['id' => $id])));
        self::assertStringContainsString('À rembourser au client', $this->http($session, 'GET', '/invoices/' . $invoice['id'])->body);

        // Livraison après paiement : bon de livraison, pas de deuxième facture.
        $this->service($this->admin, ReservationService::class)->deliver($id, ['delivered_on' => $today]);
        self::assertSame([1, 1], [(int) $this->value('SELECT COUNT(*) FROM invoices'), (int) $this->value('SELECT COUNT(*) FROM deliveries')]);

        // Annulation avant livraison : la facture reste, numérotée, mais annulée et hors des totaux.
        $other = $this->reserve($sponge, '5');
        $second = (int) $this->value('SELECT id FROM invoices WHERE reservation_id = :id', ['id' => $other]);
        self::assertSame('2', $this->json('/invoices/data?draw=1')['totals']['count']);
        $this->service($this->admin, ReservationService::class)->cancel($other, ['cancel_reason' => 'Le client renonce']);
        self::assertSame('1', $this->json('/invoices/data?draw=1')['totals']['count']);
        self::assertSame(2, $this->json('/invoices/data?draw=1')['recordsFiltered']);
        $cancelled = $this->http($session, 'GET', "/invoices/$second")->body;
        self::assertStringContainsString('Annulée', $cancelled);
        self::assertStringNotContainsString('name="lines[', $cancelled);
        self::assertSame(422, $this->http($session, 'POST', "/invoices/$second", ['lines' => [1 => ['unit_price' => '1']]], self::AJAX)->status);
    }

    public function testASignedDeliveryNoteIsUploadedForEachDeliveryOfAReservation(): void
    {
        $dir = sys_get_temp_dir() . '/jek-deliveries-' . bin2hex(random_bytes(4));
        \App\Services\DeliveryService::$storage = $dir;
        try {
            $soap = $this->product(['sku' => 'SAV-1', 'price' => 10]);
            $this->move(['type' => 'in', 'product_id' => $soap, 'quantity' => '10', 'reason' => 'purchase']);
            $service = $this->service($this->admin, ReservationService::class);
            $today = date('Y-m-d');
            $id = $service->create(['customer_id' => $this->customer, 'warehouse_id' => 1, 'reserved_on' => $today, 'lines' => [$soap => ['quantity' => '4']], 'credit' => '1']);
            $line = (int) $this->value('SELECT id FROM reservation_lines WHERE reservation_id = :id', ['id' => $id]);
            // Une réservation, deux livraisons : deux bons, chacun à faire signer.
            $service->deliver($id, ['delivered_on' => $today, 'lines' => [$line => '3']]);
            $service->deliver($id, ['delivered_on' => $today]);
            [$first, $second] = array_map('intval', array_column($this->db->fetchAll('SELECT id FROM deliveries WHERE reservation_id = :id ORDER BY id', ['id' => $id]), 'id'));

            $list = $this->json('/deliveries/data?draw=1');
            self::assertSame(2, $list['recordsFiltered']);
            self::assertSame(['2', '0', '2'], [$list['totals']['count'], $list['totals']['signed'], $list['totals']['unsigned']]);
            self::assertSame('Savon 1 L', $list['data'][0]['articles']);

            $clerk = $this->sessionFor($this->createUser('clerk'));
            // Fiche réservation : chaque bon non signé a son bouton « Faire signer » et sa fenêtre (imprimer, puis déposer).
            $page = $this->http($clerk, 'GET', "/reservations/$id")->body;
            self::assertStringContainsString('data-dialog-open="dlg-sign-' . $first . '"', $page);
            self::assertStringContainsString('id="dlg-sign-' . $second . '"', $page);
            self::assertStringContainsString("/deliveries/$first/sign", $page);
            self::assertStringNotContainsString("/deliveries/$first/signed", $page);
            // Fiche facture : même parcours et mêmes bons ; le Financier voit les bons, sans « Faire signer ».
            $invoice = (int) $this->value('SELECT id FROM invoices WHERE reservation_id = :id', ['id' => $id]);
            $adminPage = $this->http($this->sessionFor($this->createUser('admin')), 'GET', "/invoices/$invoice")->body;
            self::assertStringContainsString('rs-steps', $adminPage);
            self::assertStringContainsString('id="dlg-sign-' . $first . '"', $adminPage);
            $financePage = $this->http($this->sessionFor($this->createUser('finance')), 'GET', "/invoices/$invoice")->body;
            self::assertStringContainsString('data-doc-pdf="delivery-' . $first . '"', $financePage);
            self::assertStringNotContainsString('dlg-sign-', $financePage);
            $clerk = $this->sessionFor($this->createUser('clerk'));
            $sheet = $this->http($clerk, 'GET', "/deliveries/$first")->body;
            self::assertStringContainsString("/deliveries/$first/sign", $sheet);
            self::assertStringContainsString("/deliveries/$second", $sheet, 'Autre bon de la réservation rappelé');
            self::assertDoesNotMatchRegularExpression('/<script(?![^>]*(src=|type="application\/json"))/', $sheet, 'Aucun script inline (CSP)');
            self::assertSame(404, $this->http($clerk, 'GET', "/deliveries/$first/signed")->status);

            $upload = static function (string $name, string $content) use ($dir): array {
                $tmp = tempnam(sys_get_temp_dir(), 'jek');
                file_put_contents($tmp, $content);

                return ['signed_file' => ['name' => $name, 'type' => 'application/pdf', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($content)]];
            };
            $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
            $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');

            // Sans fichier, ou un fichier qui n'est ni PDF ni image (même nommé .pdf) : refusé.
            $none = $this->http($clerk, 'POST', "/deliveries/$first/sign", ['received_by' => 'Paul'], self::AJAX);
            self::assertSame(422, $none->status);
            self::assertArrayHasKey('signed_file', json_decode($none->body, true)['errors']);
            $fake = $this->http($clerk, 'POST', "/deliveries/$first/sign", [], self::AJAX, $upload('bon.pdf', '<?php echo 1;'));
            self::assertSame(422, $fake->status);
            self::assertArrayHasKey('signed_file', json_decode($fake->body, true)['errors']);
            $big = $upload('bon.pdf', $pdf);
            $big['signed_file']['size'] = \App\Services\DeliveryService::MAX_BYTES + 1;
            self::assertSame(422, $this->http($clerk, 'POST', "/deliveries/$first/sign", [], self::AJAX, $big)->status);
            self::assertNull($this->value('SELECT signed_at FROM deliveries WHERE id = :id', ['id' => $first]));

            // Bon signé déposé : rangé hors du site sous un nom au hasard, servi tel quel.
            self::assertSame(302, $this->http($clerk, 'POST', "/deliveries/$first/sign", ['received_by' => 'Paul Ilunga'], [], $upload('..\\scan bon.pdf', $pdf))->status);
            $row = $this->row('SELECT received_by, signed_file, signed_name, signed_mime, signed_at, signed_by FROM deliveries WHERE id = :id', ['id' => $first]);
            self::assertSame(['Paul Ilunga', 'scan bon.pdf', 'application/pdf'], [$row['received_by'], $row['signed_name'], $row['signed_mime']]);
            self::assertNotNull($row['signed_at']);
            self::assertNotNull($row['signed_by']);
            self::assertFileExists("$dir/{$row['signed_file']}");
            $served = $this->http($clerk, 'GET', "/deliveries/$first/signed");
            self::assertSame([200, $pdf, 'application/pdf'], [$served->status, $served->body, $served->headers['Content-Type']]);
            self::assertStringContainsString('inline', $served->headers['Content-Disposition']);
            self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM activity_log WHERE entity_type = 'delivery' AND entity_id = :id", ['id' => $first]));
            // Une fois signé : plus de « Faire signer » pour ce bon, mais l'aperçu du bon signé.
            $page = $this->http($clerk, 'GET', "/reservations/$id")->body;
            self::assertStringNotContainsString('dlg-sign-' . $first . '"', $page);
            self::assertStringContainsString("/deliveries/$first/signed", $page);
            self::assertStringContainsString('data-file-preview', $page);

            // Un nouveau dépôt remplace l'ancien fichier ; l'autre bon reste à signer.
            self::assertSame(302, $this->http($clerk, 'POST', "/deliveries/$first/sign", ['received_by' => 'Paul Ilunga'], [], $upload('photo.png', $png))->status);
            self::assertFileDoesNotExist("$dir/{$row['signed_file']}");
            self::assertSame('image/png', $this->http($clerk, 'GET', "/deliveries/$first/signed")->headers['Content-Type']);
            self::assertCount(1, glob("$dir/*"));
            $totals = $this->json('/deliveries/data?draw=1&signed=no');
            self::assertSame([1, '1', '1'], [$totals['recordsFiltered'], $totals['totals']['count'], $totals['totals']['unsigned']]);
            self::assertSame($second, (int) $totals['data'][0]['id']);
            self::assertSame(1, $this->json('/deliveries/data?draw=1&signed=yes&search[value]=ilunga')['recordsFiltered']);
            $reservation = $this->http($clerk, 'GET', "/reservations/$id")->body;
            self::assertStringContainsString("/deliveries/$second", $reservation);

            // Le lecteur consulte le bon et le bon signé, sans rien déposer.
            $viewer = $this->sessionFor($this->createUser('viewer'));
            self::assertSame(200, $this->http($viewer, 'GET', '/deliveries')->status);
            self::assertStringNotContainsString("/deliveries/$second/sign", $this->http($viewer, 'GET', "/deliveries/$second")->body);
            self::assertSame(200, $this->http($viewer, 'GET', "/deliveries/$first/signed")->status);
            self::assertSame(403, $this->http($viewer, 'POST', "/deliveries/$second/sign", [], [], $upload('bon.pdf', $pdf))->status);
            self::assertSame(404, $this->http($clerk, 'GET', '/deliveries/9999')->status);
        } finally {
            \App\Services\DeliveryService::$storage = null;
            array_map('unlink', glob("$dir/*") ?: []);
            @rmdir($dir);
        }
    }

    public function testEveryManualMovementIsBackedByAVoucherThatGroupsItsItems(): void
    {
        $dir = sys_get_temp_dir() . '/jek-vouchers-' . bin2hex(random_bytes(4));
        \App\Services\VoucherService::$storage = $dir;
        try {
            $soap = $this->product(['sku' => 'SAV-1', 'name' => 'Savon 1 L']);
            $sponge = $this->product(['sku' => 'EPO-1', 'name' => 'Éponge']);
            $this->db->execute("INSERT INTO warehouses (id, site_id, code, name) VALUES (2, 1, 'MG', 'Magasin')");
            $admin = $this->sessionFor($this->admin);
            $today = date('Y-m-d');
            $year = date('Y');

            // Une entrée de deux articles : un seul bon d'entrée, deux mouvements ; on arrive sur la fiche du bon.
            $saved = $this->http($admin, 'POST', '/movements', ['type' => 'in', 'state' => 'good', 'reason' => 'purchase', 'warehouse_id' => 1, 'moved_on' => $today, 'document' => 'FAC-778',
                'lines' => [$soap => ['quantity' => '10', 'unit_cost' => '2'], $sponge => ['quantity' => '4', 'unit_cost' => '1.5']]]);
            self::assertSame(302, $saved->status);
            $be = $this->row('SELECT id, reference, type, reason, document, warehouse_id, created_by FROM stock_vouchers');
            self::assertSame(["BE-$year-0001", 'in', 'purchase', 'FAC-778', 1, $this->admin], [$be['reference'], $be['type'], $be['reason'], $be['document'], (int) $be['warehouse_id'], (int) $be['created_by']]);
            self::assertStringEndsWith('/vouchers/' . $be['id'], $saved->headers['Location']);
            self::assertSame(2, (int) $this->value('SELECT COUNT(*) FROM stock_movements WHERE voucher_id = :v', ['v' => $be['id']]));

            // Un seul article (service) : il a aussi son bon. Chaque type a son préfixe et sa numérotation.
            $this->move(['type' => 'out', 'product_id' => $soap, 'quantity' => '1', 'reason' => 'consumption']);
            $this->move(['type' => 'transfer', 'product_id' => $soap, 'quantity' => '3', 'to_warehouse_id' => 2]);
            $this->move(['type' => 'adjust', 'product_id' => $soap, 'counted' => '5']);
            $this->move(['type' => 'downgrade', 'product_id' => $sponge, 'quantity' => '1', 'reason' => 'damaged']);
            $this->move(['type' => 'in', 'product_id' => $sponge, 'quantity' => '2', 'reason' => 'purchase']);
            $refs = array_column($this->db->fetchAll('SELECT reference FROM stock_vouchers ORDER BY id'), 'reference');
            self::assertSame(["BE-$year-0001", "BS-$year-0001", "BT-$year-0001", "INV-$year-0001", "BC-$year-0001", "BE-$year-0002"], $refs);
            self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM stock_movements WHERE voucher_id IS NULL'));

            // Un lot refusé (stock insuffisant) ne laisse ni mouvement ni bon.
            $refused = $this->http($admin, 'POST', '/movements', ['type' => 'out', 'reason' => 'consumption', 'warehouse_id' => 1, 'moved_on' => $today,
                'lines' => [$sponge => ['quantity' => '1'], $soap => ['quantity' => '999']]], self::AJAX);
            self::assertSame(422, $refused->status);
            self::assertSame(6, (int) $this->value('SELECT COUNT(*) FROM stock_vouchers'));

            // Livraison d'une réservation et retour client : bon de livraison et avoir, pas de bon de stock.
            $service = $this->service($this->admin, ReservationService::class);
            $id = $service->create(['customer_id' => $this->customer, 'warehouse_id' => 1, 'reserved_on' => $today, 'lines' => [$soap => ['quantity' => '2']], 'credit' => '1']);
            $service->deliver($id, ['delivered_on' => $today]);
            $line = (int) $this->value('SELECT id FROM reservation_lines WHERE reservation_id = :id', ['id' => $id]);
            $service->returnGoods($id, ['reason' => 'Erreur', 'state' => 'good', 'lines' => [$line => '1']]);
            self::assertSame(6, (int) $this->value('SELECT COUNT(*) FROM stock_vouchers'));
            self::assertSame(2, (int) $this->value("SELECT COUNT(*) FROM stock_movements WHERE voucher_id IS NULL AND reason IN ('sale', 'return')"));

            // Répertoire, fiche et journal des mouvements.
            $list = $this->json('/vouchers/data?draw=1&type=in');
            self::assertSame([2, '2', '2'], [$list['recordsFiltered'], $list['totals']['count'], $list['totals']['unsigned']]);
            self::assertSame(1, $this->json('/vouchers/data?draw=1&search[value]=FAC-778')['recordsFiltered']);
            self::assertSame(1, $this->json('/vouchers/data?draw=1&warehouse_id=2')['recordsFiltered']);
            $sheet = $this->http($admin, 'GET', '/vouchers/' . $be['id'])->body;
            self::assertStringContainsString('Savon 1 L', $sheet);
            self::assertStringContainsString('Éponge', $sheet);
            self::assertStringContainsString('FAC-778', $sheet);
            self::assertDoesNotMatchRegularExpression('/<script(?![^>]*(src=|type="application\/json"))/', $sheet, 'Aucun script inline (CSP)');
            self::assertSame(200, $this->http($admin, 'GET', '/vouchers')->status);
            self::assertSame("BE-$year-0001", $this->json('/movements/data?draw=1&search[value]=' . "BE-$year-0001")['data'][0]['voucher_reference']);
            self::assertStringContainsString('/vouchers/' . $be['id'], $this->http($admin, 'GET', '/products/' . $soap)->body);

            // Justificatif : PDF accepté, autre contenu refusé, consultation ouverte au lecteur, dépôt réservé.
            $upload = static function (string $name, string $content): array {
                $tmp = tempnam(sys_get_temp_dir(), 'jek');
                file_put_contents($tmp, $content);

                return ['signed_file' => ['name' => $name, 'type' => 'application/pdf', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($content)]];
            };
            $pdf = "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n";
            $clerk = $this->sessionFor($this->createUser('clerk'));
            $path = '/vouchers/' . $be['id'];
            self::assertSame(404, $this->http($clerk, 'GET', "$path/signed")->status);
            self::assertSame(422, $this->http($clerk, 'POST', "$path/sign", [], self::AJAX, $upload('bon.pdf', 'pas un pdf'))->status);
            self::assertSame(302, $this->http($clerk, 'POST', "$path/sign", ['received_by' => 'Chef de dépôt'], [], $upload('bon-entree.pdf', $pdf))->status);
            $row = $this->row('SELECT received_by, signed_file, signed_name, signed_at FROM stock_vouchers WHERE id = :id', ['id' => $be['id']]);
            self::assertSame(['Chef de dépôt', 'bon-entree.pdf'], [$row['received_by'], $row['signed_name']]);
            self::assertFileExists("$dir/{$row['signed_file']}");
            self::assertSame(1, $this->json('/vouchers/data?draw=1&signed=yes')['recordsFiltered']);
            self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM activity_log WHERE entity_type = 'voucher' AND entity_id = :id", ['id' => $be['id']]));
            $viewer = $this->sessionFor($this->createUser('viewer'));
            self::assertSame($pdf, $this->http($viewer, 'GET', "$path/signed")->body);
            self::assertStringNotContainsString("$path/sign\"", $this->http($viewer, 'GET', $path)->body);
            self::assertSame(403, $this->http($viewer, 'POST', "$path/sign", [], [], $upload('bon.pdf', $pdf))->status);
            self::assertSame(404, $this->http($admin, 'GET', '/vouchers/9999')->status);
        } finally {
            \App\Services\VoucherService::$storage = null;
            array_map('unlink', glob("$dir/*") ?: []);
            @rmdir($dir);
        }
    }

    public function testVatIsSetOnEachItemAndAppliedAutomatically(): void
    {
        $products = $this->service($this->admin, \App\Services\ProductService::class);
        // Activée sans taux : refusée. Activée à 16 % : enregistrée. Désactivée : le taux reste en mémoire, rien n'est facturé.
        try {
            $products->create(['name' => 'Seau 10 L', 'unit' => 'pièce', 'price' => '10', 'tax_enabled' => '1', 'tax_rate' => '', 'is_active' => '1']);
            self::fail('TVA activée sans taux acceptée');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('tax_rate', $e->errors);
        }
        $taxed = $products->create(['name' => 'Seau 10 L', 'unit' => 'pièce', 'price' => '10', 'tax_enabled' => '1', 'tax_rate' => '16', 'is_active' => '1']);
        $free = $products->create(['name' => 'Balai', 'unit' => 'pièce', 'price' => '10', 'tax_enabled' => '0', 'tax_rate' => '16', 'is_active' => '1']);
        self::assertSame([['1', '16.00'], ['0', '16.00']], array_map(
            fn (int $id): array => array_map('strval', array_values($this->row('SELECT tax_enabled, tax_rate FROM products WHERE id = :id', ['id' => $id]))), [$taxed, $free]));
        foreach ([$taxed, $free] as $id) {
            $this->move(['type' => 'in', 'product_id' => $id, 'quantity' => '5', 'reason' => 'purchase']);
        }
        self::assertSame('11.60', $this->value('SELECT total FROM reservations WHERE id = :id', ['id' => $this->reserve($taxed, '1')]));
        self::assertSame('10.00', $this->value('SELECT total FROM reservations WHERE id = :id', ['id' => $this->reserve($free, '1')]));

        $session = $this->sessionFor($this->admin);
        self::assertStringContainsString('name="tax_enabled"', $this->http($session, 'GET', "/products/$taxed/edit")->body);
        self::assertStringContainsString('TVA 16 %', $this->http($session, 'GET', "/products/$taxed")->body);
        self::assertStringContainsString('sans TVA', $this->http($session, 'GET', "/products/$free")->body);
        // La saisie d'une réservation reçoit le taux de chaque article pour calculer en direct.
        self::assertMatchesRegularExpression('/"tax":16[,}]/', $this->http($session, 'GET', '/reservations/create')->body);
    }

    public function testReservationScreensWorkThroughHttpWithTheRightsOfEachRole(): void
    {
        $product = $this->product(['sku' => 'SAV-1']);
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '10', 'reason' => 'purchase']);
        $sales = $this->sessionFor($this->createUser('manager'));
        $clerk = $this->sessionFor($this->createUser('clerk'));
        $finance = $this->sessionFor($this->createUser('finance'));

        self::assertSame(302, $this->http($sales, 'POST', '/customers', ['name' => 'Hôtel Lubumbashi', 'phone' => '0970 000 003', 'is_active' => '1'])->status);
        $customer = (int) $this->value("SELECT id FROM customers WHERE name = 'Hôtel Lubumbashi'");
        $form = $this->http($sales, 'GET', '/reservations/create?product_id=' . $product)->body;
        self::assertStringContainsString('data-reservation-form', $form);
        self::assertStringContainsString('id="reservation-data"', $form);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*(src=|type="application\/json"))/', $form, 'Aucun script inline (CSP)');

        $saved = $this->http($sales, 'POST', '/reservations', ['customer_id' => $customer, 'product_id' => $product, 'warehouse_id' => 1, 'quantity' => '4', 'unit_price' => '5', 'reserved_on' => date('Y-m-d')]);
        self::assertSame(302, $saved->status);
        $id = (int) $this->value('SELECT id FROM reservations');
        $refused = $this->http($sales, 'POST', '/reservations', ['customer_id' => $customer, 'product_id' => $product, 'warehouse_id' => 1, 'quantity' => '7', 'reserved_on' => date('Y-m-d')], self::AJAX);
        self::assertSame(422, $refused->status);
        self::assertArrayHasKey('quantity', json_decode($refused->body, true)['errors']);

        // Une ligne refusée renvoie sur l'écran, la saisie est réaffichée.
        $multi = $this->http($sales, 'POST', '/reservations', ['customer_id' => $customer, 'warehouse_id' => 1, 'reserved_on' => date('Y-m-d'), 'lines' => [$product => ['quantity' => '9', 'unit_price' => '5', 'discount' => '']]], self::AJAX);
        self::assertSame(422, $multi->status);
        self::assertStringContainsString('Savon 1 L', json_decode($multi->body, true)['errors']['lines']);

        self::assertSame(302, $this->http($finance, 'POST', "/reservations/$id/credit", ['allow' => '1'])->status);
        $sheet = $this->http($clerk, 'GET', "/reservations/$id")->body;
        self::assertStringContainsString('Hôtel Lubumbashi', $sheet);
        self::assertStringContainsString("/reservations/$id/deliver", $sheet);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*(src=|type="application\/json"))/', $sheet, 'Aucun script inline (CSP)');
        // Le magasinier voit les quantités à livrer, sans aucun montant ni action commerciale.
        self::assertStringNotContainsString('sd-totals', $sheet, 'Pas de bloc des totaux');
        self::assertStringNotContainsString(format_money(20), $sheet, 'Aucun montant');
        self::assertStringNotContainsString("/reservations/$id/pay", $sheet);
        self::assertStringNotContainsString("/reservations/$id/cancel", $sheet);
        foreach (['/customers', '/reservations', "/reservations/$id/cancel", "/reservations/$id/invoice"] as $path) {
            self::assertSame(403, $this->http($clerk, 'POST', $path, ['name' => 'x'])->status, "magasinier $path");
        }
        self::assertArrayNotHasKey('amount', json_decode($this->http($clerk, 'GET', '/reservations/lines?draw=1')->body, true)['data'][0]);
        // Le financier voit les montants mais ne livre pas.
        self::assertStringContainsString(format_money(20), $this->http($finance, 'GET', "/reservations/$id")->body);
        self::assertStringNotContainsString("/reservations/$id/deliver", $this->http($finance, 'GET', "/reservations/$id")->body);

        // Listes : la réservation, puis le détail « articles et clients » d'un article (fenêtre ouverte depuis les rapports).
        $list = $this->json('/reservations/lines?draw=1&status=open&product_id=' . $product);
        self::assertSame([1, 'Hôtel Lubumbashi', 'SAV-1', '4.000', 20.0], [$list['recordsFiltered'], $list['data'][0]['customer_name'], $list['data'][0]['sku'], $list['data'][0]['quantity'], (float) $list['data'][0]['amount']]);
        self::assertSame(0, $this->json('/reservations/data?draw=1&status=open&payment=paid')['recordsFiltered']);
        // Le magasinier n'encaisse pas ; le financier, oui.
        self::assertSame(403, $this->http($clerk, 'POST', "/reservations/$id/pay", ['paid_on' => date('Y-m-d')])->status);
        self::assertSame(302, $this->http($finance, 'POST', "/reservations/$id/pay", ['paid_on' => date('Y-m-d')])->status);
        self::assertSame(1, $this->json('/reservations/data?draw=1&status=open&payment=paid')['recordsFiltered']);
        self::assertSame(1, (int) $this->json('/customers/data?draw=1&search[value]=lubum')['data'][0]['open_reservations']);
        // Fiche article : réservé et non réservé visibles.
        $row = $this->json('/products/data?draw=1')['data'][0];
        self::assertSame(['10.000', '4.000', '6.000'], [$row['quantity'], $row['reserved_quantity'], $row['available']]);
        self::assertStringContainsString('/reservations/create?product_id=' . $product, $this->http($sales, 'GET', '/products/' . $product)->body);

        // Le lecteur consulte, sans rien enregistrer.
        $viewer = $this->sessionFor($this->createUser('viewer'));
        self::assertSame(200, $this->http($viewer, 'GET', '/reservations')->status);
        self::assertSame(200, $this->http($viewer, 'GET', "/reservations/$id")->status);
        self::assertStringNotContainsString("/reservations/$id/deliver", $this->http($viewer, 'GET', "/reservations/$id")->body);
        foreach (["/reservations/$id/deliver", "/reservations/$id/cancel", '/reservations', '/customers'] as $path) {
            self::assertSame(403, $this->http($viewer, 'POST', $path, ['delivered_on' => date('Y-m-d')])->status, $path);
        }

        self::assertSame(302, $this->http($clerk, 'POST', "/reservations/$id/deliver", ['delivered_on' => date('Y-m-d')])->status);
        self::assertSame([6.0, 0.0, 0.0], $this->levels($product));
    }

    public function testUnpaidGoodsLeaveOnlyWithFinanceApproval(): void
    {
        $today = date('Y-m-d');
        $product = $this->product(['name' => 'Savon', 'price' => 10]);
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '20', 'reason' => 'purchase']);
        $id = $this->reserve($product, '4', ['deposit' => '15']);
        $clerk = $this->sessionFor($this->createUser('clerk'));
        $finance = $this->sessionFor($this->createUser('finance'));
        $pending = fn (): array => json_decode($this->http($clerk, 'GET', '/deliveries/pending', ['draw' => '1'])->body, true)['data'];
        $service = $this->service($this->admin, ReservationService::class);

        // En attente : visible du magasinier, état du paiement sans aucune somme, et livraison refusée même à la Direction.
        $row = $pending()[0];
        self::assertSame(['partial', 0, 'Savon|4.000|'], [$row['payment_state'], (int) $row['deliverable'], substr($row['to_deliver'], 0, 12)]);
        foreach (['total', 'paid_amount', 'balance', 'paid_on'] as $money) {
            self::assertArrayNotHasKey($money, $row);
        }
        $sheet = $this->http($clerk, 'GET', "/reservations/$id")->body;
        self::assertStringNotContainsString("/reservations/$id/deliver", $sheet);
        self::assertStringNotContainsString("/reservations/$id/credit", $sheet);
        try {
            $service->deliver($id, ['delivered_on' => $today]);
            self::fail('Livraison non payée acceptée sans accord');
        } catch (ValidationException) {
            self::assertSame([20.0, 4.0, 0.0], $this->levels($product));
        }

        // Le magasinier ne s'autorise pas lui-même ; le Financier autorise, retire, autorise de nouveau.
        self::assertSame(403, $this->http($clerk, 'POST', "/reservations/$id/credit", ['allow' => '1'])->status);
        self::assertStringContainsString("/reservations/$id/credit", $this->http($finance, 'GET', "/reservations/$id")->body);
        foreach (['1' => 1, '0' => 0] as $allow => $expected) {
            self::assertSame(302, $this->http($finance, 'POST', "/reservations/$id/credit", ['allow' => (string) $allow, 'credit_note' => 'Client fidèle'])->status);
            self::assertSame($expected, (int) $pending()[0]['deliverable']);
        }
        $service->credit($id, ['allow' => '1']);
        self::assertStringContainsString("/reservations/$id/deliver", $this->http($clerk, 'GET', "/reservations/$id")->body);
        self::assertSame(302, $this->http($clerk, 'POST', "/reservations/$id/deliver", ['delivered_on' => $today])->status);
        self::assertSame([16.0, 0.0, 0.0], $this->levels($product));
        self::assertSame([], $pending(), 'Livrée : elle quitte la liste');
        // Le Financier n'a pas le menu Livraisons, mais ouvre le bon depuis la réservation.
        foreach (['/deliveries', '/deliveries/data', '/deliveries/pending'] as $path) {
            self::assertSame(403, $this->http($finance, 'GET', $path)->status, $path);
        }
        $note = $this->http($finance, 'GET', '/deliveries/' . $this->value('SELECT MAX(id) FROM deliveries'));
        self::assertSame(200, $note->status);
        self::assertDoesNotMatchRegularExpression('~href="[^"]*/deliveries"~', $note->body);
        self::assertMatchesRegularExpression('~href="[^"]*/deliveries"~', $this->http($clerk, 'GET', '/deliveries')->body);
        self::assertSame('25.00', $this->value('SELECT total - paid_amount FROM reservations WHERE id = :id', ['id' => $id]), 'La dette du client ne change pas');

        // Payée en entier : livrable sans accord, et plus rien à autoriser.
        $paid = $this->reserve($product, '2', ['paid' => '1']);
        try {
            $service->credit($paid, ['allow' => '1']);
            self::fail('Crédit autorisé sur une réservation payée');
        } catch (ValidationException) {
        }
        $service->deliver($paid, ['delivered_on' => $today]);
        // Accord donné dès la réservation.
        $credit = $this->reserve($product, '1', ['credit' => '1']);
        self::assertSame(1, (int) $pending()[0]['deliverable']);
        $service->deliver($credit, ['delivered_on' => $today]);
        self::assertSame([13.0, 0.0, 0.0], $this->levels($product));
    }

    /** Sortie, motif « Vente » : le Magasinier livre une réservation, sans montant ni sortie libre. */
    public function testSaleReasonDeliversAReservation(): void
    {
        $today = date('Y-m-d');
        $product = $this->product(['name' => 'Savon', 'price' => 7.77]);
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '20', 'reason' => 'purchase']);
        $ready = $this->reserve($product, '4', ['paid' => '1']);
        $waiting = $this->reserve($product, '3');
        $clerk = $this->sessionFor($this->createUser('clerk'));
        $page = fn (): string => $this->http($clerk, 'GET', '/movements/create', ['type' => 'out'])->body;
        $html = $page();
        self::assertStringContainsString('"value":"sale"', $html);
        self::assertStringContainsString("/reservations/$ready/deliver", $html);
        self::assertStringNotContainsString("/reservations/$waiting/deliver", $html, 'Non payée : visible mais bloquée');
        self::assertSame(2, substr_count($html, 'data-mv-sale-item'));
        self::assertDoesNotMatchRegularExpression('/"(cost|price)"|7[.,]77|31[.,]08|23[.,]31/', $html, 'Aucun montant');

        // Trop demandé : refusé, la saisie revient sur la même réservation et ne devient pas une sortie d'articles.
        $line = (int) $this->value('SELECT id FROM reservation_lines WHERE reservation_id = :r', ['r' => $ready]);
        $send = fn (string $q): int => $this->http($clerk, 'POST', "/reservations/$ready/deliver", ['sale_id' => (string) $ready, 'delivered_on' => $today, 'lines' => [$line => $q]])->status;
        self::assertSame(302, $send('9'));
        self::assertSame([20.0, 7.0, 0.0], $this->levels($product));
        $html = $page();
        self::assertStringContainsString('data-value="sale"', $html);
        self::assertStringContainsString('value="9"', $html);
        self::assertStringContainsString('"lines":[]', $html);

        // Livrée en deux fois : elle reste dans la liste avec le reste, puis la quitte.
        self::assertSame(302, $send('1'));
        self::assertSame([19.0, 6.0, 0.0], $this->levels($product));
        self::assertStringContainsString('Savon × 3', $page());
        self::assertSame(302, $send('3'));
        self::assertSame([16.0, 3.0, 0.0], $this->levels($product));
        self::assertSame(1, substr_count($page(), 'data-mv-sale-item'));
        self::assertSame('2', (string) $this->value('SELECT COUNT(*) FROM deliveries'));
    }

    public function testReportsGiveGoodBadSupplyMovementsAndReservedPaidFree(): void
    {
        $supplier = $this->db->insert("INSERT INTO suppliers (name) VALUES ('Kat Distribution')");
        $soap = $this->product(['sku' => 'A-SAV', 'name' => 'Savon']);
        $sponge = $this->product(['sku' => 'B-EPO', 'name' => 'Éponge', 'unit' => 'pièce', 'cost' => 1, 'price' => 3]);
        $lastMonth = date('Y-m-d', strtotime('first day of last month'));
        $this->move(['type' => 'in', 'product_id' => $soap, 'quantity' => '10', 'unit_cost' => '2', 'reason' => 'purchase', 'supplier_id' => $supplier, 'moved_on' => $lastMonth]);
        $this->move(['type' => 'in', 'product_id' => $soap, 'quantity' => '20', 'unit_cost' => '2', 'reason' => 'purchase', 'supplier_id' => $supplier]);
        $this->move(['type' => 'in', 'product_id' => $sponge, 'quantity' => '8', 'unit_cost' => '1', 'reason' => 'purchase']);
        $this->move(['type' => 'in', 'product_id' => $sponge, 'quantity' => '2', 'reason' => 'return']);
        $this->move(['type' => 'out', 'product_id' => $soap, 'quantity' => '5', 'reason' => 'consumption']);
        $this->move(['type' => 'downgrade', 'product_id' => $soap, 'quantity' => '3', 'reason' => 'damaged']);
        $this->reserve($soap, '4');
        $this->reserve($soap, '6', ['paid' => '1']);

        // Bon état : stock vendable, réservé, disponible ; la valeur ne compte pas le mauvais état.
        $good = $this->json('/reports/good/data?draw=1');
        $rows = array_column($good['data'], null, 'sku');
        self::assertSame(['22.000', '10.000', '12.000'], [$rows['A-SAV']['quantity'], $rows['A-SAV']['reserved_quantity'], $rows['A-SAV']['available']]);
        self::assertSame(['2', '1', '0'], [$good['totals']['good_items'], $good['totals']['reserved_items'], $good['totals']['out']]);
        self::assertStringContainsString('54', $good['totals']['good_value'], '22 × 2 + 10 × 1');

        // Mauvais état : seulement les articles touchés, valorisés à part, avec les déclassements de la période.
        $bad = $this->json('/reports/bad/data?draw=1&from=' . date('Y-m-01') . '&to=' . date('Y-m-d'));
        self::assertSame(['A-SAV'], array_column($bad['data'], 'sku'));
        self::assertSame(['3.000', 6.0], [$bad['data'][0]['bad_quantity'], (float) $bad['data'][0]['bad_value']]);
        self::assertSame(['1', '1'], [$bad['totals']['bad_items'], $bad['totals']['downgrades']]);
        self::assertStringContainsString('6', $bad['totals']['downgrade_value']);

        // Approvisionnements : entrées d'achat de la période par fournisseur et article ; les retours n'en font pas partie.
        $supply = $this->json('/reports/supply/data?by=item&draw=1&from=' . date('Y-m-01') . '&to=' . date('Y-m-d'));
        $lines = array_column($supply['data'], null, 'product_name');
        self::assertSame(['Savon', 'Éponge'], array_keys($lines), 'Montant le plus élevé en premier');
        self::assertSame(['Kat Distribution', 1, '20.000', 40.0], [$lines['Savon']['supplier_name'], (int) $lines['Savon']['entries'], $lines['Savon']['quantity'], (float) $lines['Savon']['amount']]);
        self::assertSame(['', '8.000'], [$lines['Éponge']['supplier_name'], $lines['Éponge']['quantity']]);
        self::assertSame(['2', '1', '2'], [$supply['totals']['entries'], $supply['totals']['suppliers'], $supply['totals']['products']]);
        self::assertSame(1, $this->json('/reports/supply/data?by=item&draw=1&supplier_id=' . $supplier . '&from=' . date('Y-m-01'))['recordsFiltered']);
        self::assertSame('2', $this->json('/reports/supply/data?by=item&draw=1&supplier_id=' . $supplier)['totals']['entries'], 'Sans période : tout l\'historique');

        // Vue Détail (par défaut) : un arrivage par ligne, avec sa date, son bon et sa quantité ; mêmes totaux que le cumul.
        $detail = $this->json('/reports/supply/data?draw=1&from=' . date('Y-m-01') . '&to=' . date('Y-m-d'));
        $rows = array_column($detail['data'], null, 'product_name');
        self::assertCount(2, $detail['data']);
        self::assertSame(['20.000', 'good', 'Kat Distribution', 40.0], [$rows['Savon']['quantity'], $rows['Savon']['state'], $rows['Savon']['supplier_name'], (float) $rows['Savon']['amount']]);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d$/', $rows['Savon']['moved_on']);
        self::assertNotEmpty($rows['Savon']['voucher_reference']);
        self::assertSame($supply['totals'], $detail['totals']);
        // Le cumul ouvre ses arrivages : ses critères ne ramènent que cet article et ce fournisseur (ou l'absence de fournisseur).
        foreach (['Savon', 'Éponge'] as $name) {
            $own = $this->json('/reports/supply/data?draw=1&' . http_build_query($lines[$name]['criteria']));
            self::assertSame([$name], array_column($own['data'], 'product_name'));
        }
        $finance = json_decode($this->http($this->sessionFor($this->createUser('finance')), 'GET', '/reports/supply/data?draw=1')->body, true);
        self::assertNull($finance['data'][0]['voucher_id'], 'Le Financier n\'ouvre pas les bons de stock');
        self::assertStringContainsString('data-table="report_supply_items"', $this->http($this->sessionFor($this->admin), 'GET', '/reports/supply?by=item')->body);

        // Mouvements : stock physique de début + entrées − sorties = stock de fin ; un déclassement ne change pas le physique.
        $moves = $this->json('/reports/movements/data?draw=1&from=' . date('Y-m-01') . '&to=' . date('Y-m-d'));
        $line = array_column($moves['data'], null, 'sku')['A-SAV'];
        self::assertSame([10.0, 20.0, 5.0, 3.0, 25.0], array_map('floatval', [$line['opening'], $line['qty_in'], $line['qty_out'], $line['downgraded'], $line['closing']]));
        self::assertSame(['5', '3', '1', '2'], [$moves['totals']['moves'], $moves['totals']['entries'], $moves['totals']['exits'], $moves['totals']['products']]);

        // Réservé non payé, réservé payé, pas encore réservé.
        $res = $this->json('/reports/reservations/data?draw=1');
        $line = array_column($res['data'], null, 'sku');
        self::assertSame([4.0, 6.0, 12.0, 50.0], array_map('floatval', [$line['A-SAV']['reserved_unpaid'], $line['A-SAV']['reserved_paid'], $line['A-SAV']['available'], $line['A-SAV']['reserved_amount']]));
        self::assertSame(10.0, (float) $line['B-EPO']['available']);
        self::assertSame(['1', '1', '2'], [$res['totals']['unpaid'], $res['totals']['paid'], $res['totals']['free_items']]);
        self::assertStringContainsString('20', $res['totals']['unpaid_amount']);
        self::assertStringContainsString('30', $res['totals']['paid_amount']);
        foreach (['reserved' => ['A-SAV'], 'unpaid' => ['A-SAV'], 'paid' => ['A-SAV'], 'free' => ['B-EPO', 'A-SAV']] as $view => $expected) {
            self::assertSame($expected, array_column($this->json('/reports/reservations/data?draw=1&view=' . $view)['data'], 'sku'), $view);
        }

        // Pages : filtres, totaux, tableau ; la quantité réservée ouvre la fenêtre « articles et clients ».
        $session = $this->sessionFor($this->admin);
        foreach (['good', 'bad', 'supply', 'movements', 'reservations'] as $report) {
            $page = $this->http($session, 'GET', '/reports/' . $report);
            self::assertSame(200, $page->status, $report);
            self::assertStringContainsString('data-table="report_' . $report . '"', $page->body);
            self::assertStringContainsString('data-report-total=', $page->body);
            self::assertDoesNotMatchRegularExpression('/<script(?![^>]*(src=|type="application\/json"))/', $page->body, 'Aucun script inline (CSP)');
        }
        self::assertSame(404, $this->http($session, 'GET', '/reports/inconnu')->status);
        // Tableau de bord : les deux rapports d'état en version courte.
        $home = $this->http($session, 'GET', '/')->body;
        self::assertStringContainsString('data-table="dash_good"', $home);
        self::assertStringContainsString('data-table="dash_bad"', $home);
        self::assertStringContainsString('data-table="dash_reservations"', $home);
        // Réservations en cours du tableau de bord : la liste porte ses totaux (payé / non payé).
        $open = $this->json('/reservations/data?draw=1&status=open')['totals'];
        self::assertSame(['2', '1', '1'], [$open['count'], $open['unpaid'], $open['paid']]);
        self::assertStringContainsString('50', $open['amount']);
        // Le lecteur voit les réservations sur son tableau de bord, sans le bouton de saisie.
        $viewerHome = $this->http($this->sessionFor($this->createUser('viewer')), 'GET', '/')->body;
        self::assertStringContainsString('data-table="dash_reservations"', $viewerHome);
        self::assertStringNotContainsString('/reservations/create', $viewerHome);
        self::assertStringNotContainsString('data-table="dash_good"', $viewerHome);

        // Rapports : direction et gestionnaire seulement.
        self::assertSame(200, $this->http($this->sessionFor($this->createUser('manager')), 'GET', '/reports/good')->status);
        foreach (['clerk', 'viewer'] as $role) {
            $other = $this->sessionFor($this->createUser($role));
            self::assertSame(403, $this->http($other, 'GET', '/reports/good')->status, $role);
            self::assertSame(403, $this->http($other, 'GET', '/reports/reservations/data?draw=1')->status, $role);
            self::assertStringNotContainsString('/reports/good', $this->http($other, 'GET', '/')->body, 'Pas de lien vers les rapports dans le menu');
        }
    }
}
