<?php
/**
 * Bons de livraison d'une vente avec leurs actions : aperçu du bon à imprimer, « Faire signer » (fenêtre : imprimer,
 * puis déposer le bon signé) tant qu'il n'est pas signé, puis « Bon signé » (aperçu). Utilisé par les fiches
 * réservation et facture ; les contenus PDF « delivery-ID » sont dans #documents-pdf.
 *
 * @var array $r réservation  @var list<array> $deliveries  @var bool $canDeliver déposer un bon signé
 */
$maxMb = (string) (\App\Services\DeliveryService::MAX_BYTES / 1024 / 1024);
?>
<?php if ($deliveries !== []): ?>
<section class="card sd-lines" id="sd-deliveries">
    <div class="sd-lines__bar"><h2><i data-lucide="truck"></i><?= e(t('deliveries.title')) ?> <span class="badge badge--muted"><?= e(count($deliveries)) ?></span></h2></div>
    <div class="table-wrap">
        <table class="table sd-table">
            <thead><tr><th><?= e(t('fields.reference')) ?></th><th><?= e(t('js.date')) ?></th><th><?= e(t('fields.lines')) ?></th><th><?= e(t('deliveries.signed_note')) ?></th><th class="num"><?= e(t('common.actions')) ?></th></tr></thead>
            <tbody>
            <?php foreach ($deliveries as $d): ?>
                <tr>
                    <td class="nowrap"><a href="<?= e(url('/deliveries/' . $d['id'])) ?>"><strong><?= e($d['reference']) ?></strong></a></td>
                    <td class="nowrap"><?= e(format_date($d['delivered_on'])) ?></td>
                    <td><?= e(implode(' · ', array_map(static fn (array $x): string => $x['product_name'] . ' × ' . format_qty($x['quantity']) . ' ' . $x['unit'], $d['lines']))) ?></td>
                    <td class="nowrap"><?= $d['signed_at'] !== null ? badge('success', t('delivery_state.signed')) . '<span class="cell-id__sub">' . e(format_date($d['signed_at']) . ($d['received_by'] ? ' · ' . $d['received_by'] : '')) . '</span>' : badge('warning', t('delivery_state.unsigned')) ?></td>
                    <td class="num nowrap rs-acts"><div class="rs-acts__in">
                        <button type="button" class="btn btn--sm" data-doc-pdf="delivery-<?= e($d['id']) ?>" title="<?= e(t('reservations.print_note')) ?>"><i data-lucide="printer"></i><?= e(t('reservations.print_note_short')) ?></button>
                        <?php if ($d['signed_at'] !== null): ?>
                            <a class="btn btn--sm" href="<?= e(url('/deliveries/' . $d['id'] . '/signed')) ?>" target="_blank" rel="noopener" data-file-preview data-file-name="<?= e($d['signed_name'] ?? 'bon-signe') ?>" data-file-title="<?= e(t('deliveries.view_signed') . ' · ' . $d['reference']) ?>"><i data-lucide="file-check-2"></i><?= e(t('reservations.view_signed_short')) ?></a>
                        <?php elseif ($canDeliver): ?>
                            <button type="button" class="btn btn--sm btn--primary" data-dialog-open="dlg-sign-<?= e($d['id']) ?>"><i data-lucide="file-signature"></i><?= e(t('reservations.sign_note')) ?></button>
                        <?php endif; ?>
                    </div></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</section>
<?php endif; ?>
<?php if ($canDeliver): foreach ($deliveries as $d): if ($d['signed_at'] !== null) { continue; } ?>
<dialog class="fx-dialog rs-sign" id="dlg-sign-<?= e($d['id']) ?>">
    <div class="fx-dialog__head"><h2><i data-lucide="file-signature"></i><?= e(t('reservations.sign_title', ['reference' => $d['reference']])) ?></h2><button type="button" class="btn btn--sm" data-dialog-close aria-label="<?= e(t('common.cancel')) ?>"><i data-lucide="x"></i></button></div>
    <div class="rs-sign__body">
        <p class="muted"><?= e(t('reservations.sign_intro', ['customer' => $r['customer_name']])) ?></p>
        <div class="rs-sign__step">
            <span class="rs-sign__n">1</span>
            <div><strong><?= e(t('reservations.sign_step1')) ?></strong><small><?= e(t('reservations.sign_step1_hint')) ?></small></div>
            <button type="button" class="btn" data-doc-pdf="delivery-<?= e($d['id']) ?>"><i data-lucide="printer"></i><?= e(t('reservations.print_note')) ?></button>
        </div>
        <form method="post" action="<?= e(url('/deliveries/' . $d['id'] . '/sign')) ?>" enctype="multipart/form-data" class="rs-sign__step rs-sign__step--form" data-live data-no-confirm>
            <?= csrf_field() ?>
            <span class="rs-sign__n">2</span>
            <div class="rs-sign__fields">
                <strong><?= e(t('reservations.sign_step2')) ?></strong><small><?= e(t('deliveries.file_hint', ['max' => $maxMb])) ?></small>
                <label class="rs-drop"><input type="file" name="signed_file" accept=".pdf,.jpg,.jpeg,.png,application/pdf,image/jpeg,image/png" required><i data-lucide="upload"></i><span data-drop-label><?= e(t('deliveries.choose_file')) ?></span></label>
                <input name="received_by" class="input" maxlength="120" placeholder="<?= e(t('deliveries.received_by_placeholder')) ?>" aria-label="<?= e(t('fields.received_by')) ?>">
                <button type="submit" class="btn btn--primary"><i data-lucide="upload"></i><?= e(t('deliveries.upload')) ?></button>
            </div>
        </form>
    </div>
</dialog>
<?php endforeach; endif; ?>
