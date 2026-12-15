<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\SupplierRepository;
use App\Services\ReferenceService;

final class SupplierController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly SupplierRepository $suppliers,
        private readonly ReferenceService $service,
        private readonly \App\Repositories\PurchaseRepository $purchases,
        private readonly \App\Security\SiteScope $sites,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('suppliers/index', ['title' => t('nav.suppliers')]);
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, SupplierRepository::SORTABLE, ['s.name', 'ASC']);

        $result = $this->suppliers->datatable($dt, ['state' => $request->string('state')], $this->sites->sql('o.warehouse_id'));

        return $this->json($this->withoutAmounts($result, ['due']));
    }

    public function create(Request $request): Response
    {
        return $this->render('suppliers/form', ['title' => t('suppliers.new'), 'item' => ['is_active' => 1], 'id' => null]);
    }

    public function store(Request $request): Response
    {
        $this->service->saveSupplier(null, $request->body);

        return $this->redirect('/suppliers', t('flash.created'));
    }

    public function edit(Request $request, array $params): Response
    {
        $supplier = $this->suppliers->find($this->id($params)) ?? throw HttpException::notFound();

        return $this->render('suppliers/form', ['title' => t('suppliers.edit'), 'item' => $supplier, 'id' => (int) $supplier['id'],
            'due' => $this->user()->can('amounts.view') ? $this->purchases->supplierDue((int) $supplier['id']) : null,
            'canPurchases' => $this->user()->can('purchases.view'),
        ]);
    }

    public function update(Request $request, array $params): Response
    {
        $this->service->saveSupplier($this->id($params), $request->body);

        return $this->redirect('/suppliers', t('flash.updated'));
    }
}
