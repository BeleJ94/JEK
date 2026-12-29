/*
 * Définitions des colonnes des tableaux DataTables (server-side).
 * Chaque colonne : data (nom côté serveur, sert au tri — doit figurer dans SORTABLE du repository, sinon orderable: false),
 * title, html(row) pour l'affichage, text(row) pour les exports Excel/PDF. Module pur, testable sous Node.
 * Un nouveau module ajoute sa définition dans defs (et ses types Excel dans XL).
 */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory(require('./jek-core.js'));
  } else {
    root.JEKTables = factory(root.JEKCore);
  }
})(typeof self !== 'undefined' ? self : this, function (Core) {
  'use strict';

  var esc = Core.escapeHtml;

  function definitions(t, locale, base) {
    base = base || '';
    var dateTime = function (v) { return Core.formatDate(v, locale, true); };
    var date = function (v) { return v ? Core.formatDate(v, locale) : '—'; };
    var money = function (v) { return Core.formatMoney(v, locale); };
    // Montant d'un compte, dans sa monnaie (r.currency).
    var native = function (v, r) { return Core.formatCurrency(v, r.currency, locale); };
    var stockMoney = function (v) { return Core.formatStockValue(v, locale); };
    var withUnit = function (v, r) { return qty(v, locale) + ' ' + r.unit; };
    var signed = function (v, r) { var n = Number(v); return n === 0 ? '—' : (n < 0 ? '−' : '+') + qty(Math.abs(n), locale) + ' ' + r.unit; };
    var skuCol = { data: 'sku', title: t('fields.sku'), className: 'nowrap', html: function (r) { return '<strong>' + esc(r.sku) + '</strong>'; }, text: function (r) { return r.sku; } };
    var nameCol = { data: 'name', title: t('fields.name'), html: function (r) { return '<strong>' + esc(r.name) + '</strong>'; }, text: function (r) { return r.name; } };
    var productCol = { data: 'name', title: t('fields.product_id'), html: function (r) {
      return '<strong>' + esc(r.name) + '</strong><span class="cell-id__sub">' + esc(r.sku) + '</span>';
    }, text: function (r) { return r.sku + ' — ' + r.name; } };
    // Valeur d'une quantité : au coût d'achat, ou au prix de vente hors taxe. Sans coût ou sans prix, la cellule le dit au lieu d'afficher 0.
    var valueCol = function (data, qtyKey, unitKey, title, perm, missing) {
      return { data: data, title: title, perm: perm, className: 'dt-right nowrap', html: function (r) {
        return Number(r[qtyKey]) > 0 && !(Number(r[unitKey]) > 0) ? '<span class="muted">' + esc(missing) + '</span>' : esc(stockMoney(r[data]));
      }, text: function (r) { return stockMoney(r[data]); } };
    };
    var costValueCol = function (data, qtyKey, title) { return valueCol(data, qtyKey, 'cost', title, 'costs', t('js.no_cost')); };
    var saleValueCol = function (data, qtyKey) { return valueCol(data, qtyKey, 'price', t('js.sale_value'), 'amounts', t('js.no_price')); };
    var categoryCol = { data: 'category_name', title: t('fields.category_id'), text: function (r) { return r.category_name || '—'; } };
    var articleCol = { data: 'product_name', title: t('fields.product_id'), html: function (r) {
      return '<strong>' + esc(r.product_name) + '</strong><span class="cell-id__sub">' + esc(r.sku) + '</span>';
    }, text: function (r) { return r.sku + ' — ' + r.product_name; } };
    var qtyCol = function (data, title, tone) {
      return { data: data, title: title, className: 'dt-right nowrap', html: function (r) {
        return Number(r[data]) === 0 ? '<span class="muted">—</span>' : '<strong class="qty' + (tone ? ' qty--' + tone : '') + '">' + esc(qty(r[data], locale)) + '</strong> <span class="muted">' + esc(r.unit) + '</span>';
      }, text: function (r) { return withUnit(r[data], r); } };
    };
    /**
     * Quantité réservée d'un article : au clic, la fenêtre de détail liste les réservations ouvertes (articles et clients).
     * payment : 'paid' | 'unpaid' | null (toutes).
     */
    var reservedCol = function (data, title, payment) {
      return { data: data, title: title, className: 'dt-right nowrap', html: function (r) {
        if (!(Number(r[data]) > 0)) return '<span class="muted">—</span>';
        var params = { product_id: r.id, status: 'open' };
        if (payment) params.payment = payment;
        var spec = {
          table: 'reservation_lines', source: base + '/reservations/lines', title: title + ' — ' + r.name, params: params,
          page: base + '/reservations?product_id=' + encodeURIComponent(r.id) + '&status=open' + (payment ? '&payment=' + payment : ''),
          row: base + '/reservations/{id}', chips: []
        };
        return '<button type="button" class="link-btn cell-drill" title="' + esc(t('js.reserved_detail')) + '" data-drill="' + esc(JSON.stringify(spec)) + '">'
          + esc(withUnit(r[data], r)) + '</button>';
      }, text: function (r) { return withUnit(r[data], r); } };
    };
    var levelCol = { data: 'is_active', title: t('fields.state'), html: function (r) {
      var level = stockLevel(r);
      return Core.badge({ inactive: 'muted', out: 'danger', low: 'warning', ok: 'success' }[level], t('stock_level.' + level));
    }, text: function (r) { return t('stock_level.' + stockLevel(r)); } };

    var defs = {
      users: {
        order: [[0, 'asc']],
        columns: [
          { data: 'name', title: t('fields.name'), html: function (r) { return '<strong>' + esc(r.name) + '</strong>'; } },
          { data: 'username', title: t('fields.username'), text: function (r) { return r.username || '—'; } },
          { data: 'email', title: t('fields.email'), text: function (r) { return r.email || '—'; } },
          { data: 'role', title: t('fields.role'), text: function (r) { return t('role.' + r.role); } },
          { data: 'sites', title: t('fields.sites'), orderable: false, text: function (r) { return r.role === 'admin' || r.role === 'audit' || !r.sites ? t('js.sites_all') : r.sites; } },
          { data: 'is_active', title: t('fields.state'), html: function (r) {
            var state = userState(r);
            return Core.badge({ active: 'success', inactive: 'muted', locked: 'danger' }[state], t('user_state.' + state));
          }, text: function (r) { return t('user_state.' + userState(r)); } },
          { data: 'last_login_at', title: t('js.last_login'), className: 'nowrap', text: function (r) { return dateTime(r.last_login_at); } }
        ]
      },

      products: {
        previewIcon: 'package',
        previewSub: function (r) { return r.category_name || ''; },
        order: [[1, 'asc']],
        columns: [
          { data: 'sku', title: t('fields.sku'), className: 'nowrap', html: function (r) { return '<strong>' + esc(r.sku) + '</strong>'; }, text: function (r) { return r.sku; } },
          { data: 'name', title: t('fields.name'), html: function (r) {
            return '<strong>' + esc(r.name) + '</strong>' + (r.barcode ? '<span class="cell-id__sub">' + esc(r.barcode) + '</span>' : '');
          }, text: function (r) { return r.name; } },
          { data: 'category_name', title: t('fields.category_id'), text: function (r) { return r.category_name || '—'; } },
          { data: 'quantity', title: t('stock_state.good'), className: 'dt-right nowrap', html: function (r) {
            return '<strong class="qty qty--' + stockLevel(r) + '">' + esc(qty(r.quantity, locale)) + '</strong> <span class="muted">' + esc(r.unit) + '</span>';
          }, text: function (r) { return qty(r.quantity, locale) + ' ' + r.unit; } },
          reservedCol('reserved_quantity', t('js.reserved'), null),
          qtyCol('bad_quantity', t('stock_state.bad'), 'out'),
          costValueCol('value', 'total_quantity', t('js.stock_value')),
          saleValueCol('sale_value', 'quantity'),
          { data: 'alert_threshold', title: t('fields.alert_threshold'), className: 'dt-right nowrap', text: function (r) { return Number(r.alert_threshold) > 0 ? qty(r.alert_threshold, locale) : '—'; } },
          { data: 'cost', title: t('fields.cost'), perm: 'costs', className: 'dt-right nowrap', text: function (r) { return Core.formatMoney(r.cost, locale); } },
          { data: 'price', title: t('fields.price'), perm: 'amounts', className: 'dt-right nowrap', html: function (r) {
            if (r.price === null) return '—';
            return r.price_amount !== null && r.price_amount !== undefined ? esc(Core.formatCurrency(r.price_amount, r.price_currency, locale)) + '<span class="cell-id__sub">' + esc(Core.formatMoney(r.price, locale)) + '</span>' : esc(Core.formatMoney(r.price, locale));
          }, text: function (r) { return r.price === null ? '—' : Core.formatMoney(r.price, locale); } },
          { data: 'is_active', title: t('fields.state'), html: function (r) {
            var level = stockLevel(r);
            return Core.badge({ inactive: 'muted', out: 'danger', low: 'warning', ok: 'success' }[level], t('stock_level.' + level));
          }, text: function (r) { return t('stock_level.' + stockLevel(r)); } }
        ]
      },

      movements: {
        previewIcon: 'arrow-left-right',
        previewSub: function (r) { return r.product_name + ' · ' + Core.formatDate(r.moved_on, locale); },
        order: [[0, 'desc']],
        columns: [
          { data: 'reference', title: t('fields.reference'), className: 'nowrap', html: function (r) { return '<strong>' + esc(r.reference) + '</strong>'; }, text: function (r) { return r.reference; } },
          { data: 'moved_on', title: t('js.date'), className: 'nowrap', text: function (r) { return Core.formatDate(r.moved_on, locale); } },
          { data: 'type', title: t('fields.type'), className: 'nowrap', html: function (r) {
            var sub = movementSub(r, t);
            return Core.badge({ 'in': 'success', out: 'warning', transfer: 'info', adjust: 'neutral', downgrade: 'danger', restore: 'info' }[r.type], t('movement_type.' + r.type))
              + (sub ? '<span class="cell-id__sub">' + esc(sub) + '</span>' : '');
          }, text: function (r) { var sub = movementSub(r, t); return t('movement_type.' + r.type) + (sub ? ' · ' + sub : ''); } },
          { data: 'product_name', title: t('fields.product_id'), html: function (r) {
            return '<strong>' + esc(r.product_name) + '</strong><span class="cell-id__sub">' + esc(r.sku) + '</span>';
          }, text: function (r) { return r.sku + ' — ' + r.product_name; } },
          { data: 'warehouse_name', title: t('fields.warehouse_id'), html: function (r) {
            return esc(r.warehouse_name) + (r.to_warehouse_name ? ' <span class="muted">→</span> ' + esc(r.to_warehouse_name) : '');
          }, text: function (r) { return r.warehouse_name + (r.to_warehouse_name ? ' → ' + r.to_warehouse_name : ''); } },
          { data: 'balance_before', title: t('js.balance_before'), className: 'dt-right nowrap', html: function (r) {
            return esc(qty(r.balance_before, locale) + ' ' + r.unit) + (r.state === 'bad' ? '<span class="cell-id__sub">' + esc(t('stock_state.bad')) + '</span>' : '');
          }, text: function (r) { return qty(r.balance_before, locale) + ' ' + r.unit + (r.state === 'bad' ? ' (' + t('stock_state.bad') + ')' : ''); } },
          { data: 'quantity', title: t('fields.quantity'), className: 'dt-right nowrap', html: function (r) {
            return '<strong class="qty qty--' + movementTone(r) + '">' + esc(signedQty(r, locale)) + '</strong> <span class="muted">' + esc(r.unit) + '</span>';
          }, text: function (r) { return signedQty(r, locale) + ' ' + r.unit; } },
          { data: 'balance_after', title: t('js.balance_after'), className: 'dt-right nowrap', html: function (r) {
            return esc(qty(r.balance_after, locale) + ' ' + r.unit) + (r.state === 'bad' ? '<span class="cell-id__sub">' + esc(t('stock_state.bad')) + '</span>' : '');
          }, text: function (r) { return qty(r.balance_after, locale) + ' ' + r.unit + (r.state === 'bad' ? ' (' + t('stock_state.bad') + ')' : ''); } },
          { data: 'unit_cost', title: t('fields.unit_cost'), perm: 'costs', orderable: false, className: 'dt-right nowrap', text: function (r) { return r.unit_cost === null ? '—' : Core.formatMoney(r.unit_cost, locale); } },
          { data: 'document', title: t('js.document'), orderable: false, text: function (r) { return [r.voucher_reference, r.document, r.supplier_name].filter(Boolean).join(' · '); } },
          { data: 'user_name', title: t('js.user'), text: function (r) { return r.user_name || '—'; } }
        ]
      },

      // Piste d'audit (AuditController) : un mouvement par ligne avec sa valeur, son délai de saisie et ses signalements.
      audit: {
        previewIcon: 'shield-check',
        order: [[0, 'desc']],
        columns: [
          { data: 'moved_on', title: t('js.date'), className: 'nowrap', html: function (r) {
            var late = Number(r.delay) > AUDIT_BACKDATE_DAYS;
            return '<strong>' + esc(Core.formatDate(r.moved_on, locale)) + '</strong><span class="cell-id__sub' + (late ? ' text-danger' : '') + '">'
              + esc(t('js.audit_entered', { date: Core.formatDate(r.created_at, locale, true) })) + '</span>';
          }, text: function (r) { return Core.formatDate(r.moved_on, locale) + ' (' + t('js.audit_entered', { date: Core.formatDate(r.created_at, locale, true) }) + ')'; } },
          { data: 'delay', title: t('js.audit_delay'), className: 'dt-right nowrap', html: function (r) {
            var d = Number(r.delay);
            return d <= 0 ? '<span class="muted">—</span>' : Core.badge(d > AUDIT_BACKDATE_DAYS ? 'danger' : 'neutral', t('js.audit_days', { n: d }));
          }, text: function (r) { return String(Math.max(0, Number(r.delay))); } },
          { data: 'reference', title: t('fields.reference'), className: 'nowrap', html: function (r) {
            return '<strong>' + esc(r.reference) + '</strong>' + (r.voucher_reference ? '<span class="cell-id__sub">' + esc(r.voucher_reference) + '</span>' : '');
          }, text: function (r) { return r.reference + (r.voucher_reference ? ' · ' + r.voucher_reference : ''); } },
          { data: 'type', title: t('fields.type'), className: 'nowrap', html: function (r) {
            var sub = movementSub(r, t);
            return Core.badge({ 'in': 'success', out: 'warning', transfer: 'info', adjust: 'neutral', downgrade: 'danger', restore: 'info' }[r.type], t('movement_type.' + r.type))
              + (sub ? '<span class="cell-id__sub">' + esc(sub) + '</span>' : '');
          }, text: function (r) { var sub = movementSub(r, t); return t('movement_type.' + r.type) + (sub ? ' · ' + sub : ''); } },
          articleCol,
          { data: 'warehouse_name', title: t('fields.warehouse_id'), text: function (r) { return r.warehouse_name + (r.to_warehouse_name ? ' → ' + r.to_warehouse_name : ''); } },
          { data: 'quantity', title: t('fields.quantity'), className: 'dt-right nowrap', html: function (r) {
            return '<strong class="qty qty--' + movementTone(r) + '">' + esc(signedQty(r, locale)) + '</strong> <span class="muted">' + esc(r.unit) + '</span>';
          }, text: function (r) { return signedQty(r, locale) + ' ' + r.unit; } },
          { data: 'value', title: t('js.audit_value'), perm: 'costs', className: 'dt-right nowrap', text: function (r) { return money(r.value); } },
          { data: 'user_name', title: t('js.audit_author'), text: function (r) { return r.user_name || '—'; } },
          { data: 'flag_count', title: t('js.audit_flags'), html: function (r) {
            var flags = auditFlags(r);
            if (!flags.length) return Core.badge('success', t('js.audit_clean'));
            return '<span class="audit-flags">' + flags.map(function (k) {
              return '<span class="audit-flag audit-flag--' + AUDIT_SEVERITY[k] + '">' + esc(t('audit_check.' + k)) + '</span>';
            }).join('') + '</span>';
          }, text: function (r) { var f = auditFlags(r); return f.length ? f.map(function (k) { return t('audit_check.' + k); }).join(', ') : t('js.audit_clean'); } }
        ]
      },
      // Journal de trésorerie (TreasuryController) : un mouvement d'argent par ligne, solde du compte après le mouvement.
      treasury: {
        previewIcon: 'wallet',
        order: [[0, 'desc']],
        columns: [
          { data: 'moved_on', title: t('js.date'), className: 'nowrap', html: function (r) {
            return '<strong>' + esc(Core.formatDate(r.moved_on, locale)) + '</strong>';
          }, text: function (r) { return Core.formatDate(r.moved_on, locale); } },
          { data: 'reference', title: t('fields.reference'), className: 'nowrap', html: function (r) { return '<strong>' + esc(r.reference) + '</strong>'; }, text: function (r) { return r.reference; } },
          { data: 'account_name', title: t('js.treasury_account'), className: 'nowrap', html: function (r) {
            return esc(r.account_name) + (r.account_site ? '<span class="cell-id__sub">' + esc(r.account_site) + '</span>' : '');
          }, text: function (r) { return r.account_name; } },
          { data: 'type', title: t('fields.type'), className: 'nowrap', html: function (r) {
            return Core.badge({ 'in': 'success', out: 'warning', transfer_in: 'info', transfer_out: 'info', adjust: 'neutral' }[r.type], t('treasury_type.' + r.type))
              + '<span class="cell-id__sub">' + esc(t('treasury_category.' + r.category)) + '</span>';
          }, text: function (r) { return t('treasury_type.' + r.type) + ' · ' + t('treasury_category.' + r.category); } },
          { data: 'category', title: t('js.treasury_label'), html: function (r) {
            var who = r.counterpart || r.supplier_name || (r.linked_account ? r.linked_account + (Number(r.cross_site) ? ' · ' + r.linked_site : '') : '');
            return esc(r.label || '—') + (who ? '<span class="cell-id__sub">' + esc(who) + '</span>' : '');
          }, text: function (r) { return [r.label, r.counterpart || r.supplier_name || r.linked_account].filter(Boolean).join(' · '); } },
          { data: 'amount', title: t('js.treasury_amount'), className: 'dt-right nowrap', html: function (r) {
            var n = Number(r.amount);
            return '<strong class="' + (n < 0 ? 'text-danger' : 'text-success') + '">' + (n < 0 ? '−' : '+') + esc(native(Math.abs(n), r)) + '</strong>'
              + (r.currency !== 'USD' ? '<span class="cell-id__sub">' + esc(money(Math.abs(Number(r.amount_usd)))) + '</span>' : '');
          }, text: function (r) { var n = Number(r.amount); return (n < 0 ? '−' : '+') + native(Math.abs(n), r) + (r.currency !== 'USD' ? ' (' + money(Math.abs(Number(r.amount_usd))) + ')' : ''); } },
          { data: 'balance_after', title: t('js.treasury_balance_after'), className: 'dt-right nowrap', text: function (r) { return native(r.balance_after, r); } },
          { data: 'proof', title: t('js.treasury_proof'), orderable: false, className: 'nowrap', html: function (r) {
            if (Number(r.has_proof)) return '<span class="tr-proof-dot tr-proof-dot--ok" title="' + esc(r.proof_name || '') + '"><i data-lucide="paperclip"></i></span>';
            return Number(r.amount) < 0 && r.type === 'out' ? '<span class="tr-proof-dot tr-proof-dot--missing" title="' + esc(t('js.treasury_proof_none')) + '"><i data-lucide="file-question"></i></span>' : '<span class="muted">—</span>';
          }, text: function (r) { return Number(r.has_proof) ? (r.proof_name || '✓') : ''; } },
          { data: 'user_name', title: t('js.user'), text: function (r) { return r.user_name || '—'; } }
        ]
      },

      // Répertoire des comptes de trésorerie : nature, solde, flux du jour, état (clôture pour une caisse).
      treasury_accounts: {
        order: [[1, 'asc']],
        columns: [
          { data: 'name', title: t('js.treasury_account'), html: function (r) {
            var icon = { cash: 'banknote', mobile: 'smartphone', bank: 'landmark' }[r.kind] || 'wallet';
            return '<span class="dir-name"><span class="td-account__icon td-account__icon--' + esc(r.kind) + '"><i data-lucide="' + icon + '"></i></span><span><strong>' + esc(r.name) + '</strong><span class="cell-id__sub">' + esc(r.code + (r.site_name ? ' · ' + r.site_name : '')) + '</span></span></span>';
          }, text: function (r) { return r.name + ' (' + r.code + ')'; } },
          { data: 'kind', title: t('js.treasury_kind'), className: 'nowrap', text: function (r) { return t('treasury_kind.' + r.kind); } },
          { data: 'number', title: t('js.treasury_number'), text: function (r) { return r.number || '—'; } },
          { data: 'balance', title: t('js.treasury_balance'), className: 'dt-right nowrap', html: function (r) { return '<strong>' + esc(native(r.balance, r)) + '</strong>'; }, text: function (r) { return native(r.balance, r); } },
          { data: 'balance_usd', title: t('js.treasury_in_dollars'), className: 'dt-right nowrap', html: function (r) {
            return r.currency !== 'USD' ? esc(money(r.balance_usd)) : '<span class="muted">—</span>';
          }, text: function (r) { return money(r.balance_usd); } },
          { data: 'today_in', title: t('js.treasury_today_in'), className: 'dt-right nowrap', html: function (r) {
            return Number(r.today_in) ? '<span class="text-success">+' + esc(native(r.today_in, r)) + '</span>' : '<span class="muted">—</span>';
          }, text: function (r) { return native(r.today_in, r); } },
          { data: 'today_out', title: t('js.treasury_today_out'), className: 'dt-right nowrap', html: function (r) {
            return Number(r.today_out) ? '<span class="text-danger">−' + esc(native(r.today_out, r)) + '</span>' : '<span class="muted">—</span>';
          }, text: function (r) { return native(r.today_out, r); } },
          { data: 'movements', title: t('js.treasury_movements'), className: 'dt-right', text: function (r) { return String(r.movements); } },
          { data: 'status', title: t('fields.status'), orderable: false, className: 'nowrap', html: function (r) {
            if (!Number(r.is_active)) return Core.badge('muted', t('js.treasury_inactive'));
            if (!r.is_cash) return Core.badge('success', t('js.treasury_active'));
            if (r.open_days === null) return Core.badge('neutral', t('js.treasury_never_closed'));
            if (Number(r.open_days) === 0) return Core.badge('success', t('js.treasury_closed_on', { day: Core.formatDate(r.last_closing, locale) }));
            return Core.badge(Number(r.open_days) > 3 ? 'danger' : 'warning', t('js.treasury_unclosed', { n: r.open_days }));
          }, text: function (r) {
            if (!Number(r.is_active)) return t('js.treasury_inactive');
            if (!r.is_cash) return t('js.treasury_active');
            if (r.open_days === null) return t('js.treasury_never_closed');
            return Number(r.open_days) === 0 ? t('js.treasury_closed_on', { day: Core.formatDate(r.last_closing, locale) }) : t('js.treasury_unclosed', { n: r.open_days });
          } },
          { data: 'action', title: '', orderable: false, export: false, className: 'dt-right nowrap', html: function (r) {
            return r.is_cash && Number(r.is_active)
              ? '<a class="btn btn--sm btn--primary" href="' + esc(base + '/treasury/closings?account_id=' + encodeURIComponent(r.id)) + '"><i data-lucide="banknote"></i>' + esc(t('js.treasury_cashbook')) + '</a>' : '';
          }, text: function () { return ''; } }
        ]
      },

      // Clôtures de caisse : attendu (solde théorique), compté, écart.
      cash_closings: {
        previewIcon: 'lock-keyhole',
        order: [[0, 'desc']],
        columns: [
          { data: 'closed_on', title: t('js.date'), className: 'nowrap', html: function (r) { return '<strong>' + esc(Core.formatDate(r.closed_on, locale)) + '</strong>'; }, text: function (r) { return Core.formatDate(r.closed_on, locale); } },
          { data: 'reference', title: t('fields.reference'), className: 'nowrap', text: function (r) { return r.reference; } },
          { data: 'account_name', title: t('js.treasury_account'), text: function (r) { return r.account_name; } },
          { data: 'expected', title: t('js.treasury_expected'), className: 'dt-right nowrap', text: function (r) { return native(r.expected, r); } },
          { data: 'counted', title: t('js.treasury_counted'), className: 'dt-right nowrap', text: function (r) { return native(r.counted, r); } },
          { data: 'difference', title: t('js.treasury_gap'), className: 'dt-right nowrap', html: function (r) {
            var n = Number(r.difference);
            return n === 0 ? Core.badge('success', t('js.treasury_gap_none')) : Core.badge(n < 0 ? 'danger' : 'warning', (n < 0 ? '−' : '+') + native(Math.abs(n), r));
          }, text: function (r) { var n = Number(r.difference); return n === 0 ? '0' : (n < 0 ? '−' : '+') + native(Math.abs(n), r); } },
          { data: 'notes', title: t('fields.notes'), orderable: false, text: function (r) { return r.notes || '—'; } },
          { data: 'user_name', title: t('js.user'), text: function (r) { return r.user_name || '—'; } }
        ]
      },
      vouchers: {
        previewIcon: 'file-stack',
        previewSub: function (r) { return t('voucher_type.' + r.type) + ' · ' + Core.formatDate(r.moved_on, locale); },
        order: [[1, 'desc']],
        columns: [
          { data: 'reference', title: t('fields.reference'), className: 'nowrap', html: function (r) { return '<strong>' + esc(r.reference) + '</strong>'; }, text: function (r) { return r.reference; } },
          { data: 'moved_on', title: t('js.date'), className: 'nowrap', text: function (r) { return Core.formatDate(r.moved_on, locale); } },
          { data: 'type', title: t('fields.type'), className: 'nowrap', html: function (r) {
            var sub = movementSub(r, t);
            return Core.badge({ 'in': 'success', out: 'warning', transfer: 'info', adjust: 'neutral', downgrade: 'danger', restore: 'info' }[r.type], t('voucher_type.' + r.type))
              + (sub ? '<span class="cell-id__sub">' + esc(sub) + '</span>' : '');
          }, text: function (r) { var sub = movementSub(r, t); return t('voucher_type.' + r.type) + (sub ? ' · ' + sub : ''); } },
          { data: 'warehouse_name', title: t('fields.warehouse_id'), html: function (r) {
            return esc(r.warehouse_name) + (r.to_warehouse_name ? ' <span class="muted">→</span> ' + esc(r.to_warehouse_name) : '');
          }, text: function (r) { return r.warehouse_name + (r.to_warehouse_name ? ' → ' + r.to_warehouse_name : ''); } },
          { data: 'items', title: t('js.delivery_items'), html: function (r) {
            return '<strong>' + esc(r.items) + '</strong><span class="cell-id__sub cell-clip">' + esc(r.articles || '') + '</span>';
          }, text: function (r) { return r.articles || ''; } },
          { data: 'document', title: t('js.document'), text: function (r) { return [r.document, r.supplier_name].filter(Boolean).join(' · ') || '—'; } },
          { data: 'user_name', title: t('js.user'), text: function (r) { return r.user_name || '—'; } },
          { data: 'signed_at', title: t('js.voucher_proof'), html: function (r) {
            return Core.badge(r.signed_at ? 'success' : 'warning', t('voucher_state.' + (r.signed_at ? 'signed' : 'unsigned')));
          }, text: function (r) { return t('voucher_state.' + (r.signed_at ? 'signed' : 'unsigned')); } }
        ]
      },

      purchases: {
        previewIcon: 'clipboard-list',
        previewSub: function (r) { return r.supplier_name + ' · ' + Core.formatDate(r.ordered_on, locale); },
        order: [[1, 'desc']],
        columns: [
          { data: 'reference', title: t('fields.reference'), className: 'nowrap', html: function (r) { return '<strong>' + esc(r.reference) + '</strong>' + (r.supplier_ref ? '<span class="cell-id__sub">' + esc(r.supplier_ref) + '</span>' : ''); }, text: function (r) { return r.reference; } },
          { data: 'ordered_on', title: t('js.purchase_ordered_on'), className: 'nowrap', text: function (r) { return Core.formatDate(r.ordered_on, locale); } },
          { data: 'supplier_name', title: t('js.purchase_supplier'), html: function (r) {
            return '<strong>' + esc(r.supplier_name) + '</strong><span class="cell-id__sub">' + esc(r.site_name + ' · ' + r.warehouse_name) + '</span>';
          }, text: function (r) { return r.supplier_name; } },
          { data: 'items', title: t('js.delivery_items'), orderable: false, html: function (r) {
            return '<span class="cell-clip" title="' + esc(r.articles || '') + '"><strong>' + esc(r.items) + '</strong> · ' + esc(r.articles || '') + '</span>';
          }, text: function (r) { return r.articles || ''; } },
          { data: 'expected_on', title: t('js.purchase_expected_on'), className: 'nowrap', html: function (r) {
            if (!r.expected_on) return '<span class="muted">—</span>';
            var d = esc(Core.formatDate(r.expected_on, locale));
            return Number(r.late) ? '<strong class="qty qty--out">' + d + '</strong>' : d;
          }, text: function (r) { return r.expected_on ? Core.formatDate(r.expected_on, locale) : ''; } },
          { data: 'status', title: t('fields.status'), html: function (r) {
            return Core.badge({ open: 'info', partial: 'warning', received: 'success', closed: 'muted', cancelled: 'muted' }[r.status], t('purchase_state.' + r.status));
          }, text: function (r) { return t('purchase_state.' + r.status); } },
          { data: 'total', title: t('js.purchase_total'), perm: 'amounts', className: 'dt-right nowrap', text: function (r) { return Core.formatMoney(r.total, locale); } },
          { data: 'due', title: t('js.purchase_due'), perm: 'amounts', className: 'dt-right nowrap', html: function (r) {
            var v = Number(r.due);
            return v > 0 ? '<strong>' + esc(Core.formatMoney(v, locale)) + '</strong>' : '<span class="muted">' + esc(Core.formatMoney(v, locale)) + '</span>';
          }, text: function (r) { return Core.formatMoney(r.due, locale); } }
        ]
      },

      transfers: {
        order: [[1, 'desc']],
        columns: [
          { data: 'reference', title: t('fields.reference'), className: 'nowrap', html: function (r) { return '<strong>' + esc(r.reference) + '</strong>'; }, text: function (r) { return r.reference; } },
          { data: 'shipped_on', title: t('js.transfer_shipped_on'), className: 'nowrap', text: function (r) { return Core.formatDate(r.shipped_on, locale); } },
          { data: 'from_name', title: t('js.transfer_from'), html: function (r) {
            return '<strong>' + esc(r.from_site) + '</strong><span class="cell-id__sub">' + esc(r.from_name) + '</span>';
          }, text: function (r) { return r.from_site + ' · ' + r.from_name; } },
          { data: 'to_name', title: t('js.transfer_to'), html: function (r) {
            return '<strong>' + esc(r.to_site) + '</strong><span class="cell-id__sub">' + esc(r.to_name) + '</span>';
          }, text: function (r) { return r.to_site + ' · ' + r.to_name; } },
          { data: 'items', title: t('js.delivery_items'), html: function (r) {
            return '<span class="cell-clip" title="' + esc(r.articles || '') + '"><strong>' + esc(r.items) + '</strong> · ' + esc(r.articles || '') + '</span>';
          }, text: function (r) { return r.articles || ''; } },
          { data: 'quantity', title: t('js.transfer_sent_received'), className: 'dt-right nowrap', orderable: false, html: function (r) {
            var sent = Core.formatNumber(r.quantity, locale);
            if (r.received_quantity === null || r.received_quantity === undefined) return sent;
            var gap = Number(r.received_quantity) < Number(r.quantity);
            return sent + ' <span class="muted">/</span> <strong class="' + (gap ? 'qty qty--out' : '') + '">' + Core.formatNumber(r.received_quantity, locale) + '</strong>';
          }, text: function (r) { return Core.formatNumber(r.quantity, locale) + (r.received_quantity != null ? ' / ' + Core.formatNumber(r.received_quantity, locale) : ''); } },
          { data: 'status', title: t('fields.status'), html: function (r) {
            var gap = r.status === 'received' && Number(r.received_quantity) < Number(r.quantity);
            return Core.badge({ transit: 'warning', received: gap ? 'danger' : 'success', cancelled: 'muted' }[r.status], t('transfer_state.' + (gap ? 'gap' : r.status)));
          }, text: function (r) { var gap = r.status === 'received' && Number(r.received_quantity) < Number(r.quantity); return t('transfer_state.' + (gap ? 'gap' : r.status)); } },
          { data: 'user_name', title: t('js.user'), text: function (r) { return r.user_name || '—'; } }
        ]
      },

      suppliers: {
        order: [[0, 'asc']],
        columns: [
          { data: 'name', title: t('fields.name'), html: function (r) {
            return '<strong>' + esc(r.name) + '</strong>' + (r.email ? '<span class="cell-id__sub">' + esc(r.email) + '</span>' : '');
          }, text: function (r) { return r.name; } },
          { data: 'contact', title: t('fields.contact'), text: function (r) { return r.contact || '—'; } },
          { data: 'phone', title: t('fields.phone'), className: 'nowrap', text: function (r) { return r.phone || '—'; } },
          { data: 'entries', title: t('js.supplier_entries'), className: 'dt-right' },
          { data: 'last_entry', title: t('js.supplier_last_entry'), className: 'nowrap', text: function (r) { return r.last_entry ? Core.formatDate(r.last_entry, locale) : '—'; } },
          { data: 'due', title: t('js.purchase_due'), perm: 'amounts', className: 'dt-right nowrap', html: function (r) {
            return Number(r.due) > 0 ? '<strong>' + esc(money(r.due)) + '</strong>' : '<span class="muted">—</span>';
          }, text: function (r) { return money(r.due); } },
          { data: 'is_active', title: t('fields.state'), html: function (r) {
            return Core.badge(Number(r.is_active) ? 'success' : 'muted', t('user_state.' + (Number(r.is_active) ? 'active' : 'inactive')));
          }, text: function (r) { return t('user_state.' + (Number(r.is_active) ? 'active' : 'inactive')); } }
        ]
      },

      customers: {
        order: [[0, 'asc']],
        columns: [
          { data: 'name', title: t('fields.name'), html: function (r) {
            return '<strong>' + esc(r.name) + '</strong>' + (r.email ? '<span class="cell-id__sub">' + esc(r.email) + '</span>' : '');
          }, text: function (r) { return r.name; } },
          { data: 'contact', title: t('fields.contact'), text: function (r) { return r.contact || '—'; } },
          { data: 'phone', title: t('fields.phone'), className: 'nowrap', text: function (r) { return r.phone || '—'; } },
          { data: 'open_reservations', title: t('js.open_reservations'), className: 'dt-right' },
          { data: 'balance', title: t('js.invoice_balance'), perm: 'amounts', className: 'dt-right nowrap', html: function (r) {
            return Number(r.balance) > 0 ? '<strong>' + esc(money(r.balance)) + '</strong>' : '<span class="muted">—</span>';
          }, text: function (r) { return money(r.balance); } },
          { data: 'last_reservation', title: t('js.last_reservation'), className: 'nowrap', text: function (r) { return date(r.last_reservation); } },
          { data: 'is_active', title: t('fields.state'), html: function (r) {
            return Core.badge(Number(r.is_active) ? 'success' : 'muted', t('user_state.' + (Number(r.is_active) ? 'active' : 'inactive')));
          }, text: function (r) { return t('user_state.' + (Number(r.is_active) ? 'active' : 'inactive')); } }
        ]
      },

      // Répertoire : une ligne par réservation.
      reservations: {
        previewIcon: 'bookmark-check',
        previewSub: function (r) { return r.customer_name + ' · ' + Core.formatDate(r.reserved_on, locale); },
        order: [[0, 'desc']],
        columns: [
          { data: 'reference', title: t('fields.reference'), className: 'nowrap', html: function (r) {
            return '<strong>' + esc(r.reference) + '</strong>' + (r.invoice_reference ? '<span class="cell-id__sub">' + esc(r.invoice_reference) + '</span>' : '');
          }, text: function (r) { return r.reference; } },
          { data: 'reserved_on', title: t('js.date'), className: 'nowrap', text: function (r) { return date(r.reserved_on); } },
          { data: 'customer_name', title: t('fields.customer_id'), html: function (r) {
            return '<strong>' + esc(r.customer_name) + '</strong>' + (r.customer_phone ? '<span class="cell-id__sub">' + esc(r.customer_phone) + '</span>' : '');
          }, text: function (r) { return r.customer_name; } },
          { data: 'items', title: t('fields.lines'), html: function (r) {
            return '<span class="cell-clip" title="' + esc(r.articles || '') + '">' + Core.badge('muted', String(r.items)) + ' ' + esc(r.articles || '') + '</span>';
          }, text: function (r) { return r.articles || ''; } },
          { data: 'warehouse_name', title: t('fields.warehouse_id') },
          { data: 'total', title: t('js.invoice_total'), perm: 'amounts', className: 'dt-right nowrap', text: function (r) { return money(r.total); } },
          { data: 'paid_amount', title: t('js.invoice_paid'), perm: 'amounts', className: 'dt-right nowrap', html: function (r) {
            return Number(r.paid_amount) > 0 ? esc(money(r.paid_amount)) : '<span class="muted">—</span>';
          }, text: function (r) { return money(r.paid_amount); } },
          { data: 'balance', title: t('js.invoice_balance'), perm: 'amounts', className: 'dt-right nowrap', html: function (r) {
            return r.status !== 'cancelled' && Number(r.balance) > 0 ? '<strong>' + esc(money(r.balance)) + '</strong>' : '<span class="muted">—</span>';
          }, text: function (r) { return money(r.balance); } },
          { data: 'delivered_pct', title: t('js.delivery'), className: 'nowrap', html: function (r) {
            var pct = Number(r.delivered_pct || 0);
            if (r.status === 'cancelled' || pct <= 0) return '<span class="muted">—</span>';
            return Core.badge(pct >= 100 ? 'info' : 'warning', pct >= 100 ? t('js.delivery_done') : pct + ' %');
          }, text: function (r) { return Number(r.delivered_pct || 0) + ' %'; } },
          { data: 'status', title: t('fields.state'), html: function (r) {
            var state = reservationState(r);
            return Core.badge({ reserved: 'warning', unpaid: 'warning', paid: 'success', delivered: 'info', delivered_unpaid: 'warning', cancelled: 'muted' }[state], t('reservation_state.' + state));
          }, text: function (r) { return t('reservation_state.' + reservationState(r)); } }
        ]
      },

      // Détail par article réservé (fenêtre ouverte depuis les rapports).
      reservation_lines: {
        previewIcon: 'bookmark-check',
        previewSub: function (r) { return r.customer_name + ' · ' + Core.formatDate(r.reserved_on, locale); },
        order: [[0, 'desc']],
        columns: [
          { data: 'reference', title: t('fields.reference'), className: 'nowrap', html: function (r) { return '<strong>' + esc(r.reference) + '</strong>'; }, text: function (r) { return r.reference; } },
          { data: 'reserved_on', title: t('js.date'), className: 'nowrap', text: function (r) { return date(r.reserved_on); } },
          { data: 'customer_name', title: t('fields.customer_id'), html: function (r) {
            return '<strong>' + esc(r.customer_name) + '</strong>' + (r.customer_phone ? '<span class="cell-id__sub">' + esc(r.customer_phone) + '</span>' : '');
          }, text: function (r) { return r.customer_name; } },
          articleCol,
          { data: 'warehouse_name', title: t('fields.warehouse_id') },
          qtyCol('quantity', t('fields.quantity')),
          { data: 'amount', title: t('js.amount'), perm: 'amounts', className: 'dt-right nowrap', text: function (r) { return money(r.amount); } },
          { data: 'status', title: t('fields.state'), html: function (r) {
            var state = reservationState(r);
            return Core.badge({ reserved: 'warning', unpaid: 'warning', paid: 'success', delivered: 'info', delivered_unpaid: 'warning', cancelled: 'muted' }[state], t('reservation_state.' + state));
          }, text: function (r) { return t('reservation_state.' + reservationState(r)); } }
        ]
      },

      // À livrer : ce qui reste à remettre, et si la marchandise peut partir (soldée ou crédit autorisé).
      to_deliver: {
        previewIcon: 'package-check',
        previewSub: function (r) { return r.customer_name + ' · ' + Core.formatDate(r.wanted_on, locale); },
        order: [[5, 'desc'], [1, 'asc']],
        columns: [
          { data: 'reference', title: t('fields.reference'), className: 'nowrap', html: function (r) {
            return '<strong>' + esc(r.reference) + '</strong>' + (r.invoice_reference ? '<span class="cell-id__sub">' + esc(r.invoice_reference) + '</span>' : '');
          }, text: function (r) { return r.reference; } },
          { data: 'wanted_on', title: t('js.date'), className: 'nowrap', text: function (r) { return date(r.wanted_on); } },
          { data: 'customer_name', title: t('fields.customer_id'), html: function (r) {
            return '<strong>' + esc(r.customer_name) + '</strong>' + (r.customer_phone ? '<span class="cell-id__sub">' + esc(r.customer_phone) + '</span>' : '');
          }, text: function (r) { return r.customer_name; } },
          { data: 'to_deliver', title: t('js.to_deliver'), orderable: false, html: function (r) {
            return remainingItems(r).map(function (i) { return '<div><strong>' + esc(Core.formatNumber(i.quantity, locale)) + ' ' + esc(i.unit) + '</strong> ' + esc(i.name) + '</div>'; }).join('');
          }, text: function (r) {
            return remainingItems(r).map(function (i) { return Core.formatNumber(i.quantity, locale) + ' ' + i.unit + ' ' + i.name; }).join(', ');
          } },
          { data: 'warehouse_name', title: t('fields.warehouse_id') },
          { data: 'payment_state', title: t('js.payment'), html: function (r) {
            var credit = r.payment_state !== 'paid' && Number(r.deliverable) === 1;
            return Core.badge(r.payment_state === 'paid' ? 'success' : 'warning', t('payment_state.' + r.payment_state)) + (credit ? ' ' + Core.badge('info', t('js.credit_allowed')) : '')
              + (proof(r, credit) ? '<span class="cell-id__sub">' + esc(proof(r, credit)) + '</span>' : '');
          }, text: function (r) { return [t('payment_state.' + r.payment_state), proof(r, r.payment_state !== 'paid' && Number(r.deliverable) === 1)].filter(Boolean).join(' · '); } },
          { data: 'deliverable', title: t('js.delivery'), orderable: false, className: 'nowrap', html: function (r) {
            return Number(r.deliverable) === 1 ? Core.badge('success', t('js.deliver_ready')) : Core.badge('muted', t('js.deliver_waiting'));
          }, text: function (r) { return t(Number(r.deliverable) === 1 ? 'js.deliver_ready' : 'js.deliver_waiting'); } }
        ]
      },

      deliveries: {
        previewIcon: 'truck',
        previewSub: function (r) { return r.customer_name + ' · ' + Core.formatDate(r.delivered_on, locale); },
        order: [[0, 'desc']],
        columns: [
          { data: 'reference', title: t('fields.reference'), className: 'nowrap', html: function (r) { return '<strong>' + esc(r.reference) + '</strong>'; }, text: function (r) { return r.reference; } },
          { data: 'delivered_on', title: t('fields.delivered_on'), className: 'nowrap', text: function (r) { return date(r.delivered_on); } },
          { data: 'customer_name', title: t('fields.customer_id'), html: function (r) {
            return '<strong>' + esc(r.customer_name) + '</strong>' + (r.customer_phone ? '<span class="cell-id__sub">' + esc(r.customer_phone) + '</span>' : '');
          }, text: function (r) { return r.customer_name; } },
          { data: 'reservation_reference', title: t('entity.reservation'), className: 'nowrap', html: function (r) {
            return esc(r.reservation_reference) + (r.proof ? '<span class="cell-id__sub">' + esc(r.proof) + '</span>' : '');
          }, text: function (r) { return [r.reservation_reference, r.proof].filter(Boolean).join(' · '); } },
          { data: 'items', title: t('js.delivery_items'), html: function (r) {
            return '<strong>' + esc(r.items) + '</strong><span class="cell-id__sub cell-clip">' + esc(r.articles || '') + '</span>';
          }, text: function (r) { return r.articles || ''; } },
          { data: 'received_by', title: t('fields.received_by'), text: function (r) { return r.received_by || '—'; } },
          { data: 'signed_at', title: t('js.delivery_signed'), html: function (r) {
            return Core.badge(r.signed_at ? 'success' : 'warning', t('delivery_state.' + (r.signed_at ? 'signed' : 'unsigned')));
          }, text: function (r) { return t('delivery_state.' + (r.signed_at ? 'signed' : 'unsigned')); } }
        ]
      },

      invoices: {
        previewIcon: 'receipt-text',
        previewSub: function (r) { return r.customer_name + ' · ' + Core.formatDate(r.invoiced_on, locale); },
        order: [[0, 'desc']],
        columns: [
          { data: 'reference', title: t('fields.reference'), className: 'nowrap', html: function (r) {
            return '<strong>' + esc(r.reference) + '</strong>' + (r.collect_account ? '<span class="cell-id__sub"><i data-lucide="hand-coins"></i> ' + esc(r.collect_account + ' · ' + r.collect_site) + '</span>' : '');
          }, text: function (r) { return r.reference; } },
          { data: 'invoiced_on', title: t('js.invoice_date'), className: 'nowrap', text: function (r) { return date(r.invoiced_on); } },
          { data: 'customer_name', title: t('fields.customer_id'), html: function (r) {
            return '<strong>' + esc(r.customer_name) + '</strong>' + (r.customer_phone ? '<span class="cell-id__sub">' + esc(r.customer_phone) + '</span>' : '');
          }, text: function (r) { return r.customer_name; } },
          { data: 'reservation_reference', title: t('entity.reservation'), className: 'nowrap' },
          { data: 'total', title: t('js.invoice_total'), perm: 'amounts', className: 'dt-right nowrap', text: function (r) { return money(r.total); } },
          { data: 'paid_amount', title: t('js.invoice_paid'), perm: 'amounts', className: 'dt-right nowrap', text: function (r) { return money(r.paid_amount); } },
          { data: 'balance', title: t('js.invoice_balance'), perm: 'amounts', className: 'dt-right nowrap', html: function (r) {
            return Number(r.balance) > 0 ? '<strong>' + esc(money(r.balance)) + '</strong>' : '<span class="muted">—</span>';
          }, text: function (r) { return money(r.balance); } },
          { data: 'due_on', title: t('js.invoice_due'), className: 'nowrap', text: function (r) { return date(r.due_on); } },
          { data: 'paid_on', title: t('fields.state'), html: function (r) {
            var state = invoiceState(r);
            return Core.badge({ paid: 'success', partial: 'warning', due: 'info', late: 'danger', cancelled: 'muted' }[state], t('invoice_state.' + state));
          }, text: function (r) { return t('invoice_state.' + invoiceState(r)); } }
        ]
      },

      // ---- Rapports
      report_good: {
        order: [[1, 'asc']],
        columns: [
          skuCol, nameCol, categoryCol,
          { data: 'quantity', title: t('stock_state.good'), className: 'dt-right nowrap', html: function (r) {
            return '<strong class="qty qty--' + stockLevel(r) + '">' + esc(qty(r.quantity, locale)) + '</strong> <span class="muted">' + esc(r.unit) + '</span>';
          }, text: function (r) { return withUnit(r.quantity, r); } },
          reservedCol('reserved_quantity', t('js.reserved'), null),
          qtyCol('available', t('js.available')),
          { data: 'alert_threshold', title: t('fields.alert_threshold'), className: 'dt-right nowrap', text: function (r) { return Number(r.alert_threshold) > 0 ? qty(r.alert_threshold, locale) : '—'; } },
          { data: 'cost', title: t('fields.cost'), perm: 'costs', className: 'dt-right nowrap', text: function (r) { return money(r.cost); } },
          costValueCol('good_value', 'quantity', t('js.stock_value')),
          saleValueCol('sale_value', 'quantity'),
          levelCol
        ]
      },

      report_bad: {
        order: [[3, 'desc']],
        columns: [
          skuCol, nameCol, categoryCol,
          qtyCol('bad_quantity', t('stock_state.bad'), 'out'),
          qtyCol('quantity', t('stock_state.good')),
          { data: 'cost', title: t('fields.cost'), perm: 'costs', className: 'dt-right nowrap', text: function (r) { return money(r.cost); } },
          costValueCol('bad_value', 'bad_quantity', t('js.stock_value')),
          saleValueCol('bad_sale_value', 'bad_quantity')
        ]
      },

      // Tableau de bord : les deux mêmes rapports, en version courte (l'essentiel en quelques colonnes).
      dash_good: {
        order: [[0, 'asc']],
        columns: [
          productCol,
          { data: 'quantity', title: t('stock_state.good'), className: 'dt-right nowrap', html: function (r) {
            return '<strong class="qty qty--' + stockLevel(r) + '">' + esc(qty(r.quantity, locale)) + '</strong> <span class="muted">' + esc(r.unit) + '</span>';
          }, text: function (r) { return withUnit(r.quantity, r); } },
          reservedCol('reserved_quantity', t('js.reserved'), null),
          qtyCol('available', t('js.available')),
          costValueCol('good_value', 'quantity', t('js.stock_value')),
          saleValueCol('sale_value', 'quantity')
        ]
      },

      dash_bad: {
        order: [[1, 'desc']],
        columns: [
          productCol,
          qtyCol('bad_quantity', t('stock_state.bad'), 'out'),
          qtyCol('quantity', t('stock_state.good')),
          costValueCol('bad_value', 'bad_quantity', t('js.stock_value')),
          saleValueCol('bad_sale_value', 'bad_quantity')
        ]
      },

      // Approvisionnements, vue Détail : une ligne par arrivage.
      report_supply: {
        order: [[0, 'desc']],
        columns: [
          { data: 'moved_on', title: t('js.date'), className: 'nowrap', html: function (r) { return '<strong>' + esc(date(r.moved_on)) + '</strong>'; }, text: function (r) { return date(r.moved_on); } },
          { data: 'voucher_reference', title: t('js.supply_voucher'), className: 'nowrap', html: function (r) {
            var ref = esc(r.voucher_reference || r.reference);
            return (r.voucher_id ? '<a href="' + esc(base + '/vouchers/' + r.voucher_id) + '">' + ref + '</a>' : ref) + (r.document ? '<span class="cell-id__sub">' + esc(r.document) + '</span>' : '');
          }, text: function (r) { return [r.voucher_reference || r.reference, r.document].filter(Boolean).join(' · '); } },
          articleCol,
          qtyCol('quantity', t('fields.quantity')),
          { data: 'state', title: t('fields.state'), html: function (r) { return Core.badge(r.state === 'bad' ? 'danger' : 'success', t('stock_state.' + r.state)); }, text: function (r) { return t('stock_state.' + r.state); } },
          { data: 'warehouse_name', title: t('fields.warehouse_id') },
          { data: 'supplier_name', title: t('fields.supplier_id'), html: function (r) {
            return r.supplier_name ? '<strong>' + esc(r.supplier_name) + '</strong>' : '<span class="muted">' + esc(t('js.no_supplier')) + '</span>';
          }, text: function (r) { return r.supplier_name || t('js.no_supplier'); } },
          { data: 'amount', title: t('js.amount'), perm: 'costs', className: 'dt-right nowrap', text: function (r) { return money(r.amount); } }
        ]
      },

      report_supply_items: {
        order: [[5, 'desc']],
        columns: [
          { data: 'supplier_name', title: t('fields.supplier_id'), html: function (r) {
            return r.supplier_name ? '<strong>' + esc(r.supplier_name) + '</strong>' : '<span class="muted">' + esc(t('js.no_supplier')) + '</span>';
          }, text: function (r) { return r.supplier_name || t('js.no_supplier'); } },
          articleCol,
          // Au clic : les arrivages de ce fournisseur et de cet article, avec leur date et leur quantité.
          { data: 'entries', title: t('js.supplier_entries'), className: 'dt-right nowrap', html: function (r) {
            var spec = { table: 'report_supply', source: base + '/reports/supply/data', title: t('js.supply_lines') + ' — ' + r.product_name, params: r.criteria || {}, page: null, row: null, chips: [] };
            return '<button type="button" class="link-btn cell-drill" title="' + esc(t('js.supply_lines')) + '" data-drill="' + esc(JSON.stringify(spec)) + '">' + esc(r.entries) + '</button>';
          }, text: function (r) { return String(r.entries); } },
          qtyCol('quantity', t('fields.quantity')),
          qtyCol('bad_quantity', t('js.of_which_bad'), 'out'),
          { data: 'amount', title: t('js.amount'), perm: 'costs', className: 'dt-right nowrap', text: function (r) { return money(r.amount); } },
          { data: 'last_entry', title: t('js.supplier_last_entry'), className: 'nowrap', text: function (r) { return date(r.last_entry); } }
        ]
      },

      report_movements: {
        order: [[1, 'asc']],
        columns: [
          skuCol, nameCol, categoryCol,
          qtyCol('opening', t('js.opening')),
          qtyCol('qty_in', t('js.series_in'), 'in'),
          qtyCol('qty_out', t('js.series_out'), 'out'),
          { data: 'transfers', title: t('js.transfers_net'), className: 'dt-right nowrap', text: function (r) { return signed(r.transfers, r); } },
          { data: 'adjusted', title: t('js.adjusted'), className: 'dt-right nowrap', text: function (r) { return signed(r.adjusted, r); } },
          { data: 'downgraded', title: t('js.downgraded'), className: 'dt-right nowrap', text: function (r) { return Number(r.downgraded) === 0 ? '—' : withUnit(r.downgraded, r); } },
          { data: 'closing', title: t('js.closing'), className: 'dt-right nowrap', html: function (r) {
            return '<strong>' + esc(qty(r.closing, locale)) + '</strong> <span class="muted">' + esc(r.unit) + '</span>';
          }, text: function (r) { return withUnit(r.closing, r); } }
        ]
      },

      report_reservations: {
        order: [[1, 'asc']],
        columns: [
          skuCol, nameCol, categoryCol,
          qtyCol('quantity', t('stock_state.good')),
          reservedCol('reserved_unpaid', t('reservation_state.unpaid'), 'unpaid'),
          reservedCol('reserved_paid', t('reservation_state.paid'), 'paid'),
          qtyCol('available', t('js.available'), 'in'),
          { data: 'reserved_amount', title: t('js.reserved_amount'), className: 'dt-right nowrap', text: function (r) { return Number(r.reserved_amount) > 0 ? money(r.reserved_amount) : '—'; } }
        ]
      },

      activity: {
        order: [[0, 'desc']],
        columns: [
          { data: 'created_at', title: t('js.date'), className: 'nowrap', text: function (r) { return dateTime(r.created_at); } },
          { data: 'user_name', title: t('js.user'), html: function (r) {
            return '<strong>' + esc(actorName(r, t)) + '</strong>';
          }, text: function (r) { return actorName(r, t); } },
          { data: 'entity_type', title: t('fields.entity_type'), text: function (r) { return t('entity.' + r.entity_type) + (r.entity_id ? ' #' + r.entity_id : ''); } },
          { data: 'action', title: t('js.action'), html: function (r) {
            return '<span class="badge badge--plain log-action log-action--' + actionTone(r.action) + '">' + esc(t('action.' + r.action)) + '</span>';
          }, text: function (r) { return t('action.' + r.action); } },
          { data: 'summary', title: t('js.summary'), orderable: false, html: function (r) {
            return esc(r.summary) + diffHtml(activityDiff(r, t));
          }, text: function (r) { return (r.summary || '') + diffText(activityDiff(r, t)); } }
        ]
      }
    };

    // Types Excel : les exports écrivent de vrais nombres / dates (tri, filtres, sommes) avec un format adapté.
    // type : date | datetime | int | dec | qty | money | stock (valeur du stock, dans la monnaie choisie) ; unit : suffixe affiché ; blankZero : cellule vide si 0.
    var XL = {
      users: { last_login_at: { type: 'datetime' } },
      products: { quantity: { type: 'qty' }, reserved_quantity: { type: 'qty' }, bad_quantity: { type: 'qty' }, alert_threshold: { type: 'qty' }, cost: { type: 'money' }, price: { type: 'money' }, value: { type: 'stock' }, sale_value: { type: 'stock' } },
      customers: { open_reservations: { type: 'int' }, last_reservation: { type: 'date' }, balance: { type: 'money' } },
      reservations: { reserved_on: { type: 'date' }, total: { type: 'money' }, paid_amount: { type: 'money' }, balance: { type: 'money' } },
      reservation_lines: { reserved_on: { type: 'date' }, quantity: { type: 'qty' }, amount: { type: 'money' } },
      deliveries: { delivered_on: { type: 'date' } },
      invoices: { invoiced_on: { type: 'date' }, total: { type: 'money' }, paid_amount: { type: 'money' }, balance: { type: 'money' }, due_on: { type: 'date' } },
      dash_good: { quantity: { type: 'qty' }, reserved_quantity: { type: 'qty' }, available: { type: 'qty' }, good_value: { type: 'stock' }, sale_value: { type: 'stock' } },
      dash_bad: { bad_quantity: { type: 'qty' }, quantity: { type: 'qty' }, bad_value: { type: 'stock' }, bad_sale_value: { type: 'stock' } },
      report_good: { quantity: { type: 'qty' }, reserved_quantity: { type: 'qty' }, available: { type: 'qty' }, alert_threshold: { type: 'qty' }, cost: { type: 'money' }, good_value: { type: 'stock' }, sale_value: { type: 'stock' } },
      report_bad: { bad_quantity: { type: 'qty' }, quantity: { type: 'qty' }, cost: { type: 'money' }, bad_value: { type: 'stock' }, bad_sale_value: { type: 'stock' } },
      report_supply: { moved_on: { type: 'date' }, quantity: { type: 'qty' }, amount: { type: 'money' } },
      report_supply_items: { entries: { type: 'int' }, quantity: { type: 'qty' }, bad_quantity: { type: 'qty' }, amount: { type: 'money' }, last_entry: { type: 'date' } },
      report_movements: { opening: { type: 'qty' }, qty_in: { type: 'qty' }, qty_out: { type: 'qty' }, transfers: { type: 'qty' }, adjusted: { type: 'qty' }, downgraded: { type: 'qty' }, closing: { type: 'qty' } },
      report_reservations: { quantity: { type: 'qty' }, reserved_unpaid: { type: 'qty' }, reserved_paid: { type: 'qty' }, available: { type: 'qty' }, reserved_amount: { type: 'money' } },
      vouchers: { moved_on: { type: 'date' }, items: { type: 'int' } },
      transfers: { shipped_on: { type: 'date' }, items: { type: 'int' } },
      purchases: { ordered_on: { type: 'date' }, expected_on: { type: 'date' }, total: { type: 'money' }, due: { type: 'money' } },
      movements: { moved_on: { type: 'date' }, balance_before: { type: 'qty' }, balance_after: { type: 'qty' }, unit_cost: { type: 'money' } },
      suppliers: { entries: { type: 'int' }, last_entry: { type: 'date' }, due: { type: 'money' } },
      activity: { created_at: { type: 'datetime' } },
      // Comptes de monnaies différentes : seule la colonne en dollars s'additionne.
      treasury_accounts: { balance_usd: { type: 'money' }, movements: { type: 'int' } }
    };
    // Tableau de bord : réservations en cours, en version courte (client, articles, total, reste à payer, date, état).
    defs.dash_reservations = {
      order: [[4, 'desc']],
      columns: [2, 3, 5, 7, 1, 9].map(function (i) { return defs.reservations.columns[i]; })
    };

    Object.keys(XL).forEach(function (name) {
      defs[name].columns.forEach(function (col) {
        if (XL[name][col.data]) col.xl = XL[name][col.data];
      });
    });
    return defs;
  }

  /** Quantité sans décimales inutiles (3 → « 3 », 2,5 → « 2,5 », jusqu'à trois décimales). */
  /** Pourcentage à une décimale au plus : « 12,5 % ». */
  function pct(value, locale) {
    var n = Number(value);
    return Core.formatNumber(n, locale, Math.round(n) === n ? 0 : 1) + ' %';
  }

  /** Évolution d'un article dans le classement de la demande : « ▲ +35 % », « ▼ −12 % », « Nouveau »… */
  function trendText(row, t, locale) {
    if (row.change === null || row.change === undefined) return t('demand_trend.' + row.trend);
    var n = Number(row.change);
    var arrow = row.trend === 'up' ? '▲ ' : (row.trend === 'down' ? '▼ ' : '');
    return arrow + (n > 0 ? '+' : (n < 0 ? '−' : '')) + pct(Math.abs(n), locale);
  }

  /** Petite courbe SVG d'une série de valeurs (ventes des 12 derniers mois). */
  function sparkline(values, width, height) {
    var w = width || 96, h = height || 24, n = values.length;
    if (!n) return '';
    var max = Math.max.apply(null, values.map(Number).concat([0]));
    if (max <= 0) return '<span class="muted">—</span>';
    var points = values.map(function (v, i) {
      var x = n === 1 ? w / 2 : (i * (w - 4)) / (n - 1) + 2;
      var y = h - 2 - (Math.max(0, Number(v)) / max) * (h - 4);
      return x.toFixed(1) + ',' + y.toFixed(1);
    });
    var last = points[n - 1].split(',');
    return '<svg class="sparkline" width="' + w + '" height="' + h + '" viewBox="0 0 ' + w + ' ' + h + '" aria-hidden="true">'
      + '<polyline points="' + points.join(' ') + '" /><circle cx="' + last[0] + '" cy="' + last[1] + '" r="2" /></svg>';
  }

  /*
   * Audit : gravité de chaque contrôle et délai de saisie toléré. Doivent rester alignés sur App\Domain\Audit
   * (CHECKS et BACKDATE_DAYS) ; tests/js/foundation.test.js le vérifie.
   */
  var AUDIT_SEVERITY = { adjust: 'high', backdated: 'high', losses: 'medium', large: 'medium', no_proof: 'low', purchase_doc: 'medium', other_reason: 'low', off_hours: 'low' };
  var AUDIT_BACKDATE_DAYS = 3;

  /** Contrôles remplis par un mouvement (colonne « flags » : clés séparées par des virgules). */
  function auditFlags(row) {
    return String(row.flags || '').split(',').filter(function (k) { return k !== ''; });
  }
  function qty(value, locale) {
    var n = Number(value);
    if (!isFinite(n)) return '';
    var d = Math.round(n) === n ? 0 : (Math.round(n * 10) === n * 10 ? 1 : (Math.round(n * 100) === n * 100 ? 2 : 3));
    return Core.formatNumber(n, locale, d);
  }

  /** État du stock d'un article : désactivé > rupture > stock bas (au seuil d'alerte ou en dessous) > en stock. */
  function stockLevel(row) {
    if (!Number(row.is_active)) return 'inactive';
    var q = Number(row.quantity);
    if (q <= 0) return 'out';
    return q <= Number(row.alert_threshold) ? 'low' : 'ok';
  }

  /** Sens d'un mouvement pour le dépôt d'origine : entrée (+), sortie (−), transfert (⇄), écart d'inventaire signé. */
  function movementTone(row) {
    if (row.type === 'in' || row.type === 'restore') return 'in';
    if (row.type === 'out' || row.type === 'downgrade') return 'out';
    if (row.type === 'transfer') return 'move';
    return Number(row.quantity) < 0 ? 'out' : 'in';
  }

  /** Ligne sous le type d'un mouvement : son motif, et « mauvais état » quand il touche ce stock sans être un changement d'état. */
  function movementSub(row, t) {
    var swap = row.type === 'downgrade' || row.type === 'restore';
    return [
      row.type === 'in' || row.type === 'out' || swap ? t('movement_reason.' + row.reason) : '',
      row.state === 'bad' && !swap ? t('stock_state.bad') : ''
    ].filter(Boolean).join(' · ');
  }

  /** Reçus de caisse, et numéro de l'accord quand la livraison est à crédit. */
  function proof(row, credit) { return [row.receipts, credit ? row.credit_reference : null].filter(Boolean).join(', '); }

  /** État affiché d'une réservation : annulée > livrée (payée ou non) > réservée (payée ou non). */
  // Reste à livrer d'une réservation : une ligne « article|quantité|unité » par article.
  function remainingItems(row) {
    return String(row.to_deliver || '').split('\n').filter(Boolean).map(function (line) {
      var parts = line.split('|');
      var unit = parts.pop();
      var quantity = Number(parts.pop());
      return { name: parts.join('|'), quantity: quantity, unit: unit };
    });
  }

  function reservationState(row) {
    if (row.status === 'cancelled') return 'cancelled';
    // Sans le droit de voir les montants, le serveur ne transmet que l'état du paiement (payment_state), jamais les sommes.
    if (!('paid_on' in row) && row.payment_state && row.status === 'open') return row.payment_state === 'paid' ? 'paid' : 'unpaid';
    if (!('paid_on' in row)) return row.status === 'delivered' ? 'delivered' : 'reserved';
    if (row.status === 'delivered') return row.paid_on ? 'delivered' : 'delivered_unpaid';
    return row.paid_on ? 'paid' : 'unpaid';
  }

  /** État affiché d'une facture : soldée > échéance dépassée > payée en partie > à payer. */
  function invoiceState(row) {
    if (row.status === 'cancelled') return 'cancelled';
    if (Number(row.balance) <= 0) return 'paid';
    var d = new Date();
    var today = d.getFullYear() + '-' + ('0' + (d.getMonth() + 1)).slice(-2) + '-' + ('0' + d.getDate()).slice(-2);
    if (row.due_on && row.due_on < today) return 'late';
    return Number(row.paid_amount) > 0 ? 'partial' : 'due';
  }

  function signedQty(row, locale) {
    var n = Number(row.quantity);
    if (row.type === 'transfer') return '⇄ ' + qty(n, locale);
    // Changement d'état, vu du bon état : un déclassement le diminue, une remise en état l'augmente.
    if (row.type === 'downgrade') return '↘ ' + qty(n, locale);
    if (row.type === 'restore') return '↗ ' + qty(n, locale);
    if (row.type === 'out') return '−' + qty(n, locale);
    return (n < 0 ? '−' : '+') + qty(Math.abs(n), locale);
  }

  /** État d'un compte : verrouillé (échecs de connexion) > inactif > actif. */
  function userState(row) {
    if (Number(row.is_locked)) return 'locked';
    return Number(row.is_active) ? 'active' : 'inactive';
  }

  /** Date / date-heure SQL → Date UTC (Excel l'affiche telle quelle, sans décalage de fuseau). */
  function sqlDate(v) {
    var m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(String(v || ''));
    return m ? new Date(Date.UTC(+m[1], +m[2] - 1, +m[3], +(m[4] || 0), +(m[5] || 0))) : null;
  }

  function unitFormat(base, unit) {
    return unit ? base + '" ' + String(unit).replace(/"/g, '') + '"' : base;
  }

  /**
   * Valeur native d'une cellule pour Excel : { v: nombre | Date | null, fmt: code de format } ;
   * null si la colonne est textuelle (l'export utilise alors le texte affiché).
   */
  function cellValue(column, row, locale) {
    var xl = column.xl;
    if (!xl) return null;
    var raw = row[column.data];
    if (xl.type === 'date' || xl.type === 'datetime') {
      var d = sqlDate(raw);
      var dfmt = locale === 'en' ? 'yyyy-mm-dd' : 'dd/mm/yyyy';
      return { v: d, fmt: xl.type === 'datetime' ? dfmt + ' hh:mm' : dfmt };
    }
    if (raw === null || raw === undefined || raw === '' || !isFinite(Number(raw))) return { v: null, fmt: null };
    var n = Number(raw);
    if (xl.blankZero && n === 0) return { v: null, fmt: null };
    switch (xl.type) {
      case 'money': return { v: n, fmt: '#,##0.00" ' + Core.currency().replace(/"/g, '') + '"' };
      case 'stock': return { v: Core.stockValue(n), fmt: Core.stockExcelFormat() };
      case 'qty': return { v: n, fmt: unitFormat(Math.round(n) === n ? '#,##0' : '#,##0.00', row.unit) };
      case 'dec': return { v: n, fmt: unitFormat('#,##0.0', xl.unit) };
      default: return { v: n, fmt: unitFormat('#,##0', xl.unit) };
    }
  }

  function parseJson(value) {
    if (!value) return null;
    try { return JSON.parse(value); } catch (e) { return null; }
  }

  function scalar(v) {
    if (v === null || v === undefined || v === '') return '∅';
    return typeof v === 'object' ? JSON.stringify(v) : String(v);
  }

  /** Auteur d'une entrée : compte, tâche planifiée (« system ») ou identifiant saisi sans session. */
  function actorName(row, t) {
    if (!row.user_name) return t('js.log_anonymous');
    return row.user_name === 'system' && !row.user_id ? t('js.log_system') : String(row.user_name);
  }

  /** Famille d'une action, pour la couleur de sa pastille. */
  function actionTone(action) {
    if (action === 'create') return 'add';
    if (action === 'archive' || action === 'delete') return 'remove';
    if (action === 'login_failed') return 'alert';
    if (action === 'login' || action === 'logout') return 'session';
    return 'change';
  }

  // Champs dont la valeur est un code traduit : champ => groupe du catalogue
  // (ou { type d'élément: groupe } si le même champ change de sens selon l'élément).
  var VALUE_GROUPS = {
    role: 'role',
    type: { stock_movement: 'movement_type' },
    state: { stock_movement: 'stock_state' },
    reason: { stock_movement: 'movement_reason' },
    credit: { reservation: 'credit_value' }
  };

  function fieldLabel(key, t) {
    var label = t('fields.' + key);
    return label === 'fields.' + key ? key : label;
  }

  function valueLabel(key, value, entityType, t) {
    var group = VALUE_GROUPS[key];
    if (group && typeof group === 'object') group = group[entityType];
    if (!group || value === null || value === undefined || value === '' || typeof value === 'object') return scalar(value);
    var label = t(group + '.' + value);
    return label === group + '.' + value ? scalar(value) : label;
  }

  /**
   * Détail lisible d'une entrée du journal : libellés de champs et valeurs traduits.
   * Modification → { label, before, after } ; création / événement (un seul côté) → { label, value }.
   */
  function activityDiff(row, t) {
    var before = parseJson(row.before_data);
    var after = parseJson(row.after_data);
    var type = row.entity_type;
    if (before && after) {
      return Object.keys(after).map(function (key) {
        return { label: fieldLabel(key, t), before: valueLabel(key, before[key], type, t), after: valueLabel(key, after[key], type, t) };
      });
    }
    var only = after || before;
    if (!only || typeof only !== 'object') return [];
    return Object.keys(only).filter(function (key) {
      return only[key] !== null && only[key] !== '';
    }).map(function (key) {
      return { label: fieldLabel(key, t), value: valueLabel(key, only[key], type, t) };
    });
  }

  function changes(entries) {
    return entries.filter(function (e) { return e.before !== undefined; });
  }

  function diffHtml(entries) {
    entries = changes(entries);
    if (!entries.length) return '';
    return '<div class="diff">' + entries.map(function (e) {
      return '<div>' + esc(e.label) + ' : <del>' + esc(e.before) + '</del> → <ins>' + esc(e.after) + '</ins></div>';
    }).join('') + '</div>';
  }

  function diffText(entries) {
    entries = changes(entries);
    return entries.length ? ' [' + entries.map(function (e) { return e.label + ': ' + e.before + ' → ' + e.after; }).join('; ') + ']' : '';
  }

  /** Valeur texte d'une cellule (exports), à partir de la définition de colonne. */
  function cellText(column, row) {
    if (typeof column.text === 'function') return column.text(row);
    var v = row[column.data];
    return v === null || v === undefined ? '' : String(v);
  }

  /** Valeur HTML d'une cellule (affichage), toujours échappée. */
  function cellHtml(column, row) {
    if (typeof column.html === 'function') return column.html(row);
    return esc(cellText(column, row));
  }

  return {
    cellValue: cellValue,
    auditFlags: auditFlags,
    AUDIT_SEVERITY: AUDIT_SEVERITY,
    AUDIT_KEYS: Object.keys(AUDIT_SEVERITY),
    AUDIT_BACKDATE_DAYS: AUDIT_BACKDATE_DAYS,
    definitions: definitions,
    activityDiff: activityDiff,
    actorName: actorName,
    actionTone: actionTone,
    userState: userState,
    stockLevel: stockLevel,
    reservationState: reservationState,
    qty: qty,
    signedQty: signedQty,
    pct: pct,
    trendText: trendText,
    sparkline: sparkline,
    cellText: cellText,
    cellHtml: cellHtml
  };
});
