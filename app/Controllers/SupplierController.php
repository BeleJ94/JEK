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

        return $this->json($this->suppliers->datatable($dt, ['state' => $request->string('state')]));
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

        return $this->render('suppliers/form', ['title' => t('suppliers.edit'), 'item' => $supplier, 'id' => (int) $supplier['id']]);
    }

    public function update(Request $request, array $params): Response
    {
        $this->service->saveSupplier($this->id($params), $request->body);

        return $this->redirect('/suppliers', t('flash.updated'));
    }
}
