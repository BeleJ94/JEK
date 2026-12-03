<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Repositories\ReferenceRepository;
use App\Services\ReferenceService;

/** Paramètres : catégories d'articles et dépôts. La page se met à jour sur place après chaque enregistrement. */
final class SettingsController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly ReferenceRepository $reference,
        private readonly ReferenceService $service,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('settings/index', [
            'title' => t('nav.settings'),
            'categories' => $this->reference->categories(),
            'warehouses' => $this->reference->warehouses(),
        ]);
    }

    public function categorySave(Request $request, array $params): Response
    {
        $id = isset($params['id']) ? (int) $params['id'] : null;
        $this->service->saveCategory($id, $request->body);

        return $this->saved($request, '/settings', t($id === null ? 'flash.created' : 'flash.updated'));
    }

    public function warehouseSave(Request $request, array $params): Response
    {
        $id = isset($params['id']) ? (int) $params['id'] : null;
        $this->service->saveWarehouse($id, $request->body);

        return $this->saved($request, '/settings', t($id === null ? 'flash.created' : 'flash.updated'));
    }
}
