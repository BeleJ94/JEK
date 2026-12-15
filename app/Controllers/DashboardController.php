<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Repositories\ReferenceRepository;
use App\Services\DashboardService;
use App\Services\NotificationService;

final class DashboardController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly DashboardService $dashboard,
        private readonly NotificationService $notifications,
        private readonly ReferenceRepository $reference,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        // Le Financier n'a pas accès au stock : son accueil est le tableau de bord de la trésorerie.
        if (!$this->user()->can('stock.view') && $this->user()->can('treasury.view')) {
            return Response::redirect(url('/treasury'));
        }
        return $this->render('dashboard/index', [
            'title' => t('nav.dashboard'), 'stats' => $this->dashboard->stats($this->user()),
            // Critères des filtres des tableaux du tableau de bord.
            'categories' => $this->reference->categories(), 'warehouses' => $this->reference->scopedWarehouses(),
        ]);
    }

    /** Cloche et pastilles du menu (JSON, actualisé chaque minute par le navigateur). */
    public function notifications(Request $request): Response
    {
        return $this->json(['items' => $this->notifications->items($this->user())]);
    }
}
