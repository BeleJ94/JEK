/*
 * Page Articles.
 *  1. Panneau « Tendance des ventes » (colonne de droite) : lit /products/demand (classement de App\Domain\Demand) et
 *     affiche, pour la classe choisie, les articles les plus vendus. Il suit la catégorie et le dépôt de la liste.
 *  2. Deux fenêtres de détail, chacune avec « Voir plus de détails », Excel et PDF (JEK.openSheet, app.js) :
 *     - ligne de la liste des articles : fiche de stock (niveaux, stock par dépôt, derniers mouvements) ;
 *     - ligne du panneau : tendance des ventes (12 mois, évolution, classe, couverture).
 */
(function ($, Core, Tables) {
  'use strict';
  if (!$ || !Core || !Tables || !window.JEK) return;

  var t = window.JEK.t;
  var locale = window.JEK.locale;
  var can = (window.JEK.config && window.JEK.config.can) || {};
  var esc = Core.escapeHtml;
  var qty = function (v, unit) { return Tables.qty(v, locale) + (unit ? ' ' + unit : ''); };
  var money = function (v) { return v === null || v === undefined || v === '' ? '—' : Core.formatMoney(v, locale); };
  var today = function () { return Core.formatDate(new Date().toISOString().slice(0, 10), locale); };

  var parts = window.JEK.sheetParts;
  var factsHtml = parts.facts, tilesHtml = parts.tiles, tableHtml = parts.table, section = parts.section;

  // ---------------------------------------------------------------- 1. Fenêtre « fiche de stock » (liste des articles)
  var productsTable = document.querySelector('table[data-table="products"]');

  function productSheet(row, href) {
    var level = Tables.stockLevel(row);
    var available = Math.max(0, Number(row.quantity) - Number(row.reserved_quantity || 0));
    var tiles = [
      [t('stock_state.good'), qty(row.quantity, row.unit), level === 'out' ? 'danger' : (level === 'low' ? 'warning' : '')],
      [t('js.reserved'), qty(row.reserved_quantity || 0, row.unit)],
      [t('js.available'), qty(available, row.unit)],
      [t('stock_state.bad'), qty(row.bad_quantity || 0, row.unit), Number(row.bad_quantity) > 0 ? 'danger' : '']
    ];
    var identity = [
      [t('fields.sku'), row.sku],
      [t('fields.barcode'), row.barcode || '—'],
      [t('fields.category_id'), row.category_name || '—'],
      [t('fields.unit'), row.unit],
    ].concat(can.amounts ? [[t('fields.price'), row.price_amount !== null && row.price_amount !== undefined ? Core.formatCurrency(row.price_amount, row.price_currency, locale) + ' = ' + money(row.price) : money(row.price)]] : []).concat([
      [t('fields.alert_threshold'), Number(row.alert_threshold) > 0 ? qty(row.alert_threshold, row.unit) : '—']
    ]);
    if (can.costs) {
      identity.push([t('fields.cost'), money(row.cost)], [t('js.stock_value'), Core.formatStockValue(row.value, locale)
        + (Number(row.bad_value) > 0 ? ' (' + t('stock_state.good') + ' ' + Core.formatStockValue(row.value - row.bad_value, locale) + ' · ' + t('stock_state.bad') + ' ' + Core.formatStockValue(row.bad_value, locale) + ')' : '')]);
    }
    if (can.amounts) identity.push([t('js.sale_value'), Core.formatStockValue(row.sale_value, locale)]);
    var detail = null; // niveaux et mouvements, chargés à l'ouverture

    window.JEK.openSheet({
      icon: 'package', title: row.name, sub: [row.sku, row.category_name].filter(Boolean).join(' · '), href: href, wide: true,
      badge: Core.badge({ inactive: 'muted', out: 'danger', low: 'warning', ok: 'success' }[level], t('stock_level.' + level)),
      body: tilesHtml(tiles) + section(t('js.sheet_identity'), factsHtml(identity))
        + '<div data-sheet-detail><p class="muted sheet-loading">' + esc(t('js.loading')) + '</p></div>',
      onOpen: function (popup) {
        var url = Core.fillUrl(productsTable.dataset.summaryUrl, row);
        $.getJSON(url).done(function (json) {
          detail = json;
          var zone = popup.querySelector('[data-sheet-detail]');
          if (zone) zone.innerHTML = section(t('js.sheet_by_warehouse'), tableHtml.apply(null, warehouseTable(json, row.unit)))
            + section(t('js.sheet_movements'), json.movements.length ? tableHtml.apply(null, movementTable(json, row.unit)) : '<p class="muted">' + esc(t('js.sheet_no_movement')) + '</p>');
        });
      },
      sheet: function () {
        var sections = [
          { title: t('js.sheet_stock'), facts: tiles.map(function (x) { return [x[0], x[1]]; }) },
          { title: t('js.sheet_identity'), facts: identity.concat([[t('fields.state'), t('stock_level.' + level)]]) }
        ];
        if (detail) {
          var w = warehouseTable(detail, row.unit);
          var m = movementTable(detail, row.unit);
          sections.push({ title: t('js.sheet_by_warehouse'), headers: w[0], rows: w[1] });
          if (m[1].length) sections.push({ title: t('js.sheet_movements'), headers: m[0], rows: m[1] });
        }
        return { title: t('js.sheet_product') + ' — ' + row.name, subtitle: [row.sku, row.category_name].filter(Boolean).join(' · '), sections: sections };
      }
    });
  }

  function warehouseTable(json, unit) {
    return [[t('fields.warehouse_id'), t('stock_state.good'), t('js.reserved'), t('stock_state.bad')],
      json.levels.map(function (l) { return [l.warehouse_name, qty(l.quantity, unit), qty(l.reserved_quantity, unit), qty(l.bad_quantity, unit)]; }),
      [false, true, true, true]];
  }

  function movementTable(json, unit) {
    return [[t('js.date'), t('fields.reference'), t('fields.type'), t('fields.quantity'), t('js.balance_after')],
      json.movements.map(function (m) {
        return [Core.formatDate(m.moved_on, locale), m.reference, t('movement_type.' + m.type), Tables.signedQty(m, locale) + ' ' + unit, qty(m.balance_after, unit)];
      }),
      [false, false, false, true, true]];
  }

  if (productsTable) window.JEK.rowModals.products = productSheet;

  // ---------------------------------------------------------------- 2. Panneau « Tendance des ventes »
  var panel = document.querySelector('[data-demand]');
  if (!panel) return;

  var PREVIEW = 6;
  var state = { cls: 'high', expanded: false, request: null, json: null };
  var list = panel.querySelector('[data-demand-list]');
  var more = panel.querySelector('[data-demand-more]');
  var period = panel.querySelector('[data-demand-period]');
  var mainFilters = document.querySelector('form[data-filters-for="products"]');

  function mainFilter(name) {
    var field = mainFilters && mainFilters.querySelector('[name="' + name + '"]');
    return field ? field.value : '';
  }

  function load() {
    if (state.request) state.request.abort();
    panel.classList.add('is-loading');
    state.request = $.getJSON(panel.dataset.source, {
      draw: 1, start: 0, length: state.expanded ? 200 : PREVIEW,
      period: period.value, demand_class: state.cls,
      category_id: mainFilter('category_id'), warehouse_id: mainFilter('warehouse_id')
    }).done(render).always(function () { panel.classList.remove('is-loading'); });
  }

  function render(json) {
    state.json = json;
    panel.querySelector('[data-demand-mix]').innerHTML = (json.summary || []).map(function (s) {
      return s.share > 0 ? '<span class="trend-mix trend-mix--' + s['class'] + '" style="width:' + s.share + '%" title="'
        + esc(t('demand_class.' + s['class']) + ' : ' + Tables.pct(s.share, locale)) + '"></span>' : '';
    }).join('');
    (json.summary || []).forEach(function (s) {
      var el = panel.querySelector('[data-demand-count="' + s['class'] + '"]');
      if (el) el.textContent = s.count;
    });
    panel.querySelector('[data-demand-period-hint]').textContent = (json.totals && json.totals.period) || '';

    var rows = json.data || [];
    list.innerHTML = rows.length ? rows.map(item).join('') : '<li class="trend-list__empty muted">' + esc(t('js.demand_empty')) + '</li>';

    var total = json.recordsFiltered || 0;
    more.hidden = total <= PREVIEW;
    more.textContent = state.expanded ? t('js.demand_less') : t('js.demand_more', { n: total });
  }

  function item(r, i) {
    var tone = { up: 'up', down: 'down', 'new': 'new' }[r.trend] || 'flat';
    return '<li><a class="trend-item" data-trend-index="' + i + '" href="' + esc(Core.fillUrl(panel.dataset.productUrl, r)) + '">'
      + '<span class="trend-item__rank">' + esc(r.rank) + '</span>'
      + '<span class="trend-item__main"><span class="trend-item__name" title="' + esc(r.name) + '">' + esc(r.name) + '</span>'
      + '<span class="trend-item__sub">' + esc(t('js.demand_sold_line', { qty: Tables.qty(r.sold, locale), unit: r.unit, share: Tables.pct(r.share, locale) })) + '</span></span>'
      + '<span class="trend-item__spark">' + Tables.sparkline(r.months || [], 56, 20) + '</span>'
      + '<span class="trend-item__change trend-item__change--' + tone + '">' + esc(Tables.trendText(r, t, locale)) + '</span>'
      + '</a></li>';
  }

  /** Mois « AAAA-MM » en abrégé : « janv. 26 ». */
  function monthLabel(key) {
    var parts = key.split('-');
    var d = new Date(Number(parts[0]), Number(parts[1]) - 1, 1);
    try { return new Intl.DateTimeFormat(locale === 'en' ? 'en-GB' : 'fr-FR', { month: 'short', year: '2-digit' }).format(d); } catch (e) { return key; }
  }

  /** Histogramme SVG des 12 mois : une barre par mois, la dernière (mois en cours) en couleur pleine. */
  function monthBars(values, months, unit) {
    var max = Math.max.apply(null, values.map(Number).concat([0]));
    var bars = values.map(function (v, i) {
      var h = max > 0 ? Math.max(2, Math.round(Number(v) / max * 100)) : 2;
      return '<div class="month-bars__col" title="' + esc(monthLabel(months[i]) + ' : ' + qty(v, unit)) + '">'
        + '<span class="month-bars__value">' + esc(Number(v) > 0 ? Tables.qty(v, locale) : '') + '</span>'
        + '<span class="month-bars__bar' + (i === values.length - 1 ? ' is-current' : '') + '" style="height:' + h + '%"></span>'
        + '<span class="month-bars__label">' + esc(monthLabel(months[i]).replace(/\s?\d{2}$/, '')) + '</span></div>';
    }).join('');
    return '<div class="month-bars" role="img" aria-label="' + esc(t('js.trend_months')) + '">' + bars + '</div>';
  }

  function trendSheet(r) {
    var json = state.json || {};
    var months = json.months || [];
    var periodText = (json.totals && json.totals.period) || '';
    var tone = { up: 'success', down: 'danger', 'new': 'info' }[r.trend] || '';
    var tiles = [
      [t('js.trend_sold'), qty(r.sold, r.unit)],
      [t('js.trend_previous'), qty(r.previous, r.unit)],
      [t('js.trend_change'), Tables.trendText(r, t, locale), tone],
      [t('js.trend_share'), Tables.pct(r.share, locale)]
    ];
    var facts = [
      [t('js.trend_rank'), String(r.rank)],
      [t('js.trend_class'), t('demand_class.' + r['class'])],
      [t('js.trend_available'), qty(r.available, r.unit)],
      [t('js.trend_cover'), r.cover_days === null ? '—' : t('js.trend_cover_days', { days: r.cover_days })],
      [t('js.trend_period'), periodText]
    ];

    window.JEK.openSheet({
      icon: 'trending-up', title: r.name, sub: [r.sku, r.category_name].filter(Boolean).join(' · '), wide: true,
      href: Core.fillUrl(panel.dataset.productUrl, r),
      badge: Core.badge({ high: 'success', medium: 'warning', low: 'muted' }[r['class']], t('demand_class.' + r['class'])),
      body: tilesHtml(tiles) + section(t('js.trend_months'), monthBars(r.months || [], months, r.unit)) + section(t('js.trend_summary'), factsHtml(facts)),
      sheet: {
        title: t('js.sheet_trend') + ' — ' + r.name,
        subtitle: [r.sku, r.category_name, periodText].filter(Boolean).join(' · '),
        sections: [
          { title: t('js.trend_summary'), facts: tiles.map(function (x) { return [x[0], x[1]]; }).concat(facts) },
          { title: t('js.trend_months'), headers: [t('js.trend_month'), t('fields.quantity')],
            rows: (r.months || []).map(function (v, i) { return [monthLabel(months[i]), qty(v, r.unit)]; }) }
        ]
      }
    });
  }

  panel.addEventListener('click', function (e) {
    var link = e.target.closest('[data-trend-index]');
    if (link) {
      // Ctrl / Cmd / clic milieu : la fiche complète dans un nouvel onglet, comme un lien ordinaire.
      if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) return;
      e.preventDefault();
      var r = state.json && state.json.data[Number(link.dataset.trendIndex)];
      if (r) trendSheet(r);
      return;
    }
    var tab = e.target.closest('[data-demand-class]');
    if (tab) {
      state.cls = tab.dataset.demandClass;
      state.expanded = false;
      panel.querySelectorAll('[data-demand-class]').forEach(function (b) { b.setAttribute('aria-selected', String(b === tab)); });
      load();
    } else if (e.target.closest('[data-demand-more]')) {
      state.expanded = !state.expanded;
      load();
    }
  });
  period.addEventListener('change', load);
  if (mainFilters) {
    $(mainFilters).on('change', '[name="category_id"], [name="warehouse_id"]', load);
  }
  load();
})(window.jQuery, window.JEKCore, window.JEKTables);
