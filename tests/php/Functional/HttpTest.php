<?php

declare(strict_types=1);

namespace Tests\Functional;

use App\Core\App;
use Tests\DatabaseTestCase;

/** Parcours HTTP : connexion, droits par rôle, en-têtes de sécurité, écrans du socle. */
final class HttpTest extends DatabaseTestCase
{
    public function testAnonymousIsRedirectedToLoginAndLoginOpensDashboard(): void
    {
        $this->createUser('admin', 'admin@test.local');
        $session = $this->sessionFor(null);

        $home = $this->http($session, 'GET', '/');
        self::assertSame(302, $home->status);
        self::assertStringEndsWith('/login', $home->headers['Location']);
        self::assertSame(401, $this->http($session, 'GET', '/notifications', [], ['X-Requested-With' => 'XMLHttpRequest'])->status);

        $page = $this->http($session, 'GET', '/login');
        self::assertSame(200, $page->status);
        self::assertStringContainsString('J-HESABU', $page->body);
        self::assertSame(App::CSP, $page->headers['Content-Security-Policy']);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*(src=|type="application\/json"))/', $page->body, 'Aucun script inline (CSP)');

        $bad = $this->http($session, 'POST', '/login', ['type' => 'admin', 'login' => 'admin@test.local', 'password' => 'faux']);
        self::assertSame(422, $bad->status);
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM activity_log WHERE action = 'login_failed'"));

        $ok = $this->http($session, 'POST', '/login', ['type' => 'admin', 'login' => 'Admin@Test.local', 'password' => self::PASSWORD]);
        self::assertSame(302, $ok->status);
        $dashboard = $this->http($session, 'GET', '/');
        self::assertSame(200, $dashboard->status);
        self::assertStringContainsString('data-drill=', $dashboard->body);
        self::assertStringContainsString('chart-movements', $dashboard->body);
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*(src=|type="application\/json"))/', $dashboard->body, 'Aucun script inline (CSP)');

        self::assertSame(302, $this->http($session, 'POST', '/logout')->status);
        self::assertSame(302, $this->http($session, 'GET', '/')->status);
        self::assertSame(['login_failed', 'login', 'logout'], array_column($this->db->fetchAll('SELECT action FROM activity_log ORDER BY id'), 'action'));
    }

    public function testLoginStartsWithTheAccountTypeAndAcceptsAUsername(): void
    {
        $id = $this->createUser('finance', 'cluca@test.local');
        $this->db->execute("UPDATE users SET username = 'cluca' WHERE id = :id", ['id' => $id]);
        $session = $this->sessionFor(null);

        // Étape 1 : une carte par type de compte ; étape 2 : le type choisi et le formulaire.
        $step1 = $this->http($session, 'GET', '/login')->body;
        self::assertSame(4, substr_count($step1, 'class="role-card"'));
        self::assertStringNotContainsString('type=manager', $step1);
        self::assertStringNotContainsString('type=viewer', $step1);
        self::assertStringNotContainsString('name="password"', $step1);
        $step2 = $this->http($session, 'GET', '/login?type=finance')->body;
        self::assertStringContainsString('name="type" value="finance"', $step2);
        self::assertStringContainsString('name="login"', $step2);

        // Sans type : retour à l'étape 1. Mauvais type : refus sans session, même avec le bon mot de passe.
        self::assertSame(422, $this->http($session, 'POST', '/login', ['login' => 'cluca', 'password' => self::PASSWORD])->status);
        $wrong = $this->http($session, 'POST', '/login', ['type' => 'admin', 'login' => 'cluca', 'password' => self::PASSWORD]);
        self::assertSame(422, $wrong->status);
        self::assertStringContainsString('« Direction »', $wrong->body);
        self::assertSame(302, $this->http($session, 'GET', '/treasury')->status, 'Pas de session ouverte');

        // Bon type : connexion par nom d'utilisateur (sans casse) ou par e-mail.
        self::assertSame(302, $this->http($session, 'POST', '/login', ['type' => 'finance', 'login' => 'CLuca', 'password' => self::PASSWORD])->status);
        self::assertSame(200, $this->http($session, 'GET', '/treasury')->status);
        $this->http($session, 'POST', '/logout');
        $again = $this->sessionFor(null);
        self::assertSame(302, $this->http($again, 'POST', '/login', ['type' => 'finance', 'login' => 'cluca@test.local', 'password' => self::PASSWORD])->status);
        self::assertSame('cluca', $this->value("SELECT summary FROM activity_log WHERE action = 'login' ORDER BY id DESC LIMIT 1"));
    }

    public function testPostWithoutCsrfTokenIsRejected(): void
    {
        $session = $this->sessionFor($this->createUser('admin'));
        $response = $this->http($session, 'POST', '/users', ['_csrf' => 'mauvais', 'email' => 'x@test.local']);
        self::assertSame(419, $response->status);
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM users'));
    }

    public function testAccountLocksAfterRepeatedFailures(): void
    {
        $id = $this->createUser('viewer', 'lock@test.local');
        $session = $this->sessionFor(null);
        for ($i = 0; $i < 6; $i++) {
            $this->http($session, 'POST', '/login', ['type' => 'viewer', 'login' => 'lock@test.local', 'password' => 'faux']);
        }
        self::assertNotNull($this->value('SELECT locked_until FROM users WHERE id = :id', ['id' => $id]));
        $locked = $this->http($session, 'POST', '/login', ['type' => 'viewer', 'login' => 'lock@test.local', 'password' => self::PASSWORD]);
        self::assertSame(422, $locked->status);

        // L'administrateur le voit dans la cloche ; le gestionnaire voit les échecs du jour ; la consultation ne voit rien.
        $items = fn (string $role): array => array_column(
            json_decode($this->http($this->sessionFor($this->createUser($role)), 'GET', '/notifications')->body, true)['items'],
            'count',
            'key'
        );
        self::assertSame(1, $items('admin')['users_locked']);
        self::assertSame(['login_failed'], array_keys($items('manager')));
        self::assertSame([], $items('viewer'));
    }

    public function testPermissionsByRole(): void
    {
        $matrix = [
            'admin' => ['/' => 200, '/products' => 200, '/products/create' => 200, '/products/data?draw=1' => 200, '/movements' => 200, '/movements/create' => 200,
                '/movements/data?draw=1' => 200, '/suppliers' => 200, '/suppliers/create' => 200, '/suppliers/data?draw=1' => 200, '/settings' => 302, '/settings/sites' => 200, '/settings/warehouses' => 200, '/settings/categories' => 200, '/settings/accounts' => 200,
                '/users' => 200, '/users/create' => 200, '/users/data?draw=1' => 200, '/activity' => 200, '/activity/data?draw=1' => 200, '/activity/summary' => 200, '/search?q=te' => 200, '/audit' => 403],
            'manager' => ['/' => 200, '/products' => 200, '/products/create' => 200, '/movements/create' => 200, '/suppliers' => 200, '/settings' => 403, '/settings/sites' => 403, '/settings/accounts' => 403, '/users' => 403,
                '/users/data?draw=1' => 403, '/activity' => 200, '/activity/data?draw=1' => 200, '/search?q=te' => 200, '/audit' => 403],
            // Magasinier : stock et livraisons en quantités ; ni réservation à créer, ni facture, ni client, ni rapport.
            'clerk' => ['/' => 200, '/products' => 200, '/products/create' => 403, '/movements' => 200, '/movements/create' => 200, '/suppliers' => 403, '/settings' => 403, '/settings/sites' => 403, '/settings/accounts' => 403, '/activity' => 403,
                '/vouchers' => 200, '/reservations' => 200, '/reservations/create' => 403, '/deliveries' => 200, '/invoices' => 403, '/invoices/data?draw=1' => 403,
                '/customers' => 403, '/reports/good' => 403],
            // Financier : les chiffres de vente et la trésorerie ; ni articles, ni stock, ni mouvements ou bons de stock.
            'finance' => ['/' => 302, '/products' => 403, '/products/data?draw=1' => 403, '/products/create' => 403, '/movements' => 403, '/movements/data?draw=1' => 403, '/movements/create' => 403,
                '/vouchers' => 403, '/treasury' => 200, '/reservations' => 200, '/reservations/create' => 200, '/invoices' => 200, '/invoices/data?draw=1' => 200, '/deliveries' => 200,
                '/customers' => 200, '/customers/create' => 403, '/reports/good' => 403, '/reports/good/data?draw=1' => 403, '/reports/bad' => 403, '/reports/movements' => 403, '/reports/supply' => 200, '/reports/reservations' => 200, '/suppliers' => 403, '/settings' => 403, '/settings/sites' => 403, '/settings/accounts' => 403, '/users' => 403, '/activity' => 403, '/audit' => 403],
            // Audit : tout en lecture (montants, coûts, rapports, journal) et l'audit des mouvements ; aucune saisie.
            'audit' => ['/' => 200, '/audit' => 200, '/audit/summary' => 200, '/audit/data?draw=1' => 200, '/products' => 200, '/products/create' => 403,
                '/movements' => 200, '/movements/create' => 403, '/vouchers' => 200, '/reservations' => 200, '/reservations/create' => 403, '/invoices' => 200,
                '/customers' => 200, '/customers/create' => 403, '/reports/movements' => 200, '/activity' => 200, '/suppliers' => 403, '/settings' => 403, '/settings/sites' => 403, '/settings/accounts' => 403, '/users' => 403],
            'viewer' => ['/' => 200, '/products' => 200, '/products/data?draw=1' => 200, '/movements' => 200, '/movements/create' => 403, '/suppliers' => 403, '/users' => 403,
                '/activity' => 403, '/activity/data?draw=1' => 403, '/notifications' => 200],
        ];
        foreach ($matrix as $role => $paths) {
            $session = $this->sessionFor($this->createUser($role));
            foreach ($paths as $path => $status) {
                self::assertSame($status, $this->http($session, 'GET', $path)->status, "$role $path");
            }
        }
        // Le menu ne propose que les pages autorisées.
        $viewerHome = $this->http($this->sessionFor($this->createUser('viewer')), 'GET', '/')->body;
        self::assertStringContainsString('/products"', $viewerHome);
        self::assertStringNotContainsString('/users"', $viewerHome);
        self::assertStringNotContainsString('/suppliers"', $viewerHome);
        self::assertStringNotContainsString('/activity"', $viewerHome);
        self::assertStringNotContainsString('/movements/create', $viewerHome, 'Pas de raccourci de saisie sans le droit');
        self::assertSame(404, $this->http($this->sessionFor($this->createUser('admin')), 'GET', '/inconnu')->status);

        // Le magasinier ne reçoit aucun montant : ni dans la liste des articles, ni dans celle des réservations.
        $clerk = $this->sessionFor($this->createUser('clerk'));
        $this->db->insert("INSERT INTO products (sku, name, unit, cost, price) VALUES ('ART-T1', 'Savon', 'bidon', 2, 5)");
        $products = json_decode($this->http($clerk, 'GET', '/products/data?draw=1')->body, true);
        self::assertNotEmpty($products['data']);
        self::assertArrayNotHasKey('price', $products['data'][0]);
        self::assertArrayNotHasKey('cost', $products['data'][0]);
        $reservations = json_decode($this->http($clerk, 'GET', '/reservations/data?draw=1')->body, true);
        self::assertArrayNotHasKey('amount', $reservations['totals']);
        self::assertArrayNotHasKey('paid_amount', $reservations['totals']);
        $menu = $this->http($clerk, 'GET', '/')->body;
        // Graphiques de l'accueil : le magasinier n'a que les quantités (santé du stock, stock par dépôt sans valeur).
        preg_match('#<script type="application/json" id="dashboard-data">(.*?)</script>#s', $menu, $m);
        $charts = json_decode(html_entity_decode($m[1]), true)['charts'];
        self::assertSame(['health', 'warehouses'], array_keys($charts));
        self::assertArrayNotHasKey('value', $charts['warehouses'][0]);
        preg_match('#<script type="application/json" id="dashboard-data">(.*?)</script>#s', $this->http($this->sessionFor($this->createUser('audit')), 'GET', '/')->body, $m);
        self::assertSame(['health', 'warehouses', 'value', 'sales'], array_keys(json_decode(html_entity_decode($m[1]), true)['charts']));
        self::assertStringNotContainsString('/invoices"', $menu);
        self::assertStringNotContainsString('/customers"', $menu);
        $finance = $this->http($this->sessionFor($this->createUser('finance')), 'GET', '/treasury')->body;
        self::assertStringContainsString('/invoices"', $finance);
        foreach (['href="/products"', 'href="/movements"', 'href="/vouchers"', '/movements/create'] as $hidden) {
            self::assertStringNotContainsString($hidden, $finance, 'Le financier ne voit ni articles, ni stock, ni mouvements');
        }
    }

    public function testLocaleSwitchIsRememberedForTheAccount(): void
    {
        $id = $this->createUser('viewer');
        $session = $this->sessionFor($id);
        self::assertStringContainsString('Tableau de bord', $this->http($session, 'GET', '/')->body);
        self::assertSame(302, $this->http($session, 'POST', '/locale', ['locale' => 'en', 'back' => '/'])->status);
        self::assertStringContainsString('Dashboard', $this->http($session, 'GET', '/')->body);
        self::assertSame('en', $this->value('SELECT locale FROM users WHERE id = :id', ['id' => $id]));
    }
}
