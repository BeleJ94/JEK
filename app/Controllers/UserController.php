<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\DataTableRequest;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Domain\Role;
use App\Repositories\ReferenceRepository;
use App\Repositories\UserRepository;
use App\Services\UserService;

final class UserController extends Controller
{
    public const STATES = ['active', 'inactive', 'locked'];

    public function __construct(
        ControllerContext $ctx,
        private readonly UserRepository $users,
        private readonly UserService $service,
        private readonly ReferenceRepository $reference,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->render('users/index', ['title' => t('nav.users'), 'roles' => Role::cases(), 'states' => self::STATES]);
    }

    public function data(Request $request): Response
    {
        $dt = DataTableRequest::fromQuery($request->query, UserRepository::SORTABLE, ['u.last_name', 'ASC']);
        $role = $request->string('role');
        $state = $request->string('state');

        return $this->json($this->users->datatable($dt, [
            'role' => in_array($role, Role::values(), true) ? $role : null,
            'state' => in_array($state, self::STATES, true) ? $state : null,
        ]));
    }

    public function create(Request $request): Response
    {
        return $this->form(['locale' => 'fr', 'is_active' => 1], null);
    }

    public function store(Request $request): Response
    {
        $this->service->create($request->body);

        return $this->redirect('/users', t('flash.created'));
    }

    public function edit(Request $request, array $params): Response
    {
        $user = $this->users->find($this->id($params)) ?? throw HttpException::notFound();
        $user['sites'] = $this->users->siteIds((int) $user['id']);
        $user['accounts'] = $this->users->accountIds((int) $user['id']);
        $user['warehouses'] = $this->users->warehouseIds((int) $user['id']);

        return $this->form($user, (int) $user['id']);
    }

    public function update(Request $request, array $params): Response
    {
        $this->service->update($this->id($params), $request->body);

        return $this->redirect('/users', t('flash.updated'));
    }

    private function form(array $user, ?int $id): Response
    {
        return $this->render('users/form', [
            'title' => $id === null ? t('users.new') : t('users.edit'),
            'item' => $user,
            'id' => $id,
            'roles' => Role::cases(),
            'minPassword' => UserService::MIN_PASSWORD,
            'sites' => $this->reference->sites(),
            'accounts' => $this->users->treasuryAccounts(),
            'warehouses' => $this->reference->warehouses(),
        ]);
    }
}
