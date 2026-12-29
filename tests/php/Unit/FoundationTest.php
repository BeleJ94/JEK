<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\I18n;
use App\Core\Migrator;
use App\Core\Router;
use App\Domain\Movement;
use App\Domain\Role;
use App\Services\ActivityLogger;
use App\Services\DashboardService;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Règles du socle : rôles, routes, traductions, migrations, utilitaires purs. */
final class FoundationTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../..';

    public function testRolePermissions(): void
    {
        $granted = static fn (Role $role): array => array_values(array_filter(Role::permissions(), $role->can(...)));

        // La Direction a tout, sauf la page Audit (réservée au compte Audit).
        self::assertSame(array_values(array_diff(Role::permissions(), ['audit.view'])), $granted(Role::Admin));
        // Le gestionnaire tient le stock et le catalogue, sans toucher aux dépôts ni aux comptes, et ne s'audite pas lui-même.
        self::assertSame(array_values(array_diff(Role::permissions(), ['settings.manage', 'users.manage', 'data.import', 'data.reset', 'treasury.manage', 'treasury.accounts', 'credit.approve', 'returns.approve', 'exits.approve', 'rates.manage', 'audit.view'])), $granted(Role::Manager));
        // Le magasinier saisit les mouvements courants et livre, sans inventaire ni aucun montant.
        self::assertSame(['dashboard.view', 'stock.view', 'stock.move', 'purchases.view', 'reservations.view', 'deliveries.view', 'deliveries.manage'], $granted(Role::Clerk));
        self::assertSame(['dashboard.view', 'stock.view', 'purchases.view', 'amounts.view', 'reservations.view', 'deliveries.view', 'invoices.view'], $granted(Role::Viewer));
        // Le financier voit les chiffres de vente et la trésorerie, encaisse et facture ; ni articles, ni stock, ni mouvements.
        self::assertSame(['dashboard.view', 'purchases.view', 'amounts.view', 'costs.view', 'reports.view', 'reservations.view', 'reservations.manage', 'invoices.view', 'invoices.manage', 'payments.manage', 'credit.approve', 'returns.approve', 'customers.view', 'treasury.view', 'treasury.manage'], $granted(Role::Finance));
        // L'audit lit tout (montants, coûts, rapports, journal) et audite les mouvements, sans rien enregistrer.
        self::assertSame(['dashboard.view', 'stock.view', 'purchases.view', 'amounts.view', 'costs.view', 'reports.view', 'stock_reports.view', 'reservations.view', 'deliveries.view', 'invoices.view', 'customers.view', 'activity.view', 'treasury.view', 'audit.view'], $granted(Role::Audit));
        foreach (Role::permissions() as $permission) {
            if (str_ends_with($permission, '.manage') || in_array($permission, ['stock.move', 'stock.adjust', 'exits.approve', 'credit.approve', 'returns.approve'], true)) {
                self::assertFalse(Role::Audit->can($permission), $permission);
            }
        }
        self::assertFalse(Role::Admin->can('inconnue'));
        self::assertSame(['admin', 'manager', 'clerk', 'viewer', 'finance', 'audit'], Role::values());
        self::assertSame('stock.adjust', Movement::permission(Movement::ADJUST));
        self::assertSame('stock.move', Movement::permission(Movement::TRANSFER));
        // Déclasser est un geste courant ; remettre en bon état rend la marchandise vendable : réservé au gestionnaire.
        self::assertSame('stock.move', Movement::permission(Movement::DOWNGRADE));
        self::assertSame('stock.adjust', Movement::permission(Movement::RESTORE));
    }

    public function testEveryRouteDeclaresAKnownPermissionOrIsExplicitlyOpen(): void
    {
        $router = new Router();
        (require self::ROOT . '/app/routes.php')($router);
        $open = ['/login', '/logout', '/locale', '/site', '/account/password'];
        $routes = (fn () => $this->routes)->call($router);
        self::assertNotEmpty($routes);
        foreach ($routes as $route) {
            $permission = $route['options']['permission'] ?? null;
            if ($permission === null) {
                self::assertContains($route['pattern'], $open, "Route sans permission : {$route['pattern']}");
            } else {
                self::assertContains($permission, Role::permissions(), $route['pattern']);
            }
        }
    }

    public function testCataloguesShareTheSameKeysAndCoverEveryKeyUsedInPhp(): void
    {
        $fr = require self::ROOT . '/lang/fr.php';
        $en = require self::ROOT . '/lang/en.php';
        self::assertSame([], array_diff_key($fr, $en), 'Clés absentes de en.php');
        self::assertSame([], array_diff_key($en, $fr), 'Clés absentes de fr.php');

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::ROOT . '/app', RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            // Clés littérales : t('…'), et libellés de champs passés au gabarit de champ ('labelKey' => '…').
            preg_match_all("/(?:\\bt\\(|'labelKey' => )'([a-z_]+\\.[a-z0-9_.]+)'/", (string) file_get_contents((string) $file), $m);
            foreach ($m[1] as $key) {
                self::assertArrayHasKey($key, $fr, basename((string) $file) . " : clé inconnue $key");
            }
        }
        foreach (Role::cases() as $role) {
            self::assertArrayHasKey($role->labelKey(), $fr);
        }
        foreach (\App\Controllers\ActivityController::ACTIONS as $action) {
            self::assertArrayHasKey("action.$action", $fr);
        }
        foreach (\App\Controllers\ActivityController::ENTITY_TYPES as $type) {
            self::assertArrayHasKey("entity.$type", $fr);
        }
        foreach (Movement::TYPES as $type) {
            self::assertArrayHasKey("movement_type.$type", $fr);
            self::assertNotEmpty(Movement::REASONS[$type]);
        }
        foreach (Movement::reasons() as $reason) {
            self::assertArrayHasKey("movement_reason.$reason", $fr);
        }
        foreach (['ok', 'low', 'out', 'inactive'] as $level) {
            self::assertArrayHasKey("stock_level.$level", $fr);
        }
    }

    public function testTranslationFallsBackToFrenchThenToTheKey(): void
    {
        $i18n = new I18n(self::ROOT . '/lang', 'en');
        self::assertSame('Dashboard', $i18n->get('nav.dashboard'));
        self::assertSame('3 locked account(s)', $i18n->get('notify.users_locked', ['count' => 3]));
        self::assertSame('cle.inconnue', $i18n->get('cle.inconnue'));
        self::assertArrayHasKey('js.yes', $i18n->jsCatalogue());
        self::assertArrayNotHasKey('auth.title', $i18n->jsCatalogue(), 'Seuls les préfixes JS_PREFIXES sont exposés au navigateur');
    }

    public function testActivityDiffKeepsOnlyChangedFields(): void
    {
        [$before, $after] = ActivityLogger::diff(
            ['id' => 7, 'name' => 'A', 'quantity' => 100, 'unit_cost' => '12.50', 'notes' => null, 'updated_at' => 'x'],
            ['name' => 'B', 'quantity' => '100', 'unit_cost' => 12.5, 'notes' => '', 'updated_at' => 'y', 'unit' => 'carton']
        );

        self::assertSame(['name' => 'A'], $before);
        self::assertSame(['name' => 'B', 'unit' => 'carton'], $after);
    }

    public function testDashboardStockValueIsRebuiltBackwardsFromTodaysValue(): void
    {
        // Aujourd'hui 100 ; hier +30 (entrée), avant-hier −10 (sortie) : 100 → 70 en fin d'avant-hier… → 80 avant.
        $series = DashboardService::valueSeries(100.0, ['2026-11-26' => 30.0, '2026-11-25' => -10.0], new DateTimeImmutable('2026-11-27 10:00:00'), 4);

        self::assertSame(['2026-11-24', '2026-11-25', '2026-11-26', '2026-11-27'], $series['keys']);
        self::assertSame([80.0, 70.0, 100.0, 100.0], $series['value']);
    }

    public function testDashboardDailySeriesFillsMissingDays(): void
    {
        $series = DashboardService::dailySeries(
            [['day' => '2026-11-25', 'kind' => 'in', 'n' => '3'], ['day' => '2026-11-27', 'kind' => 'out', 'n' => 2]],
            new DateTimeImmutable('2026-11-27 10:00:00'),
            4,
            ['in', 'out', 'other']
        );

        self::assertSame(['2026-11-24', '2026-11-25', '2026-11-26', '2026-11-27'], $series['keys']);
        self::assertSame(['24/11', '25/11', '26/11', '27/11'], $series['labels']);
        self::assertSame([0, 3, 0, 0], $series['in']);
        self::assertSame([0, 0, 0, 2], $series['out']);
        self::assertSame([0, 0, 0, 0], $series['other']);
    }

    public function testMovementSign(): void
    {
        self::assertSame(5.0, Movement::sign(Movement::IN, 5));
        self::assertSame(-5.0, Movement::sign(Movement::OUT, 5));
        self::assertSame(-5.0, Movement::sign(Movement::TRANSFER, 5));
        self::assertSame(5.0, Movement::sign(Movement::TRANSFER, 5, true));
        self::assertSame(-2.5, Movement::sign(Movement::ADJUST, -2.5));
    }

    public function testMigrationFilesAreNumberedAndOrdered(): void
    {
        $files = array_values(array_filter(scandir(self::ROOT . '/database/migrations') ?: [], static fn ($f) => $f[0] !== '.'));
        foreach ($files as $file) {
            self::assertMatchesRegularExpression('/^\d{4}_[a-z0-9_]+\.sql$/', $file, "Nom de migration non conforme : $file");
        }
        self::assertSame(range(1, count($files)), array_map(static fn ($f) => (int) substr($f, 0, 4), $files), 'Numérotation continue sans doublon');
    }

    public function testSqlSplitterIgnoresCommentsAndTrailingSeparators(): void
    {
        $statements = Migrator::splitStatements("-- commentaire\nCREATE TABLE a (x INT);\n\nINSERT INTO a VALUES (1);\n-- fin\n");
        self::assertSame(['CREATE TABLE a (x INT)', 'INSERT INTO a VALUES (1)'], $statements);
    }

    public function testHelpersEscapeAndFormat(): void
    {
        I18n::setCurrent(new I18n(self::ROOT . '/lang', 'fr'));
        self::assertSame('&lt;b&gt;&quot;x&quot; &amp; &apos;y&apos;', e('<b>"x" & \'y\''));
        self::assertSame('<span class="badge badge--danger">Rupture</span>', badge('danger', 'Rupture'));
        self::assertSame('27/11/2026 09:05', format_date('2026-11-27 09:05:00', true));
        self::assertSame("1\u{202F}234,50", format_number(1234.5, 2));
        self::assertSame(['3', '2,5', '0,75'], [format_qty(3), format_qty('2.500'), format_qty(0.75)]);
        self::assertSame(' aria-current="page"', nav_current('/products/12/edit', '/products'));
        self::assertSame('', nav_current('/products-archive', '/products'));
        self::assertSame('', nav_current('/products', '/'));
        self::assertStringContainsString('&quot;params&quot;:{}', drill('users', '/users/data', 'Titre'), 'Paramètres vides encodés en objet JSON');
        $json = json_for_html(['a' => '</script>']);
        self::assertStringNotContainsString('<', $json, 'Chevrons encodés : un bloc JSON ne peut pas fermer sa balise script');
        self::assertSame(['a' => '</script>'], json_decode($json, true));
    }
}
