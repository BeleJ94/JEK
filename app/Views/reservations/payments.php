<?php
/**
 * Paiements d'une réservation (fiche de la réservation et fiche de la facture) : versements reçus, chacun avec son reçu de caisse et sa facture
 * partielle (PDF dans #documents-pdf) si la facture n'a pas été réglée en une fois, puis saisie d'un
 * versement tant qu'il reste à payer.
 *
 * @var array $r en-tête de la réservation  @var list<array> $payments  @var float $balance  @var bool $canPay  @var int|null $invoiceId
 * @var list<string> $currencies monnaies dans lesquelles le client peut payer  @var array<string, string> $currencyStates  @var \App\Domain\RateTable $rates
 * @var ?string $payUrl autre adresse d'encaissement (facture reçue d'un autre site)
 */
$payUrl ??= null;
$today = date('Y-m-d');
// Une facture confiée à un compte en francs ou en euros se paie dans cette monnaie.
$first = $currencies[0] ?? 'USD';
$amount = rtrim(rtrim(number_format(\App\Domain\Currency::fromUsd($first, $balance, $rates->rate($first, $today), true), 2, '.', ''), '0'), '.');
?>
<?php if ($payments === [] && $canPay): ?>
<?php elseif ($payments === []): ?>
    <p class="muted sd-side__hint"><?= e(t('invoices.no_payment')) ?></p>
<?php else: ?>
    <ul class="sd-pay">
        <?php foreach ($payments as $p): ?>
            <li>
                <span><strong><?= e(format_date($p['paid_on'])) ?></strong><small class="muted"><?= e($p['receipt']) ?></small><small class="muted"><?= e(t('payment_method.' . $p['method'])) ?><?= $p['reference'] ? ' · ' . e($p['reference']) : '' ?></small>
                    <?php if (($note = payment_currency_note($p)) !== ''): ?><small class="muted"><?= e($note) ?></small><?php endif; ?>
                    <?php if ($p['partial'] !== null): ?><small class="muted"><?= e($p['partial']['reference']) ?> · <?= e((float) $p['partial']['balance'] > 0 ? t('partials.left', ['amount' => format_money($p['partial']['balance'])]) : t('invoices.settled')) ?></small><?php endif; ?></span>
                <span class="sd-pay__tools"><strong class="nowrap"><?= e(format_money($p['amount'])) ?></strong><button type="button" class="btn btn--sm" data-doc-pdf="receipt-<?= e($p['id']) ?>" title="<?= e(t('receipts.open')) ?>" aria-label="<?= e(t('receipts.open') . ' ' . $p['receipt']) ?>"><i data-lucide="receipt"></i></button><?php if ($p['partial'] !== null): ?><button type="button" class="btn btn--sm" data-doc-pdf="partial-<?= e($p['id']) ?>" title="<?= e(t('partials.open')) ?>" aria-label="<?= e(t('partials.open') . ' ' . $p['partial']['reference']) ?>"><i data-lucide="file-text"></i></button><?php endif; ?></span>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if ($canPay): ?>
    <form method="post" action="<?= e(url($payUrl ?? '/reservations/' . $r['id'] . '/pay')) ?>" class="sd-payform" autocomplete="off" data-fx-pay data-fx-whole data-fx-due="<?= e(number_format($balance, 2, '.', '')) ?>" data-fx-code="<?= e($first) ?>" data-live data-confirm-title="<?= e(t('reservations.pay')) ?>"
          data-confirm="<?= e(t('reservations.pay_confirm', ['customer' => $r['customer_name']])) ?>">
        <?= csrf_field() ?>
        <?= $view->partial('partials/fx_rates', ['rates' => $rates]) ?>
        <?= $view->partial('partials/fx_simulation', ['states' => $currencyStates, 'rates' => $rates, 'due' => $balance, 'day' => $today, 'selected' => $first, 'choice' => count($currencies) > 1]) ?>
        <?php if ($invoiceId !== null): ?><input type="hidden" name="invoice_id" value="<?= e($invoiceId) ?>"><?php endif; ?>
        <div class="field">
            <label for="pay-amount"><?= e(t('fields.amount')) ?></label>
            <div class="input-group"><input id="pay-amount" name="amount" class="input" inputmode="decimal" required value="<?= e($amount) ?>" data-fx-amount><?php if (count($currencies) > 1): ?>
                <?php /* La monnaie se choisit sur les cases ; la liste, masquée, porte la valeur envoyée. */ ?>
                <select name="currency" data-fx-currency hidden><?php foreach ($currencies as $code): ?><option value="<?= e($code) ?>"><?= e($code) ?></option><?php endforeach; ?></select>
                <?php endif; ?><span class="input-unit" data-fx-unit><?= e(\App\Domain\Currency::symbol($first)) ?></span></div>
            <span class="hint" data-fx-hint hidden></span>
        </div>
        <div class="field">
            <label for="pay-method"><?= e(t('fields.payment_method')) ?></label>
            <select id="pay-method" name="method" class="input">
                <?php foreach (\App\Domain\Reservation::PAYMENT_METHODS as $method): ?><option value="<?= e($method) ?>"><?= e(t('payment_method.' . $method)) ?></option><?php endforeach; ?>
            </select>
        </div>
        <button type="submit" class="btn btn--primary sd-payform__go"><i data-lucide="hand-coins"></i><span><?= e(t('reservations.pay')) ?> <span data-fx-go><?= e(format_currency((float) $amount, $first)) ?></span></span></button>
        <details class="sd-more" id="pay-more">
            <summary><i data-lucide="chevron-right"></i><?= e(t('reservations.pay_more')) ?></summary>
            <div class="sd-more__body">
                <?= $view->partial('partials/fx_change') ?>
                <div class="field">
                    <label for="pay-date"><?= e(t('fields.paid_on')) ?></label>
                    <input id="pay-date" type="date" name="paid_on" class="input" value="<?= e($today) ?>" max="<?= e($today) ?>">
                </div>
                <div class="field">
                    <label for="pay-ref"><?= e(t('fields.payment_reference')) ?></label>
                    <input id="pay-ref" name="reference" class="input" maxlength="60">
                </div>
            </div>
        </details>
    </form>
<?php endif; ?>
