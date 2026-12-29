<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Monnaies : le dollar est la référence (tous les montants enregistrés) ; les autres servent à afficher un équivalent.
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
