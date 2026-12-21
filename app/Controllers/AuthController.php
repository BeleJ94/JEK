<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Domain\Role;
use App\Repositories\IdentityRepository;
use App\Security\SiteScope;
use App\Services\ActivityLogger;

final class AuthController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly ActivityLogger $logger,
        private readonly IdentityRepository $identities,
        private readonly SiteScope $sites,
    ) {
        parent::__construct($ctx);
    }

    public function showLogin(Request $request): Response
    {
        $user = $this->ctx->auth->user();
        if ($user !== null) {
            return $this->redirect($user->role->homePath());
        }

        // Étape 1 : choix du type de compte ; étape 2 (?type=…) : identifiant et mot de passe.
        return $this->loginPage(Role::tryFrom((string) $request->string('type')), '', null, 200);
    }

    private function loginPage(?Role $type, string $login, ?string $error, int $status): Response
    {
        return $this->render('auth/login', ['type' => $type, 'roles' => array_values(array_filter(Role::cases(), static fn (Role $r): bool => !in_array($r, [Role::Manager, Role::Viewer], true))), 'login' => $login, 'error' => $error], $status, 'layouts/minimal');
    }

    public function login(Request $request): Response
    {
        $login = (string) $request->string('login');
        $type = Role::tryFrom((string) $request->string('type'));
        if ($type === null) {
            return $this->loginPage(null, '', t('auth.choose_type'), 422);
        }
        $result = $this->ctx->auth->attempt($login, (string) ($request->body['password'] ?? ''), $type);
        if (!$result['ok']) {
            // Échec sur un compte existant (borné par le verrouillage : le journal ne peut pas être inondé).
            if (isset($result['user_id'])) {
                $this->logger->log('login_failed', 'user', $result['user_id'], null, null, mb_substr($login, 0, 190), $login);
            }

            return $this->loginPage($type, $login, t($result['error'], ['type' => t($type->labelKey())]), 422);
        }
        $user = $result['user'];
        $this->logger->log('login', 'user', $user->id, null, null, $user->login());

        return $this->redirect($user->role->homePath());
    }

    public function logout(Request $request): Response
    {
        $user = $this->ctx->auth->user();
        if ($user !== null) {
            $this->logger->log('logout', 'user', $user->id, null, null, $user->login());
        }
        $this->ctx->auth->logout();

        return $this->redirect('/login');
    }

    /** Sélecteur de site du haut de page : un site autorisé, ou « tous les sites » (site_id vide). */
    public function switchSite(Request $request): Response
    {
        $this->sites->select($request->int('site_id'));
        $back = $request->string('back');

        return Response::redirect($back !== null && str_starts_with($back, '/') && !str_starts_with($back, '//')
            ? url($back) : url('/'));
    }

    public function switchLocale(Request $request): Response
    {
        $locale = $request->string('locale');
        if (in_array($locale, ['fr', 'en'], true)) {
            $this->ctx->session->set('locale', $locale);
            $user = $this->ctx->auth->user();
            if ($user !== null) {
                $this->identities->updateLocale($user->id, $locale);
            }
        }
        $back = $request->string('back');

        return Response::redirect($back !== null && str_starts_with($back, '/') && !str_starts_with($back, '//')
            ? url($back) : url('/'));
    }
}
