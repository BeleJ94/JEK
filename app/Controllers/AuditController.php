<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Audit;
use App\Domain\Movement;
use App\Repositories\AuditRepository;
use App\Repositories\ReferenceRepository;

/**
 * Audit des mouvements de stock (permission audit.view : Direction et Audit). Lecture seule.
 * La page (audit/index) charge sa synthèse par /audit/summary et sa piste d'audit par /audit/data, avec les mêmes
 * filtres ; /audit/movements/{id} donne la fiche de contrôle d'un mouvement.
 */
final class AuditController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly AuditRepository $audit,
        private readonly ReferenceRepository $reference,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('audit/index', [
            'title' => t('audit.title'),
            'filters' => $this->filters($request),
            'warehouses' => $this->reference->warehouses(),
            'authors' => $this->audit->authors(),
        ]);
    }

    public function summary(Request $request): Response
    {
        $filters = $this->filters($request);
        $summary = $this->audit->summary($filters);
        $compliance = Audit::compliance($summary['total'], $summary['flagged']);
        $checks = [];
        foreach (Audit::CHECKS as $key => [$severity, $icon]) {
            $checks[] = ['key' => $key, 'severity' => $severity, 'icon' => $icon] + $summary['checks'][$key];
        }

        return $this->json([
            'filters' => $filters,
            'total' => $summary['total'], 'flagged' => $summary['flagged'], 'users' => $summary['users'],
            'value' => $summary['value'], 'flagged_value' => $summary['flagged_value'], 'large_min' => $summary['large_min'],
            'compliance' => $compliance, 'grade' => Audit::grade($compliance),
            'checks' => $checks,
            'authors' => $this->audit->byUser($filters),
            'timeline' => $this->audit->timeline($filters),
        ]);
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, AuditRepository::SORTABLE, ['m.id', 'DESC']);

        return $this->json($this->audit->datatable($dt, $this->filters($request)));
    }

    public function movement(Request $request, array $params): Response
    {
        $row = $this->audit->find($this->id($params), $this->filters($request)) ?? throw HttpException::notFound();
        $row['siblings'] = $row['voucher_id'] !== null ? $this->audit->siblings((int) $row['voucher_id'], (int) $row['id']) : [];

        return $this->json($row);
    }

    /**
     * Période (90 derniers jours par défaut, au plus 3 ans), dépôt, auteur, type de mouvement, contrôle.
     *
     * @return array{from: string, to: string, warehouse_id: ?int, user_id: ?int, type: ?string, check: ?string}
     */
    private function filters(Request $request): array
    {
        $isDate = static fn (?string $d): bool => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1 && strtotime($d) !== false;
        $to = $isDate($request->string('to')) ? (string) $request->string('to') : date('Y-m-d');
        $from = $isDate($request->string('from')) ? (string) $request->string('from') : date('Y-m-d', strtotime($to . ' -' . (Audit::DEFAULT_PERIOD - 1) . ' days'));
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        if (strtotime($to) - strtotime($from) > 3 * 366 * 86400) {
            $from = date('Y-m-d', strtotime($to . ' -3 years'));
        }
        $check = $request->string('check');
        $type = $request->string('type');

        return [
            'from' => $from, 'to' => $to,
            'warehouse_id' => $request->int('warehouse_id'),
            'user_id' => $request->int('user_id'),
            'type' => in_array($type, Movement::TYPES, true) ? $type : null,
            'check' => $check === 'any' || $check === 'clean' || isset(Audit::CHECKS[$check ?? '']) ? $check : null,
        ];
    }
}
