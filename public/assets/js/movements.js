/*
 * Journal des mouvements : un clic sur une ligne ouvre la fenêtre de détail du mouvement (JEK.openSheet, app.js),
 * avec « Voir plus de détails » (bon de stock du mouvement, sinon fiche de l'article), Excel et PDF.
 * Le stock par dépôt et les derniers mouvements de l'article sont chargés à l'ouverture (/products/{id}/summary).
 */
(function ($, Core, Tables) {
  'use strict';
  var table = document.querySelector('table[data-table="movements"]');
  if (!$ || !Core || !Tables || !window.JEK || !table) return;

  var t = window.JEK.t;
  var locale = window.JEK.locale;
  var can = (window.JEK.config && window.JEK.config.can) || {};
  var parts = window.JEK.sheetParts;
  var qty = function (v, unit) { return Tables.qty(v, locale) + (unit ? ' ' + unit : ''); };
  var TONES = { 'in': 'success', out: 'warning', transfer: 'info', adjust: 'neutral', downgrade: 'danger', restore: 'info' };

  function movementSheet(row, productHref) {
    var swap = row.type === 'downgrade' || row.type === 'restore';
    var stateLabel = t('stock_state.' + (row.state || 'good'));
    var tiles = [
      [t('js.balance_before'), qty(row.balance_before, row.unit)],
      [t('fields.quantity'), Tables.signedQty(row, locale) + ' ' + row.unit, { 'in': 'success', out: 'warning', downgrade: 'danger' }[row.type] || ''],
      [t('js.balance_after'), qty(row.balance_after, row.unit)],
      [t('fields.state'), stateLabel, row.state === 'bad' ? 'danger' : '']
    ];
    var facts = [
      [t('fields.reference'), row.reference],
      [t('fields.moved_on'), Core.formatDate(row.moved_on, locale)],
      [t('fields.type'), t('movement_type.' + row.type)],
      [t('fields.reason'), row.reason ? t('movement_reason.' + row.reason) : '—'],
      [t('fields.product_id'), row.sku + ' — ' + row.product_name],
      [row.to_warehouse_name ? t('js.mv_from') : t('fields.warehouse_id'), row.warehouse_name]
    ];
    if (row.to_warehouse_name) facts.push([t('fields.to_warehouse_id'), row.to_warehouse_name]);
    if (row.supplier_name) facts.push([t('fields.supplier_id'), row.supplier_name]);
    if (can.costs && row.unit_cost !== null && row.unit_cost !== undefined) facts.push([t('fields.unit_cost'), Core.formatMoney(row.unit_cost, locale) + (row.cost_amount !== null && row.cost_amount !== undefined ? ' (' + Core.formatCurrency(row.cost_amount, row.cost_currency, locale) + ')' : '')]);
    facts.push(
      [t('js.mv_voucher'), row.voucher_reference || '—'],
      [t('fields.document'), row.document || '—'],
      [t('fields.notes'), row.notes || '—'],
      [t('js.user'), row.user_name || '—'],
      [t('fields.created_at'), Core.formatDate(row.created_at, locale, true)]
    );
    if (swap) facts.splice(3, 0, [t('js.mv_state_change'), row.type === 'downgrade' ? t('js.mv_good_to_bad') : t('js.mv_bad_to_good')]);

    var href = row.voucher_id ? Core.fillUrl(table.dataset.voucherUrl, { id: row.voucher_id }) : productHref;
    var detail = null;

    window.JEK.openSheet({
      icon: 'arrow-left-right', title: row.reference, wide: true, href: href,
      sub: row.product_name + ' · ' + Core.formatDate(row.moved_on, locale),
      badge: Core.badge(TONES[row.type], t('movement_type.' + row.type)),
      body: parts.tiles(tiles) + parts.section(t('js.mv_sheet_movement'), parts.facts(facts))
        + '<div data-sheet-detail><p class="muted sheet-loading">' + Core.escapeHtml(t('js.loading')) + '</p></div>',
      onOpen: function (popup) {
        $.getJSON(Core.fillUrl(table.dataset.summaryUrl, { id: row.product_id })).done(function (json) {
          detail = json;
          var zone = popup.querySelector('[data-sheet-detail]');
          if (!zone) return;
          var w = warehouses(json, row.unit);
          var m = history(json, row);
          zone.innerHTML = parts.section(t('js.mv_sheet_stock_now'), parts.table(w[0], w[1], w[2]))
            + parts.section(t('js.mv_sheet_history'), parts.table(m[0], m[1], m[2]));
        });
      },
      sheet: function () {
        var sections = [
          { title: t('js.mv_sheet_movement'), facts: tiles.map(function (x) { return [x[0], x[1]]; }).concat(facts) }
        ];
        if (detail) {
          var w = warehouses(detail, row.unit);
          var m = history(detail, row);
          sections.push({ title: t('js.mv_sheet_stock_now'), headers: w[0], rows: w[1] }, { title: t('js.mv_sheet_history'), headers: m[0], rows: m[1] });
        }
        return { title: t('js.mv_sheet_title') + ' ' + row.reference, subtitle: row.sku + ' — ' + row.product_name, sections: sections };
      }
    });
  }

  /** Stock actuel de l'article, par dépôt. */
  function warehouses(json, unit) {
    return [[t('fields.warehouse_id'), t('stock_state.good'), t('js.reserved'), t('stock_state.bad')],
      json.levels.map(function (l) { return [l.warehouse_name, qty(l.quantity, unit), qty(l.reserved_quantity, unit), qty(l.bad_quantity, unit)]; }),
      [false, true, true, true]];
  }

  /** Derniers mouvements de l'article ; celui de la fenêtre est repéré par « ● ». */
  function history(json, current) {
    return [[t('js.date'), t('fields.reference'), t('fields.type'), t('fields.quantity'), t('js.balance_after')],
      json.movements.map(function (m) {
        return [Core.formatDate(m.moved_on, locale), (String(m.id) === String(current.id) ? '● ' : '') + m.reference, t('movement_type.' + m.type),
          Tables.signedQty(m, locale) + ' ' + current.unit, qty(m.balance_after, current.unit)];
      }),
      [false, false, false, true, true]];
  }

  window.JEK.rowModals.movements = movementSheet;
})(window.jQuery, window.JEKCore, window.JEKTables);
