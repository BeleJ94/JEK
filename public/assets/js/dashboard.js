/*
 * Tableau de bord : courbe d'évolution des mouvements de stock (Chart.js).
 *  - période 7 / 30 / 90 jours, comparée à la période précédente de même durée (le serveur envoie 180 jours) ;
 *  - une carte par série (entrées, sorties, transferts et inventaires) : total, évolution, clic = afficher / masquer ;
 *  - courbes lissées, aire en dégradé, ligne de repère verticale et infobulle détaillée au survol ;
 *  - moyenne mobile sur 7 jours (facultative) ;
 *  - clic sur un jour : fenêtre de détail des mouvements de ce jour ; « Afficher les données » suit la période.
 */
(function ($, Core) {
  'use strict';
  if (!window.Chart) return;

  var el = document.getElementById('dashboard-data');
  var canvas = document.getElementById('chart-movements');
  var root = document.querySelector('[data-trend-chart]');
  if (!el || !canvas || !root) return;
  var data = JSON.parse(el.textContent);
  var t = window.JEK.t;
  var locale = window.JEK.locale;
  var urls = data.urls || {};
  var daily = data.daily;
  var esc = Core.escapeHtml;
  var intlLocale = locale === 'en' ? 'en-GB' : 'fr-FR';

  var INK = '#1B2430';
  var MUTED = '#5B6573';
  var GRID = '#EEF0F3';
  var SERIES = [
    { key: 'out', label: t('js.series_out'), color: Core.COLORS.accent },
    { key: 'in', label: t('js.series_in'), color: Core.COLORS.success },
    { key: 'other', label: t('js.series_other'), color: '#8D9098', dashed: true }
  ];
  var state = { days: 30, hidden: {}, average: false };

  Chart.defaults.font.family = '"IBM Plex Sans", system-ui, sans-serif';
  Chart.defaults.font.size = 12;
  Chart.defaults.color = MUTED;

  // ---------------------------------------------------------------- Données de la période
  var n = daily.keys.length;
  function range(days, offset) { return [Math.max(0, n - days * (offset + 1)), n - days * offset]; }
  function sum(list) { return list.reduce(function (s, v) { return s + Number(v); }, 0); }
  function slice(key, days, offset) { var r = range(days, offset); return daily[key].slice(r[0], r[1]); }
  function totals(i) { return SERIES.reduce(function (s, x) { return s + Number(daily[x.key][i]); }, 0); }

  /** Moyenne mobile du total sur 7 jours, calculée avec les jours qui précèdent la période. */
  function movingAverage(days) {
    var r = range(days, 0);
    var out = [];
    for (var i = r[0]; i < r[1]; i++) {
      var from = Math.max(0, i - 6), acc = 0;
      for (var j = from; j <= i; j++) acc += totals(j);
      out.push(Math.round(acc / (i - from + 1) * 10) / 10);
    }
    return out;
  }

  var dayFormat = new Intl.DateTimeFormat(intlLocale, { day: 'numeric', month: 'short' });
  var longFormat = new Intl.DateTimeFormat(intlLocale, { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' });
  function asDate(key) { var p = key.split('-'); return new Date(Number(p[0]), Number(p[1]) - 1, Number(p[2])); }
  function num(v) { return Core.formatNumber(v, locale, 0); }

  function delta(current, previous) {
    if (previous <= 0) return current > 0 ? { text: t('demand_trend.new'), tone: 'flat' } : { text: '—', tone: 'flat' };
    var pct = Math.round((current - previous) / previous * 100);
    return { text: (pct > 0 ? '▲ +' : (pct < 0 ? '▼ −' : '')) + Math.abs(pct) + ' %', tone: pct > 0 ? 'up' : (pct < 0 ? 'down' : 'flat') };
  }

  // ---------------------------------------------------------------- Cartes des séries (légende interactive)
  var seriesZone = root.querySelector('[data-trend-series]');
  function renderSeries() {
    var all = { now: 0, before: 0 };
    var cards = SERIES.map(function (s) {
      var now = sum(slice(s.key, state.days, 0));
      var before = sum(slice(s.key, state.days, 1));
      all.now += now; all.before += before;
      var d = delta(now, before);
      return '<button type="button" class="trend-card" data-series="' + s.key + '" aria-pressed="' + (!state.hidden[s.key]) + '">'
        + '<span class="trend-card__label"><span class="trend-card__swatch' + (s.dashed ? ' is-dashed' : '') + '" style="--c:' + s.color + '"></span>' + esc(s.label) + '</span>'
        + '<strong class="trend-card__value">' + esc(num(now)) + '</strong>'
        + '<span class="trend-card__delta trend-card__delta--' + d.tone + '">' + esc(d.text) + '</span></button>';
    });
    var d = delta(all.now, all.before);
    seriesZone.innerHTML = '<div class="trend-card trend-card--total"><span class="trend-card__label">' + esc(t('js.dash_trend_total')) + '</span>'
      + '<strong class="trend-card__value">' + esc(num(all.now)) + '</strong>'
      + '<span class="trend-card__delta trend-card__delta--' + d.tone + '" title="' + esc(t('js.dash_trend_vs_previous')) + '">' + esc(d.text) + ' <small>' + esc(t('js.dash_trend_vs_previous_short')) + '</small></span></div>'
      + cards.join('');
  }

  // ---------------------------------------------------------------- Graphique
  function gradient(ctx, area, color) {
    var g = ctx.createLinearGradient(0, area.top, 0, area.bottom);
    g.addColorStop(0, color + '33');
    g.addColorStop(1, color + '00');
    return g;
  }

  /** Ligne de repère verticale sur le jour survolé. */
  var crosshair = {
    id: 'crosshair',
    afterDatasetsDraw: function (chart) {
      var active = chart.tooltip && chart.tooltip.getActiveElements();
      if (!active || !active.length) return;
      var x = active[0].element.x;
      var ctx = chart.ctx;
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

  var tip = root.querySelector('[data-trend-tip]');
  /** Infobulle HTML : date complète, valeur de chaque série visible, total du jour, invitation au clic. */
  function externalTooltip(context) {
    var model = context.tooltip;
    if (model.opacity === 0 || !model.dataPoints || !model.dataPoints.length) { tip.hidden = true; return; }
    var index = model.dataPoints[0].dataIndex;
    var key = currentKeys()[index];
    var abs = range(state.days, 0)[0] + index;
    var rows = model.dataPoints.map(function (p) {
      var ds = p.dataset;
      return '<li><span class="trend-tip__dot" style="--c:' + ds.borderColor + '"></span>' + esc(ds.label)
        + '<strong>' + esc(Core.formatNumber(p.parsed.y, locale, ds.isAverage ? 1 : 0)) + '</strong></li>';
    }).join('');
    tip.innerHTML = '<div class="trend-tip__date">' + esc(longFormat.format(asDate(key))) + '</div><ul>' + rows + '</ul>'
      + '<div class="trend-tip__total">' + esc(t('js.dash_trend_day_total')) + '<strong>' + esc(num(totals(abs))) + '</strong></div>'
      + '<div class="trend-tip__hint">' + esc(t('js.dash_trend_click')) + '</div>';
    tip.hidden = false;
    var box = context.chart.canvas.parentNode.getBoundingClientRect();
    var left = model.caretX + 16;
    if (left + tip.offsetWidth > box.width) left = model.caretX - tip.offsetWidth - 16;
    tip.style.left = Math.max(0, left) + 'px';
    tip.style.top = Math.max(0, Math.min(model.caretY - tip.offsetHeight / 2, box.height - tip.offsetHeight)) + 'px';
  }

  function currentKeys() { var r = range(state.days, 0); return daily.keys.slice(r[0], r[1]); }

  function datasets() {
    var sets = SERIES.map(function (s) {
      return {
        label: s.label, key: s.key, data: slice(s.key, state.days, 0), hidden: !!state.hidden[s.key],
        borderColor: s.color, borderWidth: s.dashed ? 1.5 : 2.25, borderDash: s.dashed ? [5, 4] : [],
        backgroundColor: function (c) { return c.chart.chartArea && !s.dashed ? gradient(c.chart.ctx, c.chart.chartArea, s.color) : 'transparent'; },
        fill: !s.dashed, tension: 0.38, cubicInterpolationMode: 'monotone',
        pointRadius: state.days <= 7 ? 3 : 0, pointHoverRadius: 5, pointBackgroundColor: '#FFFFFF', pointBorderColor: s.color, pointBorderWidth: 2,
        pointHitRadius: 12
      };
    });
    if (state.average) {
      sets.push({ label: t('js.dash_trend_average'), isAverage: true, data: movingAverage(state.days), borderColor: INK, borderWidth: 1.5,
        borderDash: [2, 3], fill: false, tension: 0.4, pointRadius: 0, pointHoverRadius: 0 });
    }
    return sets;
  }

  var chart = new Chart(canvas, {
    type: 'line',
    data: { labels: currentKeys(), datasets: datasets() },
    plugins: [crosshair],
    options: {
      maintainAspectRatio: false,
      animation: { duration: 450, easing: 'easeOutCubic' },
      interaction: { mode: 'index', intersect: false },
      layout: { padding: { top: 8, right: 4 } },
      onHover: function (evt, elements) { evt.native.target.style.cursor = elements.length ? 'pointer' : 'default'; },
      onClick: function (evt, elements) {
        if (!elements.length || !window.JEK.drill) return;
        var day = currentKeys()[elements[0].index];
        window.JEK.drill({
          table: 'movements', source: urls.movements, row: urls.product,
          page: urls.movements_page + '?from=' + day + '&to=' + day,
          title: t('js.drill_day', { day: Core.formatDate(day, locale) }),
          params: { from: day, to: day },
          chips: []
        });
      },
      scales: {
        x: {
          grid: { display: false }, border: { color: '#DDE1E6' },
          ticks: { autoSkip: true, maxTicksLimit: 8, maxRotation: 0, callback: function (v) { return dayFormat.format(asDate(currentKeys()[v])); } }
        },
        y: {
          beginAtZero: true, grace: '10%', border: { display: false },
          ticks: { precision: 0, maxTicksLimit: 5, padding: 8 },
          grid: { color: GRID, drawTicks: false }
        }
      },
      plugins: {
        legend: { display: false },
        tooltip: { enabled: false, external: externalTooltip }
      }
    }
  });
  canvas.addEventListener('mouseleave', function () { tip.hidden = true; });

  // ---------------------------------------------------------------- Mise à jour (période, séries, moyenne)
  var rangeText = root.querySelector('[data-trend-range]');
  var tableBody = document.querySelector('[data-trend-table]');

  function refresh(animate) {
    var keys = currentKeys();
    chart.data.labels = keys;
    chart.data.datasets = datasets();
    chart.update(animate === false ? 'none' : undefined);
    renderSeries();
    rangeText.textContent = t('js.dash_trend_range', { from: longFormat.format(asDate(keys[0])), to: longFormat.format(asDate(keys[keys.length - 1])) });
    if (tableBody) {
      var r = range(state.days, 0);
      var rows = [];
      for (var i = r[1] - 1; i >= r[0]; i--) {
        rows.push('<tr><td>' + esc(Core.formatDate(daily.keys[i], locale)) + '</td><td class="num">' + daily['in'][i] + '</td><td class="num">' + daily.out[i] + '</td><td class="num">' + daily.other[i] + '</td></tr>');
      }
      tableBody.innerHTML = rows.join('');
    }
  }

  root.addEventListener('click', function (e) {
    var period = e.target.closest('[data-trend-days]');
    if (period) {
      state.days = Number(period.dataset.trendDays);
      root.querySelectorAll('[data-trend-days]').forEach(function (b) { b.setAttribute('aria-pressed', String(b === period)); });
      refresh();
      return;
    }
    var card = e.target.closest('button[data-series]');
    if (card) {
      var key = card.dataset.series;
      var visible = SERIES.filter(function (s) { return !state.hidden[s.key]; }).length;
      // Au moins une série reste affichée.
      if (!state.hidden[key] && visible === 1) return;
      state.hidden[key] = !state.hidden[key];
      refresh();
    }
  });
  root.querySelector('[data-trend-average]').addEventListener('change', function () { state.average = this.checked; refresh(); });

  refresh(false);
})(window.jQuery, window.JEKCore);
