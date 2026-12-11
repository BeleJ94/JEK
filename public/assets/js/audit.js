/*
 * Audit des mouvements (/audit). Une barre de filtres pilote toute la page :
 * - synthèse (/audit/summary) : indice de conformité, chiffres clés, contrôles, chronologie, auteurs ;
 * - piste d'audit (table « audit », rechargée par app.js) et ses pastilles de contrôle ;
 * - fiche de contrôle d'un mouvement (clic sur une ligne) ;
 * - rapport d'audit en Excel ou en PDF (synthèse, contrôles, auteurs).
 * Lecture seule : rien sur cette page n'enregistre de donnée.
 */
(function ($, Core, Tables) {
  'use strict';

  var root = document.querySelector('[data-audit]');
  if (!root || !Core || !Tables) return;

  var t = window.JEK.t;
  var locale = window.JEK.locale;
  var esc = Core.escapeHtml;
  var form = document.querySelector('form[data-filters-for="audit"]');
  var $check = $(form).find('[name="check"]');
  var $user = $(form).find('[name="user_id"]');
  var num = function (v) { return Core.formatNumber(v, locale, 0); };
  var money = function (v) { return Core.formatMoney(v, locale); };
  var pct = function (v) { return Core.formatNumber(v, locale, 1) + ' %'; };
  var date = function (v) { return Core.formatDate(v, locale); };
  var SEV = Tables.AUDIT_SEVERITY;
  var SEV_LABEL = { high: t('js.audit_sev_high'), medium: t('js.audit_sev_medium'), low: t('js.audit_sev_low') };
  var GRADE_LABEL = { good: t('js.audit_grade_good'), watch: t('js.audit_grade_watch'), alert: t('js.audit_grade_alert') };
  var last = null;      // dernière synthèse reçue (rapport)
  var request = null;
  var timeline = null;

  function icons() { if (window.lucide) window.lucide.createIcons(); }

  function filters() {
    var entries = [];
    new FormData(form).forEach(function (value, key) { entries.push([key, value]); });
    return Core.filtersFromEntries(entries);
  }

  /** Change un filtre puis recharge toute la page (la table par app.js, la synthèse ici). */
  function setFilter($field, value) {
    $field.val(value === null || value === undefined ? '' : String(value)).trigger('change');
  }

  function scrollToTrail() {
    root.querySelector('[data-audit-trail]').scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  // ---------------------------------------------------------------- Période : 30 / 90 / 365 jours
  function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }

  root.querySelectorAll('[data-audit-days]').forEach(function (button) {
    button.addEventListener('click', function () {
      var days = Number(button.dataset.auditDays);
      var to = new Date();
      var from = new Date(to.getTime() - (days - 1) * 86400000);
      form.elements.to.value = iso(to);
      $(form.elements.from).val(iso(from)).trigger('change');
    });
  });

  function syncPeriodButtons() {
    var f = form.elements.from.value, to = form.elements.to.value;
    var span = f && to ? Math.round((new Date(to) - new Date(f)) / 86400000) + 1 : 0;
    var isToday = to === iso(new Date());
    root.querySelectorAll('[data-audit-days]').forEach(function (b) {
      b.setAttribute('aria-pressed', String(isToday && Number(b.dataset.auditDays) === span));
    });
  }

  // ---------------------------------------------------------------- Synthèse
  function load() {
    syncPeriodButtons();
    if (request) request.abort();
    root.classList.add('is-loading');
    request = $.getJSON(root.dataset.summaryUrl, filters()).done(function (json) {
      last = json;
      renderScore(json);
      renderKpis(json);
      renderChecks(json);
      renderAuthors(json);
      renderTimeline(json);
      renderChips(json);
      icons();
    }).always(function () { root.classList.remove('is-loading'); });
  }

  function renderScore(s) {
    var ring = root.querySelector('[data-audit-ring]');
    ring.style.setProperty('--p', String(s.compliance));
    ring.dataset.grade = s.grade;
    root.querySelector('[data-audit-compliance]').textContent = pct(s.compliance);
    var grade = root.querySelector('[data-audit-grade]');
    grade.className = 'badge badge--' + { good: 'success', watch: 'warning', alert: 'danger' }[s.grade];
    grade.textContent = GRADE_LABEL[s.grade];
    root.querySelector('[data-audit-verdict]').textContent = s.total === 0
      ? t('js.audit_none')
      : t('js.audit_verdict', { flagged: num(s.flagged), total: num(s.total), from: date(s.filters.from), to: date(s.filters.to) });
  }

  function renderKpis(s) {
    var high = s.checks.filter(function (c) { return c.severity === 'high'; }).reduce(function (n, c) { return n + c.count; }, 0);
    var tiles = [
      { label: t('js.audit_kpi_total'), value: num(s.total), hint: t('js.audit_kpi_users', { n: num(s.users) }), check: '' },
      { label: t('js.audit_kpi_value'), value: money(s.value), hint: t('js.audit_kpi_value_hint') },
      { label: t('js.audit_kpi_flagged'), value: num(s.flagged), hint: money(s.flagged_value), tone: s.flagged > 0 ? 'warn' : '', check: 'any' },
      { label: t('js.audit_kpi_high'), value: num(high), hint: t('js.audit_kpi_high_hint'), tone: high > 0 ? 'alert' : '', check: high > 0 ? 'high' : null }
    ];
    root.querySelector('[data-audit-kpis]').innerHTML = tiles.map(function (k) {
      var clickable = k.check !== undefined && k.check !== null;
      var tag = clickable ? 'button type="button"' : 'div';
      return '<' + tag + ' class="kpi' + (clickable ? ' kpi--button' : '') + (k.tone ? ' kpi--' + k.tone : '') + '"' + (clickable ? ' data-audit-kpi="' + esc(k.check) + '"' : '') + '>'
        + '<div class="kpi__label">' + esc(k.label) + '</div><div class="kpi__value">' + esc(k.value) + '</div>'
        + '<div class="kpi__hint">' + esc(k.hint) + '</div></' + (clickable ? 'button' : 'div') + '>';
    }).join('');
  }

  root.addEventListener('click', function (e) {
    var kpi = e.target.closest('[data-audit-kpi]');
    if (!kpi) return;
    // « Gravité haute » : le premier contrôle de gravité haute qui a des écarts.
    var value = kpi.dataset.auditKpi;
    if (value === 'high' && last) {
      var first = last.checks.filter(function (c) { return c.severity === 'high' && c.count > 0; })[0];
      value = first ? first.key : 'any';
    }
    setFilter($check, value);
    scrollToTrail();
  });

  function renderChecks(s) {
    var zone = root.querySelector('[data-audit-checks]');
    zone.innerHTML = s.checks.map(function (c) {
      var share = s.total > 0 ? c.count / s.total * 100 : 0;
      var ok = c.count === 0;
      var active = $check.val() === c.key;
      return '<button type="button" class="audit-check audit-check--' + (ok ? 'ok' : c.severity) + (active ? ' is-active' : '') + '" data-audit-check="' + esc(c.key) + '" aria-pressed="' + active + '">'
        + '<span class="audit-check__head"><span class="audit-check__icon"><i data-lucide="' + esc(c.icon) + '"></i></span>'
        + '<span class="audit-check__title">' + esc(t('audit_check.' + c.key)) + '</span>'
        + '<span class="audit-sev audit-sev--' + c.severity + '">' + esc(SEV_LABEL[c.severity]) + '</span></span>'
        + '<span class="audit-check__rule">' + esc(t('audit_rule.' + c.key, { days: Tables.AUDIT_BACKDATE_DAYS, amount: money(s.large_min) })) + '</span>'
        + '<span class="audit-check__figures">'
        + (ok ? '<span class="audit-check__ok"><i data-lucide="circle-check"></i>' + esc(t('js.audit_check_ok')) + '</span>'
          : '<strong>' + esc(num(c.count)) + '</strong><span>' + esc(t('js.audit_movements_short')) + ' · ' + esc(money(c.value)) + '</span>')
        + '</span>'
        + '<span class="audit-check__bar" aria-hidden="true"><span style="width:' + Math.min(100, share).toFixed(1) + '%"></span></span>'
        + '</button>';
    }).join('');
  }

  root.addEventListener('click', function (e) {
    var card = e.target.closest('[data-audit-check]');
    if (!card) return;
    var key = card.dataset.auditCheck;
    setFilter($check, $check.val() === key ? '' : key);
    if ($check.val() !== '') scrollToTrail();
  });

  function renderAuthors(s) {
    var zone = root.querySelector('[data-audit-authors]');
    if (!s.authors.length) {
      zone.innerHTML = '<p class="empty">' + esc(t('js.audit_none')) + '</p>';
      return;
    }
    var current = $user.val();
    zone.innerHTML = '<table class="audit-table"><thead><tr><th>' + esc(t('js.audit_author')) + '</th><th class="num">' + esc(t('js.audit_movements_short')) + '</th>'
      + '<th>' + esc(t('js.audit_rate')) + '</th><th class="num">' + esc(t('js.audit_sev_high')) + '</th></tr></thead><tbody>'
      + s.authors.map(function (a) {
        var rate = a.total > 0 ? a.flagged / a.total * 100 : 0;
        var tone = rate >= 15 ? 'danger' : (rate >= 5 ? 'warning' : 'success');
        var selected = current !== '' && String(a.user_id) === current;
        return '<tr class="audit-author' + (selected ? ' is-active' : '') + '"' + (a.user_id ? ' data-audit-user="' + a.user_id + '" tabindex="0"' : '') + '>'
          + '<td><strong>' + esc(a.user_name || t('js.audit_unknown')) + '</strong>' + (a.role ? '<span class="cell-id__sub">' + esc(t('role.' + a.role)) + '</span>' : '') + '</td>'
          + '<td class="num">' + esc(num(a.total)) + '</td>'
          + '<td><span class="audit-rate audit-rate--' + tone + '"><span class="audit-rate__bar"><span style="width:' + Math.min(100, rate).toFixed(1) + '%"></span></span>'
          + esc(num(a.flagged)) + ' · ' + esc(pct(rate)) + '</span></td>'
          + '<td class="num">' + (a.high > 0 ? Core.badge('danger', num(a.high)) : '<span class="muted">—</span>') + '</td></tr>';
      }).join('') + '</tbody></table>';
  }

  $(root).on('click keydown', '[data-audit-user]', function (e) {
    if (e.type === 'keydown' && e.key !== 'Enter') return;
    var id = this.dataset.auditUser;
    setFilter($user, $user.val() === id ? '' : id);
  });

  function renderTimeline(s) {
    var canvas = root.querySelector('[data-audit-timeline]');
    if (!window.Chart || !canvas) return;
    var points = s.timeline;
    var weekly = points.length > 1 && (new Date(s.filters.to) - new Date(s.filters.from)) / 86400000 > 92;
    root.querySelector('[data-audit-timeline-hint]').textContent = t(weekly ? 'js.audit_timeline_weekly' : 'js.audit_timeline_daily');
    var labels = points.map(function (p) { return Core.formatDate(p.day, locale); });
    var data = {
      labels: labels,
      datasets: [
        { label: t('js.audit_clean'), data: points.map(function (p) { return p.total - p.flagged; }), backgroundColor: '#C9D5FB', borderRadius: 3, stack: 's' },
        { label: t('js.audit_kpi_flagged'), data: points.map(function (p) { return p.flagged; }), backgroundColor: Core.COLORS.danger, borderRadius: 3, stack: 's' }
      ]
    };
    if (timeline) {
      timeline.data = data;
      timeline.update();
      return;
    }
    timeline = new window.Chart(canvas, {
      type: 'bar',
      data: data,
      options: {
        maintainAspectRatio: false,
        animation: { duration: 350 },
        interaction: { mode: 'index', intersect: false },
        scales: {
          x: { stacked: true, grid: { display: false }, ticks: { maxTicksLimit: 8, maxRotation: 0 } },
          y: { stacked: true, beginAtZero: true, ticks: { precision: 0, maxTicksLimit: 5 }, grid: { color: '#EEF0F3' }, border: { display: false } }
        },
        plugins: {
          legend: { position: 'bottom', labels: { boxWidth: 10, boxHeight: 10, usePointStyle: true } },
          tooltip: { callbacks: {
            title: function (items) {
              var p = last.timeline[items[0].dataIndex];
              return weeklyNow() ? t('js.audit_week_of', { day: Core.formatDate(p.day, locale) }) : Core.formatDate(p.day, locale);
            },
            footer: function (items) {
              var p = last.timeline[items[0].dataIndex];
              return p.total > 0 ? t('js.audit_rate') + ' : ' + pct(p.flagged / p.total * 100) : '';
            }
          } }
        },
        onHover: function (evt, els) { evt.native.target.style.cursor = els.length ? 'pointer' : 'default'; },
        // Clic sur une barre : les mouvements signalés de ce jour (ou de cette semaine) dans la fenêtre de détail.
        onClick: function (evt, els) {
          if (!els.length || !window.JEK.drill) return;
          var p = last.timeline[els[0].index];
          var to = weeklyNow() ? iso(new Date(new Date(p.day).getTime() + 6 * 86400000)) : p.day;
          var params = $.extend(filters(), { from: p.day, to: to, check: 'any' });
          window.JEK.drill({
            table: 'audit', source: $('table[data-table="audit"]').data('source'), row: null, params: params, chips: [],
            title: t('js.audit_drill_title', { period: p.day === to ? date(p.day) : date(p.day) + ' – ' + date(to) })
          });
        }
      }
    });
  }

  function weeklyNow() {
    return last && (new Date(last.filters.to) - new Date(last.filters.from)) / 86400000 > 92;
  }

  // ---------------------------------------------------------------- Pastilles de la piste d'audit
  function renderChips(s) {
    var current = $check.val();
    var chips = [['', t('js.audit_chip_all'), s.total], ['any', t('js.audit_kpi_flagged'), s.flagged], ['clean', t('js.audit_clean'), s.total - s.flagged]]
      .concat(s.checks.filter(function (c) { return c.count > 0; }).map(function (c) { return [c.key, t('audit_check.' + c.key), c.count, c.severity]; }));
    root.querySelector('[data-audit-chips]').innerHTML = chips.map(function (c) {
      return '<button type="button" class="chip-btn' + (c[3] ? ' chip-btn--' + c[3] : '') + '" data-audit-chip="' + esc(c[0]) + '" aria-pressed="' + (current === c[0]) + '">'
        + esc(c[1]) + ' <span class="chip-btn__count">' + esc(num(c[2])) + '</span></button>';
    }).join('');
  }

  root.addEventListener('click', function (e) {
    var chip = e.target.closest('[data-audit-chip]');
    if (chip) setFilter($check, chip.dataset.auditChip);
  });

  // Tout changement de filtre recharge la synthèse (la table est rechargée par app.js).
  var timer = null;
  $(form).on('change', '[data-filter]', function () {
    clearTimeout(timer);
    timer = setTimeout(load, 120);
  });

  // ---------------------------------------------------------------- Fiche de contrôle d'un mouvement
  window.JEK.rowModals = window.JEK.rowModals || {};
  window.JEK.rowModals.audit = function (row) {
    var url = Core.fillUrl(root.dataset.movementUrl, { id: row.id });
    $.getJSON(url, { from: form.elements.from.value, to: form.elements.to.value }).done(openSheet);
  };

  /** Ton de la gravité la plus haute parmi des signalements : danger, warning ou info (observations seules). */
  function worst(flags) {
    return flags.some(function (k) { return SEV[k] === 'high'; }) ? 'danger' : (flags.some(function (k) { return SEV[k] === 'medium'; }) ? 'warning' : 'info');
  }

  function openSheet(m) {
    var P = window.JEK.sheetParts;
    var flags = Tables.auditFlags(m);
    var unit = m.unit;
    var facts = [
      [t('js.date'), date(m.moved_on)],
      [t('js.audit_entered_on'), Core.formatDate(m.created_at, locale, true)],
      [t('js.audit_author'), m.user_name || t('js.audit_unknown')],
      [t('fields.warehouse_id'), m.warehouse_name + (m.to_warehouse_name ? ' → ' + m.to_warehouse_name : '')],
      [t('fields.reason'), t('movement_reason.' + m.reason)],
      [t('js.document'), [m.document, m.supplier_name].filter(Boolean).join(' · ') || '—'],
      [t('js.audit_voucher'), m.voucher_reference ? m.voucher_reference + ' — ' + (Number(m.has_proof) ? t('js.audit_proof_ok', { name: m.signed_name || m.received_by || '' }) : t('js.audit_proof_missing')) : t('js.audit_no_voucher')],
      [t('fields.notes'), m.notes || '—']
    ];
    var controls = Tables.AUDIT_KEYS.map(function (key) {
      var hit = flags.indexOf(key) !== -1;
      return '<li class="audit-ctrl audit-ctrl--' + (hit ? SEV[key] : 'ok') + '"><i data-lucide="' + (hit ? 'triangle-alert' : 'circle-check') + '"></i>'
        + '<span><strong>' + esc(t('audit_check.' + key)) + '</strong>' + (hit ? '<small>' + esc(t('audit_why.' + key, { days: m.delay })) + '</small>' : '') + '</span></li>';
    }).join('');
    var body = P.tiles([
      [t('fields.quantity'), Tables.signedQty(m, locale) + ' ' + unit, ''],
      [t('js.audit_value'), money(m.value), ''],
      [t('js.audit_delay'), Number(m.delay) > 0 ? t('js.audit_days', { n: m.delay }) : t('js.audit_same_day'), Number(m.delay) > Tables.AUDIT_BACKDATE_DAYS ? 'danger' : ''],
      [t('js.audit_flags'), flags.length ? num(flags.length) : t('js.audit_clean'), flags.length ? worst(flags) : 'success']
    ])
      + P.section(t('js.audit_controls'), '<ul class="audit-ctrls">' + controls + '</ul>')
      + P.section(t('js.audit_trace'), P.facts(facts));
    if (m.siblings && m.siblings.length) {
      body += P.section(t('js.audit_same_voucher', { ref: m.voucher_reference }), P.table(
        [t('fields.reference'), t('fields.product_id'), t('fields.quantity'), t('js.audit_value')],
        m.siblings.map(function (s) { return [s.reference, s.sku + ' — ' + s.product_name, Tables.qty(s.quantity, locale) + ' ' + s.unit, money(s.value)]; }),
        [false, false, true, true]
      ));
    }
    var badge = flags.length
      ? Core.badge(worst(flags), t('js.audit_n_flags', { n: flags.length }))
      : Core.badge('success', t('js.audit_clean'));
    window.JEK.openSheet({
      icon: 'shield-check', wide: true,
      title: m.reference, sub: m.sku + ' — ' + m.product_name,
      badge: badge, body: body,
      href: m.voucher_id ? Core.fillUrl(root.dataset.voucherUrl, { id: m.voucher_id }) : Core.fillUrl(root.dataset.productUrl, { id: m.product_id }),
      sheet: function () {
        var sections = [
          { title: t('js.audit_trace'), facts: [[t('fields.quantity'), Tables.signedQty(m, locale) + ' ' + unit], [t('js.audit_value'), money(m.value)]].concat(facts) },
          { title: t('js.audit_controls'), headers: [t('js.audit_check_label'), t('js.audit_result')], rows: Tables.AUDIT_KEYS.map(function (key) {
            var hit = flags.indexOf(key) !== -1;
            return [t('audit_check.' + key), hit ? t('audit_why.' + key, { days: m.delay }) : t('js.audit_check_ok')];
          }) }
        ];
        if (m.siblings && m.siblings.length) {
          sections.push({ title: t('js.audit_same_voucher', { ref: m.voucher_reference }), headers: [t('fields.reference'), t('fields.product_id'), t('fields.quantity'), t('js.audit_value')],
            rows: m.siblings.map(function (s) { return [s.reference, s.sku + ' — ' + s.product_name, Tables.qty(s.quantity, locale) + ' ' + s.unit, money(s.value)]; }) });
        }
        return { title: t('js.audit_sheet_title') + ' ' + m.reference, subtitle: m.sku + ' — ' + m.product_name, sections: sections };
      }
    });
  }

  // ---------------------------------------------------------------- Rapport d'audit (Excel / PDF)
  function describeScope() {
    var out = [];
    form.querySelectorAll('select[data-filter]').forEach(function (s) {
      if (s.value === '') return;
      var label = form.querySelector('label[for="' + s.id + '"]');
      out.push((label ? label.textContent.trim() : s.name) + ' : ' + s.selectedOptions[0].textContent.trim());
    });
    return out.length ? out.join(' · ') : t('js.audit_scope_all');
  }

  function reportSheet() {
    var s = last;
    return {
      title: t('js.audit_report_title'),
      subtitle: t('js.audit_report_period', { from: date(s.filters.from), to: date(s.filters.to) }),
      sections: [
        { title: t('js.audit_report_summary'), facts: [
          [t('js.audit_report_scope'), describeScope()],
          [t('js.audit_compliance'), pct(s.compliance) + ' — ' + GRADE_LABEL[s.grade]],
          [t('js.audit_kpi_total'), num(s.total)],
          [t('js.audit_kpi_value'), money(s.value)],
          [t('js.audit_kpi_flagged'), num(s.flagged) + ' (' + money(s.flagged_value) + ')'],
          [t('js.audit_report_authors'), num(s.users)],
          [t('js.audit_report_large'), money(s.large_min)]
        ] },
        { title: t('js.audit_controls_title'), headers: [t('js.audit_check_label'), t('js.audit_report_severity'), t('js.audit_movements_short'), t('js.audit_value'), t('js.audit_report_share')],
          rows: s.checks.map(function (c) {
            return [t('audit_check.' + c.key), SEV_LABEL[c.severity], num(c.count), money(c.value), s.total > 0 ? pct(c.count / s.total * 100) : '—'];
          }) },
        { title: t('js.audit_by_author'), headers: [t('js.audit_author'), t('js.audit_movements_short'), t('js.audit_kpi_flagged'), t('js.audit_rate'), t('js.audit_sev_high'), t('js.audit_value')],
          rows: s.authors.map(function (a) {
            return [a.user_name || t('js.audit_unknown'), num(a.total), num(a.flagged), a.total > 0 ? pct(a.flagged / a.total * 100) : '—', num(a.high), money(a.value)];
          }) },
        { title: t('js.audit_report_rules'), facts: s.checks.map(function (c) {
          return [t('audit_check.' + c.key), t('audit_rule.' + c.key, { days: Tables.AUDIT_BACKDATE_DAYS, amount: money(s.large_min) })];
        }) }
      ]
    };
  }

  document.querySelectorAll('[data-audit-report]').forEach(function (button) {
    button.addEventListener('click', function () {
      if (!last) return;
      window.JEK.exportSheet({ sheet: reportSheet() }, button.dataset.auditReport, button);
    });
  });

  load();
})(window.jQuery, window.JEKCore, window.JEKTables);
