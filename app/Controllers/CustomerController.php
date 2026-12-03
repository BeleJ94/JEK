<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\CustomerRepository;
use App\Services\ReferenceService;

final class CustomerController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly CustomerRepository $customers,
        private readonly ReferenceService $service,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('customers/index', ['title' => t('nav.customers')]);
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, CustomerRepository::SORTABLE, ['c.name', 'ASC']);

        return $this->json($this->customers->datatable($dt, ['state' => $request->string('state')]));
    }

    public function create(Request $request): Response
    {
        return $this->render('customers/form', ['title' => t('customers.new'), 'item' => ['is_active' => 1], 'id' => null]);
    }

    public function store(Request $request): Response
    {
        $this->service->saveCustomer(null, $request->body);

        return $this->redirect('/customers', t('flash.created'));
    }

    /** Compte du client : commandé, facturé, payé, reste dû, avec ses factures, ses réservations et ses versements. */
    public function show(Request $request, array $params): Response
    {
        $customer = $this->customers->find($this->id($params)) ?? throw HttpException::notFound();

        return $this->render('customers/show', [
            'title' => $customer['name'],
            'customer' => $customer,
            'account' => $this->customers->account((int) $customer['id']),
            'payments' => $this->customers->payments((int) $customer['id']),
            'canReserve' => $this->user()->can('reservations.manage'),
        ]);
    }

    public function edit(Request $request, array $params): Response
    {
        $customer = $this->customers->find($this->id($params)) ?? throw HttpException::notFound();

        return $this->render('customers/form', ['title' => t('customers.edit'), 'item' => $customer, 'id' => (int) $customer['id']]);
    }

    public function update(Request $request, array $params): Response
    {
        $this->service->saveCustomer($this->id($params), $request->body);

        return $this->redirect('/customers', t('flash.updated'));
    }
}
