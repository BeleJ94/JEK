<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\ActivityLogRepository;
use App\Repositories\ProductRepository;
use App\Repositories\InvoiceRepository;
use App\Repositories\PurchaseRepository;
use App\Repositories\ReservationRepository;
use App\Repositories\TransferRepository;
use App\Repositories\UserRepository;
use App\Security\CurrentUser;

/**
 * Points d'attention de la cloche et pastilles du menu. Chaque point :
 * key (stable, sert aux pastilles data-nav-badge et au suivi « nouveau »), count, level (bad | warn | info),
 * icon (Lucide), label, puis drill (fenêtre de détail) ou link (page).
 * Un point n'est émis que si l'utilisateur a le droit d'ouvrir son détail.
 */
final class NotificationService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly ActivityLogRepository $activity,
        private readonly ProductRepository $products,
        private readonly TransferRepository $transfers,
        private readonly InvoiceRepository $invoices,
        private readonly PurchaseRepository $purchases,
        private readonly ReservationRepository $reservations,
        private readonly \App\Repositories\ExitRequestRepository $exits,
        private readonly \App\Repositories\ReturnRequestRepository $returns,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function items(CurrentUser $user): array
    {
        $items = [];
        if ($user->can('stock.view')) {
            $counts = $this->products->counts();
            $drill = static fn (string $level, string $title): array => [
                'table' => 'products', 'source' => url('/products/data'), 'title' => $title, 'params' => ['level' => $level],
                'page' => url('/products', ['level' => $level]), 'row' => url('/products/{id}'), 'chips' => [],
            ];
            if ($counts['out'] > 0) {
                $items[] = [
                    'key' => 'stock_out', 'count' => $counts['out'], 'level' => 'bad', 'icon' => 'package-x',
                    'label' => t('notify.stock_out', ['count' => $counts['out']]), 'drill' => $drill('out', t('notify.stock_out_title')),
                ];
            }
            if ($counts['low'] > 0) {
                $items[] = [
                    'key' => 'stock_low', 'count' => $counts['low'], 'level' => 'warn', 'icon' => 'triangle-alert',
                    'label' => t('notify.stock_low', ['count' => $counts['low']]), 'drill' => $drill('low', t('notify.stock_low_title')),
                ];
            }
        }
        if ($user->can('stock.view')) {
            // Marchandise expédiée par un autre site, attendue dans un dépôt de mes sites.
            $incoming = $this->transfers->toReceiveCount();
            if ($incoming > 0) {
                $items[] = [
                    'key' => 'transfers_to_receive', 'count' => $incoming, 'level' => 'warn', 'icon' => 'truck',
                    'label' => t('notify.transfers_to_receive', ['count' => $incoming]),
                    'link' => url('/transfers', ['status' => 'transit', 'direction' => 'in']),
                ];
            }
        }
        if ($user->can('exits.approve')) {
            // Entrées et sorties demandées par un dépôt : elles attendent la Direction.
            $asked = $this->exits->pendingCount();
            if ($asked > 0) {
                $items[] = [
                    'key' => 'exits_pending', 'count' => $asked, 'level' => 'warn', 'icon' => 'clipboard-check',
                    'label' => t('notify.exits_pending', ['count' => $asked]), 'link' => url('/exits'),
                ];
            }
        }
        if ($user->can('returns.approve')) {
            // Retours clients constatés par un dépôt : l'avoir attend un accord.
            $back = $this->returns->pendingCount();
            if ($back > 0) {
                $items[] = [
                    'key' => 'returns_pending', 'count' => $back, 'level' => 'warn', 'icon' => 'undo-2',
                    'label' => t('notify.returns_pending', ['count' => $back]), 'link' => url('/returns'),
                ];
            }
        }
        if ($user->can('deliveries.manage')) {
            // Réservations payées, ou à crédit autorisé : la marchandise peut être remise au client.
            $ready = $this->reservations->pendingCounts()['ready'];
            if ($ready > 0) {
                $items[] = [
                    'key' => 'to_deliver', 'count' => $ready, 'level' => 'warn', 'icon' => 'package-check',
                    'label' => t('notify.to_deliver', ['count' => $ready]), 'link' => url('/deliveries'),
                ];
            }
        }
        if ($user->can('credit.approve')) {
            // Réservations pas soldées et sans accord : le dépôt attend le paiement ou une autorisation.
            $waiting = $this->reservations->pendingCounts()['waiting'];
            if ($waiting > 0) {
                $items[] = [
                    'key' => 'credit_waiting', 'count' => $waiting, 'level' => 'info', 'icon' => 'handshake',
                    'label' => t('notify.credit_waiting', ['count' => $waiting]), 'link' => url('/reservations', ['status' => 'open', 'payment' => 'unpaid']),
                ];
            }
        }
        if ($user->can('purchases.view')) {
            // Commandes fournisseurs dont la date de livraison prévue est passée.
            $late = $this->purchases->lateCount();
            if ($late > 0) {
                $items[] = [
                    'key' => 'purchases_late', 'count' => $late, 'level' => 'warn', 'icon' => 'clipboard-list',
                    'label' => t('notify.purchases_late', ['count' => $late]),
                    'link' => url('/purchases', ['status' => 'late']),
                ];
            }
        }
        if ($user->can('invoices.view')) {
            // Factures d'un autre site confiées à un compte de mes sites : le client vient payer ici.
            $toCollect = $this->invoices->toCollectCount();
            if ($toCollect > 0) {
                $items[] = [
                    'key' => 'invoices_to_collect', 'count' => $toCollect, 'level' => 'warn', 'icon' => 'hand-coins',
                    'label' => t('notify.invoices_to_collect', ['count' => $toCollect]),
                    'link' => url('/invoices', ['collect' => 'here', 'payment' => 'unpaid']),
                ];
            }
        }
        if ($user->can('users.manage')) {
            $locked = $this->users->counts()['locked'];
            if ($locked > 0) {
                $items[] = [
                    'key' => 'users_locked', 'count' => $locked, 'level' => 'bad', 'icon' => 'lock',
                    'label' => t('notify.users_locked', ['count' => $locked]),
                    'drill' => [
                        'table' => 'users', 'source' => url('/users/data'), 'title' => t('notify.users_locked_title'),
                        'params' => ['state' => 'locked'], 'page' => url('/users'), 'row' => url('/users/{id}/edit'), 'chips' => [],
                    ],
                ];
            }
        }
        if ($user->can('activity.view')) {
            $failed = $this->activity->countSince(date('Y-m-d') . ' 00:00:00', 'login_failed');
            if ($failed > 0) {
                $items[] = [
                    'key' => 'login_failed', 'count' => $failed, 'level' => 'warn', 'icon' => 'shield-alert',
                    'label' => t('notify.login_failed', ['count' => $failed]),
                    'link' => url('/activity', ['action' => 'login_failed', 'from' => date('Y-m-d')]),
                ];
            }
        }

        return $items;
    }
}
