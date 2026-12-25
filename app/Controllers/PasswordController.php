<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\UserService;

/** Mon mot de passe : chaque utilisateur connecté change le sien. */
final class PasswordController extends Controller
{
    public function __construct(ControllerContext $ctx, private readonly UserService $users)
    {
        parent::__construct($ctx);
    }

    public function edit(Request $request): Response
    {
        return $this->render('account/password', ['title' => t('password.title'), 'errors' => []]);
    }

    public function update(Request $request): Response
    {
        try {
            $this->users->changeOwnPassword(
                $this->user()->id,
                (string) ($request->body['current_password'] ?? ''),
                (string) ($request->body['password'] ?? ''),
                (string) ($request->body['password_confirmation'] ?? ''),
            );
        } catch (ValidationException $e) {
            return $this->render('account/password', ['title' => t('password.title'), 'errors' => $e->errors], 422);
        }

        return $this->redirect('/account/password', t('password.changed'));
    }
}
