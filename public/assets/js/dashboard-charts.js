/*
 * Tableau de bord : graphiques d'analyse (Chart.js), dans le même style que la courbe des mouvements (dashboard.js).
 *  - Santé du stock : anneau en stock / stock bas / rupture / désactivés ; clic = liste des articles filtrée.
 *  - Stock par dépôt : barres horizontales (disponible, réservé, mauvais état) ou valeur ; clic = articles du dépôt.
 *  - Valeur du stock : courbe sur 30 / 90 / 180 jours, reconstituée au coût actuel (coûts visibles seulement).
 *  - Ventes et encaissements : réservé, facturé, encaissé, par jour ou par semaine ; cartes cliquables (montants visibles seulement).
 * Les données viennent de #dashboard-data (DashboardService::charts), déjà filtrées selon les droits.
 */
(function (Core) {
  'use strict';
  var el = document.getElementById('dashboard-data');
  if (!window.Chart || !el || !Core) return;
  var payload = JSON.parse(el.textContent);
  var charts = payload.charts || {};
  var urls = payload.urls || {};
  var t = window.JEK.t;
  var locale = window.JEK.locale;
  var esc = Core.escapeHtml;
  var intl = locale === 'en' ? 'en-GB' : 'fr-FR';

  // ---------------------------------------------------------------- Outils communs
  var C = { accent: Core.COLORS.accent, soft: '#8EA6F5', success: Core.COLORS.success, warning: '#D9822B', danger: Core.COLORS.danger, muted: '#A6A9AE', violet: '#6941C6' };
  var GRID = '#EEF0F3';

  /** Ouvre la fenêtre de détail (même fenêtre que la courbe des mouvements) ; à défaut, la page de la liste. */
  function openDetail(spec) {
    if (window.JEK.drill) window.JEK.drill(spec); else if (spec.page) window.location.href = spec.page;
  }
  /** « le 3 déc. 2026 » ou « du 1 au 7 déc. 2026 ». */
  function periodText(from, to) {
    return from === to ? t('js.drill_on', { day: Core.formatDate(from, locale) })
      : t('js.drill_between', { from: Core.formatDate(from, locale), to: Core.formatDate(to, locale) });
  }
  var productsSpec = function (title, params) {
    return { table: 'products', source: urls.products_data, row: urls.product_row, title: title, params: params,
      page: urls.products + '?' + new URLSearchParams(params).toString(), chips: [] };
  };
  var num = function (v, d) { return Core.formatNumber(v, locale, d || 0); };
  var money = function (v) { return Core.formatMoney(v, locale); };
  // Valeurs du stock : converties une fois pour toutes dans la monnaie choisie, axes compris.
  if (charts.value) charts.value.value = charts.value.value.map(Core.stockValue);
  (charts.warehouses || []).forEach(function (w) { if (w.value) w.value = Core.stockValue(w.value); });
  var stockMoney = function (v) { return Core.formatStockAmount(v, locale); };
  var compactMoney = function (v) {
    var a = Math.abs(v);
    if (a >= 1e6) return Core.formatNumber(v / 1e6, locale, 1) + ' M';
    if (a >= 1e3) return Core.formatNumber(v / 1e3, locale, a >= 1e4 ? 0 : 1) + ' k';
    return Core.formatNumber(v, locale, 0);
  };
  var shortDate = new Intl.DateTimeFormat(intl, { day: 'numeric', month: 'short' });
  var longDate = new Intl.DateTimeFormat(intl, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
  var asDate = function (key) { var p = key.split('-'); return new Date(Number(p[0]), Number(p[1]) - 1, Number(p[2])); };
  var sum = function (list) { return list.reduce(function (s, v) { return s + Number(v); }, 0); };

  function delta(current, previous) {
    if (previous === null || previous === undefined) return { text: '—', tone: 'flat' };
    if (previous <= 0) return current > 0 ? { text: t('demand_trend.new'), tone: 'flat' } : { text: '—', tone: 'flat' };
    var pct = Math.round((current - previous) / previous * 100);
    return { text: (pct > 0 ? '▲ +' : (pct < 0 ? '▼ −' : '')) + Math.abs(pct) + ' %', tone: pct > 0 ? 'up' : (pct < 0 ? 'down' : 'flat') };
  }

  function gradient(chart, color) {
    var area = chart.chartArea;
    if (!area) return 'transparent';
    var g = chart.ctx.createLinearGradient(0, area.top, 0, area.bottom);
    g.addColorStop(0, color + '38');
    g.addColorStop(1, color + '00');
    return g;
  }

  /** Ligne de repère verticale sur le point survolé (courbes). */
  var crosshair = {
    id: 'jekCrosshair',
    afterDatasetsDraw: function (chart) {
      if (chart.config.type !== 'line') return;
      var active = chart.tooltip && chart.tooltip.getActiveElements();
      if (!active || !active.length) return;
      var x = active[0].element.x, ctx = chart.ctx;
      ctx.save();
      ctx.beginPath();
      ctx.moveTo(x, chart.chartArea.top);
      ctx.lineTo(x, chart.chartArea.bottom);
      ctx.lineWidth = 1;
      ctx.strokeStyle = 'rgba(27,36,48,.25)';
      ctx.setLineDash([3, 3]);
      ctx.stroke();
      ctx.restore();
    }
  };

  /** Infobulle HTML commune : titre, lignes [couleur, libellé, valeur], pied [libellé, valeur], invitation au clic. */
  function htmlTip(card, build) {
    var tip = card.querySelector('[data-tip]');
    return function (context) {
      var model = context.tooltip;
      if (!tip) return;
      if (model.opacity === 0 || !model.dataPoints || !model.dataPoints.length) { tip.hidden = true; return; }
      var c = build(model.dataPoints);
      tip.innerHTML = '<div class="trend-tip__date">' + esc(c.title) + '</div><ul>'
        + c.rows.map(function (r) { return '<li><span class="trend-tip__dot" style="--c:' + r[0] + '"></span>' + esc(r[1]) + '<strong>' + esc(r[2]) + '</strong></li>'; }).join('')
        + '</ul>' + (c.foot ? '<div class="trend-tip__total">' + esc(c.foot[0]) + '<strong>' + esc(c.foot[1]) + '</strong></div>' : '')
        + (c.hint ? '<div class="trend-tip__hint">' + esc(c.hint) + '</div>' : '');
      tip.hidden = false;
      var box = context.chart.canvas.parentNode.getBoundingClientRect();
      var left = model.caretX + 16;
      if (left + tip.offsetWidth > box.width) left = model.caretX - tip.offsetWidth - 16;
      tip.style.left = Math.max(0, left) + 'px';
      tip.style.top = Math.max(0, Math.min(model.caretY - tip.offsetHeight / 2, box.height - tip.offsetHeight)) + 'px';
    };
  }

  function hideTipOnLeave(card) {
    var canvas = card.querySelector('canvas'), tip = card.querySelector('[data-tip]');
    if (canvas && tip) canvas.addEventListener('mouseleave', function () { tip.hidden = true; });
  }

  /** Cartes de chiffres clés : { key, label, value, delta, tone, color, toggle (bouton) }. */
  function kpiCards(zone, cards, hidden) {
    zone.innerHTML = cards.map(function (c) {
      var tag = c.toggle ? 'button' : 'div';
      return '<' + tag + (c.toggle ? ' type="button" data-series="' + c.key + '" aria-pressed="' + (!hidden[c.key]) + '"' : '') + ' class="trend-card' + (c.tone ? ' trend-card--' + c.tone : '') + '">'
        + '<span class="trend-card__label">' + (c.color ? '<span class="trend-card__swatch" style="--c:' + c.color + '"></span>' : '') + esc(c.label) + '</span>'
        + '<strong class="trend-card__value">' + esc(c.value) + '</strong>'
        + (c.delta ? '<span class="trend-card__delta trend-card__delta--' + c.delta.tone + '">' + esc(c.delta.text) + (c.deltaNote ? ' <small>' + esc(c.deltaNote) + '</small>' : '') + '</span>' : '')
        + '</' + tag + '>';
    }).join('');
  }

  /** Sélecteur de période d'une carte. */
  function onPeriod(card, callback) {
    card.addEventListener('click', function (e) {
      var b = e.target.closest('[data-days]');
      if (!b) return;
      card.querySelectorAll('[data-days]').forEach(function (x) { x.setAttribute('aria-pressed', String(x === b)); });
      callback(Number(b.dataset.days));
    });
  }

  var lineOptions = function (tooltip, yTick) {
    return {
      maintainAspectRatio: false,
      animation: { duration: 450, easing: 'easeOutCubic' },
      interaction: { mode: 'index', intersect: false },
      layout: { padding: { top: 6, right: 4 } },
      scales: {
        x: { grid: { display: false }, border: { color: '#DDE1E6' }, ticks: { autoSkip: true, maxTicksLimit: 6, maxRotation: 0 } },
        y: { beginAtZero: false, grace: '8%', border: { display: false }, grid: { color: GRID, drawTicks: false }, ticks: { maxTicksLimit: 5, padding: 8, callback: yTick } }
      },
      plugins: { legend: { display: false }, tooltip: { enabled: false, external: tooltip } }
    };
  };

  // ---------------------------------------------------------------- 1. Santé du stock (anneau)
  (function () {
    var card = document.querySelector('[data-chart="health"]');
    var h = charts.health;
    if (!card || !h) return;
    var parts = [
      { key: 'ok', label: t('stock_level.ok'), value: h.ok, color: C.success, params: { level: 'ok' } },
      { key: 'low', label: t('stock_level.low'), value: h.low, color: C.warning, params: { level: 'low' } },
      { key: 'out', label: t('stock_level.out'), value: h.out, color: C.danger, params: { level: 'out' } },
      { key: 'inactive', label: t('stock_level.inactive'), value: h.inactive, color: C.muted, params: { state: 'inactive' } }
    ];
    var total = sum(parts.map(function (p) { return p.value; }));
    var center = card.querySelector('[data-health-center]');
    var link = function (p) { return urls.products + '?' + new URLSearchParams(p.params).toString(); };
    var pct = function (v) { return total > 0 ? Math.round(v / total * 100) : 0; };
    var showCenter = function (p) {
      center.innerHTML = p
        ? '<strong style="color:' + p.color + '">' + esc(num(p.value)) + '</strong><span>' + esc(p.label) + ' · ' + pct(p.value) + ' %</span>'
        : '<strong>' + esc(num(total)) + '</strong><span>' + esc(t('js.dash_items')) + '</span>';
    };
    showCenter(null);

    card.querySelector('[data-health-legend]').innerHTML = parts.map(function (p, i) {
      return '<li><a href="' + esc(link(p)) + '" data-part="' + i + '"><span class="health__dot" style="--c:' + p.color + '"></span>'
        + '<span class="health__label">' + esc(p.label) + '</span><strong>' + esc(num(p.value)) + '</strong>'
        + '<span class="health__bar"><span style="width:' + pct(p.value) + '%;background:' + p.color + '"></span></span>'
        + '<span class="health__pct">' + pct(p.value) + ' %</span></a></li>';
    }).join('');

    var chart = new Chart(card.querySelector('canvas'), {
      type: 'doughnut',
      data: { labels: parts.map(function (p) { return p.label; }), datasets: [{
        data: parts.map(function (p) { return p.value; }), backgroundColor: parts.map(function (p) { return p.color; }),
        borderColor: '#FFFFFF', borderWidth: 3, hoverOffset: 6, borderRadius: 3
      }] },
      options: {
        maintainAspectRatio: false, cutout: '72%', animation: { animateRotate: true, duration: 600 },
        layout: { padding: 6 },
        plugins: { legend: { display: false }, tooltip: { enabled: false } },
        onHover: function (evt, els) {
          evt.native.target.style.cursor = els.length ? 'pointer' : 'default';
          showCenter(els.length ? parts[els[0].index] : null);
        },
        onClick: function (evt, els) { if (els.length) openPart(parts[els[0].index]); }
      }
    });
    // Survol de la légende : la part correspondante s'éclaire dans l'anneau.
    function openPart(p) { openDetail(productsSpec(p.label + ' (' + num(p.value) + ')', p.params)); }
    card.querySelectorAll('[data-part]').forEach(function (a) {
      a.addEventListener('click', function (e) { e.preventDefault(); openPart(parts[Number(a.dataset.part)]); });
      a.addEventListener('mouseenter', function () {
        var i = Number(a.dataset.part);
        chart.setActiveElements([{ datasetIndex: 0, index: i }]);
        chart.update();
        showCenter(parts[i]);
      });
      a.addEventListener('mouseleave', function () { chart.setActiveElements([]); chart.update(); showCenter(null); });
    });
    card.querySelector('canvas').addEventListener('mouseleave', function () { showCenter(null); });
  })();

  // ---------------------------------------------------------------- 2. Stock par dépôt (barres horizontales)
  (function () {
    var card = document.querySelector('[data-chart="warehouses"]');
    var list = charts.warehouses;
    if (!card || !list) return;
    var measure = 'qty';
    var box = card.querySelector('.chart-box');
    box.style.height = Math.max(180, list.length * 46 + 50) + 'px';

    function datasets() {
      if (measure === 'value') {
        return [{ label: t('js.dash_value'), key: 'value', data: list.map(function (w) { return w.value || 0; }), backgroundColor: C.accent, borderRadius: 4, maxBarThickness: 26 }];
      }
      return [
        { label: t('js.dash_free'), key: 'free', data: list.map(function (w) { return Math.max(0, w.good - w.reserved); }), backgroundColor: C.accent },
        { label: t('js.reserved'), key: 'reserved', data: list.map(function (w) { return Math.min(w.reserved, w.good); }), backgroundColor: C.soft },
        { label: t('stock_state.bad'), key: 'bad', data: list.map(function (w) { return w.bad; }), backgroundColor: C.danger }
      ].map(function (d, i, all) {
        return Object.assign(d, { borderRadius: i === all.length - 1 ? { topRight: 4, bottomRight: 4 } : 0, borderSkipped: false, maxBarThickness: 26, borderColor: '#FFFFFF', borderWidth: { right: i < all.length - 1 ? 2 : 0 } });
      });
    }

    var chart = new Chart(card.querySelector('canvas'), {
      type: 'bar',
      data: { labels: list.map(function (w) { return w.name; }), datasets: datasets() },
      options: {
        indexAxis: 'y', maintainAspectRatio: false,
        animation: { duration: 450, easing: 'easeOutCubic' },
        interaction: { mode: 'index', intersect: false, axis: 'y' },
        scales: {
          x: { stacked: true, beginAtZero: true, border: { display: false }, grid: { color: GRID, drawTicks: false },
            ticks: { maxTicksLimit: 5, padding: 6, callback: function (v) { return measure === 'value' ? compactMoney(v) : num(v); } } },
          y: { stacked: true, grid: { display: false }, border: { color: '#DDE1E6' }, ticks: { color: '#1B2430', font: { weight: 500 } } }
        },
        plugins: {
          legend: { position: 'bottom', align: 'start', labels: { usePointStyle: true, pointStyle: 'rectRounded', boxWidth: 8, boxHeight: 8, padding: 14, color: '#1B2430' } },
          tooltip: { enabled: false, external: htmlTip(card, function (points) {
            var w = list[points[0].dataIndex];
            var rows = measure === 'value' ? [[C.accent, t('js.dash_value'), stockMoney(w.value || 0)]]
              : [[C.accent, t('js.dash_free'), num(Math.max(0, w.good - w.reserved), 3)], [C.soft, t('js.reserved'), num(w.reserved, 3)], [C.danger, t('stock_state.bad'), num(w.bad, 3)]];
            return { title: w.name, rows: rows, foot: [t('js.dash_products_in_stock'), num(w.products)], hint: t('js.dash_click_products') };
          }) }
        },
        onHover: function (evt, els) { evt.native.target.style.cursor = els.length ? 'pointer' : 'default'; },
        onClick: function (evt, els) {
          if (!els.length) return;
          var w = list[els[0].index];
          openDetail(productsSpec(t('js.drill_warehouse', { name: w.name }), { warehouse_id: w.id }));
        }
      }
    });
    hideTipOnLeave(card);

    card.addEventListener('click', function (e) {
      var b = e.target.closest('[data-measure]');
      if (!b) return;
      measure = b.dataset.measure;
      card.querySelectorAll('[data-measure]').forEach(function (x) { x.setAttribute('aria-pressed', String(x === b)); });
      chart.data.datasets = datasets();
      chart.options.plugins.legend.display = measure !== 'value';
      chart.update();
    });
  })();

  // ---------------------------------------------------------------- 3. Valeur du stock (courbe)
  (function () {
    var card = document.querySelector('[data-chart="value"]');
    var v = charts.value;
    if (!card || !v) return;
    var days = 90;
    var keys = function () { return v.keys.slice(-days); };
    var values = function () { return v.value.slice(-days); };

    var chart = new Chart(card.querySelector('canvas'), {
      type: 'line',
      data: { labels: keys(), datasets: [{
        label: t('js.dash_value'), data: values(), borderColor: C.accent, borderWidth: 2.25,
        backgroundColor: function (c) { return gradient(c.chart, C.accent); }, fill: true, tension: 0.35, cubicInterpolationMode: 'monotone',
        pointRadius: 0, pointHoverRadius: 5, pointBackgroundColor: '#FFFFFF', pointBorderColor: C.accent, pointBorderWidth: 2, pointHitRadius: 12
      }] },
      plugins: [crosshair],
      options: lineOptions(htmlTip(card, function (points) {
        var i = points[0].dataIndex, list = values();
        var change = list[i] - list[0];
        return { title: longDate.format(asDate(keys()[i])), rows: [[C.accent, t('js.dash_value'), stockMoney(list[i])]],
          foot: [t('js.dash_since_start'), (change >= 0 ? '+' : '−') + stockMoney(Math.abs(change))] };
      }), compactMoney)
    });
    chart.options.onHover = function (evt, els) { evt.native.target.style.cursor = els.length ? 'pointer' : 'default'; };
    // Clic sur un jour : les mouvements qui ont fait varier la valeur ce jour-là.
    chart.options.onClick = function (evt, els) {
      if (!els.length) return;
      var day = keys()[els[0].index];
      openDetail({ table: 'movements', source: urls.movements, row: urls.product, params: { from: day, to: day },
        page: urls.movements_page + '?from=' + day + '&to=' + day, title: t('js.drill_value_day', { day: Core.formatDate(day, locale) }), chips: [] });
    };
    chart.options.scales.x.ticks.callback = function (i) { return shortDate.format(asDate(keys()[i])); };
    hideTipOnLeave(card);

    function refresh() {
      var list = values(), k = keys();
      chart.data.labels = k;
      chart.data.datasets[0].data = list;
      chart.update();
      var first = list[0], last = list[list.length - 1];
      var change = last - first;
      kpiCards(card.querySelector('[data-kpis]'), [
        { label: t('js.dash_value_now'), value: stockMoney(last), delta: delta(last, first), deltaNote: t('js.dash_over_period') },
        { label: t('js.dash_value_change'), value: (change >= 0 ? '+' : '−') + stockMoney(Math.abs(change)), tone: change < 0 ? 'down' : '' },
        { label: t('js.dash_value_high'), value: stockMoney(Math.max.apply(null, list)) },
        { label: t('js.dash_value_low'), value: stockMoney(Math.min.apply(null, list)) }
      ], {});
      card.querySelector('[data-range]').textContent = t('js.dash_trend_range', { from: longDate.format(asDate(k[0])), to: longDate.format(asDate(k[k.length - 1])) });
    }
    onPeriod(card, function (d) { days = d; refresh(); });
    refresh();
  })();

  // ---------------------------------------------------------------- 4. Ventes et encaissements (courbes)
  (function () {
    var card = document.querySelector('[data-chart="sales"]');
    var s = charts.sales;
    if (!card || !s) return;
    var SERIES = [
      { key: 'reserved', label: t('js.dash_reserved'), color: C.accent },
      { key: 'invoiced', label: t('js.dash_invoiced'), color: C.violet, dashed: true },
      { key: 'collected', label: t('js.dash_collected'), color: C.success }
    ];
    var state = { days: 90, hidden: {} };
    var n = s.keys.length;

    /** Points du graphique : par jour jusqu'à 30 jours, par semaine au-delà (lecture plus nette). */
    function buckets() {
      var start = n - state.days, step = state.days > 30 ? 7 : 1, out = [];
      for (var i = start; i < n; i += step) {
        var end = Math.min(n, i + step);
        var b = { from: s.keys[i], to: s.keys[end - 1] };
        SERIES.forEach(function (x) { b[x.key] = sum(s[x.key].slice(i, end)); });
        out.push(b);
      }
      return out;
    }
    var current = buckets();
    var label = function (b) { return b.from === b.to ? shortDate.format(asDate(b.from)) : shortDate.format(asDate(b.from)); };

    function datasets() {
      return SERIES.map(function (x) {
        return {
          label: x.label, data: current.map(function (b) { return b[x.key]; }), hidden: !!state.hidden[x.key],
          borderColor: x.color, borderWidth: x.dashed ? 1.75 : 2.25, borderDash: x.dashed ? [5, 4] : [],
          backgroundColor: function (c) { return x.key === 'collected' ? gradient(c.chart, x.color) : 'transparent'; }, fill: x.key === 'collected',
          tension: 0.35, cubicInterpolationMode: 'monotone', pointRadius: current.length <= 31 && state.days <= 30 ? 0 : 2.5, pointHoverRadius: 5,
          pointBackgroundColor: '#FFFFFF', pointBorderColor: x.color, pointBorderWidth: 2, pointHitRadius: 12
        };
      });
    }

    var opts = lineOptions(htmlTip(card, function (points) {
      var b = current[points[0].dataIndex];
      var title = b.from === b.to ? longDate.format(asDate(b.from)) : t('js.dash_week', { from: shortDate.format(asDate(b.from)), to: shortDate.format(asDate(b.to)) });
      return { title: title, rows: points.map(function (p) { return [p.dataset.borderColor, p.dataset.label, money(p.parsed.y)]; }),
        foot: [t('js.dash_gap'), money(Math.max(0, b.reserved - b.collected))] };
    }), compactMoney);
    opts.scales.y.beginAtZero = true;
    opts.scales.x.ticks.callback = function (i) { return current[i] ? label(current[i]) : ''; };
    opts.onHover = function (evt, els) { evt.native.target.style.cursor = els.length ? 'pointer' : 'default'; };
    /*
     * Clic sur un point : la série la plus proche du pointeur décide du détail.
     * Réservé : réservations de la période ; facturé : factures de la période ; encaissé : factures payées pendant la période.
     */
    opts.onClick = function (evt, els) {
      if (!els.length) return;
      var near = chart.getElementsAtEventForMode(evt.native || evt, 'nearest', { intersect: false }, true)[0] || els[0];
      var b = current[near.index];
      var key = SERIES[near.datasetIndex] ? SERIES[near.datasetIndex].key : 'reserved';
      var when = periodText(b.from, b.to);
      if (key === 'reserved' && urls.reservations) {
        openDetail({ table: 'reservations', source: urls.reservations, row: urls.reservation_row, params: { from: b.from, to: b.to },
          page: urls.reservations_page + '?from=' + b.from + '&to=' + b.to, title: t('js.drill_reserved', { period: when }), chips: [] });
      } else if (key === 'invoiced' && urls.invoices) {
        openDetail({ table: 'invoices', source: urls.invoices, row: urls.invoice_row, params: { from: b.from, to: b.to },
          page: urls.invoices_page + '?from=' + b.from + '&to=' + b.to, title: t('js.drill_invoiced', { period: when }), chips: [] });
      } else if (key === 'collected' && urls.invoices) {
        openDetail({ table: 'invoices', source: urls.invoices, row: urls.invoice_row, params: { paid_from: b.from, paid_to: b.to },
          page: urls.invoices_page, title: t('js.drill_collected', { period: when }), chips: [] });
      }
    };
    var chart = new Chart(card.querySelector('canvas'), { type: 'line', data: { labels: current.map(label), datasets: datasets() }, plugins: [crosshair], options: opts });
    hideTipOnLeave(card);

    function refresh() {
      current = buckets();
      chart.data.labels = current.map(label);
      chart.data.datasets = datasets();
      chart.update();
      var hasPrevious = n >= state.days * 2;
      var cards = SERIES.map(function (x) {
        var now = sum(s[x.key].slice(n - state.days));
        var before = hasPrevious ? sum(s[x.key].slice(n - state.days * 2, n - state.days)) : null;
        return { key: x.key, label: x.label, value: money(now), delta: delta(now, before), color: x.color, toggle: true };
      });
      cards.push({ label: t('js.dash_outstanding'), value: money(s.outstanding), tone: s.outstanding > 0 ? 'warn' : '' });
      kpiCards(card.querySelector('[data-kpis]'), cards, state.hidden);
      var k = s.keys.slice(n - state.days);
      card.querySelector('[data-range]').textContent = t('js.dash_trend_range', { from: longDate.format(asDate(k[0])), to: longDate.format(asDate(k[k.length - 1])) })
        + (state.days > 30 ? ' · ' + t('js.dash_by_week') : '');
    }
    onPeriod(card, function (d) { state.days = d; refresh(); });
    card.addEventListener('click', function (e) {
      var b = e.target.closest('button[data-series]');
      if (!b) return;
      var key = b.dataset.series;
      var visible = SERIES.filter(function (x) { return !state.hidden[x.key]; }).length;
      if (!state.hidden[key] && visible === 1) return;
      state.hidden[key] = !state.hidden[key];
      refresh();
    });
    refresh();
  })();
})(window.JEKCore);
