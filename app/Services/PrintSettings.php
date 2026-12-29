<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\ValidationException;
use App\Security\SiteScope;

/**
 * Impression des documents de vente : format (A4, ticket de 80 ou 58 mm), message de bas de ticket et impression automatique,
 * réglés par caisse et par dépôt. Un reçu suit la caisse qui a encaissé, un bon de livraison son dépôt ; une facture ou un
 * avoir, la caisse que tient l'utilisateur, sinon le dépôt. Le format n'est qu'une proposition : l'aperçu permet d'en changer.
 */
final class PrintSettings
{
    public const FORMATS = ['a4', '80', '58'];
    private const TABLES = ['account' => 'treasury_accounts', 'warehouse' => 'warehouses'];

    /** @var array<string, array> réglages déjà lus */
    private array $cache = [];

    public function __construct(
        private readonly Database $db,
        private readonly SiteScope $scope,
        private readonly ActivityLogger $logger,
    ) {
    }

    /** @return array{account: list<array>, warehouse: list<array>} caisses et dépôts actifs */
    public function all(): array
    {
        return [
            'account' => $this->db->fetchAll('SELECT a.id, a.name, s.name AS site_name, a.print_format, a.print_message, a.print_auto
                FROM treasury_accounts a JOIN sites s ON s.id = a.site_id WHERE a.is_active = 1 ORDER BY s.name, a.name'),
            'warehouse' => $this->db->fetchAll('SELECT w.id, w.name, s.name AS site_name, w.print_format, w.print_message, 0 AS print_auto
                FROM warehouses w JOIN sites s ON s.id = w.site_id WHERE w.is_active = 1 ORDER BY s.name, w.name'),
        ];
    }

    /** Enregistre la page de réglages : items[account|warehouse][id] = {format, message, auto}. Renvoie le nombre de lignes modifiées. */
    public function save(array $input): int
    {
        return $this->db->transaction(function () use ($input): int {
            $changed = 0;
            foreach ($this->all() as $kind => $rows) {
                foreach ($rows as $row) {
                    $new = $input['items'][$kind][$row['id']] ?? null;
                    if (!is_array($new)) {
                        continue;
                    }
                    $format = (string) ($new['format'] ?? '');
                    $message = trim((string) ($new['message'] ?? ''));
                    if (!in_array($format, self::FORMATS, true)) {
                        throw ValidationException::withMessage('format', t('printing.error_format', ['name' => $row['name']]));
                    }
                    if (mb_strlen($message) > 200) {
                        throw ValidationException::withMessage('message', t('printing.error_message', ['name' => $row['name']]));
                    }
                    $after = ['print_format' => $format, 'print_message' => $message === '' ? null : $message];
                    if ($kind === 'account') {
                        $after['print_auto'] = ($new['auto'] ?? '0') === '1' ? 1 : 0;
                    }
                    $before = array_intersect_key($row, $after);
                    if ($before == $after) {
                        continue;
                    }
                    $set = implode(', ', array_map(static fn (string $c): string => "$c = :$c", array_keys($after)));
                    $this->db->execute('UPDATE ' . self::TABLES[$kind] . " SET $set WHERE id = :id", $after + ['id' => $row['id']]);
                    $this->logger->log('update', 'settings', (int) $row['id'], $before, $after, t('nav.settings_printing') . ' · ' . $row['name']);
                    $changed++;
                }
            }
            $this->cache = [];

            return $changed;
        });
    }

    /** Reçu, facture partielle : la caisse qui a encaissé (à défaut, celle de l'utilisateur ou le dépôt). */
    public function forPayment(array $payment, int $warehouseId): array
    {
        return ($payment['account_id'] ?? null) ? $this->read('account', (int) $payment['account_id']) : $this->forSale($warehouseId);
    }

    /** Facture, avoir : la caisse que tient l'utilisateur, sinon le dépôt de la vente. */
    public function forSale(int $warehouseId): array
    {
        $mine = $this->scope->accountIds();
        if ($mine) {
            $id = $this->db->fetchValue('SELECT id FROM treasury_accounts WHERE is_active = 1 AND id IN (' . implode(',', array_map('intval', $mine)) . ") ORDER BY print_format = 'a4', kind <> 'cash', id LIMIT 1");
            if ($id) {
                return $this->read('account', (int) $id);
            }
        }

        return $this->forWarehouse($warehouseId);
    }

    /** Bon de livraison : le dépôt qui remet la marchandise. */
    public function forWarehouse(int $warehouseId): array
    {
        return $this->read('warehouse', $warehouseId);
    }

    /** @return array{format: string, message: string, auto: bool, site: string, address: string} contenu « print » d'un document */
    private function read(string $kind, int $id): array
    {
        return $this->cache["$kind-$id"] ??= (function () use ($kind, $id): array {
            $row = $this->db->fetchOne('SELECT x.*, s.name AS site_name, s.address AS site_address, s.city AS site_city FROM ' . self::TABLES[$kind] . ' x JOIN sites s ON s.id = x.site_id WHERE x.id = :id', ['id' => $id]) ?? [];

            return [
                'format' => (string) ($row['print_format'] ?? 'a4'),
                'message' => (string) ($row['print_message'] ?? ''),
                'auto' => (bool) ($row['print_auto'] ?? false),
                'site' => (string) ($row['site_name'] ?? ''),
                'address' => implode(', ', array_filter([$row['site_address'] ?? null, $row['site_city'] ?? null])),
            ];
        })();
    }
}
