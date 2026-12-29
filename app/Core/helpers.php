<?php

declare(strict_types=1);

use App\Core\Csrf;
use App\Core\I18n;
use App\Core\Url;

/**
 * Échappe une valeur pour une sortie HTML (texte ou attribut).
 * À utiliser pour TOUTE donnée affichée dans une vue.
 */
function e(mixed $value): string
{
    if ($value === null) {
        return '';
    }
    if (is_bool($value)) {
        $value = $value ? '1' : '0';
    }
    if ($value instanceof BackedEnum) {
        $value = $value->value;
    }

    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

/** Traduction via le catalogue i18n courant (non échappée : passer par e()). */
function t(string $key, array $params = []): string
{
    return I18n::current()->get($key, $params);
}

/** URL absolue depuis la racine de l'application (gère un sous-répertoire). */
function url(string $path = '/', array $query = []): string
{
    return Url::to($path, $query);
}

function asset(string $path): string
{
    return Url::asset($path);
}

function csrf_field(): string
{
    return '<input type="hidden" name="_csrf" value="' . e(Csrf::current()->token()) . '">';
}

function csrf_token(): string
{
    return Csrf::current()->token();
}

/** Encode des données pour un bloc <script type="application/json"> sans risque d'injection. */
function json_for_html(mixed $data): string
{
    return json_encode(
        $data,
        JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
    );
}

function format_date(?string $value, bool $withTime = false): string
{
    if ($value === null || $value === '') {
        return '';
    }
    $ts = strtotime($value);
    if ($ts === false) {
        return '';
    }
    $format = I18n::current()->locale() === 'en'
        ? ($withTime ? 'Y-m-d H:i' : 'Y-m-d')
        : ($withTime ? 'd/m/Y H:i' : 'd/m/Y');

    return date($format, $ts);
}

/** Valeur à réafficher dans un champ : saisie précédente (après erreur) sinon valeur courante. */
function old(string $field, mixed $default = null): mixed
{
    return \App\Core\FormState::hasOld() ? \App\Core\FormState::old($field) : $default;
}

/** Message d'erreur de validation d'un champ, déjà traduit (non échappé). */
function field_error(string $field): ?string
{
    return \App\Core\FormState::error($field);
}

/** Libellé d'un statut / d'une énumération via le catalogue i18n. */
function label(string $group, ?string $value): string
{
    return $value === null || $value === '' ? '' : t($group . '.' . $value);
}

/**
 * Pastille d'état. $tone : success | danger | info | warning | muted | neutral (couleurs de la charte).
 */
function badge(string $tone, string $text): string
{
    return '<span class="badge badge--' . e($tone) . '">' . e($text) . '</span>';
}

/** Attribut aria-current pour la navigation. */
function nav_current(string $currentPath, string $prefix): string
{
    $active = $prefix === '/' ? $currentPath === '/' : ($currentPath === $prefix || str_starts_with($currentPath, $prefix . '/'));

    return $active ? ' aria-current="page"' : '';
}

function format_number(mixed $value, int $decimals = 0): string
{
    if ($value === null || $value === '') {
        return '';
    }
    $fr = I18n::current()->locale() !== 'en';

    return number_format((float) $value, $decimals, $fr ? ',' : '.', $fr ? "\u{202F}" : ',');
}

/** Symbole de la devise de l'application (APP_CURRENCY, USD par défaut). */
/** Code ISO de la devise de l'application (APP_CURRENCY, USD par défaut). */
function currency_code(): string
{
    return strtoupper((string) \App\Core\Env::get('APP_CURRENCY', 'USD'));
}

function currency_symbol(): string
{
    $code = currency_code();

    return ['USD' => '$', 'EUR' => '€', 'CDF' => 'FC', 'ZAR' => 'R'][$code] ?? $code;
}

/** Montant formaté dans la devise de l'application. */
function format_money(mixed $value): string
{
    return $value === null || $value === '' ? '' : format_number($value, 2) . ' ' . currency_symbol();
}

/** Montant dans la monnaie d'un compte ou d'un paiement (USD, CDF, EUR). */
function format_currency(mixed $value, ?string $code): string
{
    if ($value === null || $value === '' || $code === null || !isset(\App\Domain\Currency::FOREIGN[$code])) {
        return format_money($value);
    }

    return format_number($value, \App\Domain\Currency::decimals($code)) . ' ' . \App\Domain\Currency::symbol($code);
}

/** Somme reçue et taux appliqué d'un paiement en francs ou en euros : « 28 000 FC · 1 $ = 2 800 FC » ; vide en dollars. */
function payment_currency_note(array $payment): string
{
    $code = (string) ($payment['currency'] ?? '');

    return !isset(\App\Domain\Currency::FOREIGN[$code]) || ($payment['received'] ?? null) === null ? ''
        : format_currency($payment['received'], $code) . ' · ' . \App\Domain\Currency::sentence($code, (float) $payment['rate']);
}

/** Prix unitaire d'une ligne ou d'un article dans la monnaie où il a été fixé : « 500 FC » ou « 4,10 $ ». */
function format_price(array $line, string $usd = 'unit_price'): string
{
    $code = (string) ($line['price_currency'] ?? '');

    return isset(\App\Domain\Currency::FOREIGN[$code]) && ($line['price_amount'] ?? null) !== null
        ? format_currency($line['price_amount'], $code) : format_money($line[$usd] ?? null);
}

/** Taux figé d'une ligne dont le prix est en francs ou en euros : « 1 $ = 2 800 FC » ; vide en dollars. */
function price_rate_note(array $line): string
{
    $code = (string) ($line['price_currency'] ?? '');

    return isset(\App\Domain\Currency::FOREIGN[$code]) && (float) ($line['price_rate'] ?? 0) > 0 ? \App\Domain\Currency::sentence($code, (float) $line['price_rate']) : '';
}

/** Total d'une facture dans la monnaie de ses prix, au taux de la facture ; vide si les prix sont en dollars ou en plusieurs monnaies. */
function price_total(array $lines, float $total): string
{
    $codes = array_unique(array_map(static fn (array $l): string => (string) ($l['price_currency'] ?? 'USD') . '|' . (float) ($l['price_rate'] ?? 0), $lines));
    $first = reset($lines);
    if (count($codes) !== 1 || $total <= 0 || price_rate_note($first) === '') {
        return '';
    }

    return format_currency(\App\Domain\Currency::fromUsd($first['price_currency'], $total, (float) $first['price_rate'], true), $first['price_currency']);
}

/** Nom d'un compte de trésorerie, avec sa monnaie si ce n'est pas le dollar. */
function account_label(array $account): string
{
    $code = (string) ($account['currency'] ?? '');

    return $account['name'] . (isset(\App\Domain\Currency::FOREIGN[$code]) ? ' (' . \App\Domain\Currency::symbol($code) . ')' : '');
}

/** Valeur de stock (en dollars) affichée dans la monnaie choisie par l'utilisateur (App\Services\StockCurrency). */
function format_stock_value(mixed $usd): string
{
    return \App\Services\StockCurrency::current()?->format($usd) ?? format_money($usd);
}

/** Quantité sans décimales inutiles (2,50 → 2,5 ; 3,00 → 3). */
function format_qty(mixed $value): string
{
    $float = (float) $value;
    $decimals = fmod($float, 1.0) === 0.0 ? 0 : (fmod($float * 10, 1.0) === 0.0 ? 1 : 2);

    return format_number($float, $decimals);
}

/**
 * Attribut data-drill : ouvre, au clic, la fenêtre de détail (tableau filtrable + exports Excel / PDF).
 *
 * @param string      $table  définition de tableau (JEKTables) : users, activity…
 * @param string      $source route JSON DataTables (ex. /users/data)
 * @param array       $params filtres imposés
 * @param string|null $page   page complète équivalente (lien « Ouvrir la liste »)
 * @param string|null $row    lien d'une ligne (ex. /users/{id}/edit)
 * @param list<array{label: string, params: array}> $chips filtres rapides proposés dans la fenêtre
 */
function drill(string $table, string $source, string $title, array $params = [], ?string $page = null, ?string $row = null, array $chips = []): string
{
    $params = array_filter($params, static fn ($v) => $v !== null && $v !== '');
    $spec = [
        'table' => $table,
        'source' => url($source),
        'title' => $title,
        'params' => (object) $params,
        'page' => $page !== null ? url($page, $params) : null,
        'row' => $row !== null ? url($row) : null,
        'chips' => $chips,
    ];

    return ' data-drill="' . e(json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) . '"';
}
