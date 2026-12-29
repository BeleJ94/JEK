'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { ROOT, loadCatalogue, sortableKeys } = require('./helpers.js');
const Core = require('../../public/assets/js/jek-core.js');
const Tables = require('../../public/assets/js/jek-tables.js');
const Exporter = require('../../public/assets/js/jek-export.js');

const fr = loadCatalogue('fr');
const t = Core.createTranslator(fr);

test('catalogues FR/EN : mêmes clés', () => {
  const en = Object.keys(loadCatalogue('en')).sort();
  assert.ok(en.length > 100);
  assert.deepEqual(en, Object.keys(fr).sort());
});

test('toutes les clés utilisées par le JavaScript existent et sont exposées au navigateur', () => {
  const i18nPhp = fs.readFileSync(path.join(ROOT, 'app/Core/I18n.php'), 'utf8');
  const prefixes = [...(/const JS_PREFIXES = \[([^\]]+)\]/.exec(i18nPhp)[1].matchAll(/'([^']+)'/g))].map((m) => m[1]);
  const dir = path.join(ROOT, 'public/assets/js');
  for (const file of fs.readdirSync(dir).filter((f) => f.endsWith('.js'))) {
    const source = fs.readFileSync(path.join(dir, file), 'utf8');
    // Clés littérales t('…') et clés déclarées dans des tables (label: 'js.…', ['bad', 'js.…']).
    const keys = [...source.matchAll(/\bt\('([a-z_]+\.[a-z0-9_.]+)'/g), ...source.matchAll(/'(js\.[a-z0-9_.]+)'/g)].map((m) => m[1]);
    for (const key of keys) {
      assert.ok(fr[key] !== undefined, `${file} : clé inconnue ${key}`);
      assert.ok(prefixes.some((p) => key.startsWith(p)), `${file} : ${key} non exposée au navigateur`);
    }
  }
});

test('utilitaires : échappement, dates, nombres, pastilles, URL, noms de fichiers', () => {
  assert.equal(Core.escapeHtml('<a href="x">&\'</a>'), '&lt;a href=&quot;x&quot;&gt;&amp;&#039;&lt;/a&gt;');
  assert.equal(Core.formatDate('2026-11-27 09:05:00', 'fr', true), '27/11/2026 09:05');
  assert.equal(Core.formatDate('2026-11-27', 'en'), '2026-11-27');
  assert.equal(Core.formatDate('pas une date', 'fr'), '');
  assert.equal(Core.formatNumber(1234567.5, 'fr', 2), '1\u202f234\u202f567,50');
  assert.equal(Core.formatNumber(-1234.5, 'en'), '-1,234.50');
  assert.equal(Core.formatNumber('', 'fr'), '');
  assert.equal(Core.badge('danger', '<Rupture>'), '<span class="badge badge--danger">&lt;Rupture&gt;</span>');
  assert.equal(Core.badge('inconnue', 'x'), '<span class="badge badge--neutral">x</span>');
  assert.equal(Core.fillUrl('/products/{id}', { id: '7 8' }), '/products/7%208');
  assert.deepEqual(Core.filtersFromEntries([['level', 'low'], ['state', '']]), { level: 'low' });
  assert.equal(Core.exportFileName('État du stock', 'xlsx', new Date(2026, 10, 27)), 'jek-etat-du-stock-20261127.xlsx');
  assert.equal(t('js.rows_count', { n: 3 }).includes('3'), true);
  assert.equal(t('cle.inconnue'), 'cle.inconnue');
});

test('tableaux : chaque colonne triable existe côté serveur (SORTABLE), les libellés sont traduits', () => {
  const defs = Tables.definitions(t, 'fr');
  const repositories = { users: 'UserRepository', activity: 'ActivityLogRepository', products: 'ProductRepository', movements: 'StockRepository', suppliers: 'SupplierRepository',
    customers: 'CustomerRepository', reservations: 'ReservationRepository', reservation_lines: 'ReservationRepository:LINE_SORTABLE', invoices: 'InvoiceRepository', deliveries: 'DeliveryRepository', to_deliver: 'ReservationRepository:PENDING_SORTABLE', vouchers: 'VoucherRepository', transfers: 'TransferRepository', purchases: 'PurchaseRepository', report_good: 'ProductRepository', report_bad: 'ProductRepository', dash_good: 'ProductRepository', dash_bad: 'ProductRepository', dash_reservations: 'ReservationRepository',
    report_supply: 'ReportRepository:SUPPLY_LINES_SORTABLE', report_supply_items: 'ReportRepository:SUPPLY_SORTABLE', report_movements: 'ReportRepository:MOVEMENTS_SORTABLE', report_reservations: 'ReportRepository:RESERVATIONS_SORTABLE',
    audit: 'AuditRepository', treasury: 'TreasuryRepository', cash_closings: 'TreasuryRepository:CLOSING_SORTABLE',
    treasury_accounts: 'TreasuryRepository:ACCOUNT_SORTABLE' };
  assert.deepEqual(Object.keys(defs).sort(), Object.keys(repositories).sort());
  for (const [name, repository] of Object.entries(repositories)) {
    const sortable = sortableKeys(...repository.split(':'));
    assert.ok(sortable.length > 0, `${name} : liste SORTABLE introuvable`);
    for (const col of defs[name].columns) {
      assert.ok(!/^[a-z_]+\.[a-z_.]+$/.test(col.title), `${name}.${col.data} : titre non traduit (${col.title})`);
      if (col.orderable !== false) assert.ok(sortable.includes(col.data), `${name}.${col.data} triable mais absent de SORTABLE`);
    }
  }
});

test('stock : niveau d\'un article, quantités sans décimales inutiles, sens d\'un mouvement', () => {
  assert.equal(Tables.stockLevel({ is_active: 1, quantity: '0.000', alert_threshold: '5' }), 'out');
  assert.equal(Tables.stockLevel({ is_active: 1, quantity: '5.000', alert_threshold: '5' }), 'low');
  assert.equal(Tables.stockLevel({ is_active: 1, quantity: '5.001', alert_threshold: '5' }), 'ok');
  assert.equal(Tables.stockLevel({ is_active: 1, quantity: '3', alert_threshold: '0' }), 'ok', 'Seuil à 0 : pas d\'alerte de stock bas');
  assert.equal(Tables.stockLevel({ is_active: 0, quantity: '0', alert_threshold: '5' }), 'inactive');
  assert.deepEqual(['3.000', '2.500', '0.750', '1234.125'].map((v) => Tables.qty(v, 'fr')), ['3', '2,5', '0,75', '1\u202f234,125']);
  assert.equal(Tables.signedQty({ type: 'in', quantity: '12.000' }, 'fr'), '+12');
  assert.equal(Tables.signedQty({ type: 'out', quantity: '2.500' }, 'fr'), '−2,5');
  assert.equal(Tables.signedQty({ type: 'transfer', quantity: '4' }, 'fr'), '⇄ 4');
  assert.equal(Tables.signedQty({ type: 'adjust', quantity: '-3.000' }, 'fr'), '−3');

  const defs = Tables.definitions(t, 'fr');
  const row = { sku: 'A<1>', name: 'Savon', unit: 'bidon', quantity: '0.000', alert_threshold: '5.000', cost: '2.5', price: null, value: '0', is_active: 1, category_name: null, barcode: null };
  const col = (name) => defs.products.columns.find((c) => c.data === name);
  assert.equal(Tables.cellHtml(col('sku'), row), '<strong>A&lt;1&gt;</strong>');
  assert.match(Tables.cellHtml(col('is_active'), row), /badge--danger/);
  assert.equal(Tables.cellText(col('is_active'), row), fr['stock_level.out']);
  assert.equal(Tables.cellText(col('quantity'), row), '0 bidon');
  assert.equal(Tables.cellText(col('price'), row), '—');
  assert.deepEqual(defs.products.columns.filter((c) => c.perm === 'costs').map((c) => c.data), ['value', 'cost'], 'Colonnes réservées à qui voit les coûts');
  assert.deepEqual(defs.products.columns.filter((c) => c.perm === 'amounts').map((c) => c.data), ['sale_value', 'price'], 'Prix de vente caché au magasinier');

  const movement = { reference: 'MV-202611-0001', moved_on: '2026-11-27', type: 'transfer', reason: 'transfer', sku: 'A1', product_name: 'Savon', unit: 'bidon',
    warehouse_name: 'Dépôt principal', to_warehouse_name: 'Magasin', quantity: '4.000', balance_after: '6.000', unit_cost: '2.5', document: 'BL-7', supplier_name: null, user_name: 'Lina Kabila' };
  const mcol = (name) => defs.movements.columns.find((c) => c.data === name);
  assert.equal(Tables.cellText(mcol('warehouse_name'), movement), 'Dépôt principal → Magasin');
  assert.equal(Tables.cellText(mcol('type'), movement), fr['movement_type.transfer']);
  assert.equal(Tables.cellText(mcol('type'), { type: 'out', reason: 'sale' }), fr['movement_type.out'] + ' · ' + fr['movement_reason.sale']);
  assert.equal(Tables.cellText(mcol('document'), movement), 'BL-7');
});

test('tableaux : état d\'un compte, journal lisible, contenu toujours échappé', () => {
  const defs = Tables.definitions(t, 'fr');
  const state = defs.users.columns.find((c) => c.data === 'is_active');
  assert.equal(Tables.cellText(state, { is_active: 1, is_locked: 1 }), fr['user_state.locked']);
  assert.match(Tables.cellHtml(state, { is_active: 0, is_locked: 0 }), /badge--muted/);
  assert.equal(Tables.cellHtml(defs.users.columns[0], { name: '<script>' }), '<strong>&lt;script&gt;</strong>');

  const row = { entity_type: 'user', action: 'update', summary: 'a@b.c', before_data: '{"role":"viewer"}', after_data: '{"role":"manager"}', user_name: 'system', user_id: null };
  assert.deepEqual(Tables.activityDiff(row, t), [{ label: fr['fields.role'], before: fr['role.viewer'], after: fr['role.manager'] }]);
  const summary = defs.activity.columns.find((c) => c.data === 'summary');
  assert.match(Tables.cellHtml(summary, row), /<del>.*<\/del> → <ins>/);
  assert.equal(Tables.actorName(row, t), fr['js.log_system']);
  assert.equal(Tables.actionTone('login_failed'), 'alert');
  assert.deepEqual(Tables.activityDiff({ after_data: '{"email":"a@b.c","locale":null}' }, t), [{ label: fr['fields.email'], value: 'a@b.c' }]);
  // Mouvement de stock : type et motif traduits dans le journal.
  assert.deepEqual(Tables.activityDiff({ entity_type: 'stock_movement', after_data: '{"type":"in","reason":"purchase","quantity":"12 bidon"}' }, t), [
    { label: fr['fields.type'], value: fr['movement_type.in'] }, { label: fr['fields.reason'], value: fr['movement_reason.purchase'] }, { label: fr['fields.quantity'], value: '12 bidon' }
  ]);
});

test('export : valeurs natives Excel, classeur stylé, PDF paginé et sans espaces fines', () => {
  const defs = Tables.definitions(t, 'fr');
  const rows = [
    { name: 'Lina Kabila', username: 'lkabila', email: 'lina@test.local', role: 'admin', is_active: 1, is_locked: 0, last_login_at: '2026-11-27 09:05:00' },
    { name: 'Zoé Mbuyi', email: 'zoe@test.local', role: 'viewer', is_active: 0, is_locked: 0, last_login_at: null }
  ];
  const data = Exporter.tableData(defs.users.columns, rows, 'fr');
  assert.deepEqual(data.body[0], ['Lina Kabila', 'lkabila', 'lina@test.local', fr['role.admin'], fr['js.sites_all'], fr['user_state.active'], '27/11/2026 09:05']);
  assert.equal(data.cells[0][6].v.toISOString(), '2026-11-27T09:05:00.000Z');
  assert.equal(data.cells[0][6].fmt, 'dd/mm/yyyy hh:mm');
  assert.equal(data.cells[1][6].v, null);

  // Double minimal d'ExcelJS : on vérifie ce que le module configure.
  class Sheet {
    constructor() { this.rows = []; this.columnsList = []; }
    addRow(values) {
      const cells = {};
      const row = { values, cells, getCell: (n) => (cells[n] = cells[n] || {}) };
      this.rows.push(row);
      values.forEach((_, i) => { this.columnsList[i] = this.columnsList[i] || {}; });
      return row;
    }
    getRow(n) { return this.rows[n - 1]; }
    get columns() { return this.columnsList; }
  }
  class Workbook {
    constructor() { this.sheets = []; }
    addWorksheet(name, opts) { const s = new Sheet(); s.name = name; s.opts = opts; this.sheets.push(s); return s; }
  }
  data.body[0][1] = 'x'.repeat(200);
  const meta = { company: 'Kat Distribution', accent: '#0a7d4f', subtitle: '2 lignes', filters: ['Rôle : Direction'], labels: { filters: 'Filtres', none: 'aucun', total: 'Total' } };
  // Avec des indicateurs : une feuille de résumé d'abord, le détail ensuite ; le PDF les montre en tuiles avant le tableau.
  const summarized = Exporter.buildWorkbook({ Workbook }, 'Stock', data, Object.assign({ summary: [['Articles en stock', '23'], ['Valeur', '8 454,93 $']] }, meta));
  assert.deepEqual(summarized.sheets.map((s) => s.name), ['Résumé', 'Détail']);
  assert.deepEqual(summarized.sheets[0].rows.slice(5).map((r) => r.values), [['Indicateur', 'Valeur'], ['Articles en stock', '23'], ['Valeur', '8 454,93 $']]);
  assert.equal(summarized.sheets[0].rows[6].cells[2].font.bold, true);
  assert.equal(summarized.sheets[1].rows[Exporter.HEADER_ROW - 1].values[0], data.headers[0]);
  const summaryDoc = Exporter.listDocDefinition('Stock', data, { summary: [['Articles en stock', '23'], ['Valeur', '8 454,93 $']] });
  assert.equal(summaryDoc.content.length, 4);
  assert.deepEqual(summaryDoc.content[2].table.body[0].map((c) => c.stack[1].text), ['23', '8 454,93 $']);
  assert.equal(summaryDoc.content[3].table.headerRows, 1);

  const sheet = Exporter.buildWorkbook({ Workbook }, 'Utilisateurs de la plateforme JEK au complet', data, meta).sheets[0];
  const head = Exporter.HEADER_ROW; // les lignes au-dessus forment l'en-tête du document
  assert.ok(sheet.name.length <= 31, 'Nom de feuille ≤ 31 caractères (limite Excel)');
  assert.deepEqual(sheet.rows.slice(0, 4).map((r) => r.values[0]), ['Kat Distribution', 'Utilisateurs de la plateforme JEK au complet', '2 lignes', 'Filtres : Rôle : Direction']);
  assert.equal(sheet.rows.length, head + 2, 'En-tête du document, en-tête du tableau, deux lignes, pas de total sans colonne chiffrée');
  assert.equal(sheet.rows[head - 1].font.bold, true);
  assert.equal(sheet.rows[head - 1].fill.fgColor.argb, 'FF0A7D4F', 'Couleur demandée');
  assert.deepEqual(sheet.autoFilter, { from: { row: head, column: 1 }, to: { row: head, column: 7 } });
  assert.equal(sheet.opts.views[0].ySplit, head);
  assert.equal(sheet.columns[1].width, 60);
  assert.equal(sheet.rows[head].cells[7].numFmt, 'dd/mm/yyyy hh:mm');
  assert.equal(sheet.pageSetup.orientation, 'landscape');
  assert.equal(Exporter.buildWorkbook({ Workbook }, 'Sans couleur', data).sheets[0].rows[head - 1].fill.fgColor.argb, 'FF0231CF', 'Couleur par défaut');
  assert.equal(Exporter.filtersLine({ labels: meta.labels }), 'Filtres : aucun');

  const doc = Exporter.listDocDefinition('Utilisateurs', data, { subtitle: '1 234 lignes' });
  assert.equal(doc.pageOrientation, 'landscape');
  assert.equal(doc.content[2].table.headerRows, 1);
  assert.equal(doc.content[2].table.body.length, 3);
  assert.equal(Exporter.pdfSafe(doc).content[1].text, '1 234 lignes');
  assert.equal(doc.footer(2, 5).columns[1].text, '2 / 5');

  // État du stock : quantités avec leur unité, colonnes d'argent totalisées en Excel et en PDF.
  const stock = Exporter.tableData(defs.products.columns, [
    { sku: 'A1', name: 'Savon', category_name: 'Entretien', unit: 'bidon', quantity: '40.000', alert_threshold: '10.000', cost: '2.5', price: '4.00', value: '100.00', is_active: 1 },
    { sku: 'A2', name: 'Éponge', category_name: null, unit: 'pièce', quantity: '7.500', alert_threshold: '0.000', cost: '1', price: null, value: '7.50', is_active: 1 }
  ], 'fr');
  const quantity = defs.products.columns.findIndex((c) => c.data === 'quantity');
  const value = defs.products.columns.findIndex((c) => c.data === 'value');
  assert.equal(stock.cells[0][quantity].v, 40);
  assert.match(stock.cells[0][quantity].fmt, /bidon/);
  assert.equal(Exporter.totals(stock)[value].value, 107.5);
  const priced = Exporter.buildWorkbook({ Workbook }, 'État du stock', stock, meta).sheets[0];
  assert.equal(priced.rows.length, head + 3, 'Une ligne de total après les deux articles');
  assert.deepEqual([priced.rows[head + 2].values[0], priced.rows[head + 2].values[value]], ['Total', 107.5]);
  const pdfTotal = Exporter.listDocDefinition('État du stock', stock, meta).content[2].table.body[3];
  assert.equal(pdfTotal[0].text, 'Total');
  assert.match(pdfTotal[value].text, /107,50/);
});

test('export PDF : le logo, s\'il est fourni, remplace le nom de l\'entreprise dans l\'en-tête', () => {
  const data = { headers: ['A'], body: [['x']] };
  const without = Exporter.listDocDefinition('Titre', data, { company: 'J-HESABU' }).content[0].columns;
  assert.equal(without.length, 2);
  assert.equal(without[0].stack[0].text, 'J-HESABU');
  const withLogo = Exporter.listDocDefinition('Titre', data, { company: 'J-HESABU', logo: 'data:image/png;base64,AAAA' }).content[0].columns;
  assert.equal(withLogo[0].image, 'data:image/png;base64,AAAA');
  assert.equal(withLogo[1].text, 'Titre');
});

test('fiche exportée (fenêtre de détail) : sections de faits et petits tableaux, tendance et courbe', () => {
  const sheet = { title: 'Fiche article — Savon', subtitle: 'ART-0001', sections: [
    { title: 'Stock', facts: [['Bon état', '12 bidon'], ['Réservé', '2 bidon']] },
    { title: 'Stock par dépôt', headers: ['Dépôt', 'Bon état'], rows: [['Central', '12 bidon']] }
  ] };
  const doc = Exporter.sheetDocDefinition(sheet, { company: 'J-HESABU' });
  const texts = JSON.stringify(doc.content);
  for (const expected of ['Fiche article — Savon', 'Stock par dépôt', 'Bon état', '12 bidon', 'Central']) assert.ok(texts.includes(expected), expected);
  assert.equal(doc.content.filter((n) => n.table).length, 2, 'Un tableau par section');

  assert.equal(Tables.trendText({ trend: 'up', change: 35 }, t, 'fr'), '▲ +35 %');
  assert.equal(Tables.trendText({ trend: 'down', change: -12.5 }, t, 'fr'), '▼ −12,5 %');
  assert.equal(Tables.trendText({ trend: 'new', change: null }, t, 'fr'), 'Nouveau');
  assert.ok(Tables.sparkline([1, 3, 2], 56, 20).startsWith('<svg'));
  assert.ok(Tables.sparkline([0, 0]).includes('—'), 'Aucune vente : pas de courbe');
});

test('valeurs du stock : converties dans la monnaie choisie, à l\'écran et dans Excel', () => {
  const Core = require('../../public/assets/js/jek-core.js');
  const col = (name) => Tables.definitions(t, 'fr').products.columns.find((c) => c.data === name);
  const row = { quantity: '10', unit: 'bidon', cost: '2.5', price: '4', value: '25', sale_value: '40' };
  try {
    Core.setStockCurrency({ factor: 2800, symbol: 'FC', decimals: 0 });
    assert.equal(Tables.cellText(col('value'), row).replace(/\s/g, ' '), '70 000 FC');
    assert.deepEqual(Tables.cellValue(col('value'), row, 'fr'), { v: 70000, fmt: '#,##0" FC"' });
    assert.equal(Tables.cellText(col('cost'), row).replace(/\s/g, ' '), '2,50 $', 'Coûts et prix restent en dollars');
  } finally {
    Core.setStockCurrency(null);
  }
  assert.equal(Tables.cellText(col('value'), row).replace(/\s/g, ' '), '25,00 $');
});

test('monnaies : taux du jour, conversion et arrondi comme sur le serveur', () => {
  const table = { CDF: { perUsd: true, rates: [['2026-02-01', 2500], ['2026-01-01', 2800]] }, EUR: { perUsd: false, rates: [['2026-01-01', 1.25]] } };
  const plain = (s) => s.replace(/[\u00a0\u202f]/g, ' ');
  assert.equal(Core.fxRate(table, 'CDF', '2026-01-31'), 2800);
  assert.equal(Core.fxRate(table, 'CDF', '2026-02-01'), 2500);
  assert.equal(Core.fxRate(table, 'CDF', '2025-12-31'), null);
  assert.equal(Core.fxToUsd(table, 'CDF', 140000, '2026-01-15'), 50);
  assert.equal(Core.fxFromUsd(table, 'CDF', 3.33, '2026-01-15', true), 9320, 'La somme la plus ronde qui règle 3,33 $');
  assert.equal(Core.fxFromUsd(table, 'CDF', 17.86, '2026-01-15', true), 50000);
  assert.equal(Core.fxFromUsd(table, 'CDF', 3.33, '2026-01-15'), 9324);
  assert.equal(Core.fxUnitUsd(table, 'CDF', 500, '2026-01-15'), 0.178571);
  assert.equal(Core.fxFromUsd(table, 'EUR', 10, '2026-01-15'), 8);
  assert.equal(Core.fxFromUsd(table, 'USD', 10, '2026-01-15'), 10);
  assert.equal(plain(Core.formatCurrency(140000, 'CDF', 'fr')), '140 000 FC');
  assert.equal(plain(Core.formatCurrency(12.5, 'USD', 'fr')), '12,50 $');
  assert.equal(plain(Core.fxSentence(table, 'CDF', 2800, 'fr')), '1 $ = 2 800 FC');
  assert.equal(plain(Core.fxSentence(table, 'EUR', 1.25, 'fr')), '1 € = 1,25 $');
});

test('un document sans total ni paiement (reçu d\'une facture soldée) n\'a aucun tableau vide', () => {
  const Exporter = require('../../public/assets/js/jek-export.js');
  const data = { state: 'paid', word: 'Reçu', number: 'REC-1', stamp: 'Reçu', company: 'X', customer: { title: 'Reçu de', lines: ['Client'] },
    meta: [['Date', '1', true]], head: ['#', 'Objet', '', 'Montant'], lines: [{ no: '1', label: 'Facture', sub: '', visits: '', amount: '1' }],
    payments: { title: '', rows: [] }, notes: ['n'], totals: [], due: ['Somme reçue', '1'], footer: '' };
  let tables = 0;
  const walk = (node) => {
    if (!node || typeof node !== 'object') return;
    if (node.table) { tables++; assert.ok(node.table.body.length > 0 && node.table.body[0].length > 0); }
    Object.values(node).forEach(walk);
  };
  walk(Exporter.invoiceDocDefinition(data, '#0231CF').content);
  assert.ok(tables >= 4);
});

test('ticket de caisse : largeur du papier, longueur libre, noir sur blanc, message et caissier', () => {
  const data = { state: 'paid', word: 'Reçu', number: 'REC-1', stamp: 'Payé', company: 'X', customer: { title: 'Reçu de', lines: ['Client', '+243'] },
    meta: [['Date', '1', true]], head: ['#', 'Objet', 'Qté', 'Montant'], lines: [{ no: '1', label: 'Facture', sub: 'Espèces', visits: '', amount: '1' }],
    payments: { title: '', rows: [] }, notes: ['n'], totals: [], due: ['Somme reçue', '1'], footer: '', by: ['Caissier', 'A. B.'],
    signatures: [['Client', 'C']], print: { site: 'Kolwezi', address: '', message: 'Merci' } };
  for (const paper of [80, 58]) {
    const doc = Exporter.ticketDocDefinition(data, paper);
    assert.ok(Math.abs(doc.pageSize.width - paper * 72 / 25.4) < 0.01);
    assert.equal(doc.pageSize.height, 'auto');
    const text = JSON.stringify(doc.content);
    assert.ok(text.includes('Merci') && text.includes('Caissier : A. B.') && text.includes('Kolwezi'));
    assert.ok(!text.includes('fillColor') && !text.includes('undefined'));
    assert.ok(!text.includes('Qté'), 'Pas de quantité : pas de titre orphelin');
  }
  const note = JSON.stringify(Exporter.ticketDocDefinition({ ...data, by: undefined }, 80).content);
  assert.ok(note.includes('"lineWidth":0.7}]'), 'Bon : une ligne à signer');
  const invoice = JSON.stringify(Exporter.ticketDocDefinition({ ...data, by: false }, 80).content);
  assert.ok(!invoice.includes('"lineWidth":0.7}]') && !invoice.includes('Caissier'), 'Facture : rien à signer');
});

test('rapport des livraisons : prêtes d\'abord, retards, quantités par article, bons', () => {
  const { buildReport } = require('../../public/assets/js/deliveries.js');
  const row = (id, more) => ({ id, reference: 'RES-' + id, wanted_on: '2026-12-20', due_on: null, customer_name: 'Client ' + id, warehouse_name: 'Central', payment_state: 'paid', deliverable: 1, receipts: 'REC-' + id, to_deliver: 'Savon|2.000|sac', ...more });
  const pending = [
    row(1, { deliverable: 0, payment_state: 'unpaid', receipts: null, to_deliver: 'Savon|5.000|sac\nClous|1.500|kg' }),
    row(2, { due_on: '2026-12-30' }),
    row(3, { due_on: '2026-12-01', wanted_on: '2026-12-25', payment_state: 'partial', credit_reference: 'ACC-1' })
  ];
  const o = { t, locale: 'fr', today: '2026-12-29' };
  const report = buildReport(pending, [{ reference: 'BL-1', delivered_on: '2026-12-28', customer_name: 'Client 9', reservation_reference: 'RES-9', articles: 'Savon', signed_at: null }], o);
  assert.deepEqual(report.kpis.map((k) => k[1]), ['2', '1', '1', '1', '1']);
  assert.deepEqual(report.sections[0].rows.map((r) => r[0].text), ['RES-3', 'RES-2'], 'Le retard en premier');
  assert.equal(report.sections[0].rows[0][5].sub, 'REC-3, ACC-1');
  assert.deepEqual(report.sections[2].rows.map((r) => [r[0], r[3].value, r[4].value, r[5].value]), [['Clous', 0, 1.5, 1.5], ['Savon', 4, 5, 9]]);
  assert.equal(report.sheets[0].rows.length, 4, 'Excel : une ligne par article');
  assert.equal(report.sheets.length, 3);
  assert.ok(!/undefined|null/.test(JSON.stringify(report.sheets.map((s) => s.rows))));
  const doc = JSON.stringify(Exporter.reportDocDefinition(report, { company: 'J-HESABU' }).content);
  for (const text of ['Rapport des livraisons', 'Prêtes à livrer (2)', 'En attente de paiement (1)', 'Quantités à préparer par article', 'BL-1']) assert.ok(doc.includes(text), text);

  // Seulement « À livrer », même sans aucune réservation : un document lisible, sans tableau vide (pdfmake le refuse).
  const empty = buildReport([], null, o);
  assert.equal(empty.title, 'Marchandise à livrer');
  assert.deepEqual([empty.kpis.length, empty.sections.length, empty.sheets.length], [3, 3, 2]);
  assert.ok(JSON.stringify(Exporter.reportDocDefinition(empty, {}).content).includes('Aucune réservation prête à livrer.'));
});
