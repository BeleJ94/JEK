<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Contrôles d'audit des mouvements de stock. Chaque contrôle est une condition SQL sur un mouvement
 * (alias m = stock_movements, v = stock_vouchers, p = products) : un mouvement qui la remplit est « signalé ».
 * Le rôle Audit (et la Direction) les consulte dans /audit ; aucun contrôle ne modifie de donnée.
 *
 * Gravité : high = à expliquer systématiquement, medium = à vérifier par sondage, low = observation à surveiller.
 * Un mouvement est « signalé » (exception) s'il déclenche un contrôle de gravité haute ou moyenne ; les observations
 * (gravité faible) restent visibles et filtrables, mais ne comptent pas dans l'indice de conformité.
 */
final class Audit
{
    /** Saisie tardive : écart, en jours, entre la date du mouvement et sa date de saisie. */
    public const BACKDATE_DAYS = 3;
    /** Heures ouvrées : une saisie avant OPEN_HOUR, à partir de CLOSE_HOUR ou le week-end est signalée. */
    public const OPEN_HOUR = 7;
    public const CLOSE_HOUR = 20;
    /** Forte valeur : les mouvements qui dépassent ce multiple de la valeur moyenne de la période. */
    public const LARGE_FACTOR = 5;
    /** Justificatif : délai laissé pour faire signer et déposer le bon avant de le réclamer. */
    public const PROOF_GRACE_DAYS = 7;

    public const SEVERITIES = ['high', 'medium', 'low'];
    public const PERIODS = [30, 90, 365];
    public const DEFAULT_PERIOD = 90;

    /** Valeur d'un mouvement : quantité × coût saisi (achat) ou, à défaut, coût moyen actuel de l'article. */
    public const VALUE_SQL = 'ABS(m.quantity) * COALESCE(NULLIF(m.unit_cost, 0), p.cost)';

    /**
     * clé => [gravité, icône, condition SQL]. L'ordre est celui de l'affichage.
     * « large » contient {large_min} : le seuil calculé sur la période, inséré comme nombre (jamais une saisie).
     */
    public const CHECKS = [
        'adjust' => ['high', 'scale', "m.type = 'adjust' AND m.quantity <> 0"],
        'backdated' => ['high', 'calendar-clock', 'DATEDIFF(DATE(m.created_at), m.moved_on) > ' . self::BACKDATE_DAYS],
        'losses' => ['medium', 'package-x', "((m.type = 'out' AND m.reason IN ('loss', 'expired', 'destruction')) OR m.type = 'downgrade')"],
        'large' => ['medium', 'gem', self::VALUE_SQL . ' >= {large_min}'],
        'no_proof' => ['low', 'file-warning', 'm.voucher_id IS NOT NULL AND v.signed_file IS NULL AND m.moved_on < CURDATE() - INTERVAL ' . self::PROOF_GRACE_DAYS . ' DAY'],
        'purchase_doc' => ['medium', 'receipt', "m.type = 'in' AND m.reason = 'purchase' AND (m.supplier_id IS NULL OR m.document IS NULL OR m.document = '')"],
        'other_reason' => ['low', 'message-circle-question', "m.reason = 'other' AND (m.notes IS NULL OR TRIM(m.notes) = '')"],
        'off_hours' => ['low', 'moon', 'HOUR(m.created_at) < ' . self::OPEN_HOUR . ' OR HOUR(m.created_at) >= ' . self::CLOSE_HOUR . ' OR DAYOFWEEK(m.created_at) IN (1, 7)'],
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::CHECKS);
    }

    public static function condition(string $key, float $largeMin): string
    {
        return '(' . str_replace('{large_min}', sprintf('%.4F', max(0.0001, $largeMin)), self::CHECKS[$key][2]) . ')';
    }

    public static function severity(string $key): string
    {
        return self::CHECKS[$key][0];
    }

    /** Liste des contrôles remplis par un mouvement, séparés par des virgules (colonne « flags »). */
    public static function flagsSql(float $largeMin): string
    {
        $parts = array_map(static fn (string $k): string => "IF(" . self::condition($k, $largeMin) . ", '$k', NULL)", self::keys());

        return 'CONCAT_WS(\',\', ' . implode(', ', $parts) . ')';
    }

    /** Un mouvement est signalé s'il déclenche au moins un contrôle de gravité haute ou moyenne. */
    public static function anySql(float $largeMin): string
    {
        $keys = array_values(array_filter(self::keys(), static fn (string $k): bool => self::severity($k) !== 'low'));

        return '(' . implode(' OR ', array_map(static fn (string $k): string => self::condition($k, $largeMin), $keys)) . ')';
    }

    /**
     * Indice de conformité : part des mouvements sans exception (gravité haute ou moyenne), en %. 100 si rien à contrôler.
     */
    public static function compliance(int $total, int $flagged): float
    {
        return $total > 0 ? round(($total - $flagged) / $total * 100, 1) : 100.0;
    }

    /** Appréciation de l'indice : good ≥ 95 %, watch ≥ 85 %, sinon alert. */
    public static function grade(float $compliance): string
    {
        return $compliance >= 95 ? 'good' : ($compliance >= 85 ? 'watch' : 'alert');
    }
}
