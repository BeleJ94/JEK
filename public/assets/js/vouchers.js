/*
 * Bons de stock : un clic sur une ligne ouvre la fenêtre de détail du bon (JEK.openSheet, app.js), avec
 * « Voir plus de détails » (page du bon : impression, dépôt du justificatif), Excel et PDF.
 * Les articles du bon sont chargés à l'ouverture (/vouchers/{id}/lines).
 */
(function ($, Core, Tables) {
  'use strict';
  var table = document.querySelector('table[data-table="vouchers"]');
  if (!$ || !Core || !Tables || !window.JEK || !table) return;

  var t = window.JEK.t;
  var locale = window.JEK.locale;
  var parts = window.JEK.sheetParts;
  var qty = function (v, unit) { return Tables.qty(v, locale) + (unit ? ' ' + unit : ''); };
  var TONES = { 'in': 'success', out: 'warning', transfer: 'info', adjust: 'neutral', downgrade: 'danger', restore: 'info' };

  function voucherSheet(row, href) {
    var signed = !!row.signed_at;
    var tiles = [
      [t('js.delivery_items'), String(row.items)],
      [t('js.date'), Core.formatDate(row.moved_on, locale)],
      [t('js.voucher_proof'), t('voucher_state.' + (signed ? 'signed' : 'unsigned')), signed ? 'success' : 'warning']
    ];
    var facts = [
      [t('fields.reference'), row.reference],
      [t('fields.type'), t('voucher_type.' + row.type)],
      [t('fields.reason'), row.reason ? t('movement_reason.' + row.reason) : '—'],
      [row.to_warehouse_name ? t('js.mv_from') : t('fields.warehouse_id'), row.warehouse_name]
    ];
    if (row.to_warehouse_name) facts.push([t('fields.to_warehouse_id'), row.to_warehouse_name]);
    if (row.state === 'bad' && row.type !== 'downgrade' && row.type !== 'restore') facts.push([t('fields.state'), t('stock_state.bad')]);
    if (row.supplier_name) facts.push([t('fields.supplier_id'), row.supplier_name]);
    facts.push(
      [t('fields.document'), row.document || '—'],
      [t('fields.notes'), row.notes || '—'],
      [t('js.user'), row.user_name || '—'],
      [t('fields.created_at'), Core.formatDate(row.created_at, locale, true)]
    );
    var proof = signed ? [
      [t('js.voucher_signed_on'), Core.formatDate(row.signed_at, locale, true)],
      [t('js.voucher_signed_by'), row.signed_by_name || '—'],
      [t('fields.received_by'), row.received_by || '—']
    ] : [[t('js.voucher_proof'), t('voucher_state.unsigned')]];
    var detail = null;

    window.JEK.openSheet({
      icon: 'file-stack', title: row.reference, wide: true, href: href,
      sub: t('voucher_type.' + row.type) + ' · ' + Core.formatDate(row.moved_on, locale),
      badge: Core.badge(TONES[row.type], t('voucher_type.' + row.type)),
      body: parts.tiles(tiles)
        + '<div data-sheet-detail><p class="muted sheet-loading">' + Core.escapeHtml(t('js.loading')) + '</p></div>'
        + parts.section(t('js.voucher_sheet_voucher'), parts.facts(facts))
        + parts.section(t('js.voucher_proof'), parts.facts(proof)),
      onOpen: function (popup) {
        $.getJSON(Core.fillUrl(table.dataset.linesUrl, row)).done(function (json) {
          detail = json;
          var zone = popup.querySelector('[data-sheet-detail]');
          var l = lines(json, row);
          if (zone) zone.innerHTML = parts.section(t('js.voucher_sheet_lines'), parts.table(l[0], l[1], l[2]));
        });
      },
      sheet: function () {
        var sections = [{ title: t('js.voucher_sheet_voucher'), facts: tiles.map(function (x) { return [x[0], x[1]]; }).concat(facts) }];
        if (detail) {
          var l = lines(detail, row);
          sections.push({ title: t('js.voucher_sheet_lines'), headers: l[0], rows: l[1] });
        }
        sections.push({ title: t('js.voucher_proof'), facts: proof });
        return { title: t('voucher_type.' + row.type) + ' ' + row.reference, subtitle: Core.formatDate(row.moved_on, locale) + ' · ' + row.warehouse_name, sections: sections };
      }
    });
  }

  /** Articles du bon ; coût et montant seulement sur un bon d'entrée, pour ceux qui voient les coûts. */
  function lines(json, voucher) {
    var costs = !!json.costs;
    var headers = [t('fields.product_id'), t('fields.quantity')];
    if (costs) headers.push(t('fields.unit_cost'), t('js.voucher_amount'));
    var rows = json.lines.map(function (m) {
      var r = [m.sku + ' — ' + m.product_name, Tables.signedQty({ type: voucher.type, quantity: m.quantity }, locale) + ' ' + m.unit];
      if (costs) {
        r.push(m.unit_cost === null ? '—' : Core.formatMoney(m.unit_cost, locale) + (m.cost_amount !== null && m.cost_amount !== undefined ? ' (' + Core.formatCurrency(m.cost_amount, m.cost_currency, locale) + ')' : ''),
          m.unit_cost === null ? '—' : Core.formatMoney(Number(m.unit_cost) * Number(m.quantity), locale));
      }
      return r;
    });
    return [headers, rows, headers.map(function (h, i) { return i > 0; })];
  }

  window.JEK.rowModals.vouchers = voucherSheet;
})(window.jQuery, window.JEKCore, window.JEKTables);
