<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\ValidationException;
use App\Services\UserService;
use Tests\DatabaseTestCase;

/** Comptes utilisateurs, journal d'activité, recherche rapide. */
final class UserAndActivityTest extends DatabaseTestCase
{
    private int $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->createUser('admin', 'admin@test.local');
    }

    public function testCreateAndUpdateAreLoggedWithChangedFieldsOnly(): void
    {
        $session = $this->sessionFor($this->admin);
        $created = $this->http($session, 'POST', '/users', [
            'email' => 'Lina@Test.local', 'first_name' => 'Lina', 'last_name' => 'Kabila', 'role' => 'viewer', 'locale' => 'fr',
            'is_active' => '1', 'password' => self::PASSWORD,
        ]);
        self::assertSame(302, $created->status);
        $user = $this->row("SELECT * FROM users WHERE email = 'lina@test.local'");
        self::assertTrue(password_verify(self::PASSWORD, $user['password_hash']));

        $log = $this->row("SELECT * FROM activity_log WHERE action = 'create'");
        self::assertSame([(int) $user['id'], $this->admin, 'Admin Test', '127.0.0.1'], [(int) $log['entity_id'], (int) $log['user_id'], $log['user_name'], $log['ip_address']]);
        self::assertStringNotContainsString(self::PASSWORD, (string) $log['after_data']);

        $this->http($session, 'POST', '/users/' . $user['id'], [
            'email' => 'lina@test.local', 'first_name' => 'Lina', 'last_name' => 'Kabila', 'role' => 'manager', 'locale' => 'fr', 'is_active' => '1',
        ]);
        $update = $this->row("SELECT * FROM activity_log WHERE action = 'update'");
        self::assertSame(['role' => 'viewer'], json_decode($update['before_data'], true));
        self::assertSame(['role' => 'manager'], json_decode($update['after_data'], true));

        // Sans changement : aucune entrée supplémentaire.
        $this->http($session, 'POST', '/users/' . $user['id'], [
            'email' => 'lina@test.local', 'first_name' => 'Lina', 'last_name' => 'Kabila', 'role' => 'manager', 'locale' => 'fr', 'is_active' => '1',
        ]);
        self::assertSame(1, (int) $this->value("SELECT COUNT(*) FROM activity_log WHERE action = 'update'"));
    }

    public function testInvalidInputIsRejectedAndFormIsRefilled(): void
    {
        $session = $this->sessionFor($this->admin);
        $response = $this->http($session, 'POST', '/users', [
            'email' => 'admin@test.local', 'first_name' => 'Double', 'last_name' => 'Compte', 'role' => 'viewer', 'locale' => 'fr', 'password' => self::PASSWORD,
        ], ['Referer' => 'http://localhost/users/create']);
        self::assertSame(302, $response->status);
        $form = $this->http($session, 'GET', '/users/create')->body;
        // Gestionnaire de stock et Consultation ne s'attribuent plus, mais restent sur la fiche de qui les a déjà.
        self::assertStringContainsString('<option value="clerk"', $form);
        self::assertStringNotContainsString('<option value="manager"', $form);
        self::assertStringNotContainsString('<option value="viewer"', $form);
        self::assertStringContainsString('value="Double"', $form);
        self::assertStringContainsString('aria-invalid="true"', $form);
        self::assertStringNotContainsString(self::PASSWORD, $form);

        $service = $this->service($this->admin, UserService::class);
        foreach ([['password' => 'court'], ['role' => 'pirate'], ['email' => 'pas-un-email']] as $bad) {
            try {
                $service->create($bad + ['email' => 'n@test.local', 'first_name' => 'N', 'last_name' => 'N', 'role' => 'viewer', 'locale' => 'fr', 'password' => self::PASSWORD]);
                self::fail('Saisie invalide acceptée : ' . json_encode($bad));
            } catch (ValidationException $e) {
                self::assertArrayHasKey(array_key_first($bad), $e->errors);
            }
        }
        self::assertSame(1, (int) $this->value('SELECT COUNT(*) FROM users'));
        self::assertStringContainsString('<option value="manager" selected', $this->http($session, 'GET', '/users/' . $this->createUser('manager') . '/edit')->body);
    }

    public function testAdminCannotRemoveOwnRights(): void
    {
        $this->expectException(ValidationException::class);
        $this->service($this->admin, UserService::class)->update($this->admin, [
            'email' => 'admin@test.local', 'first_name' => 'Admin', 'last_name' => 'Test', 'role' => 'viewer', 'locale' => 'fr', 'is_active' => '1',
        ]);
    }

    public function testUserListFiltersSortAndFullExport(): void
    {
        $this->createUser('manager', 'zoe@test.local');
        $this->createUser('viewer', 'off@test.local', false);
        $session = $this->sessionFor($this->admin);
        $json = fn (string $query): array => json_decode($this->http($session, 'GET', "/users/data?draw=1&$query")->body, true);

        self::assertSame(3, $json('')['recordsTotal']);
        self::assertSame(['off@test.local'], array_column($json('state=inactive')['data'], 'email'));
        self::assertSame(['zoe@test.local'], array_column($json('role=manager')['data'], 'email'));
        self::assertSame(['zoe@test.local'], array_column($json('search[value]=zoe')['data'], 'email'));
        self::assertSame(['admin@test.local', 'off@test.local', 'zoe@test.local'], array_column($json('order[0][column]=1&order[0][dir]=asc&columns[1][data]=email')['data'], 'email'));
        // Export : toutes les lignes (length = -1), sans jamais exposer le hachage du mot de passe.
        $export = $json('start=0&length=-1');
        self::assertCount(3, $export['data']);
        self::assertArrayNotHasKey('password_hash', $export['data'][0]);
    }

    public function testActivityListSummaryAndFilters(): void
    {
        $session = $this->sessionFor(null);
        $this->http($session, 'POST', '/login', ['type' => 'admin', 'login' => 'admin@test.local', 'password' => 'faux']);
        $this->http($session, 'POST', '/login', ['type' => 'admin', 'login' => 'admin@test.local', 'password' => self::PASSWORD]);

        $all = json_decode($this->http($session, 'GET', '/activity/data?draw=1')->body, true);
        self::assertSame(2, $all['recordsTotal']);
        self::assertSame('login', $all['data'][0]['action'], 'Plus récent en premier');
        $failed = json_decode($this->http($session, 'GET', '/activity/data?draw=1&action=login_failed')->body, true);
        self::assertSame(1, $failed['recordsFiltered']);
        self::assertNull($failed['data'][0]['user_id'], 'Échec de connexion : aucune session, identifiant saisi comme auteur');
        self::assertSame('admin@test.local', $failed['data'][0]['user_name']);

        $summary = json_decode($this->http($session, 'GET', '/activity/summary?from=' . date('Y-m-d'))->body, true)['users'];
        $byUser = array_column($summary, null, 'user_id');
        self::assertSame(['Admin Test', 'admin', 1], [$byUser[$this->admin]['user_name'], $byUser[$this->admin]['role'], (int) $byUser[$this->admin]['actions']]);
        self::assertCount(2, $summary, 'Le compte et les entrées sans session');
        self::assertSame(200, $this->http($session, 'GET', '/activity?user_id=' . $this->admin . '&action=login')->status);
    }

    public function testQuickSearchFindsUsersForAdminsOnly(): void
    {
        $this->createUser('viewer', 'zoe.mbuyi@test.local');
        $groups = fn (int $userId): array => json_decode($this->http($this->sessionFor($userId), 'GET', '/search?q=zoe')->body, true)['groups'];

        $found = $groups($this->admin);
        self::assertSame('zoe.mbuyi@test.local', $found[0]['items'][0]['sub']);
        self::assertStringContainsString('/users/', $found[0]['items'][0]['url']);
        self::assertSame([], $groups($this->createUser('manager')));
        self::assertSame([], json_decode($this->http($this->sessionFor($this->admin), 'GET', '/search?q=z')->body, true)['groups'], 'Deux caractères minimum');
    }
}
