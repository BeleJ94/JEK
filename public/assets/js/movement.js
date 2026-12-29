/*
 * Saisie de mouvements de stock pour un ou plusieurs articles.
 *
 * En-tête : le type choisi montre les champs utiles (les autres sont masqués et désactivés, donc ni envoyés ni repris
 * dans la fenêtre de confirmation) ; les motifs suivent le type et l'état de la marchandise.
 * Tableau des articles : recherche intelligente (accents ignorés, plusieurs mots, nom / référence / code-barres /
 * catégorie, meilleurs résultats en premier), une quantité par article concerné, stock avant et après en direct.
 * La sélection est gardée en mémoire (elle survit à la recherche et à la pagination), résumée à droite et recopiée
 * dans le bloc [data-mv-lines] : ce sont ces champs lines[article][…] qui sont envoyés.
 * Sortie avec le motif « Vente » : le tableau laisse la place aux réservations à livrer du dépôt ([data-mv-sale]).
 * Le serveur refait tous les contrôles à l'enregistrement.
 */
(function (Core, Tables, $) {
  'use strict';
  var form = document.querySelector('[data-movement-form]');
  var el = document.getElementById('movement-data');
  if (!form || !el || !window.JEK || !$) return;
  var data = JSON.parse(el.textContent);
  var t = window.JEK.t;
  var locale = window.JEK.locale;
  var esc = Core.escapeHtml;
  var qty = function (n) { return Tables.qty(Math.round(n * 1000) / 1000, locale); };
  var plain = function (text) { return String(text || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase(); };

  var one = function (selector) { return form.querySelector(selector); };
  var all = function (selector) { return Array.prototype.slice.call(form.querySelectorAll(selector)); };
  var warehouse = one('[data-mv-warehouse]');
  var destination = one('[data-mv-to]');
  var reason = one('[data-mv-reason]');
  var search = one('[data-mv-search]');
  var category = one('[data-mv-category]');
  var only = one('[data-mv-only]');
  var parked = one('[data-mv-lines]');
  var cart = one('[data-mv-cart]');
  var errorBox = one('[data-mv-error]');

  var byId = {};
  data.products.forEach(function (p) {
    byId[p.id] = p;
    p.hay = plain([p.sku, p.name, p.barcode, p.category].join(' '));
    p.plainName = plain(p.name);
    p.plainSku = plain(p.sku);
  });

  /** Sélection : { idArticle: { q: 'saisie', cost: 'saisie' } } — les saisies sont gardées telles que tapées. */
  var sel = {};
  Object.keys(data.lines || {}).forEach(function (id) {
    var line = data.lines[id] || {};
    var q = line.quantity !== undefined ? line.quantity : line.counted;
    if (byId[id] && q !== undefined && String(q).trim() !== '') sel[id] = { q: String(q), cost: line.unit_cost ? String(line.unit_cost) : '' };
  });

  function type() {
    var checked = one('[data-mv-type]:checked');
    return checked ? checked.value : 'in';
  }

  /** Coûts saisis dans une autre monnaie que le dollar, au taux de la date du mouvement. */
  var currency = one('[data-mv-currency]');
  function code() { return currency && type() === 'in' ? currency.value : 'USD'; }
  function day() { return one('[name="moved_on"]').value || new Date().toISOString().slice(0, 10); }
  function costUsd(cost) { return code() === 'USD' ? cost : Core.fxUnitUsd(window.JEK.fx.table(), code(), cost, day()); }
  function costHint(p) {
    if (!(Number(p.cost) > 0)) return '';
    return code() === 'USD' ? Core.formatNumber(p.cost, locale, 2) : Core.formatNumber(Core.fxFromUsd(window.JEK.fx.table(), code(), Number(p.cost), day()), locale, code() === 'CDF' ? 0 : 2);
  }

  /** État du stock touché : celui choisi, ou imposé par le type (un déclassement part du bon état, une remise en état du mauvais). */
  function state() {
    var current = type();
    if (current === 'downgrade') return 'good';
    if (current === 'restore') return 'bad';
    var checked = one('[data-mv-state]:checked');
    return checked && !checked.disabled ? checked.value : 'good';
  }

  function number(value) {
    var v = String(value === undefined || value === null ? '' : value).trim().replace(/\s/g, '').replace(',', '.');
    return v === '' ? NaN : Number(v);
  }

  function level(p, warehouseId, st) {
    var l = (p.levels || {})[warehouseId] || {};
    return Number(l[st] || 0);
  }

  /**
   * Effet de la saisie d'un article : stock avant / après dans le dépôt et l'état du mouvement, écart d'un inventaire,
   * et validité (quantité positive, stock suffisant, part réservée aux clients intouchable).
   */
  function effect(p) {
    var current = type();
    var st = state();
    var before = level(p, warehouse.value, st);
    var reserved = st === 'good' ? level(p, warehouse.value, 'reserved') : 0;
    var line = sel[p.id];
    var q = line ? number(line.q) : NaN;
    var out = { before: before, after: before, reserved: reserved, filled: !!line && String(line.q).trim() !== '', valid: true, gap: null };
    if (!out.filled) return out;
    if (!isFinite(q) || q < 0 || (current !== 'adjust' && q === 0)) { out.valid = false; return out; }
    if (current === 'in') out.after = before + q;
    else if (current === 'adjust') { out.after = q; out.gap = q - before; }
    else out.after = before - q;
    if (out.after < 0 || (out.after < before && out.after < reserved) || out.gap === 0) out.valid = false;
    return out;
  }

  // ---------------------------------------------------------------- En-tête

  /** Motifs du type et de l'état ; le choix déjà fait est conservé s'il existe encore. */
  function applyReasons() {
    var current = type();
    var key = current === 'out' && state() === 'bad' ? 'out_bad' : current;
    var wanted = reason.value || reason.dataset.value || '';
    reason.innerHTML = (data.reasons[key] || []).map(function (r) {
      return '<option value="' + esc(r.value) + '">' + esc(r.label) + '</option>';
    }).join('');
    if (wanted && reason.querySelector('option[value="' + wanted + '"]')) reason.value = wanted;
    // Venu de la fiche d'un article, ou articles déjà saisis : la vente reste proposée, sans remplacer le tableau.
    else if (reason.value === 'sale' && (data.selected || Object.keys(sel).length) && reason.options[1]) reason.selectedIndex = 1;
    applySale();
  }

  // ---------------------------------------------------------------- Vente : réservations à livrer

  var salePanel = document.querySelector('[data-mv-sale]');
  function selling() { return !!salePanel && type() === 'out' && reason.value === 'sale'; }
  /** Entrée, ou sortie hors vente, sans être de la Direction : une demande, datée du jour de l'accord. */
  function requesting() { return !!data.approval && (type() === 'in' || type() === 'out') && !selling(); }
  all('[data-mv-save]').forEach(function (label) { label.dataset.save = label.textContent; });
  function applySale() {
    var on = selling();
    var ask = requesting();
    all('[data-mv-save]').forEach(function (label) { label.textContent = ask ? label.dataset.request : label.dataset.save; });
    all('[data-mv-request]').forEach(function (note) { note.hidden = !ask; });
    one('[name="notes"]').required = ask && (reason.value === 'other' || reason.value === 'return');
    if (salePanel) salePanel.hidden = !on;
    all('[data-mv-nosale]').forEach(function (block) {
      var off = on || (ask && block.hasAttribute('data-mv-norequest'));
      block.hidden = off;
      if (block.classList.contains('field')) Array.prototype.forEach.call(block.querySelectorAll('input'), function (input) { input.disabled = off; });
    });
    if (!on) return;
    var words = plain(salePanel.querySelector('[data-mv-sale-search]').value).split(/\s+/).filter(Boolean);
    var here = 0, shown = 0, elsewhere = 0;
    Array.prototype.forEach.call(salePanel.querySelectorAll('[data-mv-sale-item]'), function (item) {
      var mine = item.dataset.warehouse === warehouse.value;
      var hay = plain(item.dataset.hay);
      var show = mine && words.every(function (w) { return hay.indexOf(w) !== -1; });
      item.hidden = !show;
      if (mine) here++; else elsewhere++;
      if (show) shown++;
    });
    salePanel.querySelector('[data-mv-sale-count]').textContent = here;
    salePanel.querySelector('.mv-sale__search').hidden = here < 2;
    salePanel.querySelector('[data-mv-sale-empty]').hidden = shown > 0;
    var other = salePanel.querySelector('[data-mv-sale-elsewhere]');
    other.hidden = elsewhere === 0;
    other.textContent = other.dataset.text.replace(':count', elsewhere);
  }
  if (salePanel) salePanel.querySelector('[data-mv-sale-search]').addEventListener('input', applySale);

  /** Champs propres à un type : visibles et actifs seulement pour lui. */
  function applyType() {
    var current = type();
    all('[data-mv-for]').forEach(function (field) {
      var on = field.dataset.mvFor.split(' ').indexOf(current) !== -1;
      field.hidden = !on;
      Array.prototype.forEach.call(field.querySelectorAll('input, select, textarea'), function (input) { input.disabled = !on; });
    });
    applyReasons();
    var label = one('[data-mv-warehouse-label]');
    label.textContent = current === 'transfer' ? label.dataset.labelTransfer : label.dataset.label;
    one('[data-mv-help]').textContent = data.help[current] || '';
    syncDestination();
    redraw();
  }

  /** Un transfert ne peut pas partir et arriver dans le même dépôt. */
  function syncDestination() {
    if (!destination) return;
    Array.prototype.forEach.call(destination.options, function (option) {
      option.disabled = option.value !== '' && option.value === warehouse.value;
    });
    if (destination.value === warehouse.value) destination.value = '';
  }

  // ---------------------------------------------------------------- Tableau des articles

  function afterHtml(p) {
    var e = effect(p);
    if (!e.filled) return '<span class="muted">—</span>';
    var text = qty(e.after) + ' ' + p.unit;
    if (e.gap !== null) text += ' (' + (e.gap === 0 ? t('js.mv_no_gap') : (e.gap > 0 ? '+' : '−') + qty(Math.abs(e.gap))) + ')';
    return '<strong class="' + (e.valid ? 'mv-ok' : 'mv-bad') + '">' + esc(text) + '</strong>';
  }

  function stockHtml(p) {
    var e = effect(p);
    var extra = e.reserved > 0 ? ' <span class="muted" title="' + esc(t('js.mv_reserved_short', { quantity: qty(e.reserved) + ' ' + p.unit })) + '">· ' + esc(qty(e.reserved) + ' ' + t('js.mv_res_abbr')) + '</span>' : '';
    return (e.before > 0 ? '<strong>' + esc(qty(e.before)) + '</strong>' : '<span class="mv-bad">0</span>') + ' <span class="muted">' + esc(p.unit) + '</span>' + extra;
  }

  function inputHtml(p, field, placeholder) {
    var line = sel[p.id] || {};
    var e = effect(p);
    var bad = field === 'q' && e.filled && !e.valid;
    return '<input class="input mv-in' + (bad ? ' is-invalid' : '') + '" inputmode="decimal" data-mv-' + field + '="' + p.id + '" value="' + esc(line[field] || '') + '" placeholder="' + esc(placeholder)
      + '" aria-label="' + esc((field === 'q' ? '' : t('js.mv_cost') + ' — ') + p.name) + '">';
  }

  var table = $(one('[data-mv-table]')).DataTable({
    data: [],
    paging: true,
    pageLength: 10,
    lengthChange: false,
    searching: false,
    autoWidth: false,
    order: [[0, 'asc']],
    layout: { topStart: null, topEnd: null, bottomStart: 'info', bottomEnd: 'paging' },
    language: { info: t('js.dt.info'), infoEmpty: t('js.dt.info_empty'), zeroRecords: t('js.dt.zero'), emptyTable: t('js.dt.zero'), paginate: { first: '«', last: '»', next: '›', previous: '‹' } },
    rowId: function (p) { return 'mv-row-' + p.id; },
    columns: [
      { data: 'name', title: t('js.mv_article'), render: function (v, mode, p) {
        return mode === 'display' ? '<strong>' + esc(p.name) + '</strong><span class="cell-id__sub">' + esc(p.sku) + '</span>' : p.plainName;
      } },
      { data: 'category', title: t('js.mv_category'), render: function (v, mode) { return mode === 'display' ? '<span class="muted">' + esc(v || '—') + '</span>' : plain(v); } },
      { data: null, title: t('js.mv_stock'), className: 'dt-right nowrap', render: function (v, mode, p) { return mode === 'display' ? stockHtml(p) : effect(p).before; } },
      { data: null, title: t('js.mv_qty'), className: 'dt-right nowrap mv-col-in', orderable: false, render: function (v, mode, p) {
        return mode === 'display' ? inputHtml(p, 'q', '0') + ' <span class="muted mv-unit">' + esc(p.unit) + '</span>' : '';
      } },
      { data: null, title: t('js.mv_cost'), className: 'dt-right nowrap mv-col-in', orderable: false, visible: false, render: function (v, mode, p) {
        return mode === 'display' ? inputHtml(p, 'cost', costHint(p)) : '';
      } },
      { data: null, title: t('js.mv_after'), className: 'dt-right nowrap mv-col-after', orderable: false, render: function (v, mode, p) { return mode === 'display' ? afterHtml(p) : ''; } }
    ],
    createdRow: function (row, p) { row.classList.toggle('is-picked', !!sel[p.id]); }
  });

  /**
   * Articles qui répondent à la recherche : tous les mots doivent se trouver dans le nom, la référence, le code-barres
   * ou la catégorie. Les meilleurs d'abord : référence ou code-barres exact, puis début de référence, début du nom,
   * début d'un mot du nom, puis le reste.
   */
  function matches() {
    var words = plain(search.value).split(/\s+/).filter(Boolean);
    var cat = category ? category.value : '';
    var list = data.products.filter(function (p) {
      if (only.checked && !sel[p.id]) return false;
      if (cat && p.category !== cat) return false;
      return words.every(function (w) { return p.hay.indexOf(w) !== -1; });
    });
    if (!words.length) return { list: list, ranked: false };
    var full = words.join(' ');
    var score = function (p) {
      if (p.plainSku === full || plain(p.barcode) === full) return 0;
      if (p.plainSku.indexOf(words[0]) === 0) return 1;
      if (p.plainName.indexOf(full) === 0) return 2;
      if (p.plainName.split(/\s+/).some(function (part) { return part.indexOf(words[0]) === 0; })) return 3;
      return 4;
    };
    list.forEach(function (p) { p.score = score(p); });
    list.sort(function (a, b) { return a.score - b.score || a.plainName.localeCompare(b.plainName); });
    return { list: list, ranked: true };
  }

  function redraw(keepPage) {
    var current = type();
    var found = matches();
    var head = $(table.column(3).header());
    var title = head.find('.dt-column-title');
    (title.length ? title : head).text(current === 'adjust' ? t('js.mv_counted') : t('js.mv_qty'));
    var costHead = $(table.column(4).header());
    var costTitle = costHead.find('.dt-column-title');
    (costTitle.length ? costTitle : costHead).text(t('js.mv_cost') + (currency ? ' (' + Core.currencySymbolOf(code()) + ')' : ''));
    table.column(4).visible(current === 'in' && !!data.costs, false);
    // Avec une recherche, l'ordre est celui de la pertinence ; sinon, tri de l'utilisateur (nom par défaut).
    if (found.ranked) table.order([]);
    else if (!table.order().length) table.order([[0, 'asc']]);
    table.clear().rows.add(found.list).draw(keepPage ? false : true);
    summary();
  }

  /** Après une saisie : la ligne se met à jour sans redessiner le tableau (le curseur reste dans le champ). */
  function touch(id) {
    var p = byId[id];
    var row = document.getElementById('mv-row-' + id);
    if (row) {
      var e = effect(p);
      row.classList.toggle('is-picked', !!sel[id]);
      var input = row.querySelector('[data-mv-q]');
      if (input) input.classList.toggle('is-invalid', e.filled && !e.valid);
      var after = row.querySelector('.mv-col-after');
      if (after) after.innerHTML = afterHtml(p);
    }
    summary();
  }

  // ---------------------------------------------------------------- Sélection

  function summary() {
    var current = type();
    var field = current === 'adjust' ? 'counted' : 'quantity';
    var ids = Object.keys(sel);
    var invalid = false;
    var total = 0;
    var fields = [];
    cart.innerHTML = ids.map(function (id) {
      var p = byId[id];
      var e = effect(p);
      var line = sel[id];
      if (!e.valid) invalid = true;
      var q = number(line.q);
      var cost = number(line.cost);
      if (current === 'in' && isFinite(q)) total += q * (isFinite(cost) ? costUsd(cost) : Number(p.cost) || 0);
      fields.push('<input name="lines[' + id + '][' + field + ']" value="' + esc(line.q) + '" aria-label="' + esc(p.name + ' (' + p.unit + ')') + '">');
      if (current === 'in' && data.costs && String(line.cost || '').trim() !== '') {
        fields.push('<input name="lines[' + id + '][unit_cost]" value="' + esc(line.cost) + '" aria-label="' + esc(t('js.mv_cost') + ' — ' + p.name) + '">');
      }
      var sign = current === 'in' ? '+' : (current === 'adjust' ? '= ' : '−');
      return '<li class="' + (e.valid ? '' : 'is-bad') + '"><button type="button" class="mv-cart__name" data-mv-goto="' + id + '"><strong>' + esc(p.name) + '</strong><small>' + esc(p.sku) + '</small></button>'
        + '<span class="mv-cart__qty"><strong>' + esc(sign + (isFinite(q) ? qty(q) : line.q)) + '</strong> ' + esc(p.unit) + '<small>' + esc(qty(e.before)) + ' → ' + esc(qty(e.after)) + '</small></span>'
        + '<button type="button" class="mv-cart__remove" data-mv-remove="' + id + '" title="' + esc(t('js.mv_remove')) + '" aria-label="' + esc(t('js.mv_remove') + ' ' + p.name) + '">×</button></li>';
    }).join('');
    parked.innerHTML = fields.join('');
    all('[data-mv-count]').forEach(function (chip) { chip.textContent = ids.length; });
    one('[data-mv-cart-empty]').hidden = ids.length > 0;
    one('[data-mv-clear]').hidden = ids.length === 0;
    one('[data-mv-warning]').hidden = !invalid;
    var totalEl = one('[data-mv-total]');
    var showTotal = current === 'in' && data.costs && ids.length > 0;
    totalEl.hidden = !showTotal;
    if (showTotal) totalEl.textContent = t('js.mv_count', { n: ids.length }) + ' · ' + t('js.mv_total', { amount: Core.formatMoney(total, locale) });
    if (ids.length) errorBox.hidden = true;
  }

  function remove(id) {
    delete sel[id];
    var row = document.getElementById('mv-row-' + id);
    if (row) Array.prototype.forEach.call(row.querySelectorAll('.mv-in'), function (input) { input.value = ''; });
    if (only.checked) redraw(true); else touch(id);
  }

  /** Place le curseur dans la quantité d'un article du tableau (en l'amenant à l'écran par la recherche s'il le faut). */
  function goTo(id) {
    if (!document.getElementById('mv-row-' + id)) {
      only.checked = false;
      if (category) category.value = '';
      search.value = byId[id].sku;
      redraw();
    }
    var input = form.querySelector('[data-mv-q="' + id + '"]');
    if (input) { input.focus(); input.select(); }
  }

  // ---------------------------------------------------------------- Événements

  var tableEl = one('[data-mv-table]');
  tableEl.addEventListener('input', function (e) {
    var input = e.target;
    var id = input.dataset.mvQ || input.dataset.mvCost;
    if (!id) return;
    var line = sel[id] || { q: '', cost: '' };
    if (input.dataset.mvQ) line.q = input.value; else line.cost = input.value;
    if (String(line.q).trim() === '') delete sel[id]; else sel[id] = line;
    touch(id);
  });
  // Entrée valide la ligne et ramène à la recherche ; flèches haut / bas : ligne précédente / suivante.
  tableEl.addEventListener('keydown', function (e) {
    if (!e.target.classList.contains('mv-in')) return;
    if (e.key === 'Enter') {
      e.preventDefault();
      search.focus();
      search.select();
    } else if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
      var kind = e.target.dataset.mvQ ? '[data-mv-q]' : '[data-mv-cost]';
      var inputs = Array.prototype.slice.call(tableEl.querySelectorAll(kind));
      var next = inputs[inputs.indexOf(e.target) + (e.key === 'ArrowDown' ? 1 : -1)];
      if (next) { e.preventDefault(); next.focus(); next.select(); }
    }
  });
  var timer = null;
  search.addEventListener('input', function () {
    clearTimeout(timer);
    timer = setTimeout(redraw, 120);
  });
  search.addEventListener('keydown', function (e) {
    if (e.key !== 'Enter' && e.key !== 'ArrowDown') return;
    e.preventDefault();
    clearTimeout(timer);
    redraw();
    var first = tableEl.querySelector('[data-mv-q]');
    if (first) { first.focus(); first.select(); }
  });
  if (category) category.addEventListener('change', function () { redraw(); });
  only.addEventListener('change', function () { redraw(); });

  form.addEventListener('click', function (e) {
    var target = e.target.closest('[data-mv-remove], [data-mv-goto], [data-mv-clear]');
    if (!target) return;
    if (target.dataset.mvRemove) remove(target.dataset.mvRemove);
    else if (target.dataset.mvGoto) goTo(target.dataset.mvGoto);
    else { sel = {}; only.checked = false; redraw(true); }
  });
  form.addEventListener('change', function (e) {
    if (e.target.matches('[data-mv-type]')) applyType();
    else if (e.target.matches('[data-mv-state]')) { applyReasons(); redraw(true); }
    else if (e.target === currency || e.target.name === 'moved_on') redraw(true);
    else if (e.target === reason) { applySale(); if (!selling()) redraw(true); }
    else if (e.target === warehouse) { syncDestination(); applySale(); redraw(true); }
  });
  // Rien à enregistrer sans au moins une ligne : le message s'affiche au-dessus du tableau (avant la confirmation).
  form.addEventListener('submit', function (e) {
    if (selling()) { e.preventDefault(); e.stopImmediatePropagation(); return; }
    if (Object.keys(sel).length) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    errorBox.hidden = false;
    search.focus();
  }, true);

  applyType();
  if (data.selected && byId[data.selected]) goTo(data.selected);
  else if (!selling()) search.focus();
})(window.JEKCore, window.JEKTables, window.jQuery);
