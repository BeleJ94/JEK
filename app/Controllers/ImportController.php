<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\ImportService;

/**
 * Administration → Import des référentiels (Direction). 1) télécharger le modèle, 2) déposer le fichier : il est
 * vérifié à blanc (rien n'est enregistré), 3) importer le fichier vérifié. Le fichier attend dans storage/imports sous un
 * nom tiré au hasard, connu de la seule session qui l'a déposé.
 */
final class ImportController extends Controller
{
    private const SESSION_KEY = 'import_token';

    public function __construct(ControllerContext $ctx, private readonly ImportService $service)
    {
        parent::__construct($ctx);
    }

    public static function directory(): string
    {
        return dirname(__DIR__, 2) . '/storage/imports';
    }

    public static function template(): string
    {
        return dirname(__DIR__, 2) . '/docs/J-HESABU-Modele-referentiels.xlsx';
    }

    public function index(Request $request): Response
    {
        return $this->page(null, null, null);
    }

    /** Modèle Excel à remplir. */
    public function download(Request $request): Response
    {
        if (!is_file(self::template())) {
            throw HttpException::notFound();
        }

        return new Response((string) file_get_contents(self::template()), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="J-HESABU-Modele-referentiels.xlsx"',
        ]);
    }

    /** Dépôt du fichier et vérification à blanc. */
    public function check(Request $request): Response
    {
        $file = $request->file('file');
        if ($file === null || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_file((string) $file['tmp_name'])) {
            return $this->fail($request, t('import.error_no_file'));
        }
        if (!str_ends_with(mb_strtolower((string) ($file['name'] ?? '')), '.xlsx') || (int) ($file['size'] ?? 0) > 10 * 1024 * 1024) {
            return $this->fail($request, t('import.error_file'));
        }
        $this->forget();
        if (!is_dir(self::directory())) {
            mkdir(self::directory(), 0700, true);
        }
        $token = bin2hex(random_bytes(16));
        copy((string) $file['tmp_name'], self::directory() . '/' . $token . '.xlsx');
        try {
            $result = $this->service->run(self::directory() . '/' . $token . '.xlsx', false);
        } catch (ValidationException $e) {
            @unlink(self::directory() . '/' . $token . '.xlsx');

            return $this->fail($request, implode(' ', array_map(static fn ($m): string => is_array($m) ? implode(' ', $m) : (string) $m, $e->errors)));
        }
        if ($result['ok']) {
            $this->ctx->session->set(self::SESSION_KEY, ['token' => $token, 'name' => (string) ($file['name'] ?? '')]);
        } else {
            @unlink(self::directory() . '/' . $token . '.xlsx');
        }

        if ($request->wantsJson()) {
            return $this->json($result + ['name' => (string) ($file['name'] ?? '')]);
        }

        return $this->page($result + ['name' => (string) ($file['name'] ?? '')], null, null, $result['ok'] ? 200 : 422);
    }

    /** Import réel du fichier vérifié. */
    public function run(Request $request): Response
    {
        $pending = $this->ctx->session->get(self::SESSION_KEY);
        $path = is_array($pending) && preg_match('/^[a-f0-9]{32}$/', (string) ($pending['token'] ?? '')) === 1
            ? self::directory() . '/' . $pending['token'] . '.xlsx' : null;
        if ($path === null || !is_file($path)) {
            return $this->fail($request, t('import.error_expired'));
        }
        $result = $this->service->run($path, true);
        $this->forget();
        if ($request->wantsJson()) {
            return $this->json($result + ['name' => (string) $pending['name'], 'error' => $result['ok'] ? null : t('import.error_changed')], $result['ok'] ? 200 : 422);
        }

        return $this->page(null, $result['ok'] ? null : t('import.error_changed'), $result + ['name' => (string) $pending['name']], $result['ok'] ? 200 : 422);
    }

    /** Refus : message JSON pour l'appel AJAX, sinon la page avec l'alerte. */
    private function fail(Request $request, string $message): Response
    {
        return $request->wantsJson() ? $this->json(['error' => $message], 422) : $this->page(null, $message, null, 422);
    }

    private function forget(): void
    {
        $pending = $this->ctx->session->get(self::SESSION_KEY);
        if (is_array($pending) && preg_match('/^[a-f0-9]{32}$/', (string) ($pending['token'] ?? '')) === 1) {
            @unlink(self::directory() . '/' . $pending['token'] . '.xlsx');
        }
        $this->ctx->session->remove(self::SESSION_KEY);
    }

    private function page(?array $check, ?string $error, ?array $done, int $status = 200): Response
    {
        return $this->render('settings/import', [
            'title' => t('nav.settings_import'),
            'check' => $check,
            'error' => $error,
            'done' => $done,
            'sheets' => ImportService::sheets(),
        ], $status);
    }
}
