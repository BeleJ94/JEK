<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Repositories\ReferenceRepository;
use App\Services\ReferenceService;

/** Paramètres : sites, dépôts et catégories d'articles. La page se met à jour sur place après chaque enregistrement. */
final class SettingsController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly ReferenceRepository $reference,
        private readonly ReferenceService $service,
        private readonly \App\Core\Numbering $numbering,
        private readonly \App\Services\ActivityLogger $logger,
        private readonly \App\Repositories\TreasuryRepository $treasury,
    ) {
        parent::__construct($ctx);
    }

    /** Ancienne adresse unique des paramètres : renvoie vers le premier répertoire. */
    public function index(Request $request): Response
    {
        return $this->redirect('/settings/sites');
    }

    /** Répertoire des sites (avec la numérotation par site). */
    public function sites(Request $request): Response
    {
        return $this->page('sites');
    }

    /** Répertoire des dépôts. */
    public function warehouses(Request $request): Response
    {
        return $this->page('warehouses');
    }

    /** Répertoire des catégories d'articles. */
    public function categories(Request $request): Response
    {
        return $this->page('categories');
    }

    /** Répertoire des comptes de trésorerie (caisses, mobile money, banques), réservé à la Direction (treasury.accounts). */
    public function accounts(Request $request): Response
    {
        return $this->page('accounts');
    }

    /** Une page par répertoire : la vue n'affiche que le bloc demandé ($tab). */
    private function page(string $tab): Response
    {
        return $this->render('settings/index', [
            'title' => ['sites' => t('nav.settings_sites'), 'warehouses' => t('nav.settings_warehouses'), 'categories' => t('nav.settings_categories'), 'accounts' => t('nav.settings_accounts')][$tab],
            'accounts' => $tab === 'accounts' ? $this->treasury->accounts() : [],
            'rates' => $tab === 'accounts' ? $this->treasury->rates() : null,
            'tab' => $tab,
            'categories' => $this->reference->categories(),
            'sites' => $this->reference->sites(),
            'warehouses' => $this->reference->warehouses(),
            'sitePrefix' => $this->numbering->sitePrefixEnabled(),
            'numberExample' => [$this->numbering->example('FAC', null), $this->numbering->example('FAC', $this->reference->sites()[0]['code'] ?? 'SIEGE')],
        ]);
    }

    public function categorySave(Request $request, array $params): Response
    {
        $id = isset($params['id']) ? (int) $params['id'] : null;
        $this->service->saveCategory($id, $request->body);

        return $this->saved($request, '/settings/categories', t($id === null ? 'flash.created' : 'flash.updated'));
    }

    public function siteSave(Request $request, array $params): Response
    {
        $id = isset($params['id']) ? (int) $params['id'] : null;
        $this->service->saveSite($id, $request->body);

        return $this->saved($request, '/settings/sites', t($id === null ? 'flash.created' : 'flash.updated'));
    }

    /** Préfixe de site sur les numéros des nouveaux documents (case de la carte Sites). */
    public function numberingSave(Request $request): Response
    {
        $on = ($request->body['site_prefix'] ?? '0') === '1';
        if ($on !== $this->numbering->sitePrefixEnabled()) {
            $this->numbering->setSitePrefix($on, $this->user()->id);
            $this->logger->log('update', 'settings', null, ['site_prefix' => !$on], ['site_prefix' => $on], t('settings.site_prefix'));
        }

        return $this->saved($request, '/settings/sites', t('flash.updated'));
    }

    public function warehouseSave(Request $request, array $params): Response
    {
        $id = isset($params['id']) ? (int) $params['id'] : null;
        $this->service->saveWarehouse($id, $request->body);

        return $this->saved($request, '/settings/warehouses', t($id === null ? 'flash.created' : 'flash.updated'));
    }
}
