<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Services\StockService;
use Tests\DatabaseTestCase;

/** Taux de change saisis par la Direction, et valeurs du stock affichées en francs ou en euros. */
final class ExchangeRateTest extends DatabaseTestCase
{
    public function testStockValuesFollowTheChosenCurrencyAndStayInDollarsUnderneath(): void
    {
        $adminId = $this->createUser('admin');
        $admin = $this->sessionFor($adminId);
        $product = $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('SAV-1', 'Savon', 'bidon', 2.5, 4)");
        $this->service($adminId, StockService::class)->record(['type' => 'in', 'product_id' => $product, 'quantity' => '10', 'reason' => 'purchase', 'unit_cost' => '2.5', 'warehouse_id' => 1, 'moved_on' => date('Y-m-d')]);
        $text = static fn (string $html): string => (string) preg_replace('/\s+/u', ' ', strip_tags($html));
        $rate = fn (string $currency, string $value, string $day): int => $this->http($admin, 'POST', '/settings/rates', ['currency' => $currency, 'rate' => $value, 'effective_on' => $day])->status;
        $good = fn (): string => (string) preg_replace('/\s+/u', ' ', json_decode($this->http($admin, 'GET', '/reports/good/data?draw=1')->body, true)['totals']['good_value']);

        // Sans taux : pas de choix, et une monnaie demandée quand même est ignorée.
        self::assertStringNotContainsString('cur-switch', $this->http($admin, 'GET', '/products')->body);
        $this->http($admin, 'POST', '/currency', ['currency' => 'CDF', 'back' => '/products']);
        self::assertSame('25,00 $', $good());

        // Réservé à la Direction ; fautes de frappe, date future et monnaie inconnue refusées.
        $clerk = $this->sessionFor($this->createUser('clerk'));
        $finance = $this->sessionFor($this->createUser('finance'));
        foreach ([$clerk, $finance] as $session) {
            self::assertSame(403, $this->http($session, 'GET', '/settings/rates')->status);
            self::assertSame(403, $this->http($session, 'POST', '/settings/rates', ['currency' => 'CDF', 'rate' => '2800', 'effective_on' => date('Y-m-d')])->status);
        }
        foreach ([['CDF', '28'], ['CDF', '0'], ['EUR', '1080'], ['XOF', '600'], ['CDF', 'abc']] as [$currency, $value]) {
            $rate($currency, $value, date('Y-m-d'));
        }
        $rate('CDF', '2800', date('Y-m-d', strtotime('+1 day')));
        self::assertSame(0, (int) $this->value('SELECT COUNT(*) FROM exchange_rates'));

        // Le taux le plus récent s'applique, quel que soit l'ordre de saisie ; à la même date, le dernier saisi.
        $rate('CDF', '2 700', date('Y-m-d'));
        $rate('CDF', '2 800', date('Y-m-d'));
        $rate('CDF', '2500', date('Y-m-d', strtotime('-10 days')));
        $rate('EUR', '1,25', date('Y-m-d'));
        self::assertSame(200, $this->http($admin, 'GET', '/settings/rates')->status);
        self::assertStringContainsString('1 $ = 2 800 FC', $text($this->http($admin, 'GET', '/settings/rates')->body));

        self::assertSame('25,00 $', $good(), 'Le dollar reste affiché tant qu\'on ne choisit rien');
        $this->http($admin, 'POST', '/currency', ['currency' => 'CDF', 'back' => '/products']);
        self::assertSame('70 000 FC', $good());
        foreach (['/', '/products', '/products/' . $product, '/settings/sites', '/settings/warehouses'] as $path) {
            $page = $text($this->http($admin, 'GET', $path)->body);
            self::assertStringContainsString('70 000 FC', $page, $path);
            self::assertStringContainsString('1 $ = 2 800 FC', $page, $path);
        }
        self::assertStringContainsString('2,50 $', $text($this->http($admin, 'GET', '/products/' . $product)->body), 'Le coût reste en dollars');
        $this->http($admin, 'POST', '/currency', ['currency' => 'EUR', 'back' => '//ailleurs.test']);
        self::assertSame('20,00 €', $good());

        // Les lignes transmises et la base restent en dollars ; le magasinier n'a pas le choix de monnaie.
        self::assertSame(25.0, (float) json_decode($this->http($admin, 'GET', '/reports/good/data?draw=1')->body, true)['data'][0]['value']);
        self::assertSame(2.5, (float) $this->value('SELECT cost FROM products WHERE id = :id', ['id' => $product]));
        self::assertStringNotContainsString('cur-switch', $this->http($clerk, 'GET', '/products')->body);
        self::assertSame(403, $this->http($clerk, 'POST', '/currency', ['currency' => 'CDF'])->status);
    }
}
