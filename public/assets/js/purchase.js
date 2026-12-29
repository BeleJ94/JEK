/*
 * Saisie d'une commande fournisseur (grille d'articles) :
 *  - la recherche « Ajouter un article »  ajoute une ligne (ou ramène à la ligne déjà présente) ;
 *  - les coûts se saisissent dans la monnaie de la commande, convertie en dollars au taux de sa date ;
 *  - chaque ligne : quantité, coût unitaire (coût moyen de l'article proposé), montant ; le pied fait le total.
 * Champs envoyés : lines[idArticle][quantity | unit_cost]. Le serveur refait tous les contrôles.
 */
(function (Core, Tables) {
  'use strict';
  var form = document.querySelector('[data-purchase-form]');
  var el = document.getElementById('purchase-data');
  if (!form || !el || !window.JEK) return;
  var data = JSON.parse(el.textContent);
  var locale = window.JEK.locale;
  var esc = Core.escapeHtml;
  var currency = form.querySelector('[data-po-currency]');
  var code = function () { return currency ? currency.value : 'USD'; };
  var from = code();
  var day = function () { return form.querySelector('[name="ordered_on"]').value || new Date().toISOString().slice(0, 10); };
  var table = function () { return window.JEK.fx.table(); };
  var money = function (n) { return Core.formatCurrency(Math.round(n * 100) / 100, code(), locale); };
  var localNumber = function (n) { return String(n).replace('.', locale === 'en' ? '.' : ','); };
  var body = form.querySelector('[data-po-lines]');
  var add = form.querySelector('[data-po-add]');

  function number(input) {
    var v = String(input.value).trim().replace(/\s/g, '').replace(',', '.');
    return v === '' ? NaN : Number(v);
  }

  function row(id) { return body.querySelector('tr[data-id="' + id + '"]'); }

  function addLine(id, values) {
    var p = data.products[id];
    if (!p) return null;
    var existing = row(id);
    if (existing) return existing;
    values = values || {};
    var name = function (field) { return 'lines[' + id + '][' + field + ']'; };
    var cost = values.unit_cost || (Number(p.cost) > 0 ? localNumber(code() === 'USD' ? Math.round(Number(p.cost) * 100) / 100 : Core.fxFromUsd(table(), code(), Number(p.cost), day())) : '');
    var tr = document.createElement('tr');
    tr.dataset.id = id;
    tr.innerHTML = '<td class="sd-table__no"></td>'
      + '<td><strong>' + esc(p.name) + '</strong><span class="cell-id__sub">' + esc(p.sku) + '</span></td>'
      + '<td class="num nowrap"><input class="input sd-in" inputmode="decimal" name="' + name('quantity') + '" value="' + esc(values.quantity || '') + '" data-in="quantity" aria-label="' + esc(p.name) + '"> <span class="sd-unit muted">' + esc(p.unit) + '</span></td>'
      + '<td class="num"><input class="input sd-in" inputmode="decimal" name="' + name('unit_cost') + '" value="' + esc(cost) + '" data-in="cost"></td>'
      + '<td class="num nowrap" data-cell="total"></td>'
      + '<td class="sd-table__tool"><button type="button" class="btn-icon" data-po-remove title="' + esc(data.text.remove) + '" aria-label="' + esc(data.text.remove) + '"><i data-lucide="x"></i></button></td>';
    body.appendChild(tr);
    if (window.lucide) window.lucide.createIcons();
    return tr;
  }

  function refresh() {
    var total = 0;
    var rows = body.querySelectorAll('tr');
    Array.prototype.forEach.call(rows, function (tr, index) {
      var q = number(tr.querySelector('[data-in="quantity"]'));
      var c = number(tr.querySelector('[data-in="cost"]'));
      tr.querySelector('.sd-table__no').textContent = index + 1;
      tr.querySelector('[data-in="quantity"]').classList.toggle('is-invalid', isFinite(q) && q <= 0);
      tr.querySelector('[data-in="cost"]').classList.toggle('is-invalid', isFinite(c) && c < 0);
      var amount = isFinite(q) && isFinite(c) ? Math.round(q * c * 100) / 100 : 0;
      total += amount;
      tr.querySelector('[data-cell="total"]').textContent = isFinite(q) && isFinite(c) ? money(amount) : '—';
    });
    form.querySelector('[data-po-count]').textContent = rows.length;
    form.querySelector('[data-po-empty]').hidden = rows.length > 0;
    form.querySelector('[data-po-total]').textContent = money(total);
    if (currency) {
      var rate = code() === 'USD' ? null : Core.fxRate(table(), code(), day());
      var hint = form.querySelector('[data-po-rate]');
      var usd = form.querySelector('[data-po-usd]');
      hint.hidden = code() === 'USD';
      hint.classList.toggle('text-danger', !rate);
      hint.textContent = hint.hidden ? '' : (rate ? Core.fxSentence(table(), code(), rate, locale) : window.JEK.t('js.fx_no_rate'));
      usd.hidden = !rate;
      if (rate) usd.querySelector('dd').textContent = Core.formatMoney(Core.fxToUsd(table(), code(), total, day()), locale);
    }
  }

  // Autre monnaie : les coûts déjà saisis sont convertis.
  if (currency) currency.addEventListener('change', function () {
    Array.prototype.forEach.call(body.querySelectorAll('[data-in="cost"]'), function (input) {
      var value = number(input);
      if (isFinite(value) && (code() === 'USD' || Core.fxRate(table(), code(), day()))) input.value = localNumber(Core.fxFromUsd(table(), code(), Core.fxUnitUsd(table(), from, value, day()), day()));
    });
    from = code();
  });

  add.addEventListener('change', function () {
    if (!add.value) return;
    var tr = addLine(add.value);
    add.value = '';
    add.dispatchEvent(new Event('smart:refresh'));
    refresh();
    if (tr) { var input = tr.querySelector('[data-in="quantity"]'); input.focus(); input.select(); }
  });

  body.addEventListener('click', function (event) {
    var button = event.target.closest('[data-po-remove]');
    if (!button) return;
    button.closest('tr').remove();
    refresh();
  });

  // Entrée dans une ligne : retour à la recherche pour l'article suivant, sans envoyer le formulaire.
  body.addEventListener('keydown', function (event) {
    if (event.key !== 'Enter') return;
    event.preventDefault();
    var search = document.getElementById('po-add-smart');
    if (search) search.focus();
  });

  form.addEventListener('input', refresh);
  form.addEventListener('change', refresh);
  data.lines.forEach(function (line) { addLine(line.id, line); });
  refresh();
})(window.JEKCore, window.JEKTables);
