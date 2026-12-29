<?php
/**
 * Saisie d'une réservation, sur le modèle d'un document commercial : en-tête (client, dépôt, dates), grille d'articles
 * (quantité, prix, remise, TVA de l'article), totaux (remise, TVA, acompte). js/reservation.js ajoute les lignes et calcule en direct ;
 * le serveur refait tous les contrôles à l'enregistrement.
 *
 * @var list<array> $customers  @var list<array> $products  @var list<array> $warehouses
 * @var int|string|null $customerId  @var int|null $productId  @var int|string|null $warehouseId
 * @var array $lines lignes à réafficher [idArticle => [quantity, unit_price, discount]]
 */
$view->share('pageScripts', ['js/smart-select.js', 'js/currency.js', 'js/reservation.js']);
// Le sélecteur d'articles (js/reservation.js) cherche par nom, référence ou code-barres et montre le stock du dépôt choisi.
$warehouseId = $warehouseId ?: ($warehouses[0]['id'] ?? null);
$err = static fn (string $name): string => field_error($name) ? '<span class="error">' . e(field_error($name)) . '</span>' : '';
$today = date('Y-m-d');
// Article proposé depuis sa fiche : première ligne, quantité à saisir.
if ($lines === [] && $productId !== null) {
    $lines = [$productId => ['quantity' => '', 'unit_price' => '', 'discount' => '']];
}
$initial = [];
foreach ($lines as $id => $line) {
    if (is_array($line)) {
        $initial[] = ['id' => (int) $id, 'quantity' => (string) ($line['quantity'] ?? ''), 'unit_price' => (string) ($line['unit_price'] ?? ''), 'price_currency' => (string) ($line['price_currency'] ?? ''), 'discount' => (string) ($line['discount'] ?? '')];
    }
}
?>
<div class="page-header">
    <div class="page-title">
        <span class="page-title__icon"><i data-lucide="bookmark-check"></i></span>
        <div><h1><?= e(t('reservations.new')) ?></h1><div class="page-title__meta"><span><?= e(t('reservations.new_intro')) ?></span></div></div>
    </div>
</div>

<?php if ($customers === [] || $products === []): ?>
    <section class="card"><p class="empty">
        <?= e(t($customers === [] ? 'reservations.no_customer' : 'movements.no_product')) ?>
        <a href="<?= e(url($customers === [] ? '/customers/create' : '/products/create')) ?>"><?= e(t($customers === [] ? 'customers.new' : 'products.new')) ?></a>
    </p></section>
<?php else: ?>
<form method="post" action="<?= e(url('/reservations')) ?>" class="sd" autocomplete="off" data-fx-pay data-reservation-form data-confirm-kind="create">
    <?= csrf_field() ?>
    <section class="card sd-head">
        <div class="sd-head__fields">
            <div class="field sd-head__wide">
                <label for="res-customer" class="required"><?= e(t('fields.customer_id')) ?></label>
                <select id="res-customer" name="customer_id" class="input" required data-smart data-smart-placeholder="<?= e(t('reservations.customer_placeholder')) ?>" data-smart-empty="<?= e(t('js.no_result')) ?>">
                    <option value=""></option>
                    <?php foreach ($customers as $c): ?>
                        <option value="<?= e($c['id']) ?>" data-hint="<?= e($c['phone']) ?>"<?= (string) $customerId === (string) $c['id'] ? ' selected' : '' ?>><?= e($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= $err('customer_id') ?>
            </div>
            <div class="field">
                <label for="res-ref"><?= e(t('fields.customer_ref')) ?></label>
                <input id="res-ref" name="customer_ref" class="input" maxlength="60" value="<?= e(old('customer_ref')) ?>">
                <?= $err('customer_ref') ?>
            </div>
            <div class="field">
                <label for="res-warehouse" class="required"><?= e(t('fields.warehouse_id')) ?></label>
                <select id="res-warehouse" name="warehouse_id" class="input" required data-res-warehouse>
                    <?php foreach ($warehouses as $w): ?>
                        <option value="<?= e($w['id']) ?>"<?= (string) $warehouseId === (string) $w['id'] ? ' selected' : '' ?>><?= e($w['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <?= $err('warehouse_id') ?>
            </div>
            <div class="field">
                <label for="res-date" class="required"><?= e(t('fields.reserved_on')) ?></label>
                <input id="res-date" type="date" name="reserved_on" class="input" required value="<?= e(old('reserved_on', $today)) ?>" max="<?= e($today) ?>">
                <?= $err('reserved_on') ?>
            </div>
            <div class="field">
                <label for="res-due"><?= e(t('fields.due_on')) ?></label>
                <input id="res-due" type="date" name="due_on" class="input" value="<?= e(old('due_on')) ?>">
                <?= $err('due_on') ?>
            </div>
        </div>
    </section>

    <section class="card sd-lines">
        <div class="sd-lines__bar">
            <h2><i data-lucide="list"></i><?= e(t('reservations.lines')) ?> <span class="badge badge--muted" data-res-count>0</span></h2>
        </div>
        <div class="rp" data-rp>
            <div class="rp__box">
                <i data-lucide="search" class="rp__icon"></i>
                <input id="res-add-smart" class="rp__input" type="search" autocomplete="off" spellcheck="false" role="combobox" aria-expanded="false" aria-controls="rp-list" aria-autocomplete="list"
                       placeholder="<?= e(t('reservations.picker_placeholder')) ?>" aria-label="<?= e(t('reservations.picker_placeholder')) ?>" data-rp-input>
                <label class="rp__toggle"><input type="checkbox" data-rp-instock checked><span><?= e(t('reservations.picker_instock')) ?></span></label>
                <kbd class="rp__kbd" title="<?= e(t('reservations.picker_shortcut')) ?>">/</kbd>
            </div>
            <div class="rp__panel" id="rp-list" role="listbox" hidden data-rp-panel></div>
        </div>
        <?= $err('lines') ?><?= $err('quantity') ?><?= $err('product_id') ?>
        <div class="table-wrap">
            <table class="table sd-table">
                <thead><tr>
                    <th class="sd-table__no">#</th>
                    <th><?= e(t('fields.product_id')) ?></th>
                    <th class="num"><?= e(t('reservations.col_stock')) ?></th>
                    <th class="num"><?= e(t('fields.quantity')) ?></th>
                    <th class="num"><?= e(t('fields.unit_price')) ?></th>
                    <th class="num"><?= e(t('fields.discount')) ?></th>
                    <th class="num"><?= e(t('fields.vat')) ?></th>
                    <th class="num"><?= e(t('reservations.line_total')) ?></th>
                    <th></th>
                </tr></thead>
                <tbody data-res-lines></tbody>
            </table>
        </div>
        <p class="empty sd-lines__empty" data-res-empty><?= e(t('reservations.lines_empty')) ?></p>
    </section>

    <div class="sd-foot">
        <section class="card sd-foot__notes">
            <div class="field">
                <label for="res-notes"><?= e(t('fields.notes')) ?></label>
                <textarea id="res-notes" name="notes" class="input" rows="2" maxlength="255"><?= e(old('notes')) ?></textarea>
                <?= $err('notes') ?>
            </div>
            <div class="sd-deposit">
                <div class="field">
                    <label for="res-deposit"><?= e(t('fields.deposit')) ?></label>
                    <div class="input-group"><input id="res-deposit" name="deposit" class="input" inputmode="decimal" value="<?= e(old('deposit')) ?>" data-res-deposit data-fx-amount><?= $view->partial('partials/currency_unit', ['name' => 'deposit_currency', 'currencies' => $currencies, 'selected' => old('deposit_currency')]) ?></div>
                    <span class="hint" data-fx-hint hidden></span>
                    <?= $view->partial('partials/fx_rates', ['rates' => $rates]) ?>
                    <?= $err('deposit') ?>
                </div>
                <div class="field">
                    <label for="res-method"><?= e(t('fields.payment_method')) ?></label>
                    <select id="res-method" name="deposit_method" class="input">
                        <?php foreach (\App\Domain\Reservation::PAYMENT_METHODS as $method): ?>
                            <option value="<?= e($method) ?>"<?= old('deposit_method') === $method ? ' selected' : '' ?>><?= e(t('payment_method.' . $method)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="field">
                    <label for="res-payref"><?= e(t('fields.payment_reference')) ?></label>
                    <input id="res-payref" name="deposit_reference" class="input" maxlength="60" value="<?= e(old('deposit_reference')) ?>">
                </div>
                <?= $view->partial('partials/fx_change') ?>
                <button type="button" class="btn btn--sm" data-res-pay-all><i data-lucide="hand-coins"></i><?= e(t('reservations.pay_all')) ?></button>
            </div>
            <?php if ($canCredit): ?>
            <label class="check"><input type="checkbox" name="credit" value="1"<?= old('credit') ? ' checked' : '' ?>> <?= e(t('credit.form')) ?></label>
            <?php endif; ?>
        </section>
        <section class="card sd-totals" aria-live="polite">
            <dl>
                <div><dt><?= e(t('invoices.total_gross')) ?></dt><dd data-res-total="gross">—</dd></div>
                <div><dt><?= e(t('invoices.total_discount')) ?></dt><dd data-res-total="discount">—</dd></div>
                <div><dt><?= e(t('invoices.total_net')) ?></dt><dd data-res-total="net">—</dd></div>
                <div><dt><?= e(t('fields.vat')) ?></dt><dd data-res-total="tax">—</dd></div>
                <div class="sd-totals__grand"><dt><?= e(t('invoices.total_ttc')) ?></dt><dd data-res-total="total">—</dd></div>
                <div data-res-native hidden><dt><?= e(t('invoices.native_total')) ?></dt><dd></dd></div>
                <div><dt><?= e(t('fields.deposit')) ?></dt><dd data-res-total="deposit">—</dd></div>
                <div class="sd-totals__due"><dt><?= e(t('invoices.balance')) ?></dt><dd data-res-total="balance">—</dd></div>
            </dl>
            <?= $view->partial('partials/fx_simulation', ['title' => t('fx.customer_total'), 'states' => $currencyStates, 'rates' => $rates, 'due' => 0.0, 'day' => $today, 'selected' => old('deposit_currency', 'USD'), 'choice' => count($currencies) > 1]) ?>
        </section>
    </div>

    <div class="form-actions sd-actions">
        <a class="btn" href="<?= e(url('/reservations')) ?>"><?= e(t('common.cancel')) ?></a>
        <button type="submit" class="btn" name="then" value="again"><i data-lucide="repeat"></i><?= e(t('movements.save_again')) ?></button>
        <button type="submit" class="btn btn--primary"><i data-lucide="save"></i><?= e(t('common.save')) ?></button>
    </div>
</form>
<script type="application/json" id="reservation-data"><?= json_for_html([
    'products' => array_column($products, null, 'id'), 'lines' => $initial,
    'warehouses' => array_column($warehouses, 'name', 'id'), 'currencies' => ['USD', ...$rates->codes()],
    'text' => ['remove' => t('reservations.remove_line'), 'insufficient' => t('reservations.box_insufficient'),
        'available' => t('reservations.picker_available'), 'real' => t('reservations.picker_real'), 'reserved' => t('reservations.picker_reserved'),
        'added' => t('reservations.picker_added'), 'count' => t('reservations.picker_count'), 'none' => t('reservations.picker_none'),
        'none_instock' => t('reservations.picker_none_instock'), 'elsewhere' => t('reservations.picker_elsewhere'), 'out' => t('reservations.picker_out'),
        'hint' => t('reservations.picker_hint'), 'currency' => t('fields.price_currency')],
]) ?></script>
<?php endif; ?>
