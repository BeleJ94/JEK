<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Domain\Currency;
use App\Repositories\ExchangeRateRepository;
use App\Services\ActivityLogger;
use App\Services\RateService;
use App\Services\StockCurrency;

/** Taux de change (Administration) et choix de la monnaie d'affichage des valeurs du stock. */
final class RateController extends Controller
{
    public function __construct(
        ControllerContext $ctx,
        private readonly ExchangeRateRepository $rates,
        private readonly RateService $service,
        private readonly StockCurrency $currency,
        private readonly ActivityLogger $logger,
    ) {
        parent::__construct($ctx);
    }

    public function index(Request $request): Response
    {
        $list = [];
        foreach (array_keys(Currency::FOREIGN) as $code) {
            $list[$code] = ['current' => $this->rates->current($code, date('Y-m-d')), 'history' => $this->rates->history($code)];
        }

        return $this->render('settings/rates', ['title' => t('nav.settings_rates'), 'rates' => $list]);
    }

    /** Ajoute un taux. Champs : currency, rate (tel qu'on le dit : App\Domain\Currency), effective_on. */
    public function save(Request $request): Response
    {
        $body = $request->body;
        $body['rate'] = preg_replace('/[\s\x{00A0}\x{202F}]+/u', '', (string) ($body['rate'] ?? ''));
        $code = (string) Validator::validate($body, ['currency' => 'required|string|in:' . implode(',', array_keys(Currency::FOREIGN))])['currency'];
        $spec = Currency::FOREIGN[$code];
        $data = Validator::validate($body, ['rate' => "required|numeric|min:{$spec['min']}|max:{$spec['max']}", 'effective_on' => 'required|date']);
        if ($data['effective_on'] > date('Y-m-d')) {
            throw ValidationException::withMessage('effective_on', t('stock.error_future'));
        }
        $before = $this->rates->current($code, $data['effective_on']);
        $rate = round($data['rate'], 6);
        $prices = $this->service->add($code, $rate, $data['effective_on'], $this->user()->id, fn (int $id) => $this->logger->log('update', 'settings', $id,
            ['rate' => $before !== null ? Currency::sentence($code, (float) $before['rate']) : null],
            ['rate' => Currency::sentence($code, $rate), 'effective_on' => $data['effective_on']], t('nav.settings_rates')));

        return $this->saved($request, '/settings/rates', t('rates.saved', ['rate' => Currency::sentence($code, $rate)])
            . ($prices > 0 ? ' ' . t('rates.prices', ['count' => $prices, 'currency' => Currency::symbol($code)]) : ''));
    }

    /** Monnaie d'affichage des valeurs du stock, pour la session. */
    public function select(Request $request): Response
    {
        $this->currency->select((string) $request->string('currency'));
        $back = $request->string('back');

        return Response::redirect($back !== null && str_starts_with($back, '/') && !str_starts_with($back, '//') ? url($back) : url('/'));
    }
}
