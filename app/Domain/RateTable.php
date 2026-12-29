<?php

declare(strict_types=1);

namespace App\Domain;

/** Taux de change connus, du plus récent au plus ancien : le taux d'un jour est le dernier saisi à cette date ou avant. */
final class RateTable
{
    /** @param array<string, list<array{0: string, 1: float}>> $rates monnaie => [[date, taux], …] */
    public function __construct(private readonly array $rates)
    {
    }

    /** Taux en vigueur ce jour-là, tel qu'on le dit ; null si aucun n'était encore saisi. */
    public function rate(string $code, string $day): ?float
    {
        foreach ($this->rates[$code] ?? [] as [$from, $rate]) {
            if ($from <= $day) {
                return $rate;
            }
        }

        return null;
    }

    /** Date de saisie du taux en vigueur ce jour-là. */
    public function since(string $code, string $day): ?string
    {
        foreach ($this->rates[$code] ?? [] as [$from]) {
            if ($from <= $day) {
                return $from;
            }
        }

        return null;
    }

    /** Dollars pour une unité, pour évaluer un solde. Avant le premier taux connu, c'est ce premier taux qui sert. */
    public function factor(string $code, string $day): float
    {
        if ($code === Currency::REFERENCE) {
            return 1.0;
        }
        $known = $this->rates[$code] ?? [];
        $rate = $this->rate($code, $day) ?? ($known === [] ? null : end($known)[1]);

        return $rate === null ? 0.0 : 1 / Currency::perUsd($code, $rate);
    }

    /** Valeur en dollars d'une somme, au taux de ce jour. */
    public function usd(string $code, float $amount, string $day): float
    {
        return round($amount * $this->factor($code, $day), 2);
    }

    /** @return list<string> monnaies étrangères qui ont un taux */
    public function codes(): array
    {
        return array_keys(array_filter($this->rates));
    }

    /** Pour les formulaires (js/currency.js). @return array<string, array> */
    public function forPage(): array
    {
        $out = [];
        foreach ($this->codes() as $code) {
            $out[$code] = ['perUsd' => Currency::FOREIGN[$code]['perUsd'], 'rates' => $this->rates[$code]];
        }

        return $out;
    }
}
