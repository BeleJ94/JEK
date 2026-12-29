/*
 * Saisie d'une réservation à plusieurs articles (grille façon document commercial).
 *  - la recherche « Ajouter un article » ajoute une ligne (ou ramène à la ligne déjà présente) ;
 *  - chaque ligne : disponible dans le dépôt choisi, quantité, prix unitaire (prix de vente proposé), remise %, TVA de
 *    l'article (activée ou non sur sa fiche, à son taux), total ;
 *  - le pied calcule remise, hors taxe, TVA, TTC, acompte et reste à payer.
 *  - le prix se saisit en dollars, en francs ou en euros (celle de l'article par défaut), converti au taux de la date.
 * Champs envoyés : lines[idArticle][quantity | unit_price | price_currency | discount]. Le serveur refait tous les contrôles.
 */
(function (Core, Tables) {
  'use strict';
  var form = document.querySelector('[data-reservation-form]');
  var el = document.getElementById('reservation-data');
  if (!form || !el || !window.JEK) return;
  var data = JSON.parse(el.textContent);
  var locale = window.JEK.locale;
  var esc = Core.escapeHtml;
  var qty = function (n) { return Tables.qty(Math.round(n * 1000) / 1000, locale); };
  var money = function (n) { return Core.formatMoney(Math.round(n * 100) / 100, locale); };
  var localNumber = function (n) { return String(n).replace('.', locale === 'en' ? '.' : ','); };

  var body = form.querySelector('[data-res-lines]');
  var warehouse = form.querySelector('[data-res-warehouse]');
  var deposit = form.querySelector('[data-res-deposit]');
  var total = function (name) { return form.querySelector('[data-res-total="' + name + '"]'); };

  function number(input) {
    var v = String(input.value).trim().replace(/\s/g, '').replace(',', '.');
    return v === '' ? NaN : Number(v);
  }

  // Prix en dollars d'une saisie dans la monnaie de la ligne, au taux de la date de réservation.
  var foreign = (data.currencies || []).length > 1 && window.JEK.fx;
  var day = function () { return form.querySelector('[name="reserved_on"]').value || new Date().toISOString().slice(0, 10); };
  function codeOf(tr) { var s = tr.querySelector('[data-in="currency"]'); return s ? s.value : 'USD'; }
  function usd(code, amount) { return code === 'USD' ? amount : Core.fxUnitUsd(window.JEK.fx.table(), code, amount, day()); }
  function currencySelect(name, code) {
    return '<select class="input sd-cur" name="' + name + '" data-in="currency" data-from="' + esc(code) + '" aria-label="' + esc(data.text.currency) + '">' + data.currencies.map(function (c) {
      return '<option value="' + c + '"' + (c === code ? ' selected' : '') + '>' + esc(Core.currencySymbolOf(c)) + '</option>';
    }).join('') + '</select>';
  }

  function row(id) { return body.querySelector('tr[data-id="' + id + '"]'); }

  // Stock de l'article dans le dépôt choisi : réel (bon état), réservé, disponible ; et le disponible des autres dépôts.
  function stockOf(p) {
    var level = (p.levels || {})[warehouse.value] || {};
    var real = Number(level.good || 0);
    var reserved = Number(level.reserved || 0);
    var other = 0;
    Object.keys(p.levels || {}).forEach(function (w) {
      if (w !== String(warehouse.value)) other += Number(p.levels[w].good || 0) - Number(p.levels[w].reserved || 0);
    });
    return { real: real, reserved: reserved, free: real - reserved, other: Math.max(0, other) };
  }
  function tone(s) { return s.free <= 0 ? 'out' : (s.free < Math.max(1, s.real * 0.2) || s.free <= 3 ? 'low' : 'ok'); }

  function addLine(id, values) {
    var p = data.products[id];
    if (!p) return null;
    var existing = row(id);
    if (existing) return existing;
    values = values || {};
    var name = function (field) { return 'lines[' + id + '][' + field + ']'; };
    var native = foreign && p.price_amount !== null && p.price_amount !== undefined;
    var code = values.price_currency || (native && !values.unit_price ? p.price_currency : 'USD');
    var proposed = native && code === p.price_currency ? p.price_amount : p.price;
    var tr = document.createElement('tr');
    tr.dataset.id = id;
    tr.innerHTML = '<td class="sd-table__no"></td>'
      + '<td><strong>' + esc(p.name) + '</strong><span class="cell-id__sub">' + esc(p.sku) + '</span></td>'
      + '<td class="num nowrap rp-stock" data-cell="free"></td>'
      + '<td class="num nowrap"><input class="input sd-in" inputmode="decimal" name="' + name('quantity') + '" value="' + esc(values.quantity || '') + '" data-in="quantity" aria-label="' + esc(p.name) + '"> <span class="sd-unit muted">' + esc(p.unit) + '</span></td>'
      + '<td class="num nowrap"><input class="input sd-in" inputmode="decimal" name="' + name('unit_price') + '" value="' + esc(values.unit_price || (proposed !== null && proposed !== undefined ? localNumber(Math.round(proposed * 100) / 100) : '')) + '" data-in="price">' + (foreign ? ' ' + currencySelect(name('price_currency'), code) : '') + '</td>'
      + '<td class="num"><input class="input sd-in sd-in--sm" inputmode="decimal" name="' + name('discount') + '" value="' + esc(values.discount || '') + '" data-in="discount" placeholder="0"></td>'
      + '<td class="num nowrap">' + (Number(p.tax) > 0 ? esc(qty(Number(p.tax))) + ' %' : '<span class="muted">—</span>') + '</td>'
      + '<td class="num nowrap" data-cell="total"></td>'
      + '<td class="sd-table__tool"><button type="button" class="btn-icon" data-res-remove title="' + esc(data.text.remove) + '" aria-label="' + esc(data.text.remove) + '"><i data-lucide="x"></i></button></td>';
    body.appendChild(tr);
    if (window.lucide) window.lucide.createIcons();
    return tr;
  }

  function refresh() {
    var gross = 0;
    var net = 0;
    var ttc = 0;
    var codes = {};
    var rows = body.querySelectorAll('tr');
    Array.prototype.forEach.call(rows, function (tr, index) {
      var p = data.products[tr.dataset.id];
      var s = stockOf(p);
      var free = s.free;
      var input = function (name) { return tr.querySelector('[data-in="' + name + '"]'); };
      var q = number(input('quantity'));
      var code = codeOf(tr);
      codes[code] = true;
      var price = usd(code, number(input('price')));
      var discount = number(input('discount'));
      var over = isFinite(q) && q > free;
      tr.querySelector('.sd-table__no').textContent = index + 1;
      var freeCell = tr.querySelector('[data-cell="free"]');
      freeCell.innerHTML = '<span class="rp-badge rp-badge--' + (over ? 'out' : tone(s)) + '">' + esc(qty(free)) + ' ' + esc(p.unit) + ' ' + esc(data.text.available) + '</span>'
        + '<span class="rp-stock__sub">' + esc(data.text.real) + ' ' + esc(qty(s.real)) + ' · ' + esc(data.text.reserved) + ' ' + esc(qty(s.reserved)) + '</span>';
      freeCell.className = 'num nowrap rp-stock';
      freeCell.title = over ? data.text.insufficient : '';
      input('quantity').classList.toggle('is-invalid', over || (isFinite(q) && q <= 0));
      input('discount').classList.toggle('is-invalid', isFinite(discount) && (discount < 0 || discount > 100));
      var lineGross = isFinite(q) && isFinite(price) ? Math.round(q * price * 100) / 100 : 0;
      var lineNet = isFinite(q) && isFinite(price) ? Math.round(q * price * (1 - (isFinite(discount) ? discount : 0) / 100) * 100) / 100 : 0;
      gross += lineGross;
      net += lineNet;
      ttc += Math.round(lineNet * (1 + Number(p.tax || 0) / 100) * 100) / 100;
      tr.querySelector('[data-cell="total"]').textContent = isFinite(q) && isFinite(price) ? money(lineNet) : '—';
    });
    form.querySelector('[data-res-count]').textContent = rows.length;
    form.querySelector('[data-res-empty]').hidden = rows.length > 0;
    ttc = Math.round(ttc * 100) / 100;
    var taxAmount = Math.round((ttc - net) * 100) / 100;
    var paid = number(deposit);
    form.dataset.fxDue = String(ttc);
    paid = isFinite(paid) ? (window.JEK.fx ? window.JEK.fx.payUsd(form) : paid) : 0;
    total('gross').textContent = money(gross);
    total('discount').textContent = gross - net > 0 ? '− ' + money(gross - net) : money(0);
    total('net').textContent = money(net);
    total('tax').textContent = money(taxAmount);
    total('total').textContent = money(ttc);
    // Tous les prix dans la même monnaie : le total dans cette monnaie, au taux de la facture.
    var only = Object.keys(codes).length === 1 ? Object.keys(codes)[0] : 'USD';
    var nativeRow = form.querySelector('[data-res-native]');
    nativeRow.hidden = only === 'USD' || !(ttc > 0);
    if (!nativeRow.hidden) nativeRow.querySelector('dd').textContent = Core.formatCurrency(Core.fxFromUsd(window.JEK.fx.table(), only, ttc, day(), true), only, locale);
    total('deposit').textContent = paid > 0 ? '− ' + money(paid) : money(0);
    total('balance').textContent = money(Math.max(0, ttc - paid));
    deposit.classList.toggle('is-invalid', paid > ttc + 0.001);
    form.dataset.total = String(ttc);
    if (window.JEK.fx) window.JEK.fx.refresh(form); // montant à payer dans chaque monnaie
  }

  // ---- Sélecteur d'articles : recherche tolérante (mots dans n'importe quel ordre, sans accents), stock du dépôt en direct.
  var picker = form.querySelector('[data-rp]');
  var search = picker.querySelector('[data-rp-input]');
  var panel = picker.querySelector('[data-rp-panel]');
  var inStock = picker.querySelector('[data-rp-instock]');
  var active = 0;
  var shown = [];
  var fold = function (s) { return String(s || '').toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, ''); };
  var list = Object.keys(data.products).map(function (id) {
    var p = data.products[id];
    return { id: id, p: p, hay: fold([p.name, p.sku, p.barcode, p.category].join(' ')) };
  });
  function mark(text, words) {
    var out = esc(text);
    words.forEach(function (w) {
      if (!w) return;
      var f = fold(text);
      var i = f.indexOf(w);
      if (i < 0) return;
      out = esc(text.slice(0, i)) + '<mark>' + esc(text.slice(i, i + w.length)) + '</mark>' + esc(text.slice(i + w.length));
      words = [];
    });
    return out;
  }
  function score(item, q, words) {
    var name = fold(item.p.name);
    var code = fold(item.p.sku) + ' ' + fold(item.p.barcode);
    var s = 0;
    if (q && code.split(' ').indexOf(q) >= 0) s += 100;
    if (q && name.indexOf(q) === 0) s += 40;
    words.forEach(function (w) { if (name.indexOf(w) >= 0) s += 10; });
    return s;
  }
  function render() {
    var q = fold(search.value.trim());
    var words = q.split(/\s+/).filter(Boolean);
    var onlyStock = inStock.checked;
    var matches = list.filter(function (item) { return words.every(function (w) { return item.hay.indexOf(w) >= 0; }); });
    var exact = q && matches.length === 1;
    shown = matches.filter(function (item) { return !onlyStock || exact || stockOf(item.p).free > 0 || row(item.id); })
      .map(function (item) { return { item: item, s: score(item, q, words), st: stockOf(item.p) }; })
      .sort(function (a, b) { return b.s - a.s || b.st.free - a.st.free || a.item.p.name.localeCompare(b.item.p.name); })
      .slice(0, 40);
    if (active >= shown.length) active = 0;
    var wname = (data.warehouses || {})[warehouse.value] || '';
    var head = '<div class="rp__head"><span>' + esc(data.text.count.replace(':n', matches.length).replace(':warehouse', wname)) + '</span><span class="rp__hint">' + esc(data.text.hint) + '</span></div>';
    if (!shown.length) {
      panel.innerHTML = head + '<div class="rp__empty">' + esc(onlyStock && matches.length ? data.text.none_instock : data.text.none) + '</div>';
    } else {
      panel.innerHTML = head + shown.map(function (r, i) {
        var p = r.item.p;
        var st = r.st;
        var added = !!row(r.item.id);
        var t = tone(st);
        return '<div class="rp__opt' + (i === active ? ' is-active' : '') + (added ? ' is-added' : '') + '" role="option" id="rp-o' + i + '" aria-selected="' + (i === active) + '" data-i="' + i + '">'
          + '<span class="rp__dot rp__dot--' + t + '"></span>'
          + '<span class="rp__main"><span class="rp__name">' + mark(p.name, words) + (added ? ' <i data-lucide="check" class="rp__check" title="' + esc(data.text.added) + '"></i>' : '') + '</span>'
          + '<span class="rp__meta">' + mark(p.sku || '', words) + (p.category ? ' · ' + esc(p.category) : '') + (st.free <= 0 && st.other > 0 ? ' · <em>' + esc(data.text.elsewhere.replace(':qty', qty(st.other) + ' ' + p.unit)) + '</em>' : '') + '</span></span>'
          + '<span class="rp__stock"><span class="rp-badge rp-badge--' + t + '">' + (st.free <= 0 ? esc(data.text.out) : esc(qty(st.free)) + ' ' + esc(p.unit) + ' ' + esc(data.text.available)) + '</span>'
          + '<span class="rp-stock__sub">' + esc(data.text.real) + ' ' + esc(qty(st.real)) + ' · ' + esc(data.text.reserved) + ' ' + esc(qty(st.reserved)) + '</span></span>'
          + '<span class="rp__price">' + (p.price !== null && p.price !== undefined ? esc(p.price_amount !== null && p.price_amount !== undefined ? Core.formatCurrency(p.price_amount, p.price_currency, locale) : money(Number(p.price))) : '<span class="muted">—</span>') + '</span>'
          + '</div>';
      }).join('');
    }
    if (window.lucide) window.lucide.createIcons();
    var a = panel.querySelector('.is-active');
    if (a) { search.setAttribute('aria-activedescendant', a.id); a.scrollIntoView({ block: 'nearest' }); }
  }
  function open() { panel.hidden = false; search.setAttribute('aria-expanded', 'true'); render(); }
  function close() { panel.hidden = true; search.setAttribute('aria-expanded', 'false'); }
  function pick(i) {
    var r = shown[i];
    if (!r) return;
    var tr = addLine(r.item.id);
    search.value = '';
    close();
    refresh();
    if (tr) { tr.classList.add('rp-flash'); var input = tr.querySelector('[data-in="quantity"]'); input.focus(); input.select(); }
  }
  search.addEventListener('focus', open);
  search.addEventListener('input', function () { active = 0; open(); });
  search.addEventListener('keydown', function (e) {
    if (e.key === 'ArrowDown') { e.preventDefault(); if (panel.hidden) open(); active = Math.min(active + 1, shown.length - 1); render(); }
    else if (e.key === 'ArrowUp') { e.preventDefault(); active = Math.max(active - 1, 0); render(); }
    else if (e.key === 'Enter') { e.preventDefault(); e.stopPropagation(); if (!panel.hidden) pick(active); }
    else if (e.key === 'Escape') { close(); }
  });
  panel.addEventListener('mousedown', function (e) {
    var o = e.target.closest('[data-i]');
    if (o) { e.preventDefault(); pick(Number(o.dataset.i)); }
  });
  inStock.addEventListener('change', function (e) { e.stopPropagation(); search.focus(); render(); });
  document.addEventListener('click', function (e) { if (!picker.contains(e.target)) close(); });
  warehouse.addEventListener('change', function () { if (!panel.hidden) render(); });
  document.addEventListener('keydown', function (e) {
    if (e.key === '/' && !/INPUT|TEXTAREA|SELECT/.test((document.activeElement || {}).tagName || '')) { e.preventDefault(); search.focus(); }
  });

  body.addEventListener('click', function (event) {
    var button = event.target.closest('[data-res-remove]');
    if (!button) return;
    button.closest('tr').remove();
    refresh();
  });

  // Autre monnaie pour un prix : la saisie est convertie.
  body.addEventListener('change', function (event) {
    var select = event.target.closest('[data-in="currency"]');
    if (!select) return;
    var input = select.closest('tr').querySelector('[data-in="price"]');
    var value = number(input);
    if (isFinite(value)) input.value = localNumber(Core.fxFromUsd(window.JEK.fx.table(), select.value, usd(select.dataset.from, value), day()));
    select.dataset.from = select.value;
  });

  // Entrée dans une ligne : retour à la recherche pour l'article suivant, sans envoyer le formulaire.
  body.addEventListener('keydown', function (event) {
    if (event.key !== 'Enter') return;
    event.preventDefault();
    var search = document.getElementById('res-add-smart');
    if (search) search.focus();
  });

  form.querySelector('[data-res-pay-all]').addEventListener('click', function () {
    var due = Number(form.dataset.total || 0);
    var currency = form.querySelector('[data-fx-currency]');
    var day = form.querySelector('[name="reserved_on"]').value;
    deposit.value = localNumber(currency && window.JEK.fx ? Core.fxFromUsd(window.JEK.fx.table(), currency.value, due, day, true) : due);
    refresh();
  });

  form.addEventListener('input', function (e) { if (e.target !== search) refresh(); });
  form.addEventListener('change', refresh);
  data.lines.forEach(function (line) { addLine(line.id, line); });
  refresh();
})(window.JEKCore, window.JEKTables);
