<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Repositories\ExitRequestRepository;
use App\Services\ExitRequestService;

/** Demandes d'entrée hors achat et de sortie hors vente : créées par le formulaire de mouvement, décidées ici par la Direction. */
final class ExitRequestController extends Controller
{
    public function __construct(ControllerContext $ctx, private readonly ExitRequestRepository $requests, private readonly ExitRequestService $service)
    {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('exits/index', [
            'title' => t('nav.exits'),
            'pending' => $this->requests->all(true),
            'decided' => $this->requests->all(false),
            'canDecide' => $this->user()->can('exits.approve'),
            'canMove' => $this->user()->can('stock.move'),
            'userId' => $this->user()->id,
        ]);
    }

    public function approve(Request $request, array $params): Response
    {
        return $this->saved($request, '/vouchers/' . $this->service->approve($this->id($params)), t('exits.approved_saved'));
    }

    public function refuse(Request $request, array $params): Response
    {
        $this->service->refuse($this->id($params), $request->body);

        return $this->saved($request, '/exits', t('exits.refused_saved'));
    }

    public function cancel(Request $request, array $params): Response
    {
        $this->service->cancel($this->id($params));

        return $this->saved($request, '/exits', t('exits.cancelled_saved'));
    }
}
