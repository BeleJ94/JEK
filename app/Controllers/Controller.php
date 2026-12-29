<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Response;
use App\Security\CurrentUser;

abstract class Controller
{
    public function __construct(protected readonly ControllerContext $ctx)
    {
    }

    protected function render(string $template, array $data = [], int $status = 200, ?string $layout = 'layouts/app'): Response
    {
        return Response::html($this->ctx->view->render($template, $data, $layout), $status);
    }

    protected function json(mixed $data, int $status = 200): Response
    {
        return Response::json($data, $status);
    }

    /**
     * Retire les montants d'une réponse de liste (rows dans « data », totaux dans « totals ») pour qui n'a pas le droit
     * amounts.view (magasinier) : le serveur ne transmet pas ce que l'écran ne doit pas montrer, exports compris.
     *
     * @param list<string> $keys champs des lignes et des totaux à retirer
     */
    protected function withoutAmounts(array $result, array $keys): array
    {
        if ($this->user()->can('amounts.view')) {
            return $result;
        }
        $drop = array_flip($keys);
        foreach ($result['data'] ?? [] as $i => $row) {
            $result['data'][$i] = array_diff_key($row, $drop);
        }
        if (isset($result['totals'])) {
            $result['totals'] = array_diff_key($result['totals'], $drop);
        }

        return $result;
    }

    protected function redirect(string $path, ?string $success = null): Response
    {
        if ($success !== null) {
            $this->ctx->session->flash('success', $success);
        }

        return Response::redirect(url($path));
    }

    /** Fin d'un enregistrement : message seul (JSON) pour une fiche qui se met à jour sans rechargement, sinon retour à la page. */
    protected function saved(\App\Core\Request $request, string $path, string $message, bool $sticky = false, ?string $document = null): Response
    {
        // document : clé d'un PDF de la fiche (data-doc-pdf) à ouvrir une fois la fiche à jour (live-page.js).
        // sticky : message à lire posément (mot de passe provisoire…), affiché jusqu'à ce qu'on le ferme.
        return $request->wantsJson() ? $this->json(['ok' => true, 'message' => $message] + ($sticky ? ['sticky' => true] : []) + ($document !== null ? ['document' => $document] : [])) : $this->redirect($path, $message);
    }

    protected function user(): CurrentUser
    {
        return $this->ctx->auth->user() ?? throw new HttpException(401, 'errors.unauthenticated');
    }

    protected function authorize(string $permission): void
    {
        if (!$this->user()->can($permission)) {
            throw HttpException::forbidden();
        }
    }

    protected function id(array $params): int
    {
        return (int) ($params['id'] ?? 0);
    }
}
