<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Backup;
use App\Core\Database;
use App\Core\ValidationException;

/**
 * Réinitialisation sélective des données (Direction seulement), par blocs :
 *  - transactions : stock (mouvements, bons, niveaux), ventes, commandes fournisseurs, transferts, trésorerie, journal ;
 *  - référentiels : articles, catégories, clients, fournisseurs, comptes de trésorerie.
 * Un bloc entraîne ceux dont il dépend (REQUIRES) : jamais de donnée orpheline. Les comptes Direction et les réglages ne
 * sont jamais effacés ; les autres utilisateurs (bloc users) et les sites avec leurs dépôts (bloc sites) peuvent l'être. Sauvegarde complète avant, effacement en une seule transaction (tout ou rien),
 * soldes de trésorerie recalculés, trace dans le journal. Les numéros de documents repartent d'eux-mêmes (dernier
 * numéro existant + 1).
 */
final class DataResetService
{
    public const TRANSACTIONS = ['stock', 'sales', 'purchases', 'transfers', 'treasury', 'activity'];
    public const REFERENCES = ['products', 'categories', 'customers', 'suppliers', 'accounts', 'sites', 'users'];

    /** Blocs entraînés par chaque bloc (fermeture calculée par closure()). */
    public const REQUIRES = [
        'stock' => ['sales', 'purchases', 'transfers'],   // ventes, réceptions et transferts réservent ou déplacent du stock
        'transfers' => ['stock'],                         // un transfert est fait de mouvements de stock
        'sales' => [],
        'purchases' => [],
        'treasury' => [],
        'activity' => [],
        'products' => ['stock'],
        'categories' => ['products'],
        'customers' => ['sales'],
        'suppliers' => ['stock', 'treasury'],
        'accounts' => ['treasury', 'sales'],
        'sites' => ['stock', 'accounts'],                 // un site emporte ses dépôts (stock, ventes, achats, transferts) et ses caisses
        'users' => [],                                    // les traces gardent le nom ; leurs liens passent à vide
    ];

    /** Tables de chaque bloc, comptées sur l'écran (la première est l'unité affichée). */
    private const COUNT = [
        'stock' => 'stock_movements', 'sales' => 'reservations', 'purchases' => 'purchase_orders', 'transfers' => 'site_transfers',
        'treasury' => 'treasury_movements', 'activity' => 'activity_log', 'products' => 'products', 'categories' => 'categories',
        'customers' => 'customers', 'suppliers' => 'suppliers', 'accounts' => 'treasury_accounts', 'sites' => 'sites',
        'users' => "users WHERE role <> 'admin'",
    ];

    public function __construct(
        private readonly Database $db,
        private readonly ActivityLogger $logger,
    ) {
    }

    /** @return array<string, int> nombre d'enregistrements par bloc */
    public function counts(): array
    {
        $out = [];
        foreach (self::COUNT as $block => $table) {
            $out[$block] = (int) $this->db->fetchValue("SELECT COUNT(*) FROM $table");
        }

        return $out;
    }

    /** @param list<string> $blocks @return list<string> les blocs demandés et tous ceux qu'ils entraînent, dans l'ordre d'affichage */
    public static function closure(array $blocks): array
    {
        $set = [];
        $stack = array_values(array_intersect($blocks, array_keys(self::REQUIRES)));
        while ($stack !== []) {
            $b = array_pop($stack);
            if (isset($set[$b])) {
                continue;
            }
            $set[$b] = true;
            foreach (self::REQUIRES[$b] as $r) {
                $stack[] = $r;
            }
        }

        return array_values(array_filter([...self::TRANSACTIONS, ...self::REFERENCES], static fn (string $b): bool => isset($set[$b])));
    }

    /**
     * Efface les blocs choisis. $backup : appel qui sauvegarde la base et renvoie le fichier (null : pas de sauvegarde).
     * @return array{blocks: list<string>, deleted: array<string, int>, backup: ?string}
     */
    public function reset(array $blocks, int $userId, string $password, string $confirm, ?callable $backup): array
    {
        $blocks = self::closure($blocks);
        if ($blocks === []) {
            throw ValidationException::withMessage('blocks', t('reset.error_nothing'));
        }
        $hash = (string) $this->db->fetchValue('SELECT password_hash FROM users WHERE id = :id', ['id' => $userId]);
        if ($hash === '' || !password_verify($password, $hash)) {
            throw ValidationException::withMessage('password', t('reset.error_password'));
        }
        if (mb_strtoupper(trim($confirm)) !== mb_strtoupper(t('reset.confirm_word'))) {
            throw ValidationException::withMessage('confirm', t('reset.error_confirm', ['word' => t('reset.confirm_word')]));
        }
        $before = $this->counts();
        $file = $backup !== null ? $backup() : null;
        $has = static fn (string $b): bool => in_array($b, $blocks, true);

        $this->db->transaction(function () use ($has): void {
            $run = fn (string $sql) => $this->db->execute($sql);
            if ($has('sales')) {
                // Mouvements de trésorerie nés des ventes (encaissements) : retirés avec elles, même si la trésorerie reste.
                $run('DELETE FROM treasury_planned WHERE movement_id IN (SELECT id FROM treasury_movements WHERE payment_id IS NOT NULL OR reservation_id IS NOT NULL)');
                $run('DELETE FROM treasury_movements WHERE payment_id IS NOT NULL OR reservation_id IS NOT NULL');
                foreach (['return_request_lines', 'return_requests', 'credit_note_lines', 'credit_notes', 'delivery_lines', 'deliveries', 'reservation_payments', 'invoices', 'reservation_lines', 'reservations'] as $t) {
                    $run("DELETE FROM $t");
                }
                $run('UPDATE stock_levels SET reserved_quantity = 0');
            }
            if ($has('purchases')) {
                $run('DELETE FROM treasury_planned WHERE movement_id IN (SELECT id FROM treasury_movements WHERE purchase_order_id IS NOT NULL)');
                $run('DELETE FROM treasury_movements WHERE purchase_order_id IS NOT NULL');
                foreach (['purchase_receipts', 'purchase_order_lines', 'purchase_orders'] as $t) {
                    $run("DELETE FROM $t");
                }
            }
            if ($has('treasury')) {
                foreach (['treasury_planned', 'treasury_movements', 'cash_closings'] as $t) {
                    $run("DELETE FROM $t");
                }
            }
            if ($has('stock')) {
                foreach (['stock_request_lines', 'stock_requests', 'stock_movements', 'site_transfer_lines', 'site_transfers', 'stock_vouchers', 'stock_levels'] as $t) {
                    $run("DELETE FROM $t");
                }
            }
            if ($has('activity')) {
                $run('DELETE FROM activity_log');
            }
            if ($has('products')) {
                $run('DELETE FROM products');
            }
            if ($has('categories')) {
                $run('DELETE FROM categories');
            }
            if ($has('customers')) {
                $run('DELETE FROM customers');
            }
            if ($has('suppliers')) {
                $run('DELETE FROM suppliers');
            }
            if ($has('accounts')) {
                $run('DELETE FROM user_accounts');
                $run('DELETE FROM treasury_accounts');
            }
            if ($has('sites')) {
                $run('DELETE FROM warehouses');
                $run('DELETE FROM sites');
            }
            if ($has('users')) {
                $run("DELETE FROM users WHERE role <> 'admin'");
            }
            // Soldes : solde d'ouverture + mouvements restants.
            $run('UPDATE treasury_accounts a SET balance = ROUND(a.opening_balance + COALESCE((SELECT SUM(m.amount) FROM treasury_movements m WHERE m.account_id = a.id), 0), 2)');
        });

        $after = $this->counts();
        $deleted = [];
        foreach ($blocks as $b) {
            $deleted[$b] = $before[$b] - $after[$b];
        }
        $this->logger->log('delete', 'settings', null, null, ['blocks' => $blocks, 'deleted' => $deleted, 'backup' => $file !== null ? basename($file) : null],
            t('reset.log_summary', ['blocks' => implode(', ', array_map(static fn (string $b): string => self::label($b), $blocks))]));

        return ['blocks' => $blocks, 'deleted' => $deleted, 'backup' => $file];
    }

    /** Libellé d'un bloc (clés littérales, sans clé dynamique). */
    public static function label(string $block): string
    {
        return [
            'stock' => t('reset.block_stock'), 'sales' => t('reset.block_sales'), 'purchases' => t('reset.block_purchases'),
            'transfers' => t('reset.block_transfers'), 'treasury' => t('reset.block_treasury'), 'activity' => t('reset.block_activity'),
            'products' => t('reset.block_products'), 'categories' => t('reset.block_categories'), 'customers' => t('reset.block_customers'),
            'suppliers' => t('reset.block_suppliers'), 'accounts' => t('reset.block_accounts'), 'sites' => t('reset.block_sites'), 'users' => t('reset.block_users'),
        ][$block] ?? $block;
    }

    /** Ce que chaque bloc efface (texte d'aide de la carte). */
    public static function hint(string $block): string
    {
        return [
            'stock' => t('reset.hint_stock'), 'sales' => t('reset.hint_sales'), 'purchases' => t('reset.hint_purchases'),
            'transfers' => t('reset.hint_transfers'), 'treasury' => t('reset.hint_treasury'), 'activity' => t('reset.hint_activity'),
            'products' => t('reset.hint_products'), 'categories' => t('reset.hint_categories'), 'customers' => t('reset.hint_customers'),
            'suppliers' => t('reset.hint_suppliers'), 'accounts' => t('reset.hint_accounts'), 'sites' => t('reset.hint_sites'), 'users' => t('reset.hint_users'),
        ][$block] ?? '';
    }

    /** Sauvegarde avant effacement ; aucune sur une base de test. */
    public static function backupFor(array $db): ?callable
    {
        return str_ends_with((string) $db['name'], '_test') ? null : static fn (): string => Backup::run($db, null, 'avant-reinit');
    }
}
