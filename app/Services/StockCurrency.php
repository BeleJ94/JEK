<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Session;
use App\Domain\Currency;
use App\Repositories\ExchangeRateRepository;

/**
 * Monnaie d'affichage des valeurs du stock, choisie par l'utilisateur pour sa session (partials/currency_switch). Les
 * valeurs restent calculées en dollars, puis converties au taux en vigueur. Sans taux saisi, seul le dollar est proposé.
 */
final class StockCurrency
{
    private const KEY = 'stock_currency';
    private static ?self $current = null;

    /** @var array<string, array>|null monnaies qui ont un taux en vigueur */
    private ?array $rates = null;

    public function __construct(private readonly Session $session, private readonly ExchangeRateRepository $repository)
    {
    }

    public static function setCurrent(?self $current): void
    {
        self::$current = $current;
    }

    public static function current(): ?self
    {
        return self::$current;
    }

    /** @return array<string, array> code => taux en vigueur (rate, effective_on) */
    public function rates(): array
    {
        if ($this->rates === null) {
            $this->rates = [];
            // Les taux partent du dollar : sans objet si l'application est réglée sur une autre monnaie.
            foreach (currency_code() === Currency::REFERENCE ? array_keys(Currency::FOREIGN) : [] as $code) {
                $rate = $this->repository->current($code, date('Y-m-d'));
                if ($rate !== null) {
                    $this->rates[$code] = $rate;
                }
            }
        }

        return $this->rates;
    }

    public function select(string $code): void
    {
        $this->session->set(self::KEY, isset($this->rates()[$code]) ? $code : Currency::REFERENCE);
    }

    public function code(): string
    {
        $code = (string) $this->session->get(self::KEY, Currency::REFERENCE);

        return $code !== Currency::REFERENCE && isset($this->rates()[$code]) ? $code : Currency::REFERENCE;
    }

    /** Facteur, symbole et décimales de la monnaie choisie. */
    public function view(): array
    {
        $code = $this->code();
        if ($code === Currency::REFERENCE) {
            return ['factor' => 1.0, 'symbol' => currency_symbol(), 'decimals' => 2, 'note' => ''];
        }

        return ['factor' => Currency::perUsd($code, (float) $this->rates()[$code]['rate']), 'symbol' => Currency::FOREIGN[$code]['symbol'],
            'decimals' => Currency::FOREIGN[$code]['decimals'], 'note' => $this->note()];
    }

    /** « Au taux du 29/12/2026 : 1 $ = 2 800 FC », vide en dollars. */
    public function note(): string
    {
        $code = $this->code();
        if ($code === Currency::REFERENCE) {
            return '';
        }
        $rate = $this->rates()[$code];

        return t('rates.note', ['date' => format_date($rate['effective_on']), 'rate' => Currency::sentence($code, (float) $rate['rate'])]);
    }

    public function format(mixed $usd): string
    {
        if ($usd === null || $usd === '') {
            return '';
        }
        $v = $this->view();

        return format_number((float) $usd * $v['factor'], $v['decimals']) . ' ' . $v['symbol'];
    }
}
