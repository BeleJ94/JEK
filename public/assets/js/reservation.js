/*
 * Saisie d'une réservation à plusieurs articles (grille façon document commercial).
 *  - la recherche « Ajouter un article » ajoute une ligne (ou ramène à la ligne déjà présente) ;
 *  - chaque ligne : disponible dans le dépôt choisi, quantité, prix unitaire (prix de vente proposé), remise %, TVA de
 *    l'article (activée ou non sur sa fiche, à son taux), total ;
 *  - le pied calcule remise, hors taxe, TVA, TTC, acompte et reste à payer.
 * Champs envoyés : lines[idArticle][quantity | unit_price | discount]. Le serveur refait tous les contrôles.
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
  var add = form.querySelector('[data-res-add]');
  var warehouse = form.querySelector('[data-res-warehouse]');
  var deposit = form.querySelector('[data-res-deposit]');
  var total = function (name) { return form.querySelector('[data-res-total="' + name + '"]'); };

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
    var tr = document.createElement('tr');
    tr.dataset.id = id;
    tr.innerHTML = '<td class="sd-table__no"></td>'
      + '<td><strong>' + esc(p.name) + '</strong><span class="cell-id__sub">' + esc(p.sku) + '</span></td>'
      + '<td class="num nowrap" data-cell="free"></td>'
      + '<td class="num nowrap"><input class="input sd-in" inputmode="decimal" name="' + name('quantity') + '" value="' + esc(values.quantity || '') + '" data-in="quantity" aria-label="' + esc(p.name) + '"> <span class="sd-unit muted">' + esc(p.unit) + '</span></td>'
      + '<td class="num"><input class="input sd-in" inputmode="decimal" name="' + name('unit_price') + '" value="' + esc(values.unit_price || (p.price !== null && p.price !== undefined ? localNumber(p.price) : '')) + '" data-in="price"></td>'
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
    var rows = body.querySelectorAll('tr');
    Array.prototype.forEach.call(rows, function (tr, index) {
      var p = data.products[tr.dataset.id];
      var level = (p.levels || {})[warehouse.value] || {};
      var free = Number(level.good || 0) - Number(level.reserved || 0);
      var input = function (name) { return tr.querySelector('[data-in="' + name + '"]'); };
      var q = number(input('quantity'));
      var price = number(input('price'));
      var discount = number(input('discount'));
      var over = isFinite(q) && q > free;
      tr.querySelector('.sd-table__no').textContent = index + 1;
      var freeCell = tr.querySelector('[data-cell="free"]');
      freeCell.textContent = qty(free) + ' ' + p.unit;
      freeCell.className = 'num nowrap' + (over || free <= 0 ? ' sd-bad' : '');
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
    paid = isFinite(paid) ? paid : 0;
    total('gross').textContent = money(gross);
    total('discount').textContent = gross - net > 0 ? '− ' + money(gross - net) : money(0);
    total('net').textContent = money(net);
    total('tax').textContent = money(taxAmount);
    total('total').textContent = money(ttc);
    total('deposit').textContent = paid > 0 ? '− ' + money(paid) : money(0);
    total('balance').textContent = money(Math.max(0, ttc - paid));
    deposit.classList.toggle('is-invalid', paid > ttc + 0.001);
    form.dataset.total = String(ttc);
  }

  add.addEventListener('change', function () {
    if (!add.value) return;
    var tr = addLine(add.value);
    add.value = '';
    add.dispatchEvent(new Event('smart:refresh'));
    refresh();
    if (tr) { var input = tr.querySelector('[data-in="quantity"]'); input.focus(); input.select(); }
  });

  body.addEventListener('click', function (event) {
    var button = event.target.closest('[data-res-remove]');
    if (!button) return;
    button.closest('tr').remove();
    refresh();
  });

  // Entrée dans une ligne : retour à la recherche pour l'article suivant, sans envoyer le formulaire.
  body.addEventListener('keydown', function (event) {
    if (event.key !== 'Enter') return;
    event.preventDefault();
    var search = document.getElementById('res-add-smart');
    if (search) search.focus();
  });

  form.querySelector('[data-res-pay-all]').addEventListener('click', function () {
    deposit.value = localNumber(form.dataset.total || '0');
    refresh();
  });

  form.addEventListener('input', refresh);
  form.addEventListener('change', refresh);
  data.lines.forEach(function (line) { addLine(line.id, line); });
  refresh();
})(window.JEKCore, window.JEKTables);
