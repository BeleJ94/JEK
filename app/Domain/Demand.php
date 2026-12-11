<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Classement de la demande des articles (méthode ABC), mesurée sur les quantités livrées aux clients moins les retours.
 *
 * Les articles sont rangés du plus vendu au moins vendu ; on cumule leur part des ventes de la période :
 *  - forte (high)   : les articles qui font les 80 premiers % des quantités vendues ;
 *  - moyenne (medium) : les 15 % suivants (jusqu'à 95 %) ;
 *  - faible (low)   : le reste, dont les articles sans aucune vente.
 * Un article appartient à la classe où commence sa part : celui qui franchit 80 % reste en forte demande.
 *
 * L'évolution compare la période à la précédente de même durée : hausse au-delà de +10 %, baisse en deçà de −10 %.
 */
final class Demand
{
    public const HIGH = 'high';
    public const MEDIUM = 'medium';
    public const LOW = 'low';
    public const CLASSES = [self::HIGH, self::MEDIUM, self::LOW];

    public const UP = 'up';
    public const STABLE = 'stable';
    public const DOWN = 'down';
    public const NEW = 'new';     // aucune vente sur la période précédente
    public const NONE = 'none';   // aucune vente sur les deux périodes
    public const TRENDS = [self::UP, self::STABLE, self::DOWN, self::NEW, self::NONE];

    public const HIGH_SHARE = 0.80;
    public const MEDIUM_SHARE = 0.95;
    public const TREND_THRESHOLD = 10.0;

    /** Périodes proposées, en jours. */
    public const PERIODS = [30, 90, 180, 365];
    public const DEFAULT_PERIOD = 90;

    /**
     * Ajoute à chaque ligne rank, share (%), class, change (% ou null) et trend.
     *
     * @param list<array<string, mixed>> $rows chaque ligne porte sold (période) et previous (période précédente)
     * @return list<array<string, mixed>> triées du plus vendu au moins vendu (puis par nom)
     */
    public static function rank(array $rows): array
    {
        usort($rows, static fn (array $a, array $b): int => [(float) $b['sold'], (string) ($a['name'] ?? '')] <=> [(float) $a['sold'], (string) ($b['name'] ?? '')]);
        $total = array_sum(array_map(static fn (array $r): float => max(0.0, (float) $r['sold']), $rows));

        $cumulative = 0.0;
        foreach ($rows as $i => &$row) {
            $sold = max(0.0, (float) $row['sold']);
            $before = $total > 0 ? $cumulative / $total : 1.0;
            $row['rank'] = $i + 1;
            $row['share'] = $total > 0 ? round($sold / $total * 100, 1) : 0.0;
            $row['class'] = $sold <= 0 ? self::LOW : ($before < self::HIGH_SHARE ? self::HIGH : ($before < self::MEDIUM_SHARE ? self::MEDIUM : self::LOW));
            [$row['change'], $row['trend']] = self::trend((float) $row['sold'], (float) $row['previous']);
            $cumulative += $sold;
        }
        unset($row);

        return $rows;
    }

    /** @return array{0: float|null, 1: string} variation en % (null sans base de comparaison) et tendance */
    public static function trend(float $current, float $previous): array
    {
        if ($previous <= 0) {
            return [null, $current > 0 ? self::NEW : self::NONE];
        }
        $change = round(($current - $previous) / $previous * 100, 1);

        return [$change, $change > self::TREND_THRESHOLD ? self::UP : ($change < -self::TREND_THRESHOLD ? self::DOWN : self::STABLE)];
    }
}
