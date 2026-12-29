<?php

declare(strict_types=1);

namespace Tests;

use App\Core\App;
use App\Core\Database;
use App\Core\I18n;
use App\Core\Request;
use App\Core\Response;
use App\Core\Session;
use PHPUnit\Framework\TestCase;

/**
 * Base des tests d'intégration et fonctionnels : base de test vidée avant chaque test,
 * fabriques de données et exécution de l'application en mémoire (sans serveur HTTP).
 */
abstract class DatabaseTestCase extends TestCase
{
    protected const PASSWORD = 'Secret-Password-42';
    protected const CSRF = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    /** Tables conservées entre les tests (référentiels issus des migrations). */
    private const KEEP = ['schema_migrations'];

    protected Database $db;

    protected function setUp(): void
    {
        $this->db = test_database();
        $this->db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->db->fetchAll('SHOW FULL TABLES WHERE Table_type = "BASE TABLE"') as $row) {
            $table = (string) array_values($row)[0];
            if (!in_array($table, self::KEEP, true)) {
                $this->db->pdo()->exec("TRUNCATE TABLE `$table`");
            }
        }
        $this->db->pdo()->exec('SET FOREIGN_KEY_CHECKS = 1');
        // Site et dépôt présents dans toute installation (créés par les migrations).
        $this->db->execute("INSERT INTO sites (id, code, name) VALUES (1, 'SIEGE', 'Siège')");
        $this->db->execute("INSERT INTO warehouses (id, site_id, code, name) VALUES (1, 1, 'DP', 'Dépôt principal')");
        I18n::setCurrent(new I18n(dirname(__DIR__, 2) . '/lang'));
    }

    protected static function config(): array
    {
        return require dirname(__DIR__, 2) . '/config/app.php';
    }

    // --- Fabriques ------------------------------------------------------------

    protected function createUser(string $role, ?string $email = null, bool $active = true): int
    {
        $email ??= $role . '.' . bin2hex(random_bytes(3)) . '@test.local';

        return $this->db->insert(
            'INSERT INTO users (email, password_hash, first_name, last_name, role, is_active) VALUES (:e, :h, :f, :l, :r, :a)',
            ['e' => $email, 'h' => password_hash(self::PASSWORD, PASSWORD_DEFAULT), 'f' => ucfirst($role), 'l' => 'Test', 'r' => $role, 'a' => $active ? 1 : 0]
        );
    }

    /** Financier relié à des caisses (par défaut : toutes celles qui existent) ; sans caisse, il ne voit aucun compte. */
    protected function createFinance(?array $accountIds = null, ?string $email = null): int
    {
        $id = $this->createUser('finance', $email);
        foreach ($accountIds ?? array_column($this->db->fetchAll('SELECT id FROM treasury_accounts'), 'id') as $account) {
            $this->db->execute('INSERT INTO user_accounts (user_id, account_id) VALUES (:u, :a)', ['u' => $id, 'a' => $account]);
        }

        return $id;
    }

    // --- Application en mémoire -------------------------------------------------

    /** Session ouverte au nom de $userId (null = anonyme), jeton CSRF connu (self::CSRF). */
    protected function sessionFor(?int $userId): Session
    {
        return Session::memory(($userId !== null ? ['auth_user_id' => $userId] : []) + ['_csrf_token' => self::CSRF]);
    }

    /**
     * @template T of object
     * @param class-string<T> $class
     * @return T
     */
    protected function service(?int $userId, string $class): object
    {
        return App::create(self::config(), $this->sessionFor($userId), $this->db, new Request('GET', '/'))->container()->get($class);
    }

    /** Exécute une requête HTTP simulée ; la session est partagée entre les appels. Le jeton CSRF est joint aux POST. */
    protected function http(Session $session, string $method, string $path, array $body = [], array $headers = [], array $files = []): Response
    {
        [$path, $query] = array_pad(explode('?', $path, 2), 2, '');
        parse_str($query, $queryParams);
        if ($method !== 'GET' && !array_key_exists('_csrf', $body)) {
            // Jeton courant de la session : il est renouvelé à la connexion.
            $body['_csrf'] = (string) $session->get('_csrf_token', self::CSRF);
        }
        $request = new Request($method, $path, $queryParams, $body, array_change_key_case($headers), ['REMOTE_ADDR' => '127.0.0.1'], $files);

        return App::create(self::config(), $session, $this->db, $request)->handle($request);
    }

    protected function row(string $sql, array $params = []): array
    {
        return $this->db->fetchOne($sql, $params) ?? [];
    }

    protected function value(string $sql, array $params = []): mixed
    {
        return $this->db->fetchValue($sql, $params);
    }
}
