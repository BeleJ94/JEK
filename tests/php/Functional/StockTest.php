<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Core\HttpException;
use App\Core\ValidationException;
use App\Services\StockService;
use Tests\DatabaseTestCase;

/** Stock : articles, mouvements (entrée, sortie, transfert, inventaire), coût moyen, droits, listes et alertes. */
final class StockTest extends DatabaseTestCase
{
    private const AJAX = ['X-Requested-With' => 'XMLHttpRequest'];

    private int $admin;
    private int $second;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createUser('admin', 'admin@test.local');
        $this->second = $this->db->insert("INSERT INTO warehouses (code, name) VALUES ('MG', 'Magasin')");
    }

    private function product(array $fields = []): int
    {
        return $this->db->insert(
            'INSERT INTO products (sku, name, unit, cost, price, alert_threshold) VALUES (:sku, :name, :unit, :cost, :price, :alert_threshold)',
            $fields + ['sku' => 'ART-' . bin2hex(random_bytes(3)), 'name' => 'Savon 1 L', 'unit' => 'bidon', 'cost' => 0, 'price' => null, 'alert_threshold' => 5]
        );
    }

    private function move(array $input, ?int $userId = null): int
    {
        return $this->service($userId ?? $this->admin, StockService::class)->record($input + ['warehouse_id' => 1, 'moved_on' => date('Y-m-d')]);
    }

    private function level(int $product, int $warehouse = 1): float
    {
        return (float) $this->value('SELECT COALESCE(SUM(quantity), 0) FROM stock_levels WHERE product_id = :p AND warehouse_id = :w', ['p' => $product, 'w' => $warehouse]);
    }

    public function testProductIsCreatedWithItsOpeningStock(): void
    {
        $session = $this->sessionFor($this->admin);
        $category = $this->db->insert("INSERT INTO categories (name) VALUES ('Entretien')");
        $response = $this->http($session, 'POST', '/products', [
            'name' => 'Savon 1 L', 'sku' => '', 'category_id' => $category, 'unit' => 'bidon', 'cost' => '2,50', 'price' => '4', 'alert_threshold' => '10',
            'is_active' => '1', 'initial_quantity' => '40', 'initial_warehouse_id' => '1',
        ]);
        self::assertSame(302, $response->status);
        $product = $this->row('SELECT * FROM products');
        self::assertSame(['ART-0001', 'Savon 1 L', 'bidon', '2.5000', '10.000'], [$product['sku'], $product['name'], $product['unit'], $product['cost'], $product['alert_threshold']]);
        self::assertStringEndsWith('/products/' . $product['id'], $response->headers['Location']);
        self::assertSame(40.0, $this->level((int) $product['id']));

        $movement = $this->row('SELECT * FROM stock_movements');
        self::assertSame(['MV-' . date('Ym') . '-0001', 'in', 'initial', '40.000', '40.000', '2.5000', $this->admin],
            [$movement['reference'], $movement['type'], $movement['reason'], $movement['quantity'], $movement['balance_after'], $movement['unit_cost'], (int) $movement['created_by']]);
        self::assertSame(['product', 'stock_movement'], array_column($this->db->fetchAll("SELECT entity_type FROM activity_log WHERE action = 'create' ORDER BY id"), 'entity_type'));

        // Fiche : stock par dépôt, raccourcis de mouvement, historique.
        $sheet = $this->http($session, 'GET', '/products/' . $product['id'])->body;
        self::assertStringContainsString('data-live-page', $sheet);
        self::assertStringContainsString('Dépôt principal', $sheet);
        self::assertStringContainsString('/movements/create?type=out&amp;product_id=' . $product['id'], $sheet);
        self::assertStringContainsString($movement['reference'], $sheet);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*(src=|type="application\/json"))/', $sheet, 'Aucun script inline (CSP)');

        // Référence et code-barres uniques ; la référence suivante est attribuée automatiquement.
        $this->http($session, 'POST', '/products', ['name' => 'Éponge', 'unit' => 'pièce', 'is_active' => '1']);
        self::assertSame('ART-0002', $this->value("SELECT sku FROM products WHERE name = 'Éponge'"));
        $duplicate = $this->http($session, 'POST', '/products', ['name' => 'Double', 'sku' => 'art-0001', 'unit' => 'pièce'], self::AJAX);
        self::assertSame(422, $duplicate->status);
        self::assertArrayHasKey('sku', json_decode($duplicate->body, true)['errors']);
    }

    public function testReceiptsUpdateTheWeightedAverageCost(): void
    {
        $product = $this->product();
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '10', 'unit_cost' => '2', 'reason' => 'purchase']);
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '30', 'unit_cost' => '4', 'reason' => 'purchase']);
        self::assertSame(40.0, $this->level($product));
        self::assertSame('3.5000', $this->value('SELECT cost FROM products WHERE id = :id', ['id' => $product]), '(10 × 2 + 30 × 4) / 40');

        // Une entrée sans coût garde le coût de l'article ; une sortie est valorisée au coût du moment.
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '5', 'reason' => 'return']);
        $out = $this->move(['type' => 'out', 'product_id' => $product, 'quantity' => '15', 'reason' => 'consumption', 'document' => 'FAC-12']);
        self::assertSame('3.5000', $this->value('SELECT cost FROM products WHERE id = :id', ['id' => $product]));
        self::assertSame(['3.5000', '30.000', 'FAC-12'], array_values($this->row('SELECT unit_cost, balance_after, document FROM stock_movements WHERE id = :id', ['id' => $out])));
        self::assertSame(['0001', '0002', '0003', '0004'], array_map(static fn (string $r): string => substr($r, -4), array_column($this->db->fetchAll('SELECT reference FROM stock_movements ORDER BY id'), 'reference')));
    }

    public function testAnIssueLargerThanTheStockIsRefused(): void
    {
        $product = $this->product();
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '8']);
        try {
            $this->move(['type' => 'out', 'product_id' => $product, 'quantity' => '9']);
            self::fail('Sortie supérieure au stock acceptée');
        } catch (ValidationException $e) {
            self::assertStringContainsString('8 bidon', $e->errors['quantity']);
        }
        self::assertSame(8.0, $this->level($product));
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM stock_movements'), 'Rien n\'est enregistré quand le mouvement est refusé');

        foreach ([
            'moved_on' => ['type' => 'out', 'product_id' => $product, 'quantity' => '1', 'moved_on' => date('Y-m-d', strtotime('+1 day'))],
            'quantity' => ['type' => 'out', 'product_id' => $product, 'quantity' => '0'],
            'reason' => ['type' => 'out', 'product_id' => $product, 'quantity' => '1', 'reason' => 'purchase'],
            'product_id' => ['type' => 'in', 'product_id' => 9999, 'quantity' => '1'],
            'warehouse_id' => ['type' => 'in', 'product_id' => $product, 'quantity' => '1', 'warehouse_id' => 9999],
            'type' => ['type' => 'vol', 'product_id' => $product, 'quantity' => '1'],
        ] as $field => $bad) {
            try {
                $this->move($bad);
                self::fail("Mouvement invalide accepté : $field");
            } catch (ValidationException $e) {
                self::assertArrayHasKey($field, $e->errors);
            }
        }
        // Un article désactivé n'accepte plus de mouvement.
        $this->db->execute('UPDATE products SET is_active = 0 WHERE id = :id', ['id' => $product]);
        $this->expectException(ValidationException::class);
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '1']);
    }

    public function testTransferMovesStockBetweenWarehousesWithoutChangingTheTotal(): void
    {
        $product = $this->product();
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '20']);
        $id = $this->move(['type' => 'transfer', 'product_id' => $product, 'to_warehouse_id' => $this->second, 'quantity' => '7.5']);
        self::assertSame([12.5, 7.5], [$this->level($product), $this->level($product, $this->second)]);
        self::assertSame(['transfer', 'transfer', '12.500', $this->second], [...array_slice(array_values($this->row('SELECT type, reason, balance_after FROM stock_movements WHERE id = :id', ['id' => $id])), 0, 3),
            (int) $this->value('SELECT to_warehouse_id FROM stock_movements WHERE id = :id', ['id' => $id])]);

        foreach ([['to_warehouse_id' => 1], ['to_warehouse_id' => $this->second, 'quantity' => '13'], []] as $bad) {
            try {
                $this->move($bad + ['type' => 'transfer', 'product_id' => $product, 'quantity' => '1']);
                self::fail('Transfert invalide accepté : ' . json_encode($bad));
            } catch (ValidationException) {
                self::assertSame([12.5, 7.5], [$this->level($product), $this->level($product, $this->second)]);
            }
        }
    }

    public function testStockCountRecordsTheVarianceAndIsReservedToManagers(): void
    {
        $product = $this->product();
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '20']);
        $id = $this->move(['type' => 'adjust', 'product_id' => $product, 'counted' => '17']);
        self::assertSame(17.0, $this->level($product));
        self::assertSame(['adjust', 'inventory', '-3.000', '17.000'], array_values($this->row('SELECT type, reason, quantity, balance_after FROM stock_movements WHERE id = :id', ['id' => $id])));

        try {
            $this->move(['type' => 'adjust', 'product_id' => $product, 'counted' => '17']);
            self::fail('Inventaire sans écart enregistré');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('counted', $e->errors);
        }

        // Le magasinier saisit entrées et sorties, pas les inventaires ; le coût qu'il enverrait est ignoré.
        $clerk = $this->createUser('clerk');
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '3', 'unit_cost' => '99'], $clerk);
        self::assertSame('0.0000', $this->value('SELECT cost FROM products WHERE id = :id', ['id' => $product]));
        $this->expectException(HttpException::class);
        $this->move(['type' => 'adjust', 'product_id' => $product, 'counted' => '1'], $clerk);
    }

    public function testMovementFormSavesThroughHttpAndReturnsToTheItem(): void
    {
        $product = $this->product(['name' => 'Savon 1 L', 'sku' => 'SAV-1']);
        $session = $this->sessionFor($this->admin);
        $form = $this->http($session, 'GET', '/movements/create?type=in&product_id=' . $product)->body;
        self::assertStringContainsString('data-movement-form', $form);
        self::assertStringContainsString('id="movement-data"', $form);
        self::assertStringContainsString('"selected":' . $product . ',', $form, 'Article prérempli dans le tableau de saisie');
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*(src=|type="application\/json"))/', $form, 'Aucun script inline (CSP)');

        $saved = $this->http($session, 'POST', '/movements', ['type' => 'in', 'product_id' => $product, 'warehouse_id' => 1, 'quantity' => '12', 'reason' => 'purchase', 'moved_on' => date('Y-m-d'), 'back' => $product]);
        self::assertSame(302, $saved->status);
        self::assertStringEndsWith('/products/' . $product, $saved->headers['Location']);
        self::assertStringContainsString('MV-' . date('Ym') . '-0001', $this->http($session, 'GET', '/products/' . $product)->body);

        // « Enregistrer et continuer » rouvre la saisie sur le même type et le même dépôt.
        $again = $this->http($session, 'POST', '/movements', ['type' => 'out', 'product_id' => $product, 'warehouse_id' => 1, 'quantity' => '2', 'reason' => 'consumption', 'moved_on' => date('Y-m-d'), 'then' => 'again']);
        self::assertStringContainsString('/movements/create?type=out&warehouse_id=1', $again->headers['Location']);
        self::assertSame(10.0, $this->level($product));

        // Refus : réponse JSON pour un envoi en arrière-plan, sinon retour au formulaire avec la saisie.
        $refused = $this->http($session, 'POST', '/movements', ['type' => 'out', 'product_id' => $product, 'warehouse_id' => 1, 'quantity' => '50', 'moved_on' => date('Y-m-d')], self::AJAX);
        self::assertSame(422, $refused->status);
        self::assertArrayHasKey('quantity', json_decode($refused->body, true)['errors']);
        // Un lecteur ne peut rien enregistrer.
        self::assertSame(403, $this->http($this->sessionFor($this->createUser('viewer')), 'POST', '/movements', ['type' => 'in', 'product_id' => $product, 'warehouse_id' => 1, 'quantity' => '1', 'moved_on' => date('Y-m-d')])->status);
    }

    public function testSeveralItemsAreMovedInOneBatchOrNotAtAll(): void
    {
        $soap = $this->product(['name' => 'Savon', 'sku' => 'SAV']);
        $sponge = $this->product(['name' => 'Éponge', 'sku' => 'EPO', 'unit' => 'pièce']);
        $unused = $this->product(['name' => 'Balai', 'sku' => 'BAL']);
        $session = $this->sessionFor($this->admin);
        $common = ['warehouse_id' => 1, 'moved_on' => date('Y-m-d')];

        // Réception de plusieurs articles : un mouvement par ligne remplie, chacun avec son coût ; les lignes vides sont ignorées.
        $in = $this->http($session, 'POST', '/movements', $common + ['type' => 'in', 'reason' => 'purchase', 'document' => 'BL-9', 'lines' => [
            $soap => ['quantity' => '10', 'unit_cost' => '2,5'], $sponge => ['quantity' => '30', 'unit_cost' => ''], $unused => ['quantity' => ''],
        ]]);
        self::assertSame(302, $in->status);
        self::assertSame([10.0, 30.0, 0.0], [$this->level($soap), $this->level($sponge), $this->level($unused)]);
        self::assertSame(['0001', '0002'], array_map(static fn (string $r): string => substr($r, -4), array_column($this->db->fetchAll('SELECT reference FROM stock_movements ORDER BY id'), 'reference')));
        self::assertSame(['BL-9', 'BL-9'], array_column($this->db->fetchAll('SELECT document FROM stock_movements ORDER BY id'), 'document'));
        self::assertSame('2.5000', $this->value('SELECT cost FROM products WHERE id = :id', ['id' => $soap]));

        // Sortie en lot : si un seul article manque de stock, rien n'est enregistré et le message nomme l'article.
        $refused = $this->http($session, 'POST', '/movements', $common + ['type' => 'out', 'reason' => 'consumption', 'lines' => [
            $soap => ['quantity' => '4'], $sponge => ['quantity' => '31'],
        ]], self::AJAX);
        self::assertSame(422, $refused->status);
        self::assertStringContainsString('Éponge', json_decode($refused->body, true)['errors']['lines']);
        self::assertSame([10.0, 30.0, 2], [$this->level($soap), $this->level($sponge), (int) $this->value('SELECT COUNT(*) FROM stock_movements')]);

        $out = $this->http($session, 'POST', '/movements', $common + ['type' => 'out', 'reason' => 'consumption', 'then' => 'again', 'lines' => [
            $soap => ['quantity' => '4'], $sponge => ['quantity' => '12,5'],
        ]]);
        self::assertStringContainsString('/movements/create?type=out&warehouse_id=1', $out->headers['Location']);
        self::assertSame([6.0, 17.5], [$this->level($soap), $this->level($sponge)]);

        // Inventaire de plusieurs articles ; sans aucune ligne remplie, la saisie est refusée.
        $this->http($session, 'POST', '/movements', $common + ['type' => 'adjust', 'lines' => [$soap => ['counted' => '5'], $sponge => ['counted' => '20']]]);
        self::assertSame([5.0, 20.0], [$this->level($soap), $this->level($sponge)]);
        $empty = $this->http($session, 'POST', '/movements', $common + ['type' => 'out', 'lines' => [$soap => ['quantity' => ' ']]], self::AJAX);
        self::assertSame(422, $empty->status);
        self::assertSame(t('stock.error_no_line'), json_decode($empty->body, true)['errors']['lines']);
    }

    public function testListsFilterByLevelAndHideCostsFromThoseWhoMayNotSeeThem(): void
    {
        $ok = $this->product(['sku' => 'A-OK', 'name' => 'Abondant', 'cost' => 2]);
        $low = $this->product(['sku' => 'B-LOW', 'name' => 'Bas']);
        $this->product(['sku' => 'C-OUT', 'name' => 'Cassé']);
        $this->move(['type' => 'in', 'product_id' => $ok, 'quantity' => '50']);
        $this->move(['type' => 'in', 'product_id' => $low, 'quantity' => '5']);
        $this->move(['type' => 'transfer', 'product_id' => $ok, 'to_warehouse_id' => $this->second, 'quantity' => '20']);

        $session = $this->sessionFor($this->admin);
        $json = fn (string $path) => json_decode($this->http($session, 'GET', $path)->body, true);
        self::assertSame(['A-OK', 'B-LOW', 'C-OUT'], array_column($json('/products/data?draw=1')['data'], 'sku'));
        self::assertSame(['B-LOW'], array_column($json('/products/data?draw=1&level=low')['data'], 'sku'));
        self::assertSame(['C-OUT'], array_column($json('/products/data?draw=1&level=out')['data'], 'sku'));
        self::assertSame(['A-OK'], array_column($json('/products/data?draw=1&level=ok')['data'], 'sku'));
        $all = array_column($json('/products/data?draw=1')['data'], null, 'sku');
        self::assertSame(['50.000', '100.0000000'], [$all['A-OK']['quantity'], $all['A-OK']['value']]);
        // Filtré sur un dépôt : la quantité devient celle de ce dépôt.
        self::assertSame('20.000', array_column($json('/products/data?draw=1&warehouse_id=' . $this->second)['data'], 'quantity', 'sku')['A-OK']);
        self::assertSame(['A-OK'], array_column($json('/products/data?draw=1&search[value]=abond')['data'], 'sku'));

        $movements = $json('/movements/data?draw=1');
        self::assertSame(3, $movements['recordsTotal']);
        self::assertSame('transfer', $movements['data'][0]['type'], 'Plus récent en premier');
        self::assertSame(['Magasin', 'Admin Test'], [$movements['data'][0]['to_warehouse_name'], $movements['data'][0]['user_name']]);
        self::assertSame(1, $json('/movements/data?draw=1&product_id=' . $low)['recordsFiltered']);
        self::assertSame(2, $json('/movements/data?draw=1&type=in')['recordsFiltered']);
        self::assertSame(2, $json('/movements/data?draw=1&warehouse_id=' . $this->second . '&from=' . date('Y-m-d'))['recordsFiltered'] + 1, 'Dépôt d\'origine ou de destination');

        // Sans le droit de voir les coûts : ni coût ni valeur dans les données, donc ni à l'écran ni dans les exports.
        $viewer = $this->sessionFor($this->createUser('viewer'));
        $row = json_decode($this->http($viewer, 'GET', '/products/data?draw=1')->body, true)['data'][0];
        self::assertArrayNotHasKey('cost', $row);
        self::assertArrayNotHasKey('value', $row);
        self::assertArrayNotHasKey('unit_cost', json_decode($this->http($viewer, 'GET', '/movements/data?draw=1')->body, true)['data'][0]);
        self::assertStringContainsString('"can":{"costs":false,"amounts":true}', $this->http($viewer, 'GET', '/products')->body);
        self::assertStringContainsString('"can":{"costs":true,"amounts":true}', $this->http($session, 'GET', '/products')->body);

        // Cloche : rupture (bloquant) et stock bas (à prévoir), avec leur fenêtre de détail.
        $items = array_column($json('/notifications')['items'], null, 'key');
        self::assertSame([1, 'bad', 1, 'warn'], [$items['stock_out']['count'], $items['stock_out']['level'], $items['stock_low']['count'], $items['stock_low']['level']]);
        self::assertSame(['level' => 'out'], $items['stock_out']['drill']['params']);
        // Recherche rapide : par nom ou référence, avec le stock en pastille.
        $found = $json('/search?q=b-low')['groups'][0]['items'][0];
        self::assertSame(['Bas', 'B-LOW', 'warning'], [$found['label'], $found['sub'], $found['badgeClass']]);
        self::assertStringContainsString('Bas', $this->http($session, 'GET', '/')->body, 'Article à réapprovisionner sur l\'accueil');
    }

    public function testItemSheetUpdatesInPlaceAndDeletionIsLimitedToUnusedItems(): void
    {
        $product = $this->product(['name' => 'Savon 1 L']);
        $session = $this->sessionFor($this->admin);

        $off = $this->http($session, 'POST', "/products/$product/status", ['is_active' => '0'], self::AJAX);
        self::assertSame(['ok' => true, 'message' => t('products.deactivated')], json_decode($off->body, true));
        self::assertSame(0, (int) $this->value('SELECT is_active FROM products WHERE id = :id', ['id' => $product]));
        self::assertSame(302, $this->http($session, 'POST', "/products/$product/status", ['is_active' => '1'])->status);

        $this->http($session, 'POST', "/products/$product", ['name' => 'Savon 2 L', 'sku' => 'SAV-2', 'unit' => 'bidon', 'cost' => '3', 'alert_threshold' => '4', 'is_active' => '1']);
        $update = $this->row("SELECT * FROM activity_log WHERE action = 'update' AND entity_type = 'product' ORDER BY id DESC");
        self::assertSame(['sku', 'name', 'cost', 'alert_threshold'], array_keys(json_decode($update['after_data'], true)));

        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '1']);
        $refused = $this->http($session, 'POST', "/products/$product/delete", [], self::AJAX);
        self::assertSame(422, $refused->status);
        $unused = $this->product(['name' => 'Erreur de saisie']);
        self::assertSame(302, $this->http($session, 'POST', "/products/$unused/delete")->status);
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM products'));
    }

    public function testSettingsAndSuppliers(): void
    {
        $session = $this->sessionFor($this->admin);
        self::assertSame(['ok' => true, 'message' => t('flash.created')], json_decode($this->http($session, 'POST', '/settings/categories', ['name' => 'Entretien', 'is_active' => '1'], self::AJAX)->body, true));
        self::assertSame(422, $this->http($session, 'POST', '/settings/categories', ['name' => 'Entretien', 'is_active' => '1'], self::AJAX)->status);
        self::assertSame(302, $this->http($session, 'POST', '/settings/warehouses', ['code' => 'atl', 'name' => 'Atelier', 'city' => 'Kolwezi', 'is_active' => '1'])->status);
        self::assertSame('ATL', $this->value("SELECT code FROM warehouses WHERE name = 'Atelier'"));

        // Un dépôt qui contient du stock ne se désactive pas.
        $product = $this->product();
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '2']);
        $kept = $this->http($session, 'POST', '/settings/warehouses/1', ['code' => 'DP', 'name' => 'Dépôt principal', 'is_active' => '0'], self::AJAX);
        self::assertSame(422, $kept->status);
        self::assertArrayHasKey('is_active', json_decode($kept->body, true)['errors']);
        $page = $this->http($session, 'GET', '/settings')->body;
        self::assertStringContainsString('Atelier', $page);
        self::assertStringContainsString('data-live-page', $page);

        self::assertSame(302, $this->http($session, 'POST', '/suppliers', ['name' => 'Kat Distribution', 'phone' => '0970 000 001', 'is_active' => '1'])->status);
        $supplier = (int) $this->value('SELECT id FROM suppliers');
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '6', 'supplier_id' => $supplier, 'reason' => 'purchase']);
        $list = json_decode($this->http($session, 'GET', '/suppliers/data?draw=1')->body, true)['data'];
        self::assertSame(['Kat Distribution', 1, date('Y-m-d')], [$list[0]['name'], (int) $list[0]['entries'], $list[0]['last_entry']]);
        self::assertSame(200, $this->http($session, 'GET', "/suppliers/$supplier/edit")->status);
        self::assertSame(1, json_decode($this->http($session, 'GET', '/movements/data?draw=1&supplier_id=' . $supplier)->body, true)['recordsFiltered']);
    }
}
