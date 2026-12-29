<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Numéros de documents, sans trou, par préfixe et par année (ou par mois pour les mouvements de stock) :
 * FAC-2026-0001. Quand le réglage « site_prefix » est actif, le code du site s'insère et le compteur devient propre à
 * chaque site : FAC-LSH-2026-0001. Les numéros déjà attribués ne changent jamais.
 * À appeler sous le verrou de numérotation du document, dans sa transaction.
 */
final class Numbering
{
    public const SETTING = 'site_prefix';

    private ?bool $enabled = null;
    /** @var array<int, string> */
    private array $codes = [];

    public function __construct(private readonly Database $db)
    {
    }

    public function sitePrefixEnabled(): bool
    {
        return $this->enabled ??= (string) $this->db->fetchValue('SELECT value FROM app_settings WHERE name = :n', ['n' => self::SETTING]) === '1';
    }

    public function setSitePrefix(bool $on, ?int $userId): void
    {
        $this->db->execute(
            'INSERT INTO app_settings (name, value, updated_by) VALUES (:n, :v, :u) ON DUPLICATE KEY UPDATE value = VALUES(value), updated_by = VALUES(updated_by)',
            ['n' => self::SETTING, 'v' => $on ? '1' : '0', 'u' => $userId]
        );
        $this->enabled = $on;
    }

    /**
     * Prochain numéro. $prefix : FAC, BL, TR… ; $siteId : site du document (ignoré sans le réglage) ;
     * $column : colonne du numéro ; $period : format de date de la période de numérotation (Y : année, Ym : mois).
     */
    public function next(string $table, string $prefix, string $day, ?int $siteId, string $period = 'Y', string $column = 'reference'): string
    {
        $start = $prefix . '-';
        $code = $siteId !== null && $this->sitePrefixEnabled() ? $this->siteCode($siteId) : '';
        if ($code !== '') {
            $start .= $code . '-';
        }
        $start .= date($period, (int) strtotime($day)) . '-';
        $last = (int) $this->db->fetchValue(
            "SELECT COALESCE(MAX(CAST(SUBSTRING($column, :l) AS UNSIGNED)), 0) FROM $table WHERE $column LIKE :p",
            ['l' => strlen($start) + 1, 'p' => addcslashes($start, '%_\\') . '%']
        );

        return $start . sprintf('%04d', $last + 1);
    }

    /** Même chose pour un document rattaché à un dépôt (site du dépôt). */
    public function forWarehouse(string $table, string $prefix, string $day, int $warehouseId, string $period = 'Y', string $column = 'reference'): string
    {
        $site = $this->db->fetchValue('SELECT site_id FROM warehouses WHERE id = :id', ['id' => $warehouseId]);

        return $this->next($table, $prefix, $day, $site !== null && $site !== false ? (int) $site : null, $period, $column);
    }

    /** Exemple de numéro pour l'écran des paramètres. */
    public function example(string $prefix, ?string $siteCode): string
    {
        return $prefix . '-' . ($siteCode !== null && $siteCode !== '' ? $siteCode . '-' : '') . date('Y') . '-0001';
    }

    private function siteCode(int $siteId): string
    {
        return $this->codes[$siteId] ??= mb_strtoupper((string) $this->db->fetchValue('SELECT code FROM sites WHERE id = :id', ['id' => $siteId]));
    }
}
