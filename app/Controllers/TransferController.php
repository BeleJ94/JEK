<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\ReferenceRepository;
use App\Repositories\TransferRepository;
use App\Security\SiteScope;
use App\Services\TransferService;

/**
 * Transferts entre sites : répertoire (en transit, à recevoir, reçus, annulés), fiche du bon avec sa réception ou son
 * annulation. Un transfert se crée depuis le formulaire de mouvement (type Transfert, destination sur un autre site).
 */
final class TransferController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly TransferRepository $transfers,
        private readonly ReferenceRepository $reference,
        private readonly TransferService $service,
        private readonly SiteScope $sites,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('transfers/index', [
            'title' => t('nav.transfers'),
            'filters' => $this->filters($request),
            'warehouses' => $this->reference->scopedWarehouses(),
            'canMove' => $this->user()->can('stock.move'),
        ]);
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, TransferRepository::SORTABLE, ['t.id', 'DESC']);
        $filters = $this->filters($request);
        $t = $this->transfers->totals($filters);
        $costs = $this->user()->can('costs.view');
        $result = $this->transfers->datatable($dt, $filters) + ['totals' => [
            'count' => format_number($t['count']), 'transit' => format_number($t['transit']), 'to_receive' => format_number($t['to_receive']),
            'received' => format_number($t['received']), 'gaps' => format_number($t['gaps']),
        ]];
        if ($costs) {
            $result['totals']['transit_value'] = t('transfers.kpi_value', ['amount' => format_money($t['transit_value'])]);
        }

        if (!$costs) {
            // Valeur au coût d'achat : seulement pour ceux qui voient les coûts.
            $result['data'] = array_map(static fn (array $row): array => array_diff_key($row, ['value' => 1]), $result['data']);
        }

        return $this->json($result);
    }

    public function show(Request $request, array $params): Response
    {
        $transfer = $this->transfers->find($this->id($params)) ?? throw HttpException::notFound();
        $user = $this->user();
        $canMove = $user->can('stock.move') && $transfer['status'] === 'transit';

        return $this->render('transfers/show', [
            'title' => $transfer['reference'],
            't' => $transfer,
            'lines' => $this->transfers->lines((int) $transfer['id']),
            'movements' => $this->transfers->movements((int) $transfer['id']),
            'pdf' => SalesDocuments::transfer($transfer, $this->transfers->lines((int) $transfer['id'])),
            'costs' => $user->can('costs.view'),
            'canReceive' => $canMove && $this->sites->allowsWarehouse((int) $transfer['to_warehouse_id']),
            'canCancel' => $canMove && $this->sites->allowsWarehouse((int) $transfer['from_warehouse_id']),
        ]);
    }

    public function receive(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->service->receive($id, $request->body);

        return $this->redirect('/transfers/' . $id, t('transfers.received_flash'));
    }

    public function cancel(Request $request, array $params): Response
    {
        $id = $this->id($params);
        $this->service->cancel($id, $request->body);

        return $this->redirect('/transfers/' . $id, t('transfers.cancelled_flash'));
    }

    private function filters(Request $request): array
    {
        $status = $request->string('status');
        $direction = $request->string('direction');
        $from = $request->string('from');
        $to = $request->string('to');
        $isDate = static fn (?string $d): bool => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;

        return [
            'status' => in_array($status, TransferRepository::STATUSES, true) ? $status : null,
            'direction' => in_array($direction, ['in', 'out'], true) ? $direction : null,
            'warehouse_id' => $request->int('warehouse_id'),
            'from' => $isDate($from) ? $from : null,
            'to' => $isDate($to) ? $to : null,
        ];
    }
}
