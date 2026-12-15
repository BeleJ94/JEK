<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\ActivityLogRepository;

/**
 * Journal d'activité : qui a fait quoi, quand, sur quel élément (liste filtrable, synthèse par utilisateur).
 * Un nouveau module déclare ici ses types d'élément, ses actions et le lien vers ses fiches.
 */
final class ActivityController extends Controller
{
    public const ENTITY_TYPES = ['user', 'product', 'stock_movement', 'reservation', 'invoice', 'delivery', 'voucher', 'customer', 'supplier', 'category', 'site', 'warehouse', 'site_transfer', 'treasury_movement', 'treasury_account', 'cash_closing', 'treasury_planned', 'settings', 'purchase_order'];

    /** Actions journalisées (filtre « Action »). */
    public const ACTIONS = ['create', 'update', 'delete', 'login', 'login_failed', 'logout'];

    /** Fiche ouverte depuis une entrée du journal : type d'élément => [chemin, permission]. */
    private const ENTITY_LINKS = [
        'user' => ['/users/{id}/edit', 'users.manage'],
        'product' => ['/products/{id}', 'stock.view'],
        'supplier' => ['/suppliers/{id}/edit', 'suppliers.manage'],
        'customer' => ['/customers/{id}', 'customers.manage'],
        'reservation' => ['/reservations/{id}', 'reservations.view'],
        'invoice' => ['/invoices/{id}', 'reservations.view'],
        'delivery' => ['/deliveries/{id}', 'reservations.view'],
        'voucher' => ['/vouchers/{id}', 'stock.view'],
        'site_transfer' => ['/transfers/{id}', 'stock.view'],
        'purchase_order' => ['/purchases/{id}', 'purchases.view'],
    ];

    public function __construct(ControllerContext $ctx, private readonly ActivityLogRepository $activity)
    {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        $user = $this->user();
        $links = [];
        foreach (self::ENTITY_LINKS as $type => [$path, $permission]) {
            if ($user->can($permission)) {
                $links[$type] = url($path);
            }
        }

        return $this->render('activity/index', [
            'title' => t('nav.activity'),
            'entityTypes' => self::ENTITY_TYPES,
            'actions' => self::ACTIONS,
            'actors' => $this->activity->actors(),
            'filters' => $this->filters($request),
            'links' => $links,
        ]);
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, ActivityLogRepository::SORTABLE, ['l.id', 'DESC']);

        return $this->json($this->activity->datatable($dt, $this->filters($request)));
    }

    /** Synthèse par utilisateur pour les filtres courants. */
    public function summary(Request $request): Response
    {
        return $this->json(['users' => $this->activity->byUser($this->filters($request))]);
    }

    /** Filtres validés, communs à la page (préremplissage par l'URL), à la liste et à la synthèse. */
    private function filters(Request $request): array
    {
        $type = $request->string('entity_type');
        $action = $request->string('action');
        $from = $request->string('from');
        $to = $request->string('to');
        $isDate = static fn (?string $d): bool => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;
        $userId = $request->int('user_id');

        return [
            'user_id' => $userId !== null && $userId >= 0 ? $userId : null,
            'action' => in_array($action, self::ACTIONS, true) ? $action : null,
            'entity_type' => in_array($type, self::ENTITY_TYPES, true) ? $type : null,
            'entity_id' => $request->int('entity_id'),
            'from' => $isDate($from) ? $from : null,
            'to' => $isDate($to) ? $to : null,
        ];
    }
}
