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
        $this->second = $this->db->insert("INSERT INTO warehouses (site_id, code, name) VALUES (1, 'MG', 'Magasin')");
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

        // Valeur de vente potentielle (bon état × prix hors taxe), et articles en stock sans coût ou sans prix signalés.
        $this->db->execute('UPDATE products SET price = 3 WHERE id = :id', ['id' => $ok]);
        $this->db->execute('UPDATE products SET price = NULL, cost = 0 WHERE id = :id', ['id' => $low]);
        self::assertSame(150.0, (float) array_column($json('/products/data?draw=1')['data'], 'sale_value', 'sku')['A-OK']);
        $home = $this->http($session, 'GET', '/')->body;
        foreach ([format_money(100), format_money(150), t('dashboard.no_cost', ['n' => '1']), t('dashboard.no_price', ['n' => '1'])] as $text) {
            self::assertStringContainsString(e($text), $home);
        }
        $good = $json('/reports/good/data?draw=1');
        self::assertSame([format_money(100), format_money(150)], [$good['totals']['good_value'], $good['totals']['good_sale_value']]);
        self::assertArrayNotHasKey('sale_value', json_decode($this->http($this->sessionFor($this->createUser('clerk')), 'GET', '/products/data?draw=1')->body, true)['data'][0]);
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

    /**
     * Sites : un utilisateur affecté à un site ne voit que le stock, les mouvements et les dépôts de ce site, et ne saisit
     * que là ; un transfert vers un autre site reste possible. La Direction voit tout et choisit le site affiché.
     */
    public function testStockIsReadAndMovedPerSite(): void
    {
        $session = $this->sessionFor($this->admin);
        self::assertSame(302, $this->http($session, 'POST', '/settings/sites', ['code' => 'lsh', 'name' => 'Lubumbashi', 'city' => 'Lubumbashi', 'is_active' => '1'])->status);
        $lubumbashi = (int) $this->value("SELECT id FROM sites WHERE code = 'LSH'");
        // Le dépôt « Magasin » passe au site de Lubumbashi.
        self::assertSame(302, $this->http($session, 'POST', "/settings/warehouses/{$this->second}", ['site_id' => (string) $lubumbashi, 'code' => 'MG', 'name' => 'Magasin', 'is_active' => '1'])->status);
        self::assertSame($lubumbashi, (int) $this->value('SELECT site_id FROM warehouses WHERE id = :id', ['id' => $this->second]));

        $product = $this->product(['name' => 'Ciment 50 kg']);
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '10']);
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '4', 'warehouse_id' => $this->second]);

        // Magasinier de Lubumbashi.
        $clerk = $this->createUser('manager', 'lsh@test.local');
        $this->db->execute('INSERT INTO user_sites (user_id, site_id) VALUES (:u, :s)', ['u' => $clerk, 's' => $lubumbashi]);
        $clerkSession = $this->sessionFor($clerk);
        $data = json_decode($this->http($clerkSession, 'GET', '/products/data?draw=1&start=0&length=10')->body, true);
        self::assertSame(4.0, (float) $data['data'][0]['quantity'], 'Stock du seul site de Lubumbashi');
        $movements = json_decode($this->http($clerkSession, 'GET', '/movements/data?draw=1&start=0&length=10')->body, true);
        self::assertSame(1, $movements['recordsTotal']);
        // Origine : seulement ses dépôts ; destination d'un transfert : tous les sites.
        $form = $this->http($clerkSession, 'GET', '/movements/create?type=out')->body;
        $origin = substr($form, (int) strpos($form, 'id="mv-warehouse"'), 400);
        self::assertStringNotContainsString('Dépôt principal', explode('</select>', $origin)[0]);
        self::assertStringContainsString('<optgroup label="Siège">', $form);

        // Saisie hors de ses sites : refusée ; transfert de son site vers le siège : accepté.
        $refused = $this->http($clerkSession, 'POST', '/movements', ['type' => 'out', 'state' => 'good', 'warehouse_id' => '1', 'reason' => 'loss', 'lines' => [$product => ['quantity' => '1']]], ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        self::assertSame(422, $refused->status, 'Sortie hors site');
        self::assertArrayHasKey('warehouse_id', json_decode($refused->body, true)['errors']);
        // Vers un autre site, pas de transfert immédiat : le service le refuse, le formulaire crée une expédition.
        try {
            $this->move(['type' => 'transfer', 'product_id' => $product, 'quantity' => '1', 'warehouse_id' => $this->second, 'to_warehouse_id' => 1], $clerk);
            self::fail('Transfert immédiat entre sites accepté');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('to_warehouse_id', $e->errors);
        }
        self::assertSame(302, $this->http($clerkSession, 'POST', '/movements', [
            'type' => 'transfer', 'state' => 'good', 'warehouse_id' => (string) $this->second, 'to_warehouse_id' => '1', 'moved_on' => date('Y-m-d'),
            'lines' => [$product => ['quantity' => '1']],
        ])->status);
        $transfer = (int) $this->value('SELECT id FROM site_transfers');
        $this->http($session, 'POST', "/transfers/$transfer/receive", ['received_on' => date('Y-m-d'), 'lines' => []]);
        self::assertSame(11.0, $this->level($product));
        self::assertSame(3.0, $this->level($product, $this->second));

        // Direction : tous les sites, puis un seul avec le sélecteur ; le choix d'un site non autorisé est ignoré.
        $all = json_decode($this->http($session, 'GET', '/products/data?draw=1&start=0&length=10')->body, true);
        self::assertSame(14.0, (float) $all['data'][0]['quantity']);
        self::assertStringContainsString('name="site_id"', $this->http($session, 'GET', '/products')->body);
        $this->http($session, 'POST', '/site', ['site_id' => (string) $lubumbashi, 'back' => '/products']);
        $one = json_decode($this->http($session, 'GET', '/products/data?draw=1&start=0&length=10')->body, true);
        self::assertSame(3.0, (float) $one['data'][0]['quantity']);
        $this->http($clerkSession, 'POST', '/site', ['site_id' => '1']);
        self::assertNull($clerkSession->get('site_id'));

        // Fiche utilisateur : sites cochés enregistrés ; aucun pour la Direction.
        self::assertSame(302, $this->http($session, 'POST', "/users/$clerk", [
            'first_name' => 'Manager', 'last_name' => 'Test', 'email' => 'lsh@test.local', 'role' => 'manager', 'locale' => 'fr', 'is_active' => '1',
            'sites' => [(string) $lubumbashi, '1'],
        ])->status);
        self::assertSame(2, (int) $this->value('SELECT COUNT(*) FROM user_sites WHERE user_id = :u', ['u' => $clerk]));

        // Un site dont un dépôt est actif ne se désactive pas.
        $off = $this->http($session, 'POST', "/settings/sites/$lubumbashi", ['code' => 'LSH', 'name' => 'Lubumbashi', 'is_active' => '0'], self::AJAX);
        self::assertSame(422, $off->status);
    }

    /** Magasinier relié à un dépôt : il ne voit et ne saisit que là, mais peut transférer vers un autre dépôt ; jamais de caisse. */
    public function testClerkIsLimitedToTheirWarehouses(): void
    {
        $admin = $this->sessionFor($this->admin);
        $product = $this->product(['name' => 'Ciment 50 kg']);
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '10']);
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '4', 'warehouse_id' => $this->second]);
        $site = (int) $this->value('SELECT site_id FROM warehouses WHERE id = :w', ['w' => $this->second]);
        $this->http($admin, 'POST', '/settings/sites', ['code' => 'LSH', 'name' => 'Lubumbashi', 'is_active' => '1']);
        $other = (int) $this->value("SELECT id FROM sites WHERE code = 'LSH'");
        $account = $this->db->insert("INSERT INTO treasury_accounts (site_id, code, name, kind, opening_balance, opened_on, balance) VALUES (:s, 'K1', 'Caisse K1', 'cash', 0, '2026-01-01', 0)", ['s' => $site]);

        $clerk = $this->createUser('clerk', 'depot@test.local');
        $base = ['first_name' => 'Dépôt', 'last_name' => 'Deux', 'email' => 'depot@test.local', 'role' => 'clerk', 'locale' => 'fr', 'is_active' => '1', 'warehouses' => [(string) $this->second]];
        self::assertSame(422, $this->http($admin, 'POST', "/users/$clerk", ['sites' => [(string) $other]] + $base, self::AJAX)->status, 'Dépôt hors des sites cochés');
        self::assertSame(422, $this->http($admin, 'POST', "/users/$clerk", ['warehouses' => ['99999']] + $base, self::AJAX)->status);
        self::assertSame(302, $this->http($admin, 'POST', "/users/$clerk", $base + ['accounts' => [(string) $account]])->status);
        self::assertSame($this->second, (int) $this->value('SELECT warehouse_id FROM user_warehouses WHERE user_id = :u', ['u' => $clerk]));
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM user_accounts WHERE user_id = :u', ['u' => $clerk]), 'Pas de caisse pour un magasinier');
        $form = $this->http($admin, 'GET', "/users/$clerk/edit")->body;
        self::assertStringContainsString('<div class="field" data-uf-for="warehouses">', $form);
        self::assertStringContainsString('<div class="field" data-uf-for="accounts" hidden>', $form);

        $session = $this->sessionFor($clerk);
        $data = json_decode($this->http($session, 'GET', '/products/data?draw=1&start=0&length=10')->body, true);
        self::assertSame(4.0, (float) $data['data'][0]['quantity']);
        self::assertSame(1, json_decode($this->http($session, 'GET', '/movements/data?draw=1&start=0&length=10')->body, true)['recordsTotal']);
        self::assertSame(200, $this->http($session, 'GET', '/')->status);
        $refused = $this->http($session, 'POST', '/movements', ['type' => 'out', 'state' => 'good', 'warehouse_id' => '1', 'reason' => 'loss', 'lines' => [$product => ['quantity' => '1']]], ['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
        self::assertSame(422, $refused->status, 'Sortie hors de ses dépôts');
        self::assertArrayHasKey('warehouse_id', json_decode($refused->body, true)['errors']);
        $this->move(['type' => 'transfer', 'product_id' => $product, 'quantity' => '1', 'warehouse_id' => $this->second, 'to_warehouse_id' => 1], $clerk);
        self::assertSame(11.0, $this->level($product));

        // Devenu Financier : ses dépôts sont retirés.
        self::assertSame(302, $this->http($admin, 'POST', "/users/$clerk", ['role' => 'finance', 'accounts' => [(string) $account]] + $base)->status);
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM user_warehouses WHERE user_id = :u', ['u' => $clerk]));
    }

    /**
     * Transfert entre sites en deux temps : l'expédition sort le stock (en transit), la réception l'entre au site
     * d'arrivée ; un manque exige une note et reste un écart ; une expédition annulée revient au dépôt d'origine.
     */
    public function testTransferBetweenSitesIsShippedThenReceived(): void
    {
        $admin = $this->sessionFor($this->admin);
        $this->http($admin, 'POST', '/settings/sites', ['code' => 'LSH', 'name' => 'Lubumbashi', 'is_active' => '1']);
        $lsh = (int) $this->value("SELECT id FROM sites WHERE code = 'LSH'");
        $this->db->execute('UPDATE warehouses SET site_id = :s WHERE id = :w', ['s' => $lsh, 'w' => $this->second]);
        $cement = $this->product(['name' => 'Ciment 50 kg', 'cost' => 10]);
        $nails = $this->product(['name' => 'Clous 70 mm', 'cost' => 2]);
        $this->move(['type' => 'in', 'product_id' => $cement, 'quantity' => '20']);
        $this->move(['type' => 'in', 'product_id' => $nails, 'quantity' => '5']);

        // Magasinier de Kinshasa (siège) : il expédie ; celui de Lubumbashi réceptionne.
        $kin = $this->createUser('clerk', 'kin@test.local');
        $this->db->execute('INSERT INTO user_sites (user_id, site_id) VALUES (:u, 1)', ['u' => $kin]);
        $lshClerk = $this->createUser('clerk', 'lshc@test.local');
        $this->db->execute('INSERT INTO user_sites (user_id, site_id) VALUES (:u, :s)', ['u' => $lshClerk, 's' => $lsh]);
        $kinSession = $this->sessionFor($kin);
        $lshSession = $this->sessionFor($lshClerk);

        // Plus que le stock : rien n'est expédié.
        $refused = $this->http($kinSession, 'POST', '/movements', [
            'type' => 'transfer', 'state' => 'good', 'warehouse_id' => '1', 'to_warehouse_id' => (string) $this->second, 'moved_on' => date('Y-m-d'),
            'lines' => [$cement => ['quantity' => '8'], $nails => ['quantity' => '9']],
        ], self::AJAX);
        self::assertSame(422, $refused->status);
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM site_transfers'));

        $shipped = $this->http($kinSession, 'POST', '/movements', [
            'type' => 'transfer', 'state' => 'good', 'warehouse_id' => '1', 'to_warehouse_id' => (string) $this->second, 'moved_on' => date('Y-m-d'),
            'document' => 'Camion KN-123', 'lines' => [$cement => ['quantity' => '8'], $nails => ['quantity' => '5']],
        ]);
        $id = (int) $this->value('SELECT id FROM site_transfers');
        self::assertSame(url('/transfers/' . $id), $shipped->headers['Location']);
        self::assertSame('TS-' . date('Y') . '-0001', $this->value('SELECT reference FROM site_transfers'));
        self::assertSame('transit', $this->value('SELECT status FROM site_transfers'));
        self::assertSame(12.0, $this->level($cement));
        self::assertSame(0.0, $this->level($cement, $this->second), 'En transit : pas encore au site d\'arrivée');
        self::assertSame(2, (int) $this->value("SELECT COUNT(*) FROM stock_movements WHERE reason = 'transit' AND transfer_id = :t", ['t' => $id]));

        // Le site d'arrivée voit le bon, la cloche l'annonce ; seul le site d'origine peut annuler, seul l'arrivée réceptionne.
        $page = $this->http($lshSession, 'GET', "/transfers/$id")->body;
        self::assertStringContainsString('/transfers/' . $id . '/receive', $page);
        self::assertStringNotContainsString('/transfers/' . $id . '/cancel', $page);
        $notes = json_decode($this->http($lshSession, 'GET', '/notifications')->body, true);
        self::assertContains('transfers_to_receive', array_column($notes['items'] ?? $notes, 'key'));
        self::assertSame(403, $this->http($kinSession, 'POST', "/transfers/$id/receive", ['received_on' => date('Y-m-d')], self::AJAX)->status);
        self::assertSame(403, $this->http($lshSession, 'POST', "/transfers/$id/cancel", ['reason' => 'Erreur'], self::AJAX)->status);
        $list = json_decode($this->http($lshSession, 'GET', '/transfers/data?draw=1&start=0&length=10&direction=in')->body, true);
        self::assertSame(1, $list['recordsFiltered']);
        self::assertSame('1', $list['totals']['to_receive']);

        // Réception avec un sac manquant : note exigée, puis l'écart reste sur la ligne.
        $lines = $this->db->fetchAll('SELECT id, product_id FROM site_transfer_lines WHERE transfer_id = :t', ['t' => $id]);
        $byProduct = array_column($lines, 'id', 'product_id');
        $receipt = ['received_on' => date('Y-m-d'), 'lines' => [$byProduct[$cement] => '7', $byProduct[$nails] => '']];
        $noNote = $this->http($lshSession, 'POST', "/transfers/$id/receive", $receipt, self::AJAX);
        self::assertSame(422, $noNote->status);
        self::assertArrayHasKey('notes', json_decode($noNote->body, true)['errors']);
        self::assertSame(422, $this->http($lshSession, 'POST', "/transfers/$id/receive", ['received_on' => date('Y-m-d'), 'lines' => [$byProduct[$cement] => '9']], self::AJAX)->status);
        self::assertSame(302, $this->http($lshSession, 'POST', "/transfers/$id/receive", $receipt + ['notes' => 'Un sac déchiré'])->status);
        self::assertSame('received', $this->value('SELECT status FROM site_transfers'));
        self::assertSame(7.0, $this->level($cement, $this->second));
        self::assertSame(5.0, $this->level($nails, $this->second));
        self::assertSame(12.0, $this->level($cement));
        self::assertSame('1', json_decode($this->http($admin, 'GET', '/transfers/data?draw=1&start=0&length=10')->body, true)['totals']['gaps']);
        self::assertSame(422, $this->http($lshSession, 'POST', "/transfers/$id/receive", $receipt + ['notes' => 'x'], self::AJAX)->status, 'Déjà reçu');

        // Annulation d'une expédition : le stock revient au départ.
        $this->http($kinSession, 'POST', '/movements', [
            'type' => 'transfer', 'state' => 'good', 'warehouse_id' => '1', 'to_warehouse_id' => (string) $this->second, 'moved_on' => date('Y-m-d'),
            'lines' => [$cement => ['quantity' => '2']],
        ]);
        $second = (int) $this->value('SELECT MAX(id) FROM site_transfers');
        self::assertSame(10.0, $this->level($cement));
        self::assertSame(302, $this->http($kinSession, 'POST', "/transfers/$second/cancel", ['reason' => 'Camion en panne'])->status);
        self::assertSame('cancelled', $this->value('SELECT status FROM site_transfers WHERE id = :id', ['id' => $second]));
        self::assertSame(12.0, $this->level($cement));

        // Le motif « transit » ne se saisit pas à la main.
        try {
            $this->move(['type' => 'out', 'product_id' => $cement, 'quantity' => '1', 'reason' => 'transit']);
            self::fail('Sortie « transit » manuelle acceptée');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('reason', $e->errors);
        }
        self::assertStringContainsString('TS-' . date('Y') . '-0001', $this->http($admin, 'GET', "/transfers/$id")->body);
    }

    public function testSettingsAndSuppliers(): void
    {
        $session = $this->sessionFor($this->admin);
        self::assertSame(['ok' => true, 'message' => t('flash.created')], json_decode($this->http($session, 'POST', '/settings/categories', ['name' => 'Entretien', 'is_active' => '1'], self::AJAX)->body, true));
        self::assertSame(422, $this->http($session, 'POST', '/settings/categories', ['name' => 'Entretien', 'is_active' => '1'], self::AJAX)->status);
        self::assertSame(302, $this->http($session, 'POST', '/settings/warehouses', ['site_id' => '1', 'code' => 'atl', 'name' => 'Atelier', 'city' => 'Kolwezi', 'is_active' => '1'])->status);
        self::assertSame('ATL', $this->value("SELECT code FROM warehouses WHERE name = 'Atelier'"));

        // Un dépôt qui contient du stock ne se désactive pas.
        $product = $this->product();
        $this->move(['type' => 'in', 'product_id' => $product, 'quantity' => '2']);
        $kept = $this->http($session, 'POST', '/settings/warehouses/1', ['site_id' => '1', 'code' => 'DP', 'name' => 'Dépôt principal', 'is_active' => '0'], self::AJAX);
        self::assertSame(422, $kept->status);
        self::assertArrayHasKey('is_active', json_decode($kept->body, true)['errors']);
        $page = $this->http($session, 'GET', '/settings/warehouses')->body;
        self::assertStringContainsString('Atelier', $page);
        self::assertStringNotContainsString('st-list--cat', $page, 'Une page par répertoire');
        self::assertStringContainsString('st-list--cat', $this->http($session, 'GET', '/settings/categories')->body);
        self::assertSame(302, $this->http($session, 'GET', '/settings')->status);
        // Administration › Comptes de trésorerie : création et modification sur place, retour sur la même page.
        self::assertSame(302, $this->http($session, 'POST', '/treasury/accounts', ['_back' => 'settings', 'code' => 'bq2', 'name' => 'Banque 2', 'kind' => 'bank', 'site_id' => '1', 'is_active' => '1'])->status);
        $acc = (int) $this->value("SELECT id FROM treasury_accounts WHERE code = 'BQ2'");
        $back = $this->http($session, 'POST', "/treasury/accounts/$acc", ['_back' => 'settings', 'code' => 'BQ2', 'name' => 'Banque deux', 'is_active' => '1']);
        self::assertSame(302, $back->status);
        self::assertStringEndsWith('/settings/accounts', (string) ($back->headers['Location'] ?? ''));
        self::assertStringContainsString('Banque deux', $this->http($session, 'GET', '/settings/accounts')->body);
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
