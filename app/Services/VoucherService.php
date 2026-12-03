<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use App\Core\Validator;
use App\Repositories\VoucherRepository;
use App\Security\Auth;

/**
 * Justificatif d'un bon de stock : le bon signé (remis par / reçu par) ou la pièce du fournisseur, scanné ou
 * photographié, est déposé sur le bon. Facultatif ; un nouveau dépôt remplace le précédent.
 * Le bon lui-même est créé par StockService à l'enregistrement du mouvement.
 */
final class VoucherService
{
    /** Autre dossier de rangement (tests) ; null : storage/vouchers. */
    public static ?string $storage = null;

    public function __construct(
        private readonly VoucherRepository $vouchers,
        private readonly ActivityLogger $logger,
        private readonly Auth $auth,
    ) {
    }

    public static function directory(): string
    {
        return self::$storage ?? dirname(__DIR__, 2) . '/storage/vouchers';
    }

    /** Champs : received_by (personne qui a signé) ; $file : entrée $_FILES du champ signed_file. */
    public function sign(int $id, array $input, ?array $file): void
    {
        $voucher = $this->vouchers->find($id) ?? throw HttpException::notFound();
        $data = Validator::validate($input, ['received_by' => 'string|max:120']);
        $stored = SignedFileStore::put($file, self::directory(), (string) $voucher['reference']);
        $this->vouchers->setSigned($id, $stored['file'], $stored['name'], $stored['mime'], $data['received_by'], $this->auth->user()?->id);
        SignedFileStore::remove(self::directory(), $voucher['signed_file']);
        $this->logger->log('update', 'voucher', $id, ['signed' => $voucher['signed_at'] !== null, 'file' => $voucher['signed_name']],
            ['signed' => true, 'file' => $stored['name'], 'received_by' => $data['received_by']], (string) $voucher['reference']);
    }

    /** @return array{content: string, mime: string, name: string}|null justificatif déposé */
    public function signedFile(int $id): ?array
    {
        $voucher = $this->vouchers->find($id) ?? throw HttpException::notFound();

        return SignedFileStore::get(self::directory(), $voucher['signed_file'], $voucher['signed_mime'], $voucher['reference'] . '-justificatif');
    }
}
