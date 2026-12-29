<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Trésorerie : comptes, types de mouvements et catégories (libellés treasury_kind.*, treasury_type.*, treasury_category.*).
 * Un encaissement client est créé automatiquement à chaque paiement d'une réservation, dans le compte qui correspond
 * à son mode de paiement ; le reste se saisit (dépense, recette, virement interne) ou naît d'une clôture de caisse.
 */
final class Treasury
{
    public const KINDS = ['cash', 'mobile', 'bank'];

    public const IN = 'in';
    public const OUT = 'out';
    public const TRANSFER_IN = 'transfer_in';
    public const TRANSFER_OUT = 'transfer_out';
    public const ADJUST = 'adjust';
    public const TYPES = [self::IN, self::OUT, self::TRANSFER_IN, self::TRANSFER_OUT, self::ADJUST];

    /** Catégories saisissables, par sens. customer_payment est réservée aux paiements des réservations. */
    public const CATEGORIES = [
        self::IN => ['other_income', 'capital', 'loan', 'refund_received'],
        self::OUT => ['supplier_purchase', 'transport', 'salaries', 'rent', 'utilities', 'taxes', 'bank_fees', 'maintenance', 'customer_refund', 'other_expense'],
    ];
    public const CUSTOMER_PAYMENT = 'customer_payment';
    /** Recette « Vente » du formulaire : encaisse une réservation (ReservationService::paySale) et s'enregistre en customer_payment. */
    public const SALE = 'sale';
    /** Nature du compte choisi → mode de paiement de la vente encaissée. */
    public const KIND_METHOD = ['cash' => 'cash', 'mobile' => 'mobile', 'bank' => 'bank'];
    public const TRANSFER = 'transfer';
    public const CASH_DIFFERENCE = 'cash_difference';

    /** Mode de paiement d'une réservation → nature du compte qui reçoit l'argent. */
    public const METHOD_KIND = ['cash' => 'cash', 'mobile' => 'mobile', 'bank' => 'bank', 'cheque' => 'bank', 'other' => 'cash'];

    /** Coupures (billets puis pièces) par devise, de la plus grande à la plus petite : grille du comptage de caisse. */
    public const DENOMINATIONS = [
        'USD' => [100, 50, 20, 10, 5, 2, 1, 0.25, 0.10, 0.05, 0.01],
        'CDF' => [20000, 10000, 5000, 1000, 500, 200, 100, 50, 20, 10, 5, 1],
        'EUR' => [500, 200, 100, 50, 20, 10, 5, 2, 1, 0.50, 0.20, 0.10, 0.05, 0.02, 0.01],
        'ZAR' => [200, 100, 50, 20, 10, 5, 2, 1, 0.50, 0.20, 0.10],
    ];

    /** Échéancier : ponctuelle ou mensuelle (l'échéance suivante est créée au règlement). */
    public const RECURRENCES = ['none', 'monthly'];

    /** Horizons de la position de trésorerie, en jours. */
    public const POSITION_DAYS = [7, 14, 30];

    /** Justificatif d'une dépense : réclamé par l'audit passé ce délai. */
    public const PROOF_GRACE_DAYS = 7;

    /** @return list<string> toutes les catégories, pour les filtres et les rapports */
    public static function allCategories(): array
    {
        return array_values(array_unique(array_merge([self::CUSTOMER_PAYMENT], self::CATEGORIES[self::IN], self::CATEGORIES[self::OUT], [self::TRANSFER, self::CASH_DIFFERENCE])));
    }

    /**
     * Billetage : nombre de billets par coupure → coupures retenues (nombre > 0) et total.
     *
     * @param array<int|string, mixed> $counts
     * @return array{0: array<string, int>, 1: float}
     */
    public static function countDenominations(array $counts, string $currency): array
    {
        $kept = [];
        $total = 0.0;
        foreach (self::denominations($currency) as $value) {
            $n = $counts[self::denominationKey($value)] ?? '';
            $n = is_numeric($n) ? (int) $n : 0;
            if ($n > 0) {
                $kept[self::denominationKey($value)] = $n;
                $total += $value * $n;
            }
        }

        return [$kept, round($total, 2)];
    }

    /** @return list<int|float> coupures de la devise (USD si la devise n'est pas connue) */
    public static function denominations(string $currency): array
    {
        return self::DENOMINATIONS[strtoupper($currency)] ?? self::DENOMINATIONS['USD'];
    }

    /** Clé d'une coupure dans le formulaire et dans le billetage enregistré : « 100 », « 0.25 ». */
    public static function denominationKey(int|float $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2, '.', ''), '0'), '.');
    }

    /** Échéance suivante d'une échéance mensuelle : même jour le mois suivant, ou dernier jour du mois s'il est plus court. */
    public static function nextMonth(string $day): string
    {
        $d = new \DateTimeImmutable($day);
        $next = $d->modify('first day of next month');
        $dayOfMonth = min((int) $d->format('j'), (int) $next->format('t'));

        return $next->setDate((int) $next->format('Y'), (int) $next->format('n'), $dayOfMonth)->format('Y-m-d');
    }

    public static function kindForMethod(string $method): string
    {
        return self::METHOD_KIND[$method] ?? 'cash';
    }

    /** Montant signé d'un mouvement saisi : + pour une entrée, − pour une sortie. */
    public static function signed(string $type, float $amount): float
    {
        $amount = round(abs($amount), 2);

        return in_array($type, [self::OUT, self::TRANSFER_OUT], true) ? -$amount : $amount;
    }

    /** Écart de caisse : compté − attendu (positif = excédent, négatif = manquant). */
    public static function difference(float $expected, float $counted): float
    {
        return round($counted - $expected, 2);
    }
}
