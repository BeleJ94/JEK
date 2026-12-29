<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\ActivityLogRepository;
use App\Repositories\ProductRepository;
use App\Repositories\ReferenceRepository;
use App\Repositories\StockRepository;
use App\Repositories\UserRepository;
use App\Security\CurrentUser;
use DateTimeImmutable;

/**
 * Indicateurs de l'accueil. Chaque bloc n'est calculé que si l'utilisateur a le droit de voir son détail ;
 * un nouveau module y ajoute ses propres indicateurs.
 */
final class DashboardService
{
    /** Historique du graphique de l'accueil : deux fois la plus longue période proposée (90 j), pour la comparer à la précédente. */
    public const DAYS = 180;

    public function __construct(
        private readonly UserRepository $users,
        private readonly ActivityLogRepository $activity,
        private readonly ProductRepository $products,
        private readonly StockRepository $stock,
        private readonly ReferenceRepository $reference,
        private readonly \App\Repositories\DashboardChartRepository $charts,
    ) {
    }

    public function stats(CurrentUser $user, ?DateTimeImmutable $now = null): array
    {
        $now ??= new DateTimeImmutable();
        $today = $now->format('Y-m-d');
        $since = $now->modify('-' . (self::DAYS - 1) . ' days')->format('Y-m-d');
        $stats = ['stock' => null, 'users' => null, 'activity' => null];
        if ($user->can('stock.view')) {
            $counts = $this->products->counts();
            $stats['stock'] = [
                'products' => $counts,
                'value' => $user->can('costs.view') ? $counts['value'] : null,
                'good_value' => $user->can('costs.view') ? $counts['good_value'] : null,
                'bad_value' => $user->can('costs.view') ? $counts['bad_value'] : null,
                'sale_value' => $user->can('amounts.view') ? $counts['sale_value'] : null,
                'today' => $this->stock->dayCounts($today),
                'daily' => self::dailySeries($this->stock->dailyCounts($since), $now, self::DAYS, ['in', 'out', 'other']),
                'restock' => $this->products->toRestock(),
                'recent' => $this->stock->recent(),
                'warehouses' => $this->reference->scopedWarehouses(true),
            ];
            $stats['charts'] = $this->charts($user, $counts, $now, $since);
        }
        if ($user->can('users.manage')) {
            $stats['users'] = $this->users->counts();
        }
        if ($user->can('activity.view')) {
            $stats['activity'] = [
                'today' => $this->activity->countSince($today . ' 00:00:00'),
                'logins_today' => $this->activity->countSince($today . ' 00:00:00', 'login'),
                'failed_today' => $this->activity->countSince($today . ' 00:00:00', 'login_failed'),
            ];
        }

        return $stats;
    }

    /**
     * Graphiques de l'accueil, selon les droits : santé du stock et stock par dépôt (quantités ; valeur avec costs.view),
     * évolution de la valeur du stock (costs.view), ventes et encaissements (amounts.view).
     */
    private function charts(CurrentUser $user, array $counts, DateTimeImmutable $now, string $since): array
    {
        $costs = $user->can('costs.view');
        $ok = max(0, $counts['active'] - $counts['out'] - $counts['low']);
        $charts = [
            'health' => ['ok' => $ok, 'low' => $counts['low'], 'out' => $counts['out'], 'inactive' => $counts['inactive']],
            'warehouses' => array_map(static fn (array $w): array => [
                'id' => (int) $w['id'], 'name' => $w['name'], 'good' => (float) $w['good'], 'reserved' => (float) $w['reserved'],
                'bad' => (float) $w['bad'], 'products' => (int) $w['products'],
            ] + ($costs ? ['value' => (float) $w['value']] : []), $this->charts->stockByWarehouse()),
        ];
        if ($costs) {
            $charts['value'] = self::valueSeries((float) $counts['value'], $this->charts->valueChanges($since), $now, self::DAYS);
        }
        if ($user->can('amounts.view')) {
            $charts['sales'] = self::dailySeries($this->charts->salesDaily($since), $now, self::DAYS, ['reserved', 'invoiced', 'collected'], true)
                + ['outstanding' => $this->charts->outstanding()];
        }

        return $charts;
    }

    /**
     * Valeur du stock en fin de chaque jour, reconstituée à rebours depuis la valeur actuelle : la valeur d'un jour est
     * celle d'aujourd'hui moins les variations des jours suivants.
     *
     * @param array<string, float> $changes [AAAA-MM-JJ => variation du jour]
     * @return array{keys: list<string>, value: list<float>}
     */
    public static function valueSeries(float $current, array $changes, DateTimeImmutable $now, int $days): array
    {
        $keys = [];
        $values = [];
        $value = $current;
        for ($i = 0; $i < $days; $i++) {
            $key = $now->modify("-$i days")->format('Y-m-d');
            $keys[] = $key;
            $values[] = round($value, 2);
            $value -= $changes[$key] ?? 0.0;
        }

        return ['keys' => array_reverse($keys), 'value' => array_reverse($values)];
    }

    /**
     * Série continue sur $days jours (jours sans donnée = 0), une liste de valeurs par nature ($kinds).
     *
     * @param list<array{day: string, kind: string, n: int|string}> $rows
     * @param list<string> $kinds
     * @return array<string, list<int|string>> keys (AAAA-MM-JJ), labels (JJ/MM), puis une entrée par nature
     */
    public static function dailySeries(array $rows, DateTimeImmutable $now, int $days, array $kinds = ['change', 'session'], bool $amounts = false): array
    {
        $index = [];
        foreach ($rows as $row) {
            $index[(string) $row['day']][(string) $row['kind']] = $amounts ? round((float) $row['n'], 2) : (int) $row['n'];
        }
        $out = ['keys' => [], 'labels' => []] + array_fill_keys($kinds, []);
        for ($i = $days - 1; $i >= 0; $i--) {
            $day = $now->modify("-$i days");
            $key = $day->format('Y-m-d');
            $out['keys'][] = $key;
            $out['labels'][] = $day->format('d/m');
            foreach ($kinds as $kind) {
                $out[$kind][] = $index[$key][$kind] ?? 0;
            }
        }

        return $out;
    }
}
