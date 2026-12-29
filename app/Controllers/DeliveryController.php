<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\CustomerRepository;
use App\Repositories\DeliveryRepository;
use App\Repositories\ReservationRepository;
use App\Services\DeliveryService;

/**
 * Livraisons : répertoire des bons de livraison, fiche d'un bon (PDF à faire signer), dépôt et consultation du bon
 * signé par le client. Un bon se crée en livrant depuis la fiche de sa réservation.
 */
final class DeliveryController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly DeliveryRepository $deliveries,
        private readonly ReservationRepository $reservations,
        private readonly CustomerRepository $customers,
        private readonly DeliveryService $service,
        private readonly \App\Services\PrintSettings $prints,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('deliveries/index', [
            'title' => t('nav.deliveries'),
            'filters' => $this->filters($request),
            'customers' => $this->customers->options(),
            'pending' => $this->reservations->pendingCounts(),
        ]);
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, DeliveryRepository::SORTABLE, ['d.id', 'DESC']);
        $filters = $this->filters($request);
        $t = $this->deliveries->totals($filters);

        return $this->json($this->deliveries->datatable($dt, $filters) + ['totals' => [
            'count' => format_number($t['count']), 'signed' => format_number($t['signed']), 'unsigned' => format_number($t['unsigned']),
        ]]);
    }

    /** Liste « À livrer » : réservations en cours, ce qui reste à remettre, et si la marchandise peut partir. */
    public function pending(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, ReservationRepository::PENDING_SORTABLE, ['r.id', 'ASC']);

        return $this->json($this->withoutAmounts($this->reservations->pendingDatatable($dt), ReservationController::MONEY_FIELDS));
    }

    public function show(Request $request, array $params): Response
    {
        $delivery = $this->deliveries->find($this->id($params)) ?? throw HttpException::notFound();
        $reservation = $this->reservations->find((int) $delivery['reservation_id']) ?? throw HttpException::notFound();
        $lines = $this->deliveries->lines((int) $delivery['id']);

        return $this->render('deliveries/show', [
            'title' => $delivery['reference'],
            'd' => $delivery,
            'r' => $reservation,
            'lines' => $lines,
            'others' => array_values(array_filter($this->reservations->deliveries((int) $reservation['id']), static fn (array $o): bool => (int) $o['id'] !== (int) $delivery['id'])),
            'pdf' => SalesDocuments::delivery($reservation, $delivery + ['lines' => $lines]) + ['print' => $this->prints->forWarehouse((int) $reservation['warehouse_id'])],
            'canManage' => $this->user()->can('deliveries.manage'),
            'maxMb' => DeliveryService::MAX_BYTES / 1024 / 1024,
        ]);
    }

    /** Dépose le bon signé par le client (PDF ou image). */
    public function sign(Request $request, array $params): Response
    {
        $this->service->sign($this->id($params), $request->body, $request->file('signed_file'));

        return $this->saved($request, '/deliveries/' . $this->id($params), t('deliveries.signed_saved'));
    }

    /** Affiche le bon signé dans le navigateur (onglet à part). */
    public function signed(Request $request, array $params): Response
    {
        $file = $this->service->signedFile($this->id($params)) ?? throw HttpException::notFound();

        return new Response($file['content'], 200, [
            'Content-Type' => $file['mime'],
            'Content-Disposition' => 'inline; filename="' . $file['name'] . '"',
            'Content-Length' => (string) strlen($file['content']),
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function filters(Request $request): array
    {
        $signed = $request->string('signed');
        $isDate = static fn (?string $d): bool => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;

        return [
            'signed' => in_array($signed, ['yes', 'no'], true) ? $signed : null,
            'customer_id' => $request->int('customer_id'),
            'reservation_id' => $request->int('reservation_id'),
            'from' => $isDate($request->string('from')) ? $request->string('from') : null,
            'to' => $isDate($request->string('to')) ? $request->string('to') : null,
        ];
    }
}
