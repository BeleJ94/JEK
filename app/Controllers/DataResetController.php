<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Backup;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\DataResetService;

/** Administration → Réinitialisation des données (permission data.reset : Direction). */
final class DataResetController extends Controller
{
    public function __construct(ControllerContext $ctx, private readonly DataResetService $service, private readonly \App\Core\Database $db)
    {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        return $this->page([], [], null);
    }

    public function run(Request $request): Response
    {
        $blocks = array_values(array_filter((array) ($request->body['blocks'] ?? []), 'is_string'));
        try {
            $result = $this->service->reset(
                $blocks, $this->user()->id, (string) ($request->body['password'] ?? ''), (string) ($request->body['confirm'] ?? ''),
                DataResetService::backupFor($this->db->config()),
            );
        } catch (ValidationException $e) {
            return $this->page($blocks, $e->errors, null, 422);
        } catch (\RuntimeException $e) {
            return $this->page($blocks, ['backup' => t('reset.error_backup') . ' ' . $e->getMessage()], null, 500);
        }

        return $this->page([], [], $result);
    }

    /** Téléchargement d'une sauvegarde faite avant une réinitialisation. */
    public function backup(Request $request, array $params): Response
    {
        $name = (string) ($params['name'] ?? '');
        // Adresse sans l'extension (le routeur n'accepte ni point ni barre) : /settings/reset/backup/jek_db-20261221-101500-avant-reinit
        $file = Backup::directory() . '/' . $name . '.sql.gz';
        if (preg_match('/^[A-Za-z0-9_\-]+-avant-reinit$/', $name) !== 1 || !is_file($file)) {
            throw HttpException::notFound();
        }

        return new Response((string) file_get_contents($file), 200, [
            'Content-Type' => 'application/gzip',
            'Content-Disposition' => 'attachment; filename="' . $name . '.sql.gz"',
        ]);
    }

    private function page(array $selected, array $errors, ?array $result, int $status = 200): Response
    {
        return $this->render('settings/reset', [
            'title' => t('nav.settings_reset'),
            'counts' => $this->service->counts(),
            'selected' => $selected,
            'errors' => $errors,
            'result' => $result,
        ], $status);
    }
}
