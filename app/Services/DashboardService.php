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
    public const DAYS = 14;

    public function __construct(
        private readonly UserRepository $users,
        private readonly ActivityLogRepository $activity,
        private readonly ProductRepository $products,
        private readonly StockRepository $stock,
        private readonly ReferenceRepository $reference,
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
                'today' => $this->stock->dayCounts($today),
                'daily' => self::dailySeries($this->stock->dailyCounts($since), $now, self::DAYS, ['in', 'out', 'other']),
                'restock' => $this->products->toRestock(),
                'recent' => $this->stock->recent(),
                'warehouses' => $this->reference->warehouses(true),
            ];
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
     * Série continue sur $days jours (jours sans donnée = 0), une liste de valeurs par nature ($kinds).
     *
     * @param list<array{day: string, kind: string, n: int|string}> $rows
     * @param list<string> $kinds
     * @return array<string, list<int|string>> keys (AAAA-MM-JJ), labels (JJ/MM), puis une entrée par nature
     */
    public static function dailySeries(array $rows, DateTimeImmutable $now, int $days, array $kinds = ['change', 'session']): array
    {
        $index = [];
        foreach ($rows as $row) {
            $index[(string) $row['day']][(string) $row['kind']] = (int) $row['n'];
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
