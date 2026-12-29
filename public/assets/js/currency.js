/*
 * Saisies en plusieurs monnaies ; le serveur refait tous les calculs (TreasuryService).
 *  - [data-fx-pay] : règlement d'un montant dû en dollars (data-fx-due). La monnaie vient d'une liste [data-fx-currency] ou du
 *    compte choisi (data-fx-accounts : { compte: monnaie }) ; en changer convertit le montant déjà saisi ;
 *  - [data-fx-sim] : ce que le client doit payer dans chaque monnaie ; [data-fx-pick] choisit celle du paiement ;
 *  - [data-fx-change] : somme remise en espèces et monnaie à rendre (aide au caissier, rien n'est envoyé) ;
 *  - [data-fx-transfer] : virement ; entre deux monnaies, la somme reçue apparaît avec le taux qu'elle représente ;
 *  - [data-fx-plan] : échéance, dans la monnaie de son compte ;
 *  - [data-fx-equiv] : prix ou coût d'un article, avec son équivalent en dollars au taux du jour.
 * Les taux sont dans [data-fx-rates]. Les écouteurs sont posés sur le document : ils suivent les fiches rafraîchies.
 */
(function ($, Core) {
  'use strict';
  if (!$ || !Core || !window.JEK) return;
  var t = window.JEK.t;
  var locale = window.JEK.locale;
  var USD = 'USD';

  function table() {
    var el = document.querySelector('[data-fx-rates]');
    return el ? JSON.parse(el.textContent) : {};
  }
  function parse(input) {
    var v = String(input.value).replace(/\s/g, '').replace(',', '.');
    return v === '' ? NaN : Number(v);
  }
  function write(input, value) {
    var text = String(value);
    input.value = input.type === 'number' ? text : text.replace('.', locale === 'en' ? '.' : ',');
  }
  function dayOf(form) {
    var el = form.querySelector('[name="paid_on"], [name="moved_on"], [name="reserved_on"]');
    return el && el.value ? el.value : new Date().toISOString().slice(0, 10);
  }
  function accounts(form) { return JSON.parse(form.dataset.fxAccounts || '{}'); }
  function show(v, code) { return Core.formatCurrency(v, code, locale); }

  // ---- Règlement d'un montant en dollars
  function payCurrency(form) {
    var select = form.querySelector('[data-fx-currency]');
    if (select) return select.value;
    var account = form.querySelector('[name="account_id"]');
    return (account && accounts(form)[account.value]) || form.dataset.fxCode || USD;
  }
  function payHint(form) {
    var hint = form.querySelector('[data-fx-hint]');
    var unit = form.querySelector('[data-fx-unit]');
    var code = payCurrency(form);
    if (unit) unit.textContent = Core.currencySymbolOf(code);
    if (!hint) return;
    var over = tooMuch(form);
    var go = form.querySelector('[data-fx-go]');
    if (go) go.closest('button').disabled = over;
    hint.hidden = code === USD && !over;
    if (over) {
      hint.classList.add('text-danger');
      hint.textContent = t('js.fx_over', { amount: show(Core.fxFromUsd(table(), code, Number(form.dataset.fxDue), dayOf(form), true), code) });
      return;
    }
    hint.classList.remove('text-danger');
    if (code === USD) return;
    var rate = Core.fxRate(table(), code, dayOf(form));
    var value = parse(form.querySelector('[data-fx-amount]'));
    hint.classList.toggle('text-danger', !rate);
    hint.textContent = !rate ? t('js.fx_no_rate')
      : t('js.fx_pays', { amount: Core.formatMoney(isFinite(value) ? payUsd(form) : 0, locale), rate: Core.fxSentence(table(), code, rate, locale) });
  }
  /** Ce que la somme saisie règle, en dollars (un petit dépassement d'arrondi règle juste le montant dû). */
  function payUsd(form) {
    var code = payCurrency(form);
    var value = parse(form.querySelector('[data-fx-amount]'));
    if (!isFinite(value)) return 0;
    var usd = Core.fxToUsd(table(), code, value, dayOf(form));
    var due = Number(form.dataset.fxDue);
    return code !== USD && isFinite(due) && usd > due && usd <= due + 0.0501 ? due : usd;
  }
  /** La somme saisie dépasse ce que le client doit. */
  function tooMuch(form) {
    var due = Number(form.dataset.fxDue);
    var code = payCurrency(form);
    if (!(due > 0) || (code !== USD && !Core.fxRate(table(), code, dayOf(form)))) return false;
    return payUsd(form) > due + 0.001;
  }
  function payConvert(form) {
    var input = form.querySelector('[data-fx-amount]');
    var from = form.dataset.fxFrom || USD;
    var to = payCurrency(form);
    form.dataset.fxFrom = to;
    var value = parse(input);
    if (from === to || !isFinite(value)) return;
    var day = dayOf(form);
    var due = Number(form.dataset.fxDue);
    var usd = Core.fxToUsd(table(), from, value, day);
    // Jamais plus que ce qui est dû : une somme laissée dans une autre monnaie ne doit pas être convertie deux fois.
    if (isFinite(due) && due > 0 && usd > due - 0.05) usd = due;
    if (to !== USD && !Core.fxRate(table(), to, day)) return;
    write(input, Core.fxFromUsd(table(), to, usd, day, true));
    input.dispatchEvent(new Event('input', { bubbles: true })); // les totaux de la page suivent
  }

  // ---- Ce que le client doit payer, dans chaque monnaie, et la monnaie à rendre
  function simulate(form) {
    var sim = form.querySelector('[data-fx-sim]');
    if (!sim) return;
    var due = Number(form.dataset.fxDue);
    var day = dayOf(form);
    var current = payCurrency(form);
    sim.hidden = !(due > 0);
    Array.prototype.forEach.call(sim.querySelectorAll('[data-fx-sim-row]'), function (row) {
      var code = row.dataset.fxSimRow;
      var entry = code === USD ? null : ((table()[code] || {}).rates || []).filter(function (r) { return r[0] <= day; })[0];
      var known = code === USD || !!entry;
      row.querySelector('[data-fx-sim-amount]').textContent = known ? show(Core.fxFromUsd(table(), code, due, day, true), code) : Core.currencySymbolOf(code);
      var note = row.querySelector('[data-fx-sim-rate]');
      if (note && table()[code]) {
        note.textContent = known ? Core.fxSentence(table(), code, Number(entry[1]), locale) : t('js.fx_no_rate_short');
        note.title = known ? t('js.fx_since', { day: Core.formatDate(entry[0], locale) }) : t('js.fx_no_rate');
      }
      row.classList.toggle('is-on', code === current);
      if (row.dataset.fxPick) { row.setAttribute('aria-pressed', String(code === current)); row.disabled = !known; }
    });
    // Le bouton dit ce qui sera encaissé.
    var go = form.querySelector('[data-fx-go]');
    var asked = parse(form.querySelector('[data-fx-amount]'));
    if (go) go.textContent = asked > 0 ? show(asked, current) : '';
  }
  function change(form) {
    var box = form.querySelector('[data-fx-change]');
    if (!box) return;
    var method = form.querySelector('[name="method"], [name="deposit_method"]');
    box.hidden = !!method && method.value !== 'cash';
    var out = box.querySelector('[data-fx-change-out]');
    var given = parse(box.querySelector('[data-fx-given]'));
    var asked = parse(form.querySelector('[data-fx-amount]'));
    var code = payCurrency(form);
    if (!isFinite(given) || !isFinite(asked)) { out.textContent = ''; return; }
    var left = Math.round((given - asked) * 100) / 100;
    out.classList.toggle('text-danger', left < 0);
    out.textContent = left === 0 ? t('js.fx_exact') : t(left > 0 ? 'js.fx_change' : 'js.fx_missing', { amount: show(Math.abs(left), code) });
  }

  // ---- Virement et change
  function transfer(form) {
    var map = accounts(form);
    var from = map[form.elements.account_id.value];
    var to = map[form.elements.to_account_id.value];
    var row = form.querySelector('[data-fx-received]');
    if (!row) return;
    var input = row.querySelector('input');
    var exchange = !!from && !!to && from !== to;
    row.hidden = !exchange;
    input.disabled = !exchange;
    if (!exchange) return;
    var day = dayOf(form);
    var sent = parse(form.elements.amount);
    var rates = table();
    var known = (from === USD || Core.fxRate(rates, from, day)) && (to === USD || Core.fxRate(rates, to, day));
    if (!input.dataset.touched && isFinite(sent) && known) {
      write(input, Core.fxFromUsd(rates, to, Core.fxToUsd(rates, from, sent, day), day));
    }
    row.querySelector('label').textContent = t('js.fx_received', { currency: Core.currencySymbolOf(to) });
    var got = parse(input);
    var hint = row.querySelector('.hint');
    if (!known) { hint.textContent = t('js.fx_no_rate'); return; }
    // Taux appliqué : celui que donnent les deux sommes.
    var foreign = to === USD ? from : to;
    var usdSide = from === USD ? sent : (to === USD ? got : Core.fxToUsd(rates, from, sent, day));
    var other = foreign === from ? sent : got;
    var applied = usdSide > 0 && other > 0 ? (rates[foreign].perUsd ? other / usdSide : usdSide / other) : 0;
    hint.textContent = applied ? t('js.fx_applied', { rate: Core.fxSentence(rates, foreign, applied, locale), day: Core.fxSentence(rates, foreign, Core.fxRate(rates, foreign, day), locale) }) : '';
  }

  // ---- Échéance : la monnaie suit le compte choisi
  function plan(form) {
    var select = form.querySelector('[name="currency"]');
    var code = accounts(form)[form.elements.account_id.value];
    if (!select) return;
    if (code) select.value = code;
    Array.prototype.forEach.call(select.options, function (o) { o.disabled = !!code && o.value !== code; });
  }

  // ---- Prix ou coût dans une monnaie : équivalent en dollars
  function equiv(box) {
    var code = box.querySelector('select').value;
    var hint = box.querySelector('[data-fx-equiv-hint]');
    var value = parse(box.querySelector('input'));
    var day = new Date().toISOString().slice(0, 10);
    hint.hidden = code === USD || !isFinite(value);
    if (hint.hidden) return;
    hint.textContent = t('js.fx_equiv', { amount: Core.formatNumber(Core.fxUnitUsd(table(), code, value, day), locale, value > 0 && Core.fxUnitUsd(table(), code, value, day) < 1 ? 4 : 2) + ' ' + Core.currencySymbolOf(USD),
      rate: Core.fxSentence(table(), code, Core.fxRate(table(), code, day), locale) });
  }

  function refresh(form) {
    if (form.matches('[data-fx-pay]')) { payHint(form); simulate(form); change(form); }
    if (form.matches('[data-fx-transfer]')) transfer(form);
    if (form.matches('[data-fx-plan]')) plan(form);
  }
  function start() {
    document.querySelectorAll('[data-fx-pay]').forEach(function (form) { 
      // data-fx-from : monnaie du montant proposé par le serveur, à convertir si le compte est dans une autre.
      if (form.dataset.fxFrom) payConvert(form); else form.dataset.fxFrom = payCurrency(form);
    });
    document.querySelectorAll('[data-fx-pay], [data-fx-transfer], [data-fx-plan]').forEach(refresh);
  }

  $(document).on('input change', '[data-fx-pay], [data-fx-transfer], [data-fx-plan]', function (e) {
    var form = this;
    if (form.matches('[data-fx-pay]') && e.type === 'change' && (e.target.matches('[data-fx-currency]') || e.target.name === 'account_id')) payConvert(form);
    if (form.matches('[data-fx-transfer]')) {
      if (e.target.name === 'received') e.target.dataset.touched = e.target.value === '' ? '' : '1';
      else if (/account_id$/.test(e.target.name)) form.elements.received.dataset.touched = '';
    }
    refresh(form);
  });
  $(document).on('click', '[data-fx-pick]', function () {
    var form = this.closest('[data-fx-pay]');
    var select = form && form.querySelector('[data-fx-currency]');
    if (!select) return;
    // Encaissement : la case annonce ce que le client doit, c'est ce montant qui est repris (un versement partiel se saisit ensuite).
    var whole = form.hasAttribute('data-fx-whole');
    if (!whole && select.value === this.dataset.fxPick) return;
    select.value = this.dataset.fxPick;
    if (whole) {
      form.dataset.fxFrom = select.value;
      write(form.querySelector('[data-fx-amount]'), Core.fxFromUsd(table(), select.value, Number(form.dataset.fxDue), dayOf(form), true));
    }
    // La somme remise était dans l'autre monnaie.
    var given = form.querySelector('[data-fx-given]');
    if (given) given.value = '';
    select.dispatchEvent(new Event('change', { bubbles: true }));
  });
  $(document).on('input change', '[data-fx-equiv]', function () { equiv(this); });
  document.querySelectorAll('[data-fx-equiv]').forEach(equiv);
  document.addEventListener('live:refreshed', start);
  window.JEK.fx = { payUsd: payUsd, refresh: refresh, table: table };
  start();
})(window.jQuery, window.JEKCore);
