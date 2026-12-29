<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Core\XlsxReader;

/**
 * Import des référentiels depuis le modèle Excel (docs/J-HESABU-Modele-referentiels.xlsx) : sites, dépôts, catégories,
 * caisses, utilisateurs (et leurs accès), articles, stock initial, clients, fournisseurs.
 *
 * Chaque ligne passe par le service métier habituel (mêmes contrôles qu'à l'écran). Une ligne dont la clé existe déjà
 * (code, nom, référence, identifiant) met la fiche à jour ; sinon elle est créée. Tout se fait dans une seule transaction :
 * la vérification exécute l'import puis annule tout ; l'import réel n'enregistre que s'il n'y a aucune erreur.
 * Les colonnes sont reconnues par leur en-tête (ligne 3), les données commencent ligne 4.
 */
final class ImportService
{
    public const HEADER_ROW = 3;

    /** Feuille => en-tête (minuscules, sans « * ») => champ. */
    private const COLUMNS = [
        'Sites' => ['code' => 'code', 'nom' => 'name', 'ville' => 'city', 'adresse' => 'address', 'actif' => 'is_active'],
        'Dépôts' => ['code' => 'code', 'nom' => 'name', 'site' => 'site', 'ville' => 'city', 'actif' => 'is_active'],
        'Catégories' => ['nom' => 'name', 'actif' => 'is_active'],
        'Caisses' => ['code' => 'code', 'nom' => 'name', 'type' => 'kind', 'monnaie' => 'currency', 'site' => 'site', 'numéro (compte, téléphone)' => 'number',
            'solde d\'ouverture' => 'opening_balance', 'date d\'ouverture' => 'opened_on', 'actif' => 'is_active'],
        'Utilisateurs' => ['identifiant' => 'username', 'e-mail' => 'email', 'prénom' => 'first_name', 'nom' => 'last_name', 'rôle' => 'role',
            'langue' => 'locale', 'actif' => 'is_active'],
        'Accès sites' => ['utilisateur' => 'user', 'site' => 'site'],
        'Accès dépôts' => ['utilisateur' => 'user', 'dépôt' => 'warehouse'],
        'Accès caisses' => ['utilisateur' => 'user', 'caisse' => 'account'],
        'Articles' => ['référence' => 'sku', 'désignation' => 'name', 'catégorie' => 'category', 'unité' => 'unit', 'code-barres' => 'barcode',
            'coût d\'achat' => 'cost', 'monnaie du coût' => 'cost_currency', 'prix de vente' => 'price', 'monnaie du prix' => 'price_currency', 'tva' => 'tax_enabled', 'taux tva %' => 'tax_rate',
            'seuil d\'alerte' => 'alert_threshold', 'notes' => 'notes', 'actif' => 'is_active'],
        'Stock initial' => ['article (référence)' => 'sku', 'dépôt' => 'warehouse', 'quantité' => 'quantity', 'coût unitaire' => 'unit_cost', 'état' => 'state'],
        'Clients' => ['nom' => 'name', 'contact' => 'contact', 'téléphone' => 'phone', 'e-mail' => 'email', 'adresse' => 'address', 'notes' => 'notes', 'actif' => 'is_active'],
        'Fournisseurs' => ['nom' => 'name', 'contact' => 'contact', 'téléphone' => 'phone', 'e-mail' => 'email', 'adresse' => 'address', 'notes' => 'notes', 'actif' => 'is_active'],
    ];

    /** Rôles attribuables : Gestionnaire de stock et Consultation ne le sont plus (comme sur la fiche utilisateur). */
    private const ROLES = [
        'direction' => 'admin', 'magasinier' => 'clerk', 'financier' => 'finance', 'audit' => 'audit',
    ];
    private const KINDS = ['caisse' => 'cash', 'mobile money' => 'mobile', 'banque' => 'bank', 'cash' => 'cash', 'mobile' => 'mobile', 'bank' => 'bank'];

    /** Monnaie d'une caisse, d'un prix ou d'un coût, telle qu'on l'écrit ; vide : dollar (ou monnaie déjà fixée). */
    private const CURRENCIES = ['usd' => 'USD', '$' => 'USD', 'dollar' => 'USD', 'cdf' => 'CDF', 'fc' => 'CDF', 'franc' => 'CDF', 'eur' => 'EUR', '€' => 'EUR', 'euro' => 'EUR'];

    /** @var list<string> */
    private array $errors = [];
    /** @var array<string, array{created: int, updated: int, skipped: int}> */
    private array $stats = [];
    /** @var list<array{login: string, name: string, password: string}> */
    private array $passwords = [];
    /** @var array<string, array<int, array{status: string, messages: list<string>}>> état de chaque ligne (feuille => ligne) */
    private array $status = [];

    public function __construct(
        private readonly Database $db,
        private readonly ReferenceService $reference,
        private readonly TreasuryService $treasury,
        private readonly UserService $users,
        private readonly ProductService $products,
        private readonly StockService $stock,
        private readonly ActivityLogger $logger,
    ) {
    }

    /** Feuilles reconnues, dans l'ordre d'import. @return list<string> */
    public static function sheets(): array
    {
        return array_keys(self::COLUMNS);
    }

    /**
     * Vérifie ($commit = false : tout est annulé) ou importe le fichier.
     * preview : feuille => {columns, rows: [{line, cells, status (create|update|skip|error), messages}]} pour l'aperçu.
     * @return array{ok: bool, committed: bool, errors: list<string>, stats: array<string, array{created: int, updated: int, skipped: int}>, passwords: list<array{login: string, name: string, password: string}>, preview: array}
     */
    public function run(string $path, bool $commit): array
    {
        try {
            $book = XlsxReader::read($path);
        } catch (\Throwable) {
            throw ValidationException::withMessage('file', t('import.error_file'));
        }
        $sheets = $this->rows($book);
        if (array_sum(array_map('count', $sheets)) === 0) {
            throw ValidationException::withMessage('file', t('import.error_empty'));
        }
        $this->errors = [];
        $this->passwords = [];
        $this->status = [];
        $this->stats = array_fill_keys(self::sheets(), ['created' => 0, 'updated' => 0, 'skipped' => 0]);
        $committed = false;
        try {
            $this->db->transaction(function () use ($sheets, $book, $commit): void {
                $this->importSites($sheets['Sites']);
                $this->importWarehouses($sheets['Dépôts']);
                $this->importCategories($sheets['Catégories']);
                $this->importAccounts($sheets['Caisses']);
                $this->importUsers($sheets['Utilisateurs'], $sheets['Accès sites'], $sheets['Accès caisses'], isset($book['Accès dépôts']) ? $sheets['Accès dépôts'] : null);
                $this->importProducts($sheets['Articles']);
                $this->importStock($sheets['Stock initial']);
                $this->importParties('Clients', $sheets['Clients'], 'customers', fn (?int $id, array $d): int => $this->reference->saveCustomer($id, $d));
                $this->importParties('Fournisseurs', $sheets['Fournisseurs'], 'suppliers', fn (?int $id, array $d): int => $this->reference->saveSupplier($id, $d));
                if ($this->errors !== [] || !$commit) {
                    throw new \DomainException('rollback');
                }
                $this->logger->log('create', 'settings', null, null, ['import' => $this->stats], t('import.log_summary'));
            });
            $committed = true;
        } catch (\DomainException $e) {
            if ($e->getMessage() !== 'rollback') {
                throw $e;
            }
        }

        return ['ok' => $this->errors === [], 'committed' => $committed, 'errors' => $this->errors, 'stats' => $this->stats,
            'passwords' => $committed ? $this->passwords : [], 'preview' => $this->preview($sheets)];
    }

    // ------------------------------------------------------------------ Lecture

    /** @return array<string, list<array{line: int, data: array<string, string>}>> */
    private function rows(array $book): array
    {
        $out = [];
        foreach (self::COLUMNS as $sheet => $columns) {
            $out[$sheet] = [];
            $grid = $book[$sheet] ?? [];
            $map = [];
            foreach ($grid[self::HEADER_ROW] ?? [] as $col => $title) {
                $key = mb_strtolower(trim(rtrim(trim((string) $title), '*')));
                if (isset($columns[$key])) {
                    $map[$col] = $columns[$key];
                }
            }
            foreach ($grid as $line => $cells) {
                if ($line <= self::HEADER_ROW) {
                    continue;
                }
                $data = [];
                foreach ($map as $col => $field) {
                    $data[$field] = trim((string) ($cells[$col] ?? ''));
                }
                if (implode('', $data) !== '') {
                    $out[$sheet][] = ['line' => $line, 'data' => $data];
                }
            }
        }

        return $out;
    }

    // ------------------------------------------------------------------ Feuilles

    private function importSites(array $rows): void
    {
        foreach ($rows as $r) {
            $d = $r['data'];
            $id = $this->idBy('sites', 'code', mb_strtoupper($d['code'] ?? ''));
            $this->save('Sites', $r['line'], $id, fn () => $this->reference->saveSite($id, ['code' => $d['code'] ?? '', 'name' => $d['name'] ?? '',
                'city' => $d['city'] ?? '', 'address' => $d['address'] ?? '', 'is_active' => $this->yes($d['is_active'] ?? '', true)]));
        }
    }

    private function importWarehouses(array $rows): void
    {
        foreach ($rows as $r) {
            $d = $r['data'];
            $site = $this->link('Dépôts', $r['line'], 'sites', 'code', $d['site'] ?? '', 'site', true);
            if ($site === false) {
                continue;
            }
            $id = $this->idBy('warehouses', 'code', mb_strtoupper($d['code'] ?? ''));
            $this->save('Dépôts', $r['line'], $id, fn () => $this->reference->saveWarehouse($id, ['site_id' => $site, 'code' => $d['code'] ?? '',
                'name' => $d['name'] ?? '', 'city' => $d['city'] ?? '', 'is_active' => $this->yes($d['is_active'] ?? '', true)]));
        }
    }

    private function importCategories(array $rows): void
    {
        foreach ($rows as $r) {
            $d = $r['data'];
            $id = $this->idBy('categories', 'name', $d['name'] ?? '');
            $this->save('Catégories', $r['line'], $id, fn () => $this->reference->saveCategory($id, ['name' => $d['name'] ?? '', 'is_active' => $this->yes($d['is_active'] ?? '', true)]));
        }
    }

    private function importAccounts(array $rows): void
    {
        foreach ($rows as $r) {
            $d = $r['data'];
            $site = $this->link('Caisses', $r['line'], 'sites', 'code', $d['site'] ?? '', 'site', true);
            if ($site === false) {
                continue;
            }
            $kind = self::KINDS[mb_strtolower($d['kind'] ?? '')] ?? ($d['kind'] ?? '');
            $id = $this->idBy('treasury_accounts', 'code', mb_strtoupper($d['code'] ?? ''));
            $this->save('Caisses', $r['line'], $id, fn () => $this->treasury->saveAccount($id, ['code' => $d['code'] ?? '', 'name' => $d['name'] ?? '',
                'kind' => $kind, 'currency' => self::currency($d['currency'] ?? ''), 'site_id' => $site, 'number' => $d['number'] ?? '', 'opening_balance' => $this->num($d['opening_balance'] ?? ''),
                'opened_on' => ($d['opened_on'] ?? '') !== '' ? XlsxReader::toDate($d['opened_on']) : '', 'is_active' => $this->yes($d['is_active'] ?? '', true)]));
        }
    }

    /** $warehouseRows = null : modèle d'avant la feuille « Accès dépôts » ; les dépôts déjà attribués sont gardés. */
    private function importUsers(array $rows, array $siteRows, array $accountRows, ?array $warehouseRows): void
    {
        // Accès : identifiant => sites / caisses (les codes inconnus sont signalés sur leur feuille).
        $sites = [];
        foreach ($siteRows as $r) {
            $site = $this->link('Accès sites', $r['line'], 'sites', 'code', $r['data']['site'] ?? '', 'site', true);
            if ($site !== false && $site !== null) {
                $sites[mb_strtolower($r['data']['user'] ?? '')][] = $site;
            }
        }
        $accounts = [];
        foreach ($accountRows as $r) {
            $account = $this->link('Accès caisses', $r['line'], 'treasury_accounts', 'code', $r['data']['account'] ?? '', 'account', true);
            if ($account !== false && $account !== null) {
                $accounts[mb_strtolower($r['data']['user'] ?? '')][] = $account;
            }
        }
        $warehouses = [];
        foreach ($warehouseRows ?? [] as $r) {
            $warehouse = $this->link('Accès dépôts', $r['line'], 'warehouses', 'code', $r['data']['warehouse'] ?? '', 'warehouse', true);
            if ($warehouse !== false && $warehouse !== null) {
                $warehouses[mb_strtolower($r['data']['user'] ?? '')][] = $warehouse;
            }
        }
        $known = [];
        foreach ($rows as $r) {
            $d = $r['data'];
            $login = mb_strtolower($d['username'] ?? '') !== '' ? mb_strtolower($d['username']) : mb_strtolower($d['email'] ?? '');
            $known[$login] = true;
            $role = self::ROLES[mb_strtolower($d['role'] ?? '')] ?? (in_array($d['role'] ?? '', ['', ...self::ROLES], true) ? ($d['role'] ?? '') : '?');
            $u = mb_strtolower($d['username'] ?? '');
            $e = mb_strtolower($d['email'] ?? '');
            $id = $this->db->fetchValue('SELECT id FROM users WHERE (username = :u AND :u2 <> \'\') OR (email = :e AND :e2 <> \'\') LIMIT 1',
                ['u' => $u, 'u2' => $u, 'e' => $e, 'e2' => $e]);
            $id = $id !== null && $id !== false ? (int) $id : null;
            $input = ['username' => $d['username'] ?? '', 'email' => $d['email'] ?? '', 'first_name' => $d['first_name'] ?? '', 'last_name' => $d['last_name'] ?? '',
                'role' => $role, 'locale' => ($d['locale'] ?? '') !== '' ? mb_strtolower($d['locale']) : 'fr', 'is_active' => $this->yes($d['is_active'] ?? '', true),
                'sites' => $sites[$login] ?? [], 'accounts' => $accounts[$login] ?? [], 'warehouses' => $warehouses[$login] ?? []];
            if ($warehouseRows === null && $id !== null) {
                $input['warehouses'] = $this->keptWarehouses($id, $input['sites']);
            }
            if ($id === null) {
                $password = self::password();
                $ok = $this->save('Utilisateurs', $r['line'], null, fn () => $this->users->create($input + ['password' => $password]));
                if ($ok) {
                    $this->passwords[] = ['login' => $login, 'name' => trim(($d['first_name'] ?? '') . ' ' . ($d['last_name'] ?? '')), 'password' => $password];
                }
            } else {
                $this->save('Utilisateurs', $r['line'], $id, fn () => $this->users->update($id, $input + ['password' => '']));
            }
        }
        foreach ([['Accès sites', $siteRows], ['Accès dépôts', $warehouseRows ?? []], ['Accès caisses', $accountRows]] as [$sheet, $list]) {
            foreach ($list as $r) {
                if (!isset($known[mb_strtolower($r['data']['user'] ?? '')])) {
                    $this->error($sheet, $r['line'], t('import.why_user', ['value' => $r['data']['user'] ?? '']), 'user', t('import.fix_user'));
                }
            }
        }
    }

    /** Dépôts déjà attribués à l'utilisateur, sur les sites du fichier (aucun site = tous). @param list<int> $sites @return list<int> */
    private function keptWarehouses(int $userId, array $sites): array
    {
        $rows = $this->db->fetchAll('SELECT w.id, w.site_id FROM user_warehouses uw JOIN warehouses w ON w.id = uw.warehouse_id WHERE uw.user_id = :u', ['u' => $userId]);

        return array_values(array_map(static fn (array $w): int => (int) $w['id'], array_filter($rows, static fn (array $w): bool => $sites === [] || in_array((int) $w['site_id'], $sites, true))));
    }

    private function importProducts(array $rows): void
    {
        foreach ($rows as $r) {
            $d = $r['data'];
            $category = $this->link('Articles', $r['line'], 'categories', 'name', $d['category'] ?? '', 'category');
            if ($category === false) {
                continue;
            }
            $sku = mb_strtoupper($d['sku'] ?? '');
            $id = $sku !== '' ? $this->idBy('products', 'sku', $sku) : null;
            $input = ['sku' => $sku, 'name' => $d['name'] ?? '', 'category_id' => $category ?? '', 'unit' => $d['unit'] ?? '', 'barcode' => $d['barcode'] ?? '',
                'cost' => $this->num($d['cost'] ?? ''), 'price' => $this->num($d['price'] ?? ''),
                'cost_currency' => self::currency($d['cost_currency'] ?? ''), 'price_currency' => self::currency($d['price_currency'] ?? ''), 'tax_enabled' => $this->yes($d['tax_enabled'] ?? '', false),
                'tax_rate' => $this->num($d['tax_rate'] ?? ''), 'alert_threshold' => $this->num($d['alert_threshold'] ?? ''), 'notes' => $d['notes'] ?? '',
                'is_active' => $this->yes($d['is_active'] ?? '', true)];
            if ($input['tax_rate'] === '') {
                unset($input['tax_rate']);
            }
            $this->save('Articles', $r['line'], $id, $id === null ? fn () => $this->products->create($input) : fn () => $this->products->update($id, $input));
        }
    }

    private function importStock(array $rows): void
    {
        foreach ($rows as $r) {
            $d = $r['data'];
            $product = $this->link('Stock initial', $r['line'], 'products', 'sku', mb_strtoupper($d['sku'] ?? ''), 'sku', true);
            $warehouse = $this->link('Stock initial', $r['line'], 'warehouses', 'code', mb_strtoupper($d['warehouse'] ?? ''), 'warehouse', true);
            if (!is_int($product) || !is_int($warehouse)) {
                continue;
            }
            // Un stock initial déjà saisi pour cet article dans ce dépôt n'est pas doublé (réimport du même fichier).
            if ((int) $this->db->fetchValue("SELECT COUNT(*) FROM stock_movements WHERE product_id = :p AND warehouse_id = :w AND reason = 'initial'", ['p' => $product, 'w' => $warehouse]) > 0) {
                $this->stats['Stock initial']['skipped']++;
                $this->mark('Stock initial', $r['line'], 'skip', t('import.skip_initial'));
                continue;
            }
            $state = in_array(mb_strtolower($d['state'] ?? ''), ['mauvais', 'bad'], true) ? 'bad' : 'good';
            $cost = $this->num($d['unit_cost'] ?? '');
            $this->save('Stock initial', $r['line'], null, fn () => $this->stock->record(['type' => 'in', 'state' => $state, 'reason' => 'initial',
                'product_id' => $product, 'warehouse_id' => $warehouse, 'quantity' => $this->num($d['quantity'] ?? ''),
                'unit_cost' => $cost !== '' ? $cost : (string) $this->db->fetchValue('SELECT cost FROM products WHERE id = :id', ['id' => $product]),
                'moved_on' => date('Y-m-d')]));
        }
    }

    private function importParties(string $sheet, array $rows, string $table, callable $save): void
    {
        foreach ($rows as $r) {
            $d = $r['data'];
            $id = $this->idBy($table, 'name', $d['name'] ?? '');
            $this->save($sheet, $r['line'], $id, fn () => $save($id, ['name' => $d['name'] ?? '', 'contact' => $d['contact'] ?? '', 'phone' => $d['phone'] ?? '',
                'email' => $d['email'] ?? '', 'address' => $d['address'] ?? '', 'notes' => $d['notes'] ?? '', 'is_active' => $this->yes($d['is_active'] ?? '', true)]));
        }
    }

    // ------------------------------------------------------------------ Outils

    /** Champ du service → colonne de la feuille (quand le nom diffère). */
    private const FIELD_TO_COLUMN = ['site_id' => 'site', 'category_id' => 'category', 'warehouse_id' => 'warehouse', 'product_id' => 'sku'];

    /** Liaison → feuille où la valeur doit exister. */
    private const LINK_SHEET = ['site' => 'Sites', 'account' => 'Caisses', 'category' => 'Catégories', 'sku' => 'Articles', 'warehouse' => 'Dépôts', 'user' => 'Utilisateurs'];

    /** Exécute l'enregistrement d'une ligne ; chaque erreur de saisie est rapportée à sa colonne, avec la valeur lue et un conseil. */
    private function save(string $sheet, int $line, ?int $id, callable $fn): bool
    {
        try {
            $fn();
            $this->stats[$sheet][$id === null ? 'created' : 'updated']++;
            $this->mark($sheet, $line, $id === null ? 'create' : 'update');

            return true;
        } catch (ValidationException $e) {
            foreach ($e->errors as $field => $message) {
                $column = self::FIELD_TO_COLUMN[$field] ?? (string) $field;
                $known = isset(array_flip(self::COLUMNS[$sheet])[$column]);
                $message = is_array($message) ? implode(' ', $message) : (string) $message;
                $this->error($sheet, $line, $known ? $this->relabel($sheet, (string) $field, $column, $message) : $message, $known ? $column : null, $this->hint($sheet, (string) $field, $column, $message));
            }
        } catch (HttpException $e) {
            $this->error($sheet, $line, t($e->getMessage()));
        }

        return false;
    }

    /** Le message du contrôle nomme le champ interne : on lui donne le nom de la colonne du modèle. */
    private function relabel(string $sheet, string $field, string $column, string $message): string
    {
        $i18n = \App\Core\I18n::current();
        $header = $this->header($sheet, $column);
        foreach (array_unique([$field, $i18n->has("fields.$field") ? $i18n->get("fields.$field") : $field]) as $name) {
            $message = str_replace(['« ' . $name . ' »', '“' . $name . '”'], ['« ' . $header . ' »', '“' . $header . '”'], $message);
        }

        return $message;
    }

    /** Conseil de correction selon le type d'erreur (reconnu au message du contrôle). */
    private function hint(string $sheet, string $field, string $column, string $message): ?string
    {
        $i18n = \App\Core\I18n::current();
        $label = $i18n->has("fields.$field") ? $i18n->get("fields.$field") : $field;
        $is = static fn (string $rule): bool => $message === $i18n->get("validation.$rule", ['field' => $label]);
        $header = $this->header($sheet, $column);

        return match (true) {
            $is('unique') => t('import.fix_unique', ['column' => $header]),
            $is('required') => t('import.fix_required', ['column' => $header]),
            $is('numeric'), $is('int') => t('import.fix_number'),
            $is('email') => t('import.fix_email'),
            $is('date') => t('import.fix_date'),
            $is('in') => $column === 'role' ? t('import.fix_role') : ($column === 'kind' ? t('import.fix_kind') : ($column === 'locale' ? t('import.fix_locale') : t('import.fix_list'))),
            $field === 'username' => t('import.fix_username'),
            $field === 'tax_rate' => t('import.fix_tax'),
            default => null,
        };
    }

    /** En-tête de colonne tel qu'il figure dans le modèle (« Code », « Site »…). */
    private function header(string $sheet, string $column): string
    {
        $key = array_flip(self::COLUMNS[$sheet] ?? [])[$column] ?? $column;

        return mb_strtoupper(mb_substr($key, 0, 1)) . mb_substr($key, 1);
    }

    /** Identifiant lié par code ou nom ; null si vide (et non obligatoire) ; false (erreur notée) si introuvable. */
    private function link(string $sheet, int $line, string $table, string $column, string $value, string $field, bool $required = false): int|false|null
    {
        $target = self::LINK_SHEET[$field] ?? '';
        if ($value === '') {
            if ($required) {
                $this->error($sheet, $line, t('import.why_empty', ['column' => $this->header($sheet, $field)]), $field, t('import.fix_pick', ['sheet' => $target]));

                return false;
            }

            return null;
        }
        $id = $this->idBy($table, $column, $column === 'code' ? mb_strtoupper($value) : $value);
        if ($id === null) {
            $this->error($sheet, $line, t('import.why_link', ['column' => $this->header($sheet, $field), 'value' => $value, 'sheet' => $target]), $field,
                t('import.fix_link', ['sheet' => $target]));

            return false;
        }

        return $id;
    }
    private function idBy(string $table, string $column, string $value): ?int
    {
        if ($value === '') {
            return null;
        }
        $id = $this->db->fetchValue("SELECT id FROM $table WHERE $column = :v LIMIT 1", ['v' => $value]);

        return $id !== null && $id !== false ? (int) $id : null;
    }

    /** Erreur d'une ligne : texte, colonne fautive (champ de la feuille) et conseil. */
    private function error(string $sheet, int $line, string $message, ?string $column = null, ?string $hint = null): void
    {
        $where = $column !== null ? t('import.error_line_col', ['sheet' => $sheet, 'line' => (string) $line, 'column' => $this->header($sheet, $column)])
            : t('import.error_line_at', ['sheet' => $sheet, 'line' => (string) $line]);
        $this->errors[] = $where . ' ' . $message . ($hint !== null ? ' ' . $hint : '');
        $this->mark($sheet, $line, 'error', ['text' => $message, 'hint' => $hint, 'column' => $column]);
    }

    /** Statut d'une ligne : une erreur l'emporte sur tout ; les messages s'ajoutent. */
    private function mark(string $sheet, int $line, string $status, string|array|null $message = null): void
    {
        $current = $this->status[$sheet][$line] ?? ['status' => $status, 'messages' => []];
        if ($current['status'] !== 'error') {
            $current['status'] = $status;
        }
        if ($message !== null) {
            $current['messages'][] = is_array($message) ? $message : ['text' => $message, 'hint' => null, 'column' => null];
        }
        $this->status[$sheet][$line] = $current;
    }
    /** Aperçu : les valeurs lues (colonnes du modèle) et l'état de chaque ligne. */
    private function preview(array $sheets): array
    {
        $out = [];
        foreach ($sheets as $sheet => $rows) {
            if ($rows === []) {
                continue;
            }
            $columns = array_keys($rows[0]['data']);
            $index = array_flip($columns);
            $out[$sheet] = [
                'columns' => array_map(fn (string $f): string => $this->header($sheet, $f), $columns),
                'rows' => array_map(fn (array $r): array => ['line' => $r['line'], 'cells' => array_values($r['data']),
                    'status' => $this->status[$sheet][$r['line']]['status'] ?? 'skip',
                    'messages' => array_map(fn (array $m): array => $m + ['col' => $m['column'] !== null ? ($index[$m['column']] ?? null) : null, 'header' => $m['column'] !== null ? $this->header($sheet, $m['column']) : null],
                        $this->status[$sheet][$r['line']]['messages'] ?? [])], $rows),
            ];
        }

        return $out;
    }

    private function yes(string $value, bool $default): string
    {
        $v = mb_strtolower(trim($value));

        return $v === '' ? ($default ? '1' : '0') : (in_array($v, ['oui', 'yes', '1', 'vrai', 'true', 'o', 'x'], true) ? '1' : '0');
    }

    /** Code d'une monnaie écrite « FC », « francs », « $ »… ; une valeur inconnue reste telle quelle et sera refusée. */
    private static function currency(string $value): string
    {
        return self::CURRENCIES[rtrim(mb_strtolower($value), 's')] ?? $value;
    }

    private function num(string $value): string
    {
        return str_replace([' ', "\u{00A0}", "\u{202F}"], '', $value);
    }

    /** Mot de passe provisoire lisible : 3 groupes de lettres/chiffres sans caractère ambigu. */
    private static function password(): string
    {
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZabcdefghjkmnpqrstuvwxyz23456789';
        $parts = [];
        for ($p = 0; $p < 3; $p++) {
            $s = '';
            for ($i = 0; $i < 4; $i++) {
                $s .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $parts[] = $s;
        }

        return implode('-', $parts);
    }
}
