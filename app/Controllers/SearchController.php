<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Repositories\ProductRepository;
use App\Repositories\SupplierRepository;
use App\Repositories\UserRepository;

/**
 * Recherche rapide (Ctrl + K). Réponse : { groups: [{ title, items: [{ label, sub, url, icon, badge, badgeClass }] }] }.
 * Chaque module ajoute son groupe ici, sous réserve de la permission correspondante.
 */
final class SearchController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly UserRepository $users,
        private readonly ProductRepository $products,
        private readonly SupplierRepository $suppliers,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        $term = trim((string) $request->string('q'));
        $user = $this->user();
        $groups = [];
        if (mb_strlen($term) >= 2 && $user->can('stock.view')) {
            $groups[] = [
                'title' => t('nav.products'),
                'items' => array_map(static function (array $p): array {
                    $quantity = (float) $p['quantity'];
                    $state = (int) $p['is_active'] !== 1 ? 'inactive' : ($quantity <= 0 ? 'out' : ($quantity <= (float) $p['alert_threshold'] ? 'low' : 'ok'));

                    return [
                        'label' => $p['name'], 'sub' => $p['sku'], 'url' => url('/products/' . $p['id']), 'icon' => 'package',
                        'badge' => $state === 'inactive' ? t('user_state.inactive') : format_qty($quantity) . ' ' . $p['unit'],
                        'badgeClass' => ['inactive' => 'muted', 'out' => 'danger', 'low' => 'warning', 'ok' => 'success'][$state],
                    ];
                }, $this->products->search($term)),
            ];
        }
        if (mb_strlen($term) >= 2 && $user->can('suppliers.manage')) {
            $groups[] = [
                'title' => t('nav.suppliers'),
                'items' => array_map(static fn (array $s): array => [
                    'label' => $s['name'], 'sub' => $s['phone'], 'url' => url('/suppliers/' . $s['id'] . '/edit'), 'icon' => 'truck',
                ], $this->suppliers->search($term)),
            ];
        }
        if (mb_strlen($term) >= 2 && $user->can('users.manage')) {
            $groups[] = [
                'title' => t('nav.users'),
                'items' => array_map(static fn (array $u): array => [
                    'label' => $u['name'],
                    'sub' => $u['username'] ?? $u['email'],
                    'url' => url('/users/' . $u['id'] . '/edit'),
                    'icon' => 'user',
                    'badge' => t('role.' . $u['role']),
                    'badgeClass' => (int) $u['is_active'] === 1 ? 'info' : 'muted',
                ], $this->users->search($term)),
            ];
        }

        return $this->json(['groups' => array_values(array_filter($groups, static fn (array $g): bool => $g['items'] !== []))]);
    }
}
