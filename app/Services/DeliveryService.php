<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use App\Core\Validator;
use App\Repositories\DeliveryRepository;
use App\Security\Auth;

/**
 * Bon de livraison signé : le client signe le bon à la remise, puis le bon signé (scan ou photo) est déposé ici.
 * Contrôle et rangement du fichier : SignedFileStore. Déposer de nouveau remplace le fichier précédent.
 */
final class DeliveryService
{
    public const MAX_BYTES = SignedFileStore::MAX_BYTES;

    /** Autre dossier de rangement (tests) ; null : storage/deliveries. */
    public static ?string $storage = null;

    public function __construct(
        private readonly DeliveryRepository $deliveries,
        private readonly ActivityLogger $logger,
        private readonly Auth $auth,
    ) {
    }

    public static function directory(): string
    {
        return self::$storage ?? dirname(__DIR__, 2) . '/storage/deliveries';
    }

    /**
     * Dépose le bon signé. Champs : received_by (nom de la personne qui a signé chez le client) ;
     * $file : entrée $_FILES du champ signed_file.
     */
    public function sign(int $id, array $input, ?array $file): void
    {
        $delivery = $this->deliveries->find($id) ?? throw HttpException::notFound();
        $data = Validator::validate($input, ['received_by' => 'string|max:120']);
        $stored = SignedFileStore::put($file, self::directory(), (string) $delivery['reference']);
        $this->deliveries->setSigned($id, $stored['file'], $stored['name'], $stored['mime'], $data['received_by'], $this->auth->user()?->id);
        SignedFileStore::remove(self::directory(), $delivery['signed_file']);
        $this->logger->log('update', 'delivery', $id, ['signed' => $delivery['signed_at'] !== null, 'file' => $delivery['signed_name']],
            ['signed' => true, 'file' => $stored['name'], 'received_by' => $data['received_by']], (string) $delivery['reference']);
    }

    /** @return array{content: string, mime: string, name: string}|null fichier du bon signé */
    public function signedFile(int $id): ?array
    {
        $delivery = $this->deliveries->find($id) ?? throw HttpException::notFound();

        return SignedFileStore::get(self::directory(), $delivery['signed_file'], $delivery['signed_mime'], $delivery['reference'] . '-signe');
    }
}
