/*
 * Livraisons : rapport de direction (PDF ou Excel). Chiffres clés, réservations à livrer (prêtes, puis en attente de
 * paiement), quantités à préparer par article, et bons de livraison. Il reprend la recherche et les filtres des deux listes.
 * La construction du rapport est pure (testée sous Node) ; le reste branche les boutons [data-delivery-report].
 */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) module.exports = factory(require('./jek-core.js'));
  else {
    root.JEKDeliveries = factory(root.JEKCore);
    root.JEKDeliveries.bind(root.jQuery, root.JEK);
  }
})(typeof self !== 'undefined' ? self : this, function (Core) {
  'use strict';

  /** « article|quantité|unité » par ligne (ReservationRepository::pendingDatatable). */
  function items(row) {
    return String(row.to_deliver || '').split('\n').filter(Boolean).map(function (line) {
      var parts = line.split('|');
      var unit = parts.pop();
      var quantity = Number(parts.pop());
      return { name: parts.join('|'), quantity: quantity, unit: unit };
    });
  }

  /**
   * @param pending lignes « À livrer »  @param notes bons de livraison, ou null pour le seul rapport « À livrer »
   * @param o { t, locale, today: 'AAAA-MM-JJ' }
   */
  function buildReport(pending, notes, o) {
    var t = o.t;
    var date = function (d) { return d ? Core.formatDate(d, o.locale) : '—'; };
    var day = function (d) { return d ? { text: date(d), value: new Date(String(d).slice(0, 10) + 'T00:00:00Z'), fmt: 'dd/mm/yyyy' } : ''; };
    var qty = function (n) { return { text: Core.formatNumber(n, o.locale), value: n, fmt: '#,##0.###' }; };
    // Seule une date de livraison convenue peut être dépassée ; sans elle, wanted_on est la date de réservation.
    var late = function (r) { return !!r.due_on && String(r.due_on).slice(0, 10) < o.today; };
    var isReady = function (r) { return Number(r.deliverable) === 1; };
    var proof = function (r) { return [r.receipts, r.payment_state !== 'paid' && isReady(r) ? r.credit_reference : null].filter(Boolean).join(', '); };
    var payment = function (r) { return t('payment_state.' + r.payment_state) + (r.payment_state !== 'paid' && isReady(r) ? ' · ' + t('js.credit_allowed') : ''); };
    var sorted = pending.slice().sort(function (a, b) {
      return Number(isReady(b)) - Number(isReady(a)) || Number(late(b)) - Number(late(a)) || String(a.wanted_on).localeCompare(String(b.wanted_on)) || Number(a.id) - Number(b.id);
    });
    var ready = sorted.filter(isReady);
    var waiting = sorted.filter(function (r) { return !isReady(r); });
    var lateCount = sorted.filter(late).length;

    // Par article et dépôt : ce qu'il faut préparer, et ce qui suivra une fois payé.
    var byItem = {};
    sorted.forEach(function (r) {
      items(r).forEach(function (i) {
        var key = [i.name, i.unit, r.warehouse_name].join('\n');
        var line = byItem[key] || (byItem[key] = { name: i.name, unit: i.unit, warehouse: r.warehouse_name, ready: 0, waiting: 0 });
        line[isReady(r) ? 'ready' : 'waiting'] += i.quantity;
      });
    });
    var round = function (n) { return Math.round(n * 1000) / 1000; };
    var products = Object.keys(byItem).map(function (k) { return byItem[k]; }).sort(function (a, b) { return a.name.localeCompare(b.name) || a.warehouse.localeCompare(b.warehouse); });

    var pendingColumns = [
      { title: t('entity.reservation'), width: 88 }, { title: t('fields.due_on'), width: 70 }, { title: t('fields.customer_id'), width: '*' },
      { title: t('js.to_deliver'), width: '*' }, { title: t('fields.warehouse_id'), width: 90 }, { title: t('js.payment'), width: 130 }
    ];
    var pendingRow = function (r) {
      return [
        { text: r.reference, sub: r.invoice_reference || ' ' },
        late(r) ? { text: date(r.due_on), sub: t('js.dr_late'), subTone: 'danger' } : date(r.due_on),
        { text: r.customer_name, sub: r.customer_phone || ' ' },
        { lines: items(r).map(function (i) { return { text: [{ text: Core.formatNumber(i.quantity, o.locale) + ' ' + i.unit, bold: true }, '  ' + i.name] }; }) },
        r.warehouse_name,
        { text: payment(r), sub: proof(r) || ' ' }
      ];
    };
    var productColumns = [
      { title: t('fields.product_id'), width: '*' }, { title: t('fields.warehouse_id'), width: 120 }, { title: t('fields.unit'), width: 60 },
      { title: t('js.dr_qty_ready'), width: 80, right: true }, { title: t('js.dr_qty_waiting'), width: 80, right: true }, { title: t('js.export_total'), width: 80, right: true }
    ];
    var productRows = products.map(function (p) { return [p.name, p.warehouse, p.unit, qty(round(p.ready)), qty(round(p.waiting)), qty(round(p.ready + p.waiting))]; });
    var noteState = function (d) { return { text: t('delivery_state.' + (d.signed_at ? 'signed' : 'unsigned')), tone: d.signed_at ? 'success' : 'warning' }; };

    var report = {
      title: t(notes ? 'js.dr_title' : 'js.dr_title_todo'),
      kpis: [
        [t('js.dr_ready'), String(ready.length), 'success'],
        [t('js.dr_waiting'), String(waiting.length), waiting.length ? 'warning' : null],
        [t('js.dr_late'), String(lateCount), lateCount ? 'danger' : null]
      ],
      sections: [
        { title: t('js.dr_ready') + ' (' + ready.length + ')', note: t('js.dr_ready_note'), empty: t('js.dr_none_ready'), columns: pendingColumns, rows: ready.map(pendingRow) },
        { title: t('js.dr_waiting') + ' (' + waiting.length + ')', note: t('js.dr_waiting_note'), empty: t('js.dr_none_waiting'), columns: pendingColumns, rows: waiting.map(pendingRow) },
        { title: t('js.dr_products'), empty: t('js.dr_none_products'), columns: productColumns, rows: productRows }
      ],
      sheets: [
        // Excel : une ligne par article, pour trier, filtrer et additionner.
        { title: t('js.dr_title_todo'), sheet: t('js.deliver_ready'), empty: t('js.dr_none_products'),
          columns: ['js.delivery', 'entity.reservation', 'entity.invoice', 'fields.due_on', 'js.dr_late', 'fields.customer_id', 'fields.phone', 'fields.product_id', 'fields.quantity', 'fields.unit', 'fields.warehouse_id', 'js.payment', 'js.dr_receipts']
            .map(function (k) { return { title: t(k), right: k === 'fields.quantity' }; }),
          rows: [].concat.apply([], sorted.map(function (r) {
            return items(r).map(function (i) {
              return [{ text: t(isReady(r) ? 'js.dr_ready' : 'js.dr_waiting'), tone: isReady(r) ? 'success' : 'warning' }, r.reference, r.invoice_reference || '', day(r.due_on),
                late(r) ? { text: t('js.dr_late'), tone: 'danger' } : '', r.customer_name, r.customer_phone || '', i.name, qty(i.quantity), i.unit, r.warehouse_name, payment(r), proof(r)];
            });
          })) },
        { title: t('js.dr_products'), sheet: t('js.dr_sheet_products'), empty: t('js.dr_none_products'), columns: productColumns, rows: productRows }
      ]
    };
    if (notes) {
      var unsigned = notes.filter(function (d) { return !d.signed_at; }).length;
      report.kpis.push([t('js.dr_notes'), String(notes.length), null], [t('js.dr_unsigned'), String(unsigned), unsigned ? 'warning' : null]);
      report.sections.push({ title: t('js.dr_notes') + ' (' + notes.length + ')', empty: t('js.dr_none_notes'),
        columns: [{ title: t('fields.reference'), width: 88 }, { title: t('fields.delivered_on'), width: 70 }, { title: t('fields.customer_id'), width: '*' }, { title: t('entity.reservation'), width: 130 },
          { title: t('js.delivery_items'), width: '*' }, { title: t('fields.received_by'), width: 90 }, { title: t('js.delivery_signed'), width: 70 }],
        rows: notes.map(function (d) {
          return [{ text: d.reference, sub: ' ' }, date(d.delivered_on), { text: d.customer_name, sub: d.customer_phone || ' ' }, { text: d.reservation_reference, sub: d.proof || ' ' }, d.articles || '', d.received_by || '—', noteState(d)];
        }) });
      report.sheets.push({ title: t('js.dr_notes'), empty: t('js.dr_none_notes'),
        columns: ['fields.reference', 'fields.delivered_on', 'fields.customer_id', 'fields.phone', 'entity.reservation', 'js.dr_receipts', 'js.delivery_items', 'fields.received_by', 'js.delivery_signed'].map(function (k) { return { title: t(k) }; }),
        rows: notes.map(function (d) {
          return [d.reference, day(d.delivered_on), d.customer_name, d.customer_phone || '', d.reservation_reference, d.proof || '', d.articles || '', d.received_by || '', noteState(d)];
        }) });
    }
    return report;
  }

  function bind($, JEK) {
    if (!$ || !JEK || !JEK.exportReport) return;
    /** Toutes les lignes d'une liste de la page, avec sa recherche, ses filtres et son tri ; liste absente : aucune ligne. */
    var fetchAll = function (name) {
      var $table = $('table[data-table="' + name + '"]');
      if (!$table.length || !$.fn.dataTable.isDataTable($table)) return Promise.resolve({ data: [], recordsFiltered: 0 });
      return Promise.resolve($.getJSON($table.data('source'), $.extend({}, $table.DataTable().ajax.params(), { start: 0, length: -1, draw: 0 })));
    };
    $(document).on('click', '[data-delivery-report]', function () {
      var button = this;
      var all = button.dataset.scope === 'all';
      button.disabled = true;
      Promise.all([fetchAll('to_deliver'), all ? fetchAll('deliveries') : null]).then(function (r) {
        var now = new Date();
        var today = [now.getFullYear(), ('0' + (now.getMonth() + 1)).slice(-2), ('0' + now.getDate()).slice(-2)].join('-');
        var report = buildReport(r[0].data || [], r[1] ? r[1].data || [] : null, { t: JEK.t, locale: JEK.locale, today: today });
        var cut = r.filter(function (x) { return x && x.recordsFiltered > x.data.length; })[0];
        if (cut) report.subtitle = JEK.t('js.export_truncated', { count: cut.data.length });
        // Chaque liste a sa recherche : le document dit à laquelle un filtre s'applique.
        var label = function (name, key) { return JEK.listFilters(name).map(function (f) { return JEK.t(key) + ' — ' + f; }); };
        return JEK.exportReport(report, button.dataset.deliveryReport, label('to_deliver', 'js.deliver_ready').concat(all ? label('deliveries', 'js.dr_notes') : []));
      }).catch(function () { JEK.alertError(); }).then(function () { button.disabled = false; });
    });
  }

  return { buildReport: buildReport, bind: bind };
});
