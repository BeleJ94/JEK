<?php
/**
 * Paiements d'une réservation (fiche de la réservation et fiche de la facture) : versements reçus, chacun avec sa facture
 * partielle (PDF dans #documents-pdf) si la facture n'a pas été réglée en une fois, puis saisie d'un
 * versement tant qu'il reste à payer.
 *
 * @var array $r en-tête de la réservation  @var list<array> $payments  @var float $balance  @var bool $canPay  @var int|null $invoiceId
 * @var list<string> $currencies monnaies dans lesquelles le client peut payer  @var \App\Domain\RateTable $rates
 * @var ?string $payUrl autre adresse d'encaissement (facture reçue d'un autre site)
 */
$payUrl ??= null;
$today = date('Y-m-d');
// Une facture confiée à un compte en francs ou en euros se paie dans cette monnaie.
$first = $currencies[0] ?? 'USD';
$amount = rtrim(rtrim(number_format(\App\Domain\Currency::fromUsd($first, $balance, $rates->rate($first, $today), true), 2, '.', ''), '0'), '.');
?>
<?php if ($payments === []): ?>
    <p class="muted sd-side__hint"><?= e(t('invoices.no_payment')) ?></p>
<?php else: ?>
    <ul class="sd-pay">
        <?php foreach ($payments as $p): ?>
            <li>
                <span><strong><?= e(format_date($p['paid_on'])) ?></strong><small class="muted"><?= e(t('payment_method.' . $p['method'])) ?><?= $p['reference'] ? ' · ' . e($p['reference']) : '' ?></small>
                    <?php if (($note = payment_currency_note($p)) !== ''): ?><small class="muted"><?= e($note) ?></small><?php endif; ?>
                    <?php if ($p['partial'] !== null): ?><small class="muted"><?= e($p['partial']['reference']) ?> · <?= e((float) $p['partial']['balance'] > 0 ? t('partials.left', ['amount' => format_money($p['partial']['balance'])]) : t('invoices.settled')) ?></small><?php endif; ?></span>
                <span class="sd-pay__tools"><strong class="nowrap"><?= e(format_money($p['amount'])) ?></strong><?php if ($p['partial'] !== null): ?><button type="button" class="btn btn--sm" data-doc-pdf="partial-<?= e($p['id']) ?>" title="<?= e(t('partials.open')) ?>" aria-label="<?= e(t('partials.open') . ' ' . $p['partial']['reference']) ?>"><i data-lucide="file-text"></i></button><?php endif; ?></span>
            </li>
        <?php endforeach; ?>
    </ul>
<?php endif; ?>
<?php if ($canPay): ?>
    <form method="post" action="<?= e(url($payUrl ?? '/reservations/' . $r['id'] . '/pay')) ?>" class="sd-payform" data-fx-pay data-fx-due="<?= e(number_format($balance, 2, '.', '')) ?>" data-fx-code="<?= e($first) ?>" data-live data-confirm-title="<?= e(t('reservations.pay')) ?>"
          data-confirm="<?= e(t('reservations.pay_confirm', ['customer' => $r['customer_name']])) ?>">
        <?= csrf_field() ?>
        <?php if ($currencies !== ['USD']): ?><?= $view->partial('partials/fx_rates', ['rates' => $rates]) ?><?php endif; ?>
        <?php if ($invoiceId !== null): ?><input type="hidden" name="invoice_id" value="<?= e($invoiceId) ?>"><?php endif; ?>
        <div class="field">
            <label for="pay-amount"><?= e(t('fields.amount')) ?></label>
            <div class="input-group"><input id="pay-amount" name="amount" class="input" inputmode="decimal" required value="<?= e($amount) ?>" data-fx-amount><?= $view->partial('partials/currency_unit', ['name' => 'currency', 'currencies' => $currencies]) ?></div>
            <span class="hint" data-fx-hint hidden></span>
        </div>
        <div class="field">
            <label for="pay-method"><?= e(t('fields.payment_method')) ?></label>
            <select id="pay-method" name="method" class="input">
                <?php foreach (\App\Domain\Reservation::PAYMENT_METHODS as $method): ?><option value="<?= e($method) ?>"><?= e(t('payment_method.' . $method)) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="field">
            <label for="pay-date"><?= e(t('fields.paid_on')) ?></label>
            <input id="pay-date" type="date" name="paid_on" class="input" value="<?= e($today) ?>" max="<?= e($today) ?>">
        </div>
        <div class="field">
            <label for="pay-ref"><?= e(t('fields.payment_reference')) ?></label>
            <input id="pay-ref" name="reference" class="input" maxlength="60">
        </div>
        <button type="submit" class="btn btn--primary sd-payform__go"><i data-lucide="hand-coins"></i><?= e(t('reservations.pay')) ?></button>
    </form>
<?php endif; ?>
