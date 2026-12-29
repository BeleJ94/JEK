<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Monnaies : le dollar est la référence (prix, factures, totaux) ; les autres sont celles de certaines caisses et de certains
 * paiements, et servent à afficher un équivalent.
 * Un taux s'écrit comme on le dit : perUsd = true, unités pour 1 dollar (1 $ = 2 800 FC) ; false, dollars pour 1 unité (1 € = 1,08 $).
 */
final class Currency
{
    public const REFERENCE = 'USD';

    /** code => symbole, sens du taux, décimales affichées, taux minimal et maximal acceptés (garde-fou contre une faute de frappe) */
    public const FOREIGN = [
        'CDF' => ['symbol' => 'FC', 'perUsd' => true, 'decimals' => 0, 'min' => 100, 'max' => 100000],
        'EUR' => ['symbol' => '€', 'perUsd' => false, 'decimals' => 2, 'min' => 0.2, 'max' => 5],
    ];

    /** @return list<string> toutes les monnaies, le dollar d'abord */
    public static function codes(): array
    {
        return [self::REFERENCE, ...array_keys(self::FOREIGN)];
    }

    public static function symbol(string $code): string
    {
        return self::FOREIGN[$code]['symbol'] ?? currency_symbol();
    }

    public static function decimals(string $code): int
    {
        return self::FOREIGN[$code]['decimals'] ?? 2;
    }

    /** Montant ramené à ce qui existe dans la monnaie : pas de centimes en francs. */
    public static function round(string $code, float $amount): float
    {
        return round($amount, self::decimals($code));
    }

    /** Équivalent en dollars d'une somme, au taux donné (null en dollars). */
    public static function toUsd(string $code, float $amount, ?float $rate): float
    {
        return round($code === self::REFERENCE || $rate === null ? $amount : $amount / self::perUsd($code, $rate), 2);
    }

    /** Somme dans la monnaie pour un montant en dollars ; $up : arrondie au-dessus, pour couvrir tout le montant. */
    public static function fromUsd(string $code, float $usd, ?float $rate, bool $up = false): float
    {
        if ($code === self::REFERENCE || $rate === null) {
            return round($usd, 2);
        }
        $unit = 10 ** self::decimals($code);
        $scaled = round($usd * self::perUsd($code, $rate) * $unit, 4);

        return ($up ? ceil($scaled) : round($scaled)) / $unit;
    }

    /** Taux réellement appliqué quand on connaît les deux sommes (change), écrit comme on le dit ; null en dollars. */
    public static function applied(string $code, float $amount, float $usd): ?float
    {
        if ($code === self::REFERENCE || $usd <= 0 || $amount <= 0) {
            return null;
        }

        return round(self::FOREIGN[$code]['perUsd'] ? $amount / $usd : $usd / $amount, 6);
    }

    /** Unités de la monnaie pour 1 dollar, d'après le taux tel qu'il est écrit. */
    public static function perUsd(string $code, float $rate): float
    {
        return self::FOREIGN[$code]['perUsd'] ? $rate : 1 / $rate;
    }

    /** « 1 $ = 2 800 FC » ou « 1 € = 1,08 $ ». */
    public static function sentence(string $code, float $rate): string
    {
        $decimals = strlen(rtrim(substr(strrchr(number_format($rate, 6, '.', ''), '.'), 1), '0'));
        $number = format_number($rate, $decimals === 1 ? 2 : $decimals);
        $symbol = self::FOREIGN[$code]['symbol'];

        return self::FOREIGN[$code]['perUsd'] ? "1 $ = $number $symbol" : "1 $symbol = $number $";
    }
}
