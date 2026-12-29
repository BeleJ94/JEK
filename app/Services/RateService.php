<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\ValidationException;
use App\Domain\Currency;
use App\Domain\RateTable;
use App\Repositories\ExchangeRateRepository;
use App\Repositories\ProductRepository;

/** Taux de change pour les prix et les coûts saisis en francs ou en euros. */
final class RateService
{
    private ?RateTable $table = null;

    public function __construct(private readonly Database $db, private readonly ExchangeRateRepository $rates, private readonly ProductRepository $products)
    {
    }

    public function table(): RateTable
    {
        return $this->table ??= $this->rates->table();
    }

    /** @return list<string> monnaies proposées pour un prix ou un coût : le dollar, puis celles qui ont un taux */
    public function currencies(): array
    {
        return [Currency::REFERENCE, ...$this->table()->codes()];
    }

    /** Taux d'une monnaie ce jour-là ; null en dollars ; refus s'il n'y en a pas. */
    public function rate(string $currency, string $day, string $field): ?float
    {
        if ($currency === Currency::REFERENCE) {
            return null;
        }

        return $this->table()->rate($currency, $day)
            ?? throw ValidationException::withMessage($field, t('treasury.error_no_rate', ['currency' => Currency::symbol($currency), 'day' => format_date($day)]));
    }

    /**
     * Nouveau taux : les prix de vente fixés dans cette monnaie ne bougent pas, leur équivalent en dollars suit.
     *
     * @return int nombre d'articles dont le prix est dans cette monnaie
     */
    public function add(string $currency, float $rate, string $day, ?int $userId, ?callable $log = null): int
    {
        return $this->db->transaction(function () use ($currency, $rate, $day, $userId, $log): int {
            $id = $this->rates->insert($currency, $rate, $day, $userId);
            $this->table = null;
            $today = $this->table()->rate($currency, date('Y-m-d'));
            $count = $today !== null ? $this->products->refreshPrices($currency, Currency::perUsd($currency, $today)) : 0;
            if ($log !== null) {
                $log($id);
            }

            return $count;
        });
    }
}
