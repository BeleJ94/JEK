/*
 * Trésorerie. Un seul script pour les pages du module ; chaque partie ne s'active que si sa page est affichée :
 * - composants communs : onglets [data-tabs], fenêtres <dialog> [data-dialog-open], tableau dépliable [data-tree-group] ;
 * - /treasury (aperçu) : liquidité réelle et prévue, un clic ouvre le journal du jour ou la position ;
 * - /treasury/journal et fiche de compte : fiche d'un mouvement (justificatif), vues enregistrées du journal ;
 * - /treasury/create : solde du compte choisi sous la liste, fournisseur proposé pour un achat ;
 * - /treasury/closings : comptage par coupures, écart calculé pendant la saisie, brouillard imprimable ;
 * - /treasury/planned : catégories selon le sens, fenêtre de règlement ;
 * - /treasury/journal, onglet Synthèse : relevé des comptes en Excel ou en PDF.
 */
(function ($, Core) {
  'use strict';
  if (!$ || !Core) return;

  var t = window.JEK.t;
  var locale = window.JEK.locale;
  var esc = Core.escapeHtml;
  // code : monnaie du compte ; en dollars sans elle.
  var money = function (v, code) { return Core.formatCurrency(v, code, locale); };
  var date = function (v) { return v ? Core.formatDate(v, locale) : '—'; };
  var signedMoney = function (v, code) { var n = Number(v); return (n < 0 ? '−' : '+') + money(Math.abs(n), code); };
  var TYPE_TONE = { 'in': 'success', out: 'warning', transfer_in: 'info', transfer_out: 'info', adjust: 'neutral' };
  function icons() { if (window.lucide) window.lucide.createIcons(); }
  function readJson(selector) {
    var el = document.querySelector(selector);
    return el ? JSON.parse(el.textContent) : null;
  }
  function failed(xhr) {
    var json = xhr && xhr.responseJSON;
    var msg = json && (json.message || (json.errors && Object.keys(json.errors).map(function (k) { return json.errors[k]; }).join('\n')));
    Swal.fire({ icon: 'error', title: t('js.error'), text: msg || t('js.error_generic') });
  }

  // ================================================================ Page principale
  var root = document.querySelector('[data-treasury]');
  if (root) {
    window.JEK.rowModals = window.JEK.rowModals || {};
    window.JEK.rowModals.treasury = function (row) {
      $.getJSON(Core.fillUrl(root.dataset.movementUrl, { id: row.id })).done(openMovement).fail(failed);
    };
  }

  function openMovement(m) {
    var P = window.JEK.sheetParts;
    var canManage = root.dataset.canManage === '1';
    var proofUrl = Core.fillUrl(root.dataset.proofUrl, { id: m.id });
    var hasProof = Number(m.has_proof) === 1;
    var related = [];
    if (m.reservation_reference) related.push(t('js.treasury_reservation') + ' ' + m.reservation_reference);
    if (m.linked_reference) related.push(t('js.treasury_linked', { ref: m.linked_reference, account: m.linked_account || '' }));
    if (m.closing_reference) related.push(t('js.treasury_closing') + ' ' + m.closing_reference);
    var cur = m.currency;
    // Compte en francs ou en euros : équivalent en dollars et taux de ce mouvement ; change : ce qui est entré ou sorti en face.
    var foreign = [];
    if (m.rate) foreign.push([t('js.treasury_in_dollars'), money(Math.abs(Number(m.amount_usd))) + ' · ' + Core.fxSentence({}, cur, Number(m.rate), locale)]);
    if (m.linked_currency && m.linked_currency !== cur) foreign.push([t('js.treasury_exchange'), money(Math.abs(Number(m.linked_amount)), m.linked_currency) + ' · ' + (m.linked_account || '')]);
    var facts = [
      [t('js.date'), date(m.moved_on)],
      [t('js.treasury_account'), m.account_name + ' (' + m.account_code + ')'],
      [t('fields.type'), t('treasury_type.' + m.type)],
      [t('js.treasury_category'), t('treasury_category.' + m.category)],
      [t('js.treasury_label'), m.label || '—'],
      [t('js.treasury_counterpart'), m.counterpart || m.supplier_name || '—'],
      [t('fields.document'), m.document || '—'],
      [t('js.treasury_related'), related.join(' · ') || '—'],
      [t('js.user'), (m.user_name || '—') + ' · ' + Core.formatDate(m.created_at, locale, true)]
    ].concat(foreign);
    var proof = hasProof
      ? '<p class="tr-proof tr-proof--ok"><i data-lucide="paperclip"></i><a href="' + esc(proofUrl) + '" target="_blank" rel="noopener">' + esc(m.proof_name) + '</a>'
        + '<small class="muted">' + esc(Core.formatDate(m.proof_at, locale, true)) + '</small></p>'
      : '<p class="tr-proof tr-proof--missing"><i data-lucide="file-question"></i>' + esc(t(Number(m.amount) < 0 ? 'js.treasury_proof_missing_out' : 'js.treasury_proof_missing')) + '</p>';
    if (canManage) {
      proof += '<label class="btn btn--sm tr-proof__upload"><i data-lucide="upload"></i>' + esc(t(hasProof ? 'js.treasury_proof_replace' : 'js.treasury_proof_add'))
        + '<input type="file" accept="image/*,application/pdf" hidden data-proof-input></label><small class="muted">' + esc(t('js.treasury_proof_hint')) + '</small>';
    }
    var body = P.tiles([
      [t('js.treasury_amount'), signedMoney(m.amount, cur), Number(m.amount) < 0 ? 'danger' : 'success'],
      [t('js.treasury_balance_before'), money(m.balance_before, cur), ''],
      [t('js.treasury_balance_after'), money(m.balance_after, cur), '']
    ]) + P.section(t('js.treasury_details'), P.facts(facts)) + P.section(t('js.treasury_proof'), proof);

    window.JEK.openSheet({
      icon: 'wallet', title: m.reference, sub: m.label || t('treasury_category.' + m.category),
      badge: Core.badge(TYPE_TONE[m.type] || 'neutral', t('treasury_type.' + m.type)), body: body,
      href: m.reservation_id ? Core.fillUrl(root.dataset.reservationUrl, { id: m.reservation_id }) : null,
      sheet: function () {
        return { title: t('js.treasury_sheet_title') + ' ' + m.reference, subtitle: m.account_name,
          sections: [{ title: t('js.treasury_details'), facts: [[t('js.treasury_amount'), signedMoney(m.amount, cur)], [t('js.treasury_balance_before'), money(m.balance_before, cur)], [t('js.treasury_balance_after'), money(m.balance_after, cur)]]
            .concat(facts).concat([[t('js.treasury_proof'), hasProof ? m.proof_name : t('js.treasury_proof_none')]]) }] };
      },
      onOpen: function (popup) {
        var input = popup.querySelector('[data-proof-input]');
        if (!input) return;
        input.addEventListener('change', function () {
          if (!input.files.length) return;
          var data = new FormData();
          data.append('proof_file', input.files[0]);
          data.append('_csrf', root.dataset.csrf);
          Swal.fire({ title: t('js.uploading', { n: 1 }), allowOutsideClick: false, didOpen: function () { Swal.showLoading(); } });
          $.ajax({ url: proofUrl, method: 'POST', data: data, processData: false, contentType: false }).done(function (res) {
            Swal.fire({ icon: 'success', title: res.message, timer: 1400, showConfirmButton: false });
            var table = document.querySelector('table[data-table="treasury"]');
            if (table && $.fn.DataTable.isDataTable(table)) $(table).DataTable().ajax.reload(null, false);
          }).fail(failed);
        });
      }
    });
  }

  // ================================================================ Saisie d'un mouvement
  var entry = document.querySelector('[data-treasury-form]');
  if (entry) {
    var balances = JSON.parse(entry.dataset.balances || '{}');
    var account = entry.querySelector('[data-balance-for]');
    var amount = entry.elements.amount;
    var hint = account && account.closest('.field').querySelector('.hint');
    var currencies = JSON.parse(entry.dataset.fxAccounts || '{}');
    var showBalance = function () {
      if (!hint) return;
      var b = balances[account.value];
      if (b === undefined) { hint.textContent = ''; return; }
      var after = account.dataset.balanceFor === 'in' ? b + Number(amount.value || 0) : b - Number(amount.value || 0);
      hint.textContent = t('js.treasury_balance_hint', { balance: money(b, currencies[account.value]), after: money(after, currencies[account.value]) });
      hint.classList.toggle('text-danger', after < 0);
    };
    $(account).on('change', showBalance);
    $(amount).on('input', showBalance);
    showBalance();

    // Recette « Vente » : on choisit la réservation à encaisser ; le montant dû se remplit dans la monnaie du compte (currency.js).
    var saleBox = entry.querySelector('[data-tr-sale]');
    if (saleBox) {
      var sale = entry.elements.reservation_id;
      var submit = entry.querySelector('[type="submit"]');
      var onSale = function () { return entry.elements.category.value === 'sale'; };
      var chosen = function () { return sale && sale.value !== '' ? sale.selectedOptions[0] : null; };
      var applyKind = function () {
        var on = onSale();
        saleBox.hidden = !on;
        if (sale) sale.disabled = !on;
        ['label', 'counterpart'].forEach(function (name) {
          var input = entry.elements[name];
          input.disabled = on;
          input.closest('.field').hidden = on;
        });
        submit.disabled = on && !sale; // aucune vente à encaisser
        entry.toggleAttribute('data-fx-pay', on && !!chosen());
      };
      var applySale = function (keepAmount) {
        applyKind();
        var option = onSale() ? chosen() : null;
        if (!option) {
          entry.dataset.fxDue = '0';
          saleBox.querySelectorAll('[data-fx-sim], [data-fx-hint]').forEach(function (el) { el.hidden = true; });
          return;
        }
        entry.dataset.fxDue = option.dataset.due;
        // Facture confiée par un autre site : son compte est imposé.
        if (option.dataset.account && account.value !== option.dataset.account) account.value = option.dataset.account;
        var code = currencies[account.value] || 'USD';
        entry.dataset.fxFrom = code;
        if (!keepAmount) {
          var date = entry.elements.moved_on.value;
          amount.value = code === 'USD' || Core.fxRate(window.JEK.fx.table(), code, date) ? Core.fxFromUsd(window.JEK.fx.table(), code, Number(option.dataset.due), date, true) : '';
        }
        amount.dispatchEvent(new Event('input', { bubbles: true }));
      };
      $(entry.elements.category).on('change', function () { applySale(false); });
      $(sale).on('change', function () { applySale(false); });
      applySale(amount.value !== '');
    }

    // Le fournisseur n'a de sens que pour un achat.
    var supplier = entry.querySelector('[data-supplier-for]');
    var category = entry.elements.category;
    if (supplier && category) {
      var toggle = function () { supplier.closest('.field').hidden = category.value !== supplier.dataset.supplierFor; };
      $(category).on('change', toggle);
      toggle();
    }
  }

  // ================================================================ Composants de page (onglets, fenêtres, arbre)

  // Onglets [data-tabs] : boutons role=tab, panneaux désignés par aria-controls. Une liste affichée est recalée.
  $(document).on('click', '[data-tabs] [role="tab"]', function () {
    var tabs = this.closest('[data-tabs]');
    tabs.querySelectorAll('[role="tab"]').forEach(function (b) {
      var on = b === this;
      b.setAttribute('aria-selected', String(on));
      var panel = document.getElementById(b.getAttribute('aria-controls'));
      if (panel) panel.hidden = !on;
    }, this);
    var shown = document.getElementById(this.getAttribute('aria-controls'));
    if (shown && $.fn.DataTable) $(shown).find('table[data-table]').each(function () { if ($.fn.DataTable.isDataTable(this)) $(this).DataTable().columns.adjust(); });
  });

  // Fenêtres de saisie (<dialog>) : ouvertes par [data-dialog-open], rouvertes au chargement après une erreur.
  // Elles se ferment le temps de la confirmation d'enregistrement (app.js) et se rouvrent si elle est annulée.
  function openDialog(dlg) { if (dlg && !dlg.open) { dlg.showModal(); icons(); var f = dlg.querySelector('input:not([type=hidden]), select'); if (f) f.focus(); } }
  $(document).on('click', '[data-dialog-open]', function () { openDialog(document.getElementById(this.dataset.dialogOpen)); });
  $(document).on('click', '[data-dialog-close]', function () { this.closest('dialog').close(); });
  document.querySelectorAll('dialog.fx-dialog').forEach(function (dlg) {
    var form = dlg.querySelector('form');
    if (form) {
      form.addEventListener('submit', function () { if (dlg.open) dlg.close(); }, true);
      $(form).on('jek:cancelled', function () { openDialog(dlg); });
    }
    if (dlg.hasAttribute('data-open-on-load')) openDialog(dlg);
  });

  // Tableau dépliable (position) : un clic ou Entrée sur un groupe affiche ses lignes de détail.
  function toggleGroup(row, open) {
    open = open === undefined ? row.getAttribute('aria-expanded') !== 'true' : open;
    row.setAttribute('aria-expanded', String(open));
    document.querySelectorAll('[data-tree-child="' + row.dataset.treeGroup + '"]').forEach(function (r) { r.hidden = !open; });
  }
  $(document).on('click keydown', '[data-tree-group]', function (e) {
    if (e.type === 'keydown' && e.key !== 'Enter' && e.key !== ' ') return;
    if ($(e.target).closest('a').length) return;
    e.preventDefault();
    toggleGroup(this);
  });
  $(document).on('click', '[data-tree-toggle-all]', function () {
    var groups = document.querySelectorAll('[data-tree-group]');
    var open = Array.prototype.some.call(groups, function (g) { return g.getAttribute('aria-expanded') !== 'true'; });
    groups.forEach(function (g) { toggleGroup(g, open); });
  });

  // ================================================================ Aperçu : liquidité réelle et prévue
  var overview = document.querySelector('[data-treasury-overview]');
  var liquidity = readJson('[data-liquidity-data]');
  if (overview && liquidity && window.Chart) {
    var accent = getComputedStyle(document.documentElement).getPropertyValue('--accent').trim() || '#2563eb';
    var real = liquidity.real;
    var projected = [];
    var run = Number(liquidity.total);
    liquidity.forecast.forEach(function (f) { run += Number(f['in']) - Number(f.out); projected.push({ day: f.day, balance: Math.round(run * 100) / 100, 'in': f['in'], out: f.out }); });
    var all = real.map(function (p) { return { day: p.day, balance: p.balance, real: true }; }).concat(projected);
    // Courbe : réel en trait plein et zone, prévision en pointillé (raccordée au dernier jour réel).
    var lastReal = real.length - 1;
    var ctx = overview.querySelector('[data-liquidity-chart]');
    var fill = ctx.getContext('2d').createLinearGradient(0, 0, 0, 260);
    fill.addColorStop(0, accent + '40');
    fill.addColorStop(1, accent + '00');
    new window.Chart(ctx, {
      type: 'line',
      data: {
        labels: all.map(function (p) { return Core.formatDate(p.day, locale).replace(/\/\d{4}$/, ''); }),
        datasets: [
          { label: t('js.treasury_real'), data: all.map(function (p, i) { return i <= lastReal ? p.balance : null; }),
            borderColor: accent, backgroundColor: fill, fill: true, tension: 0.3, borderWidth: 2.5,
            pointRadius: 3, pointHoverRadius: 7, pointHitRadius: 10, pointBackgroundColor: '#fff', pointBorderColor: accent, pointBorderWidth: 2 },
          { label: t('js.treasury_projected'), data: all.map(function (p, i) { return i >= lastReal ? p.balance : null; }),
            borderColor: accent, borderDash: [6, 4], borderWidth: 2, fill: false, tension: 0.3,
            pointRadius: function (c) { return c.dataIndex === lastReal ? 0 : 3; }, pointHoverRadius: 7, pointHitRadius: 10,
            pointBackgroundColor: '#fff', pointBorderColor: accent + 'aa', pointBorderWidth: 2 }
        ]
      },
      options: {
        maintainAspectRatio: false, spanGaps: false, interaction: { mode: 'index', intersect: false },
        plugins: { legend: { position: 'bottom', labels: { boxWidth: 18, boxHeight: 2 } }, tooltip: {
          filter: function (item) { return !(item.datasetIndex === 1 && item.dataIndex === lastReal); },
          callbacks: {
            title: function (items) { return date(all[items[0].dataIndex].day); },
            label: function (item) { return item.dataset.label + ' : ' + money(item.parsed.y); },
            afterBody: function (items) {
              var p = all[items[0].dataIndex];
              var lines = p.real ? [] : [t('js.treasury_in') + ' : +' + money(p['in']), t('js.treasury_out') + ' : −' + money(p.out)];
              return lines.concat([t('js.treasury_chart_click')]);
            }
          } } },
        scales: { x: { grid: { display: false }, ticks: { maxTicksLimit: 9 } },
          y: { grid: { color: '#eef0f3' }, ticks: { callback: function (v) { return Core.formatNumber(v, locale, 0); } } } },
        onHover: function (e, els) { e.native.target.style.cursor = els.length ? 'pointer' : 'default'; },
        onClick: function (e, els) { if (els.length) showDay(all[els[0].index]); }
      }
    });

    // Fenêtre de détail d'un jour : solde, entrées et sorties, puis le détail (réel ou prévu).
    var showDay = function (p) {
      var prev = all[all.indexOf(p) - 1];
      Swal.fire({ title: date(p.day), didOpen: function () { Swal.showLoading(); }, allowOutsideClick: true, showConfirmButton: false });
      $.getJSON(overview.dataset.dayUrl, { day: p.day }).done(function (d) {
        var row = function (cells, cls) { return '<tr' + (cls ? ' class="' + cls + '"' : '') + '>' + cells.map(function (c, i) { return '<td' + (i === cells.length - 1 ? ' class="dt-right nowrap"' : '') + '>' + c + '</td>'; }).join('') + '</tr>'; };
        var amt = function (v) { var n = Number(v); return '<strong class="' + (n < 0 ? 'text-danger' : 'text-success') + '">' + (n < 0 ? '−' : '+') + esc(money(Math.abs(n))) + '</strong>'; };
        var rows = [];
        var inSum = 0, outSum = 0;
        d.movements.forEach(function (m) {
          if (m.amount > 0) inSum += m.amount; else outSum -= m.amount;
          rows.push(row(['<strong>' + esc(m.reference) + '</strong><span class="cell-id__sub">' + esc(m.account) + '</span>', esc(m.label || t('treasury_category.' + m.category)) + '<span class="cell-id__sub">' + esc(t('treasury_category.' + m.category)) + (m.native ? ' · ' + esc(m.native) : '') + '</span>', amt(m.amount)]));
        });
        d.receipts.forEach(function (r) {
          inSum += r.amount;
          rows.push(row(['<strong>' + esc(r.reference) + '</strong><span class="cell-id__sub">' + esc(t('js.treasury_receipt_expected')) + '</span>', esc(r.customer), amt(r.amount)]));
        });
        d.planned.forEach(function (pl) {
          var v = pl.direction === 'out' ? -pl.amount : pl.amount;
          if (v > 0) inSum += v; else outSum -= v;
          var late = pl.due_on < p.day ? ' · ' + t('js.treasury_late_since', { day: date(pl.due_on) }) : '';
          rows.push(row(['<strong>' + esc(pl.label) + '</strong><span class="cell-id__sub">' + esc(t('js.treasury_planned_item')) + late + '</span>', esc(t('treasury_category.' + pl.category)) + (pl.account ? '<span class="cell-id__sub">' + esc(pl.account) + '</span>' : ''), amt(v)]));
        });
        var start = prev ? prev.balance : null;
        var facts = '<div class="liq-facts">'
          + (start !== null ? '<div><span>' + esc(t('js.treasury_opening')) + '</span><strong>' + esc(money(start)) + '</strong></div>' : '')
          + '<div><span>' + esc(t('js.treasury_in')) + '</span><strong class="' + (inSum ? 'text-success' : 'muted') + '">' + (inSum ? '+' : '') + esc(money(inSum)) + '</strong></div>'
          + '<div><span>' + esc(t('js.treasury_out')) + '</span><strong class="' + (outSum ? 'text-danger' : 'muted') + '">' + (outSum ? '−' : '') + esc(money(outSum)) + '</strong></div>'
          + '<div class="liq-facts__key"><span>' + esc(d.real ? t('js.treasury_balance_end') : t('js.treasury_balance_projected')) + '</span><strong>' + esc(money(p.balance)) + '</strong></div></div>';
        var body = rows.length
          ? '<div class="liq-list"><table class="table"><tbody>' + rows.join('') + '</tbody></table></div>'
          : '<p class="muted">' + esc(d.real ? t('js.treasury_no_movement_day') : t('js.treasury_nothing_planned')) + '</p>';
        var link = d.real
          ? overview.dataset.journalUrl + (overview.dataset.journalUrl.indexOf('?') === -1 ? '?' : '&') + 'from=' + p.day + '&to=' + p.day
          : overview.dataset.positionUrl;
        Swal.fire({
          title: date(p.day), html: '<span class="fx-pill fx-pill--' + (d.real ? 'good' : 'info') + '">' + esc(d.real ? t('js.treasury_real') : t('js.treasury_projected')) + '</span>' + facts + body,
          width: 680, customClass: { popup: 'liq-modal' }, showCloseButton: true, showConfirmButton: true, confirmButtonText: d.real ? t('js.treasury_see_movements') : t('js.treasury_see_position')
        }).then(function (res) { if (res.isConfirmed) window.location.href = link; });
      }).fail(function () { Swal.fire({ icon: 'error', title: t('js.error'), text: t('js.error_generic') }); });
    };
  }

  // ================================================================ Journal de caisse : comptage par coupures, brouillard
  // Mouvements : raccourcis (sens, période, sans justificatif) qui pilotent les filtres de la liste.
  var quick = document.querySelector('.mv-quick');
  var qform = document.querySelector('form[data-filters-for="treasury"]');
  if (quick && qform) {
    var field = function (name) { return qform.querySelector('[name="' + name + '"]'); };
    var iso = function (d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); };
    var apply = function (el) { $(el).trigger('change'); };
    var periodOf = function (v) {
      var now = new Date();
      if (v === 'today') return [iso(now), iso(now)];
      if (v === 'week') return [iso(new Date(now.getFullYear(), now.getMonth(), now.getDate() - 6)), iso(now)];
      if (v === 'month') return [iso(new Date(now.getFullYear(), now.getMonth(), 1)), iso(now)];
      if (v === 'last_month') return [iso(new Date(now.getFullYear(), now.getMonth() - 1, 1)), iso(new Date(now.getFullYear(), now.getMonth(), 0))];
      return ['', ''];
    };
    var markPeriod = function () {
      var from = field('from').value, to = field('to').value;
      quick.querySelectorAll('[data-quick-period] [data-value]').forEach(function (b) {
        var p = periodOf(b.dataset.value);
        b.setAttribute('aria-pressed', String(p[0] === from && p[1] === to));
      });
    };
    var markDirection = function () {
      var v = field('direction').value;
      quick.querySelectorAll('[data-quick-direction] button').forEach(function (b) { b.setAttribute('aria-pressed', String(b.dataset.value === v)); });
      quick.querySelector('[data-quick-proof]').setAttribute('aria-pressed', String(field('proof').value === 'without'));
    };
    $(quick).on('click', '[data-quick-direction] button', function () { field('direction').value = this.dataset.value; apply(field('direction')); });
    $(quick).on('click', '[data-quick-period] [data-value]', function () {
      var p = periodOf(this.dataset.value);
      field('from').value = p[0];
      field('to').value = p[1];
      apply(field('to'));
    });
    $(quick).on('click', '[data-quick-proof]', function () { field('proof').value = field('proof').value === 'without' ? '' : 'without'; apply(field('proof')); });
    $(qform).on('change', '[data-filter]', function () { markPeriod(); markDirection(); });
    markPeriod();
    markDirection();
  }

  // Position : masquer ou afficher les jours sans flux.
  $(document).on('change', '[data-pos-empty]', function () {
    var table = document.querySelector('[data-pos-table]');
    if (table) table.classList.toggle('hide-empty', this.checked);
  });

  // Historique des clôtures replié : la liste est recalée à l'ouverture.
  $('[data-cash-history]').on('toggle', function () {
    if (this.open && $.fn.DataTable) $(this).find('table[data-table]').each(function () { if ($.fn.DataTable.isDataTable(this)) $(this).DataTable().columns.adjust(); });
  });
  var cashbook = document.querySelector('[data-cashbook]');
  if (cashbook) {
    var book = JSON.parse(cashbook.dataset.book);
    var expected = Number(cashbook.dataset.expected);
    var unit = book.currency;
    var cents = unit === 'CDF' ? 0 : 2;
    var countForm = document.querySelector('[data-count-form]');
    var countedNow = null;
    if (countForm) {
      // Montant compté : saisi directement, ou calculé à partir des billets (le champ passe alors en lecture seule).
      var amountInput = countForm.querySelector('[data-count-amount]');
      var notesRow = countForm.querySelector('[data-count-notes]');
      var recount = function () {
        var total = 0;
        var byNotes = false;
        countForm.querySelectorAll('[data-denomination]').forEach(function (input) {
          var n = Math.max(0, parseInt(input.value, 10) || 0);
          if (n > 0) byNotes = true;
          var line = n * Number(input.dataset.denomination);
          total = Math.round((total + line) * 100) / 100;
          var out = input.nextElementSibling;
          if (out) out.textContent = n ? money(line, unit) : '—';
        });
        if (byNotes) amountInput.value = total.toFixed(cents);
        amountInput.readOnly = byNotes;
        var touched = amountInput.value !== '';
        if (!byNotes) total = Math.max(0, Number(amountInput.value) || 0);
        countedNow = touched ? total : null;
        var gapEl = countForm.querySelector('[data-count-gap]');
        var row = countForm.querySelector('[data-count-gap-row]');
        var diff = Math.round((total - expected) * 100) / 100;
        gapEl.textContent = !touched ? '—' : (diff === 0 ? t('js.treasury_gap_none') : signedMoney(diff, unit) + ' — ' + t(diff > 0 ? 'js.treasury_gap_over' : 'js.treasury_gap_short'));
        row.className = 'tr-sum' + (!touched ? '' : (diff === 0 ? ' tr-sum--good' : ' tr-sum--bad'));
        countForm.querySelector('[data-count-submit]').disabled = !touched;
        if (notesRow) notesRow.hidden = !(touched && diff !== 0) && !notesRow.querySelector('input').value;
      };
      $(countForm).on('input', '[data-denomination], [data-count-amount]', recount);
      recount();
    }
    $(document).on('click', '[data-daybook-print]', function () {
      var facts = [[t('js.treasury_opening'), money(book.opening, unit)], [t('js.treasury_in'), money(book['in'], unit)], [t('js.treasury_out'), money(book.out, unit)], [t('js.treasury_expected'), money(book.expected, unit)]];
      if (countedNow !== null) facts.push([t('js.treasury_counted'), money(countedNow, unit)], [t('js.treasury_gap'), signedMoney(countedNow - book.expected, unit)]);
      var sections = [
        { title: t('js.treasury_summary'), facts: facts },
        { title: t('js.treasury_movements'), headers: [t('fields.reference'), t('js.treasury_category'), t('js.treasury_label'), t('js.treasury_amount')],
          rows: book.movements.map(function (m) { return [m.reference, t('treasury_category.' + m.category), m.label || '', signedMoney(m.amount, unit)]; }) }
      ];
      if (countForm) {
        var lines = [];
        countForm.querySelectorAll('[data-denomination]').forEach(function (input) {
          var n = parseInt(input.value, 10) || 0;
          var v = Number(input.dataset.denomination);
          if (n) lines.push([Core.formatNumber(v, locale, v < 1 ? 2 : 0), String(n), money(n * v, unit)]);
        });
        if (lines.length) sections.push({ title: t('js.treasury_count'), headers: [t('js.treasury_note'), t('js.treasury_quantity'), t('js.treasury_amount')], rows: lines });
      }
      window.JEK.exportSheet({ sheet: { title: t('js.treasury_daybook_title', { account: book.account }), subtitle: date(book.day), sections: sections } }, 'pdf', this);
    });
  }

  // ================================================================ Échéancier : catégories selon le sens, règlement
  var planForm = document.querySelector('[data-plan-form]');
  if (planForm) {
    var dir = planForm.querySelector('[data-plan-direction]');
    var cat = planForm.elements.category;
    var syncCategories = function () {
      cat.querySelectorAll('optgroup').forEach(function (g) {
        var on = g.dataset.direction === dir.value;
        g.hidden = !on;
        g.disabled = !on;
      });
      if (cat.selectedOptions[0] && cat.selectedOptions[0].parentNode.disabled) cat.value = cat.querySelector('optgroup:not([disabled]) option').value;
    };
    $(dir).on('change', syncCategories);
    syncCategories();
  }
  var settleDialog = document.getElementById('dlg-settle');
  if (settleDialog) {
    // Montant dans la monnaie du compte choisi : celui de l'échéance, converti au taux du jour si elle est dans une autre.
    var settleAmount = function () {
      var f = settleDialog.querySelector('form');
      if (!f.dataset.plan) return;
      var s = JSON.parse(f.dataset.plan);
      var code = JSON.parse(f.dataset.fxAccounts || '{}')[f.elements.account_id.value] || s.currency;
      var day = f.elements.moved_on.value;
      var rates = window.JEK.fx.table();
      f.elements.amount.value = code === s.currency ? s.amount : Core.fxFromUsd(rates, code, Core.fxToUsd(rates, s.currency, s.amount, day), day);
      f.querySelector('label[for="' + f.elements.amount.id + '"]').textContent = t('js.treasury_amount') + ' (' + Core.currencySymbolOf(code) + ')';
    };
    $(settleDialog).on('change', '[name="account_id"], [name="moved_on"]', settleAmount);
    $(document).on('click', '[data-settle]', function () {
      var s = JSON.parse(this.dataset.settle);
      var f = settleDialog.querySelector('form');
      f.action = s.url;
      f.querySelector('[data-settle-action]').value = s.url;
      f.dataset.plan = JSON.stringify(s);
      if (s.account_id) f.elements.account_id.value = s.account_id;
      settleAmount();
      settleDialog.querySelector('[data-settle-title]').textContent = t('js.treasury_settle_title', { label: s.label });
      openDialog(settleDialog);
    });
  }

  // ================================================================ Rapport des comptes et de la caisse
  var report = readJson('[data-treasury-report-data]');
  if (report) {
    $(document).on('click', '[data-treasury-report]', function () {
      var r = report;
      var sum = function (k) { return r.statement.reduce(function (s, a) { return s + Number(a[k]); }, 0); };
      var f = r.forecast;
      var res = r.result;
      var cur = r.currency; // monnaie du compte choisi ; dollars pour l'ensemble
      // Écart en % de la période précédente (absent si elle était nulle).
      var pct = function (d, base) {
        if (!Number(base)) return '';
        var p = Math.round(d / Math.abs(base) * 1000) / 10;
        return ' (' + (p > 0 ? '+' : (p < 0 ? '−' : '')) + Core.formatNumber(Math.abs(p), locale, 1) + ' %)';
      };
      var sgn = function (v) { var n = Number(v); return (n > 0 ? '+' : (n < 0 ? '−' : '')) + money(Math.abs(n), cur); };
      window.JEK.exportSheet({ sheet: {
        title: t('js.treasury_report_title'),
        subtitle: t('js.treasury_report_period', { from: date(r.from), to: date(r.to) }),
        sections: [
          { title: t('js.treasury_summary'), facts: [[t('js.treasury_opening'), money(res.flow.opening, cur)], [t('js.treasury_in'), money(res.flow['in'], cur)], [t('js.treasury_out'), money(res.flow.out, cur)]]
            .concat(Number(res.flow.exchange) ? [[t('js.treasury_exchange_gap'), sgn(res.flow.exchange)]] : []).concat([[t('js.treasury_closing_balance'), money(res.flow.closing, cur)]]) },
          { title: t('js.treasury_result_title'), facts: [
            [t('js.treasury_net_result'), sgn(res.net)],
            [t('js.treasury_in_excl'), money(res['in'], cur)],
            [t('js.treasury_out_excl'), money(res.out, cur)],
            [t('js.treasury_previous_period', { from: date(res.previous.from), to: date(res.previous.to) }), sgn(res.previous.net)],
            [t('js.treasury_previous_in_out'), '+' + money(res.previous['in'], cur) + ' / −' + money(res.previous.out, cur)],
            [t('js.treasury_delta'), sgn(res.delta) + pct(res.delta, res.previous.net)]
          ] },
          { title: t('js.treasury_statement'), headers: [t('js.treasury_account'), t('js.treasury_kind'), t('js.treasury_opening'), t('js.treasury_in'), t('js.treasury_out'), t('js.treasury_closing_balance'), t('js.treasury_count')],
            rows: r.statement.map(function (a) { return [a.name + ' (' + a.code + ')', r.kinds[a.kind] || a.kind, money(a.opening, a.currency), money(a['in'], a.currency), money(a.out, a.currency), money(a.closing, a.currency), String(a.count)]; }) },
          { title: t('js.treasury_by_category_in') + (r.account ? ' — ' + r.account : ''), headers: [t('js.treasury_category'), t('js.treasury_amount')],
            rows: r['in'].length ? r['in'].map(function (c) { return [c[0], money(c[1], cur)]; }) : [[t('js.treasury_nothing'), '']] },
          { title: t('js.treasury_by_category_out') + (r.account ? ' — ' + r.account : ''), headers: [t('js.treasury_category'), t('js.treasury_amount')],
            rows: r.out.length ? r.out.map(function (c) { return [c[0], money(c[1], cur)]; }) : [[t('js.treasury_nothing'), '']] },
          { title: t('js.treasury_forecast'), facts: [[t('js.treasury_forecast_overdue'), money(f.overdue)], [t('js.treasury_forecast_week'), money(f.week)], [t('js.treasury_forecast_month'), money(f.month)], [t('js.treasury_forecast_later'), money(f.later)], [t('js.treasury_forecast_total'), money(f.total)]] }
        ]
      } }, this.dataset.treasuryReport, this);
    });
  }

  icons();
})(window.jQuery, window.JEKCore);
