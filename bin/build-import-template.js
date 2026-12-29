/*
 * Génère le modèle Excel d'import des référentiels : node bin/build-import-template.js
 * (docs/J-HESABU-Modele-referentiels.xlsx). Les en-têtes (ligne 3) doivent rester ceux attendus par app/Services/ImportService.php.
 */
const ExcelJS = require(require('path').join(__dirname, '../public/assets/vendor/exceljs.min.js'));
const out = process.argv[2] || require('path').join(__dirname, '../docs/J-HESABU-Modele-referentiels.xlsx');
const N = 500; // lignes de saisie par feuille
const BLUE = 'FF0A2FA8', GOLD = 'FFF5B82E', GREY = 'FFF3F5F9', LINK = 'FFE8EEFC';
const wb = new ExcelJS.Workbook();
wb.creator = 'J-HESABU';

const LISTS = {
  ouinon: ['Oui', 'Non'],
  roles: ['Direction', 'Magasinier', 'Financier', 'Audit'],
  types: ['Caisse', 'Mobile money', 'Banque'],
  monnaies: ['USD', 'CDF', 'EUR'],
  langues: ['fr', 'en'],
  etats: ['Bon', 'Mauvais'],
};
const q = (s) => "'" + s.replace(/'/g, "''") + "'";
const col = (i) => String.fromCharCode(65 + i);

// Feuilles de saisie : [nom, intro, colonnes]. Colonne : {h, w, req, list (plage), fmt, hint, look: [feuille, colonne affichée]}
const SHEETS = [
  ['Sites', 'Un site regroupe des dépôts et des caisses. Le code (lettres/chiffres, 10 max) sert aux liaisons et aux numéros de documents.', [
    { h: 'Code', w: 12, req: 1, hint: 'Ex. KIN', key: 1 }, { h: 'Nom', w: 28, req: 1, hint: 'Ex. Kinshasa' }, { h: 'Ville', w: 18 }, { h: 'Adresse', w: 34 },
    { h: 'Actif', w: 9, list: 'ouinon' }]],
  ['Dépôts', 'Chaque dépôt appartient à un site (liste issue de la feuille Sites).', [
    { h: 'Code', w: 12, req: 1, hint: 'Ex. KIN-D1', key: 1 }, { h: 'Nom', w: 28, req: 1 }, { h: 'Site', w: 12, req: 1, ref: ['Sites', 0, 1] },
    { h: 'Nom du site', w: 24, look: ['Sites', 2] }, { h: 'Ville', w: 18 }, { h: 'Actif', w: 9, list: 'ouinon' }]],
  ['Catégories', 'Catégories d\'articles (nom unique).', [
    { h: 'Nom', w: 30, req: 1, key: 1 }, { h: 'Actif', w: 9, list: 'ouinon' }]],
  ['Caisses', 'Comptes de trésorerie : caisses, mobile money, banques. Chacun rattaché à un site, dans une seule monnaie (le taux de change doit déjà être saisi pour CDF et EUR).', [
    { h: 'Code', w: 12, req: 1, hint: 'Ex. CA1', key: 1 }, { h: 'Nom', w: 28, req: 1 }, { h: 'Type', w: 15, req: 1, list: 'types' },
    { h: 'Monnaie', w: 11, list: 'monnaies', hint: 'Vide : USD' },
    { h: 'Site', w: 12, req: 1, ref: ['Sites', 0, 1] }, { h: 'Nom du site', w: 24, look: ['Sites', 2] }, { h: 'Numéro (compte, téléphone)', w: 24 },
    { h: 'Solde d\'ouverture', w: 16, fmt: '#,##0.00', num: 1 }, { h: 'Date d\'ouverture', w: 15, req: 1, fmt: 'dd/mm/yyyy', date: 1 }, { h: 'Actif', w: 9, list: 'ouinon' }]],
  ['Utilisateurs', 'Les mots de passe ne figurent pas dans ce fichier : ils sont attribués à la création des comptes.', [
    { h: 'Identifiant', w: 18, req: 1, hint: 'Ex. jdupont', key: 1 }, { h: 'E-mail', w: 28 }, { h: 'Prénom', w: 16, req: 1 }, { h: 'Nom', w: 18, req: 1 },
    { h: 'Rôle', w: 22, req: 1, list: 'roles' }, { h: 'Langue', w: 9, list: 'langues' }, { h: 'Actif', w: 9, list: 'ouinon' }]],
  ['Accès sites', 'Une ligne par utilisateur et par site qu\'il peut voir. Sans ligne : tous les sites.', [
    { h: 'Utilisateur', w: 18, req: 1, ref: ['Utilisateurs', 0, 1] }, { h: 'Nom complet', w: 26, look: ['Utilisateurs', 'name'] },
    { h: 'Site', w: 12, req: 1, ref: ['Sites', 0, 1] }, { h: 'Nom du site', w: 24, look: ['Sites', 2] }]],
  ['Accès dépôts', 'Pour les Magasiniers : une ligne par utilisateur et par dépôt. Sans ligne : tous les dépôts de ses sites.', [
    { h: 'Utilisateur', w: 18, req: 1, ref: ['Utilisateurs', 0, 1] }, { h: 'Nom complet', w: 26, look: ['Utilisateurs', 'name'] },
    { h: 'Dépôt', w: 12, req: 1, ref: ['Dépôts', 0, 1] }, { h: 'Nom du dépôt', w: 24, look: ['Dépôts', 2] }]],
  ['Accès caisses', 'Une ligne par utilisateur et par caisse qu\'il tient (encaissements). Obligatoire pour un Financier, sans effet pour un Magasinier.', [
    { h: 'Utilisateur', w: 18, req: 1, ref: ['Utilisateurs', 0, 1] }, { h: 'Nom complet', w: 26, look: ['Utilisateurs', 'name'] },
    { h: 'Caisse', w: 12, req: 1, ref: ['Caisses', 0, 1] }, { h: 'Nom de la caisse', w: 26, look: ['Caisses', 2] }]],
  ['Articles', 'Référence unique. Catégorie issue de la feuille Catégories. Laisser la référence vide pour une numérotation automatique (ART-0001…).', [
    { h: 'Référence', w: 14, hint: 'Ex. ART-0001', key: 1 }, { h: 'Désignation', w: 32, req: 1 }, { h: 'Catégorie', w: 20, ref: ['Catégories', 0, 1] },
    { h: 'Unité', w: 10, req: 1, hint: 'pièce, sac, kg…' }, { h: 'Code-barres', w: 16 }, { h: 'Coût d\'achat', w: 13, fmt: '#,##0.00', num: 1 },
    { h: 'Monnaie du coût', w: 11, list: 'monnaies', hint: 'Vide : USD' },
    { h: 'Prix de vente', w: 13, fmt: '#,##0.00', num: 1 }, { h: 'Monnaie du prix', w: 11, list: 'monnaies', hint: 'Vide : USD' }, { h: 'TVA', w: 7, list: 'ouinon' }, { h: 'Taux TVA %', w: 10, fmt: '0.00', num: 1 },
    { h: 'Seuil d\'alerte', w: 12, fmt: '#,##0.###', num: 1 }, { h: 'Notes', w: 30 }, { h: 'Actif', w: 9, list: 'ouinon' }]],
  ['Stock initial', 'Quantités de départ par article et par dépôt (entrée d\'ouverture).', [
    { h: 'Article (référence)', w: 18, req: 1, ref: ['Articles', 0, 1] }, { h: 'Désignation', w: 30, look: ['Articles', 2] },
    { h: 'Dépôt', w: 12, req: 1, ref: ['Dépôts', 0, 1] }, { h: 'Nom du dépôt', w: 24, look: ['Dépôts', 2] },
    { h: 'Quantité', w: 11, req: 1, fmt: '#,##0.###', num: 1 }, { h: 'Coût unitaire', w: 13, fmt: '#,##0.00', num: 1 }, { h: 'État', w: 10, list: 'etats' }]],
  ['Clients', 'Nom unique.', [
    { h: 'Nom', w: 30, req: 1, key: 1 }, { h: 'Contact', w: 20 }, { h: 'Téléphone', w: 16 }, { h: 'E-mail', w: 26 }, { h: 'Adresse', w: 32 }, { h: 'Notes', w: 28 }, { h: 'Actif', w: 9, list: 'ouinon' }]],
  ['Fournisseurs', 'Nom unique.', [
    { h: 'Nom', w: 30, req: 1, key: 1 }, { h: 'Contact', w: 20 }, { h: 'Téléphone', w: 16 }, { h: 'E-mail', w: 26 }, { h: 'Adresse', w: 32 }, { h: 'Notes', w: 28 }, { h: 'Actif', w: 9, list: 'ouinon' }]],
];
const FIRST = 4; // première ligne de saisie (1 titre, 2 aide, 3 en-têtes)

// ---- Mode d'emploi
const help = wb.addWorksheet('Mode d\'emploi', { properties: { tabColor: { argb: GOLD } }, views: [{ showGridLines: false }] });
help.columns = [{ width: 4 }, { width: 26 }, { width: 90 }];
help.getCell('B2').value = 'J-HESABU — Modèle d\'encodage des référentiels';
help.getCell('B2').font = { bold: true, size: 18, color: { argb: BLUE } };
help.getCell('B3').value = 'Remplissez les feuilles dans l\'ordre ci-dessous : chaque feuille utilise les codes des précédentes (listes déroulantes).';
help.getCell('B3').font = { italic: true, color: { argb: 'FF555555' } };
let r = 5;
const line = (a, b, bold) => { help.getCell('B' + r).value = a; help.getCell('C' + r).value = b; help.getCell('C' + r).alignment = { wrapText: true, vertical: 'top' }; help.getCell('B' + r).alignment = { vertical: 'top' }; if (bold) { help.getRow(r).font = { bold: true, color: { argb: 'FFFFFFFF' } }; ['B', 'C'].forEach((c) => { help.getCell(c + r).fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: BLUE } }; }); } r++; };
line('Ordre', 'Feuille et liaisons', 1);
const links = {
  'Sites': '—', 'Dépôts': 'Site → Sites', 'Catégories': '—', 'Caisses': 'Site → Sites', 'Utilisateurs': '—',
  'Accès sites': 'Utilisateur → Utilisateurs ; Site → Sites', 'Accès dépôts': 'Utilisateur → Utilisateurs ; Dépôt → Dépôts', 'Accès caisses': 'Utilisateur → Utilisateurs ; Caisse → Caisses',
  'Articles': 'Catégorie → Catégories', 'Stock initial': 'Article → Articles ; Dépôt → Dépôts', 'Clients': '—', 'Fournisseurs': '—',
};
SHEETS.forEach(([name, intro], i) => line((i + 1) + '. ' + name, (links[name] !== '—' ? 'Liaisons : ' + links[name] + '. ' : '') + intro));
r++;
line('Règles', 'À respecter', 1);
[
  ['Colonnes en bleu (*)', 'Obligatoires.'],
  ['Colonnes grises', 'Calculées automatiquement (nom lié) : ne rien saisir. « ⚠ introuvable » signale un code absent de la feuille liée.'],
  ['Codes', 'Uniques dans leur feuille ; un doublon passe en rouge. Lettres et chiffres, sans espace.'],
  ['Listes déroulantes', 'Oui/Non, rôles, types de caisse, monnaies, langues, états, et toutes les liaisons : choisir dans la liste.'],
  ['Dates', 'Format jj/mm/aaaa.'],
  ['Montants', 'Sans symbole. En dollars, sauf si une colonne Monnaie dit autre chose (caisses, coûts et prix de vente) : le taux de change doit alors déjà être saisi.'],
  ['Actif', 'Vide = Oui.'],
  ['Rôles', 'Direction : tout. Magasinier : mouvements et livraisons, sans montant. Financier : ventes et trésorerie. Audit : lecture et contrôle.'],
  ['Hors de ce fichier', 'Mots de passe et transactions (ventes, factures, mouvements autres que le stock initial).'],
].forEach(([a, b]) => line(a, b));

// ---- Listes (masquée)
const lists = wb.addWorksheet('Listes', { state: 'veryHidden' });
const listRange = {};
Object.entries(LISTS).forEach(([k, vals], i) => {
  lists.getCell(1, i + 1).value = k;
  vals.forEach((v, j) => { lists.getCell(j + 2, i + 1).value = v; });
  listRange[k] = 'Listes!$' + col(i) + '$2:$' + col(i) + '$' + (vals.length + 1);
});

// ---- Feuilles de saisie
const sheetIndex = {};
SHEETS.forEach(([name, intro, cols]) => {
  sheetIndex[name] = cols;
  const ws = wb.addWorksheet(name, { properties: { tabColor: { argb: BLUE } }, views: [{ state: 'frozen', ySplit: 3, showGridLines: true }] });
  ws.columns = cols.map((c) => ({ width: c.w }));
  ws.mergeCells(1, 1, 1, cols.length);
  ws.getCell(1, 1).value = name;
  ws.getCell(1, 1).font = { bold: true, size: 14, color: { argb: BLUE } };
  ws.mergeCells(2, 1, 2, cols.length);
  ws.getCell(2, 1).value = intro;
  ws.getCell(2, 1).font = { italic: true, size: 9, color: { argb: 'FF666666' } };
  ws.getCell(2, 1).alignment = { wrapText: true, vertical: 'top' };
  ws.getRow(2).height = 30;
  const head = ws.getRow(3);
  cols.forEach((c, i) => {
    const cell = head.getCell(i + 1);
    cell.value = c.h + (c.req ? ' *' : '');
    cell.font = { bold: true, color: { argb: c.look ? 'FF555555' : 'FFFFFFFF' } };
    cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: c.look ? 'FFD9DEE7' : (c.req ? BLUE : 'FF4B6BD6') } };
    cell.alignment = { vertical: 'middle', wrapText: true };
    cell.border = { bottom: { style: 'medium', color: { argb: GOLD } } };
    if (c.hint) cell.note = c.hint;
  });
  head.height = 28;
  ws.autoFilter = { from: { row: 3, column: 1 }, to: { row: 3, column: cols.length } };
  const last = FIRST + N - 1;
  cols.forEach((c, i) => {
    const L = col(i);
    const range = L + FIRST + ':' + L + last;
    if (c.list) ws.dataValidations.add(range, { type: 'list', allowBlank: true, formulae: [listRange[c.list]], showErrorMessage: true, errorTitle: c.h, error: 'Choisissez une valeur de la liste.' });
    if (c.ref) {
      const [sheet, idx] = c.ref;
      const RL = col(idx);
      ws.dataValidations.add(range, { type: 'list', allowBlank: true, formulae: [q(sheet) + '!$' + RL + '$' + FIRST + ':$' + RL + '$' + last], showErrorMessage: true, errorTitle: c.h, error: 'Valeur absente de la feuille « ' + sheet + ' ».' });
    }
    if (c.num) ws.dataValidations.add(range, { type: 'decimal', operator: 'greaterThanOrEqual', allowBlank: true, formulae: [0], showErrorMessage: true, error: 'Nombre positif attendu.' });
    if (c.date) ws.dataValidations.add(range, { type: 'date', operator: 'greaterThan', allowBlank: true, formulae: [new Date(2000, 0, 1)], showErrorMessage: true, error: 'Date attendue (jj/mm/aaaa).' });
    if (c.key) ws.addConditionalFormatting({ ref: range, rules: [{ type: 'expression', formulae: ['AND(' + L + FIRST + '<>"",COUNTIF($' + L + '$' + FIRST + ':$' + L + '$' + last + ',' + L + FIRST + ')>1)'], style: { fill: { type: 'pattern', pattern: 'solid', bgColor: { argb: 'FFFECACA' } }, font: { color: { argb: 'FF991B1B' }, bold: true } } }] });
  });
  // Colonnes liées (nom affiché d'après le code saisi à gauche)
  for (let row = FIRST; row <= last; row++) {
    cols.forEach((c, i) => {
      const cell = ws.getCell(row, i + 1);
      if (c.fmt) cell.numFmt = c.fmt;
      if (!c.look) return;
      const src = col(i - 1) + row;
      const [sheet, what] = c.look;
      const tgt = q(sheet) + '!$A$' + FIRST + ':$' + (what === 'name' ? 'D' : col(what - 1)) + '$' + last;
      const lookup = what === 'name'
        ? 'IFERROR(VLOOKUP(' + src + ',' + tgt + ',3,FALSE)&" "&VLOOKUP(' + src + ',' + tgt + ',4,FALSE),"⚠ introuvable")'
        : 'IFERROR(VLOOKUP(' + src + ',' + tgt + ',' + what + ',FALSE),"⚠ introuvable")';
      cell.value = { formula: 'IF(' + src + '="","",' + lookup + ')' };
      cell.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: GREY } };
      cell.font = { color: { argb: 'FF555555' }, italic: true };
    });
  }
  // Colonnes de liaison mises en évidence
  cols.forEach((c, i) => { if (c.ref) for (let row = FIRST; row <= last; row++) ws.getCell(row, i + 1).fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: LINK } }; });
});

wb.xlsx.writeBuffer().then((buf) => { require('fs').writeFileSync(out, Buffer.from(buf)); console.log('OK', out, buf.byteLength); });
