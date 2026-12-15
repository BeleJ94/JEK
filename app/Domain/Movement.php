<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Types de mouvement de stock, état de la marchandise et motifs admis. Le premier motif d'un type est proposé par défaut.
 *
 * Le stock d'un article dans un dépôt se tient en deux quantités : bon état (vendable) et mauvais état (abîmé, périmé…).
 * Un mouvement touche l'un des deux états ; le déclassement et la remise en état font passer une quantité de l'un à l'autre.
 */
final class Movement
{
    public const IN = 'in';
    public const OUT = 'out';
    public const TRANSFER = 'transfer';
    public const ADJUST = 'adjust';
    /** Déclassement : du bon vers le mauvais état, dans le même dépôt. */
    public const DOWNGRADE = 'downgrade';
    /** Remise en état : du mauvais vers le bon état, dans le même dépôt. */
    public const RESTORE = 'restore';

    public const TYPES = [self::IN, self::OUT, self::TRANSFER, self::ADJUST, self::DOWNGRADE, self::RESTORE];

    public const GOOD = 'good';
    public const BAD = 'bad';
    public const STATES = [self::GOOD, self::BAD];

    public const REASONS = [
        self::IN => ['purchase', 'return', 'production', 'initial', 'other', 'transit'],
        self::OUT => ['sale', 'consumption', 'loss', 'expired', 'supplier_return', 'destruction', 'other', 'transit'],
        self::TRANSFER => ['transfer'],
        self::ADJUST => ['inventory'],
        self::DOWNGRADE => ['damaged', 'expired', 'defect', 'other'],
        self::RESTORE => ['repaired', 'sorting_error', 'other'],
    ];

    /** Motif réservé aux livraisons des réservations : une vente ne se saisit jamais comme mouvement manuel. */
    public const SALE = 'sale';

    /**
     * Motif des mouvements d'un transfert entre sites (App\Services\TransferService) : sortie à l'expédition, entrée à la
     * réception (ou au retour d'une expédition annulée). Jamais saisi à la main.
     */
    public const TRANSIT = 'transit';

    /** Motifs proposés à la saisie manuelle d'un mouvement (sans la vente ni le transit). */
    public static function manualReasons(): array
    {
        return array_map(static fn (array $list): array => array_values(array_diff($list, [self::SALE, self::TRANSIT])), self::REASONS);
    }

    /** Une marchandise en mauvais état ne se vend pas et ne se consomme pas : elle sort en perte, retour ou destruction. */
    public const BAD_OUT_REASONS = ['loss', 'expired', 'supplier_return', 'destruction', 'other', 'transit'];

    /** Permission exigée pour enregistrer un mouvement de ce type. */
    public static function permission(string $type): string
    {
        return $type === self::ADJUST || $type === self::RESTORE ? 'stock.adjust' : 'stock.move';
    }

    /** État enregistré sur le mouvement : un changement d'état porte toujours sur le stock en mauvais état. */
    public static function state(string $type, ?string $requested): string
    {
        if ($type === self::DOWNGRADE || $type === self::RESTORE) {
            return self::BAD;
        }

        return $requested === self::BAD ? self::BAD : self::GOOD;
    }

    /** @return list<string> motifs admis pour ce type et cet état */
    public static function reasonsFor(string $type, string $state = self::GOOD): array
    {
        return $type === self::OUT && $state === self::BAD ? self::BAD_OUT_REASONS : (self::REASONS[$type] ?? []);
    }

    /** @return list<string> tous les motifs, sans doublon */
    public static function reasons(): array
    {
        return array_values(array_unique(array_merge(...array_values(self::REASONS))));
    }

    /**
     * Effet d'un mouvement sur le stock (de l'état qu'il porte) du dépôt consulté : +1 entrée, −1 sortie.
     * Un transfert sort du dépôt d'origine et entre dans le dépôt de destination ; un déclassement augmente le mauvais
     * état, une remise en état le diminue.
     */
    public static function sign(string $type, float $quantity, bool $atDestination = false): float
    {
        return match ($type) {
            self::IN, self::DOWNGRADE => $quantity,
            self::OUT, self::RESTORE => -$quantity,
            self::TRANSFER => $atDestination ? $quantity : -$quantity,
            default => $quantity, // ajustement : écart déjà signé
        };
    }
}
