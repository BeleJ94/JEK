<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\ValidationException;

/**
 * Rangement des pièces signées ou justificatives déposées par les utilisateurs (bon de livraison signé, justificatif
 * d'un bon de stock). Seul un PDF ou une image (JPG, PNG) est accepté, d'après son contenu réel et non son nom ;
 * le fichier est rangé hors du site sous un nom tiré au hasard. Les erreurs portent sur le champ signed_file.
 */
final class SignedFileStore
{
    /** Taille maximale du fichier déposé. */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** Types acceptés (contenu réel) => extension de rangement. */
    public const TYPES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    /**
     * Contrôle et range un fichier envoyé ($_FILES) dans $dir, sous « préfixe-aléa.ext ».
     *
     * @return array{file: string, name: string, mime: string} nom de rangement, nom d'origine, type réel
     */
    public static function put(?array $file, string $dir, string $prefix): array
    {
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($file === null || $error === UPLOAD_ERR_NO_FILE) {
            throw ValidationException::withMessage('signed_file', t('deliveries.error_no_file'));
        }
        $size = (int) ($file['size'] ?? 0);
        if (in_array($error, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || $size > self::MAX_BYTES) {
            throw ValidationException::withMessage('signed_file', t('deliveries.error_too_big', ['max' => (string) (self::MAX_BYTES / 1024 / 1024)]));
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        if ($error !== UPLOAD_ERR_OK || $size <= 0 || !is_file($tmp)) {
            throw ValidationException::withMessage('signed_file', t('deliveries.error_upload'));
        }
        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($tmp);
        $extension = self::TYPES[$mime] ?? throw ValidationException::withMessage('signed_file', t('deliveries.error_type'));
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $stored = strtolower($prefix) . '-' . bin2hex(random_bytes(8)) . '.' . $extension;
        // Fichier réellement envoyé par le navigateur ; en ligne de commande (tests), une simple copie.
        $moved = is_uploaded_file($tmp) ? move_uploaded_file($tmp, $dir . '/' . $stored) : (PHP_SAPI === 'cli' && copy($tmp, $dir . '/' . $stored));
        if (!$moved) {
            throw ValidationException::withMessage('signed_file', t('deliveries.error_upload'));
        }

        return ['file' => $stored, 'name' => mb_substr(basename(str_replace('\\', '/', (string) ($file['name'] ?? $stored))), 0, 255), 'mime' => $mime];
    }

    /**
     * @return array{content: string, mime: string, name: string}|null null s'il n'y a pas de fichier (ou plus sur le disque)
     */
    public static function get(string $dir, ?string $file, ?string $mime, string $name): ?array
    {
        if ($file === null || $file === '' || !isset(self::TYPES[(string) $mime])) {
            return null;
        }
        $path = $dir . '/' . basename($file);
        if (!is_file($path)) {
            return null;
        }

        return ['content' => (string) file_get_contents($path), 'mime' => (string) $mime, 'name' => strtolower($name) . '.' . self::TYPES[(string) $mime]];
    }

    public static function remove(string $dir, ?string $file): void
    {
        if ($file !== null && $file !== '') {
            @unlink($dir . '/' . basename($file));
        }
    }
}
