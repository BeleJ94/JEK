/*
 * Rapports : les totaux du haut de page suivent les filtres. Chaque réponse de la liste porte « totals »
 * ({ clé: texte déjà formaté }) ; ils sont recopiés dans les éléments [data-report-total="clé"].
 * Un formulaire [data-report-follow="table"] (journal du rapport « mauvais état ») reprend les filtres du rapport.
 */
(function ($) {
  'use strict';
  if (!$) return;

  // Lié à chaque tableau. Une liste rapide peut avoir répondu avant le chargement de ce script :
  // sa dernière réponse est alors reprise telle quelle.
  $(function () {
    $('table[data-table]').each(function () {
      $(this).on('xhr.dt', showTotals);
      if ($.fn.DataTable.isDataTable(this)) {
        var json = $(this).DataTable().ajax.json();
        if (json) showTotals.call(this, null, null, json);
      }
    });
  });

  function showTotals(e, settings, json) {
    var zone = document.querySelector('[data-report-totals="' + this.dataset.table + '"]');
    if (!zone || !json || !json.totals) return;
    Object.keys(json.totals).forEach(function (key) {
      var el = zone.querySelector('[data-report-total="' + key + '"]');
      if (!el) return;
      el.textContent = json.totals[key];
      // Couleur d'alerte seulement quand le total n'est pas nul.
      var kpi = el.closest('.kpi');
      var tone = kpi && kpi.dataset.reportTone;
      if (tone) kpi.classList.toggle('kpi--' + tone, /[1-9]/.test(json.totals[key]));
    });
  }

  // Changer de vue (détail / cumul) garde les filtres saisis.
  $(document).on('click', 'a[data-report-view]', function () {
    var form = document.querySelector('form[data-filters-for="' + this.dataset.reportView + '"]');
    if (!form) return;
    var url = new URL(this.href);
    form.querySelectorAll('[data-filter][name]').forEach(function (field) {
      if (field.value) url.searchParams.set(field.name, field.value); else url.searchParams.delete(field.name);
    });
    this.href = url.toString();
  });

  $(document).on('change', 'form[data-filters-for] [data-filter]', function () {
    var source = this.closest('form');
    var follower = document.querySelector('form[data-report-follow="' + source.dataset.filtersFor + '"]');
    if (!follower) return;
    Array.prototype.forEach.call(follower.querySelectorAll('input[type="hidden"]'), function (input) {
      var field = source.querySelector('[name="' + input.name + '"]');
      if (field) input.value = field.value;
    });
    var table = document.querySelector('table[data-table="' + follower.dataset.filtersFor + '"]');
    if (table && $.fn.DataTable.isDataTable(table)) $(table).DataTable().ajax.reload();
  });
})(window.jQuery);
