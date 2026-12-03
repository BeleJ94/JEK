<?php

declare(strict_types=1);

namespace App\Domain;

/** Règles du stock (config/app.php, section « stock »). */
final class StockSettings
{
    public function __construct(
        /** true : une sortie peut rendre le stock négatif (saisie en retard des entrées) ; false : elle est refusée. */
        public readonly bool $allowNegative = false,
        /** Taux de taxe (%) proposé sur une nouvelle réservation ; chaque réservation garde le sien. */
        public readonly float $taxRate = 0.0,
    ) {
    }
}
