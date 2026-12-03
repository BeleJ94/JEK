/*
 * Tableau de bord : graphique Chart.js des mouvements de stock par jour.
 * Barres empilées, 3 séries (entrées, sorties, transferts et ajustements), légende + infobulle + vue tableau.
 * Un clic sur une barre ouvre la fenêtre de détail des mouvements du jour.
 */
(function ($, Core) {
  'use strict';
  if (!window.Chart) return;

  var el = document.getElementById('dashboard-data');
  var canvas = document.getElementById('chart-movements');
  if (!el || !canvas) return;
  var data = JSON.parse(el.textContent);
  var t = window.JEK.t;
  var locale = window.JEK.locale;
  var urls = data.urls || {};

  var INK = '#1B2430';
  var MUTED = '#5B6573';
  var GRID = '#EEF0F3';
  var SURFACE = '#FFFFFF';
  var SERIES = [
    { key: 'in', label: t('js.series_in'), color: Core.COLORS.success },
    { key: 'out', label: t('js.series_out'), color: Core.COLORS.accent },
    { key: 'other', label: t('js.series_other'), color: Core.COLORS.muted }
  ];

  Chart.defaults.font.family = '"IBM Plex Sans", system-ui, sans-serif';
  Chart.defaults.font.size = 12;
  Chart.defaults.color = MUTED;

  new Chart(canvas, {
    type: 'bar',
    data: {
      labels: data.daily.labels,
      datasets: SERIES.map(function (s, i) {
        return {
          label: s.label,
          data: data.daily[s.key],
          backgroundColor: s.color,
          borderColor: SURFACE,
          borderWidth: { top: i === SERIES.length - 1 ? 0 : 2 }, // espace de 2 px entre segments empilés
          borderRadius: i === SERIES.length - 1 ? { topLeft: 4, topRight: 4 } : 0,
          borderSkipped: false,
          maxBarThickness: 36
        };
      })
    },
    options: {
      maintainAspectRatio: false,
      interaction: { mode: 'index', intersect: false },
      onHover: function (evt, elements) { evt.native.target.style.cursor = elements.length ? 'pointer' : 'default'; },
      onClick: function (evt, elements) {
        if (!elements.length || !window.JEK.drill) return;
        var day = data.daily.keys[elements[0].index];
        window.JEK.drill({
          table: 'movements', source: urls.movements, row: urls.product,
          page: urls.movements_page + '?from=' + day + '&to=' + day,
          title: t('js.drill_day', { day: Core.formatDate(day, locale) }),
          params: { from: day, to: day },
          chips: []
        });
      },
      scales: {
        x: { stacked: true, grid: { display: false }, border: { color: '#DDE1E6' } },
        y: { stacked: true, beginAtZero: true, ticks: { precision: 0 }, grid: { color: GRID }, border: { display: false } }
      },
      plugins: {
        legend: { position: 'top', align: 'end', labels: { usePointStyle: true, pointStyle: 'rectRounded', color: INK } },
        tooltip: {
          backgroundColor: SURFACE, titleColor: INK, bodyColor: INK, borderColor: '#DDE1E6', borderWidth: 1,
          padding: 10, boxPadding: 4, usePointStyle: true,
          callbacks: {
            footer: function (items) {
              var sum = items.reduce(function (s, it) { return s + it.parsed.y; }, 0);
              return t('js.total') + ' : ' + Core.formatNumber(sum, locale, 0);
            }
          }
        }
      }
    }
  });
})(window.jQuery, window.JEKCore);
