<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Movement;
use App\Repositories\ReferenceRepository;
use App\Repositories\SupplierRepository;
use App\Repositories\VoucherRepository;
use App\Services\SignedFileStore;
use App\Services\VoucherService;

/**
 * Bons de stock : répertoire, fiche d'un bon (PDF à imprimer et faire signer), dépôt et consultation de son
 * justificatif. Un bon se crée en enregistrant un mouvement (MovementController).
 */
final class VoucherController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly VoucherRepository $vouchers,
        private readonly ReferenceRepository $reference,
        private readonly SupplierRepository $suppliers,
        private readonly VoucherService $service,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('vouchers/index', [
            'title' => t('nav.vouchers'),
            'filters' => $this->filters($request),
            'warehouses' => $this->reference->scopedWarehouses(),
            'suppliers' => $this->suppliers->options(),
            'canMove' => $this->user()->can('stock.move'),
        ]);
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, VoucherRepository::SORTABLE, ['v.id', 'DESC']);
        $filters = $this->filters($request);
        $t = $this->vouchers->totals($filters);

        return $this->json($this->vouchers->datatable($dt, $filters) + ['totals' => [
            'count' => format_number($t['count']), 'signed' => format_number($t['signed']), 'unsigned' => format_number($t['unsigned']),
        ]]);
    }

    public function show(Request $request, array $params): Response
    {
        $voucher = $this->vouchers->find($this->id($params)) ?? throw HttpException::notFound();
        $lines = $this->vouchers->lines((int) $voucher['id']);
        $user = $this->user();
        // Les coûts ne s'affichent que sur un bon d'entrée, et seulement pour ceux qui voient les coûts.
        $costs = $voucher['type'] === Movement::IN && $user->can('costs.view');

        return $this->render('vouchers/show', [
            'title' => $voucher['reference'],
            'v' => $voucher,
            'lines' => $lines,
            'costs' => $costs,
            'pdf' => SalesDocuments::voucher($voucher, $lines, $costs),
            'canManage' => $user->can('stock.move'),
            'maxMb' => SignedFileStore::MAX_BYTES / 1024 / 1024,
        ]);
    }

    /** Lignes du bon pour la fenêtre de détail de la liste (JSON) ; coûts seulement sur un bon d'entrée et avec le droit. */
    public function lines(Request $request, array $params): Response
    {
        $voucher = $this->vouchers->find($this->id($params)) ?? throw HttpException::notFound();
        $costs = $voucher['type'] === Movement::IN && $this->user()->can('costs.view');
        $lines = $this->vouchers->lines((int) $voucher['id']);
        if (!$costs) {
            foreach ($lines as &$line) {
                unset($line['unit_cost'], $line['cost_currency'], $line['cost_amount']);
            }
            unset($line);
        }

        return $this->json(['lines' => $lines, 'costs' => $costs]);
    }

    /** Dépose le justificatif du bon (bon signé ou pièce du fournisseur, PDF ou image). */
    public function sign(Request $request, array $params): Response
    {
        $this->service->sign($this->id($params), $request->body, $request->file('signed_file'));

        return $this->saved($request, '/vouchers/' . $this->id($params), t('vouchers.signed_saved'));
    }

    /** Affiche le justificatif dans le navigateur (onglet à part). */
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
        $type = $request->string('type');
        $signed = $request->string('signed');
        $isDate = static fn (?string $d): bool => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;

        return [
            'type' => in_array($type, Movement::TYPES, true) ? $type : null,
            'signed' => in_array($signed, ['yes', 'no'], true) ? $signed : null,
            'warehouse_id' => $request->int('warehouse_id'),
            'supplier_id' => $request->int('supplier_id'),
            'from' => $isDate($request->string('from')) ? $request->string('from') : null,
            'to' => $isDate($request->string('to')) ? $request->string('to') : null,
        ];
    }
}
