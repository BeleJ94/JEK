<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Repositories\ReturnRequestRepository;
use App\Services\ReturnRequestService;

/** Retours clients à valider : constatés par le dépôt sur la réservation, accordés ici ou sur la réservation. */
final class ReturnRequestController extends Controller
{
    public function __construct(ControllerContext $ctx, private readonly ReturnRequestRepository $requests, private readonly ReturnRequestService $service)
    {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('returns/index', [
            'title' => t('nav.returns'),
            'pending' => $this->requests->all(true),
            'decided' => $this->requests->all(false),
            'userId' => $this->user()->id,
        ]);
    }

    public function approve(Request $request, array $params): Response
    {
        return $this->done($request, $this->service->approve($this->id($params)), 'returns.approved_saved');
    }

    public function refuse(Request $request, array $params): Response
    {
        return $this->done($request, $this->service->refuse($this->id($params), $request->body), 'returns.refused_saved');
    }

    public function cancel(Request $request, array $params): Response
    {
        return $this->done($request, $this->service->cancel($this->id($params)), 'returns.cancelled_saved');
    }

    /** Retour à la page d'où vient l'action : la liste, ou la réservation. */
    private function done(Request $request, array $q, string $message): Response
    {
        return $this->saved($request, $request->string('from') === 'returns' ? '/returns' : '/reservations/' . $q['reservation_id'], t($message));
    }
}
