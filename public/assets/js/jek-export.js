/*
 * Exports Excel (ExcelJS) et PDF (pdfmake). Les constructions de documents sont pures
 * (testées sous Node) ; seules exportExcel/exportPdf touchent au navigateur.
 *
 * Un export est un document à remettre : il porte le nom de l'entreprise, le titre de la liste, la date, le nombre
 * de lignes, les filtres appliqués et, pour les colonnes chiffrées, une ligne de total.
 * meta : { company, accent, subtitle, filters: [texte…], labels: { filters, none, total }, footer, date }
 */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory(require('./jek-core.js'), require('./jek-tables.js'));
  } else {
    root.JEKExport = factory(root.JEKCore, root.JEKTables);
  }
})(typeof self !== 'undefined' ? self : this, function (Core, Tables) {
  'use strict';

  var ACCENT = Core.COLORS.accent;

  /** Première ligne du tableau dans la feuille Excel : les lignes au-dessus forment l'en-tête du document. */
  var HEADER_ROW = 6;

  /** Types de colonnes dont on fait le total. */
  var SUMMED = { money: true, stock: true, int: true };

  function accentOf(meta) {
    return meta && /^#[0-9a-fA-F]{6}$/.test(meta.accent || '') ? meta.accent.toUpperCase() : ACCENT;
  }

  function labelsOf(meta) {
    var labels = (meta && meta.labels) || {};
    return { filters: labels.filters || 'Filtres', none: labels.none || '—', total: labels.total || 'Total',
      summary: labels.summary || 'Résumé', detail: labels.detail || 'Détail', indicator: labels.indicator || 'Indicateur', value: labels.value || 'Valeur' };
  }

  /** Ligne « Filtres : … » d'un export (toujours présente : un export sans filtre le dit). */
  function filtersLine(meta) {
    var labels = labelsOf(meta);
    var filters = (meta && meta.filters) || [];
    return labels.filters + ' : ' + (filters.length ? filters.join(' · ') : labels.none);
  }

  /**
   * { headers, body, cells, numeric, types } à partir des colonnes et des lignes JSON.
   * body : textes affichés (PDF) ; cells : valeurs natives pour Excel ({v, fmt} ou null = texte) ;
   * types : type Excel de chaque colonne (money, int, date…) ou null.
   */
  function tableData(columns, rows, locale) {
    return {
      headers: columns.map(function (c) { return c.title; }),
      body: rows.map(function (row) {
        return columns.map(function (c) { return Tables.cellText(c, row); });
      }),
      cells: rows.map(function (row) {
        return columns.map(function (c) { return Tables.cellValue(c, row, locale); });
      }),
      numeric: columns.map(function (c) { return !!c.xl; }),
      types: columns.map(function (c) { return c.xl ? c.xl.type : null; })
    };
  }

  /**
   * Totaux des colonnes chiffrées (montants, quantités) : [{ value, fmt } | null] par colonne, ou null si aucune
   * colonne ne se totalise ou s'il n'y a pas de ligne.
   */
  function totals(data) {
    if (!data.cells || !data.types || data.cells.length === 0) return null;
    var found = false;
    var out = data.types.map(function (type, c) {
      if (!SUMMED[type]) return null;
      var sum = 0;
      var fmt = null;
      data.cells.forEach(function (row) {
        var cell = row[c];
        if (cell && typeof cell.v === 'number' && isFinite(cell.v)) { sum += cell.v; fmt = fmt || cell.fmt || null; }
      });
      found = true;
      return { value: Math.round(sum * 100) / 100, fmt: fmt, type: type };
    });
    return found ? out : null;
  }

  /**
   * Classeur ExcelJS : en-tête du document (entreprise, titre, date, filtres), tableau à la couleur de la marque avec
   * filtre automatique et volets figés, lignes alternées, total, mise en page paysage prête à imprimer.
   */
  /**
   * Feuille « Résumé » d'un classeur : même en-tête de document que la feuille de détail, puis les indicateurs
   * (meta.summary : [[libellé, valeur déjà formatée]…]) en tableau à deux colonnes, prêt à imprimer en portrait.
   */
  function addSummarySheet(wb, title, meta, accent) {
    var labels = labelsOf(meta);
    var sheet = wb.addWorksheet(labels.summary);
    [meta.company || '', title, meta.subtitle || '', filtersLine(meta), ''].forEach(function (text, i) {
      var row = sheet.addRow([text]);
      if (sheet.mergeCells && text !== '') sheet.mergeCells(i + 1, 1, i + 1, 2);
      row.font = [{ bold: true, size: 15, color: { argb: accent } }, { bold: true, size: 12 }, { size: 9, color: { argb: 'FF5B6573' } }, { size: 9, italic: true, color: { argb: 'FF5B6573' } }, {}][i];
      if (i === 0) row.height = 24;
    });
    var header = sheet.addRow([labels.indicator, labels.value]);
    header.font = { bold: true, color: { argb: 'FFFFFFFF' } };
    header.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: accent } };
    header.height = 22;
    header.getCell(2).alignment = { horizontal: 'right', vertical: 'middle' };
    meta.summary.forEach(function (pair, i) {
      var row = sheet.addRow([pair[0], pair[1]]);
      row.height = 21;
      if (i % 2 === 1) row.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFF5F6F8' } };
      row.getCell(1).alignment = { vertical: 'middle' };
      var value = row.getCell(2);
      value.font = { bold: true, size: 12, color: { argb: accent } };
      value.alignment = { horizontal: 'right', vertical: 'middle' };
    });
    sheet.columns.forEach(function (col, i) { col.width = i === 0 ? 44 : 26; });
    sheet.pageSetup = { orientation: 'portrait', paperSize: 9, fitToPage: true, fitToWidth: 1, fitToHeight: 0, margins: { left: 0.6, right: 0.6, top: 0.6, bottom: 0.6, header: 0.2, footer: 0.3 } };
    sheet.headerFooter = { oddFooter: '&L' + (meta.footer || meta.company || '') + '&R&P / &N' };
    return sheet;
  }

  function buildWorkbook(ExcelJS, title, data, meta) {
    meta = meta || {};
    var accent = 'FF' + accentOf(meta).slice(1);
    var columns = Math.max(1, data.headers.length);
    var wb = new ExcelJS.Workbook();
    wb.creator = meta.company || 'J-HESABU';
    wb.created = meta.date ? meta.date : new Date();
    // Avec des indicateurs : le classeur s'ouvre sur le résumé, le détail est la seconde feuille.
    var summarized = !!(meta.summary && meta.summary.length);
    if (summarized) addSummarySheet(wb, title, meta, accent);
    var sheet = wb.addWorksheet(summarized ? labelsOf(meta).detail : (String(title).slice(0, 31) || 'Export'), {
      views: [{ state: 'frozen', ySplit: HEADER_ROW }]
    });

    // En-tête du document.
    var intro = [meta.company || '', title, meta.subtitle || '', filtersLine(meta), ''];
    intro.forEach(function (text, i) {
      var row = sheet.addRow([text]);
      if (sheet.mergeCells && text !== '') sheet.mergeCells(i + 1, 1, i + 1, columns);
      row.font = [{ bold: true, size: 15, color: { argb: accent } }, { bold: true, size: 12 }, { size: 9, color: { argb: 'FF5B6573' } }, { size: 9, italic: true, color: { argb: 'FF5B6573' } }, {}][i];
      if (i === 0) row.height = 24;
    });

    // Tableau.
    var header = sheet.addRow(data.headers);
    header.font = { bold: true, color: { argb: 'FFFFFFFF' } };
    header.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: accent } };
    header.alignment = { vertical: 'middle', wrapText: true };
    header.height = 22;
    data.body.forEach(function (r, i) {
      var row = sheet.addRow(r.map(function (text, c) {
        var native = data.cells && data.cells[i][c];
        return native ? native.v : text;
      }));
      if (i % 2 === 1) row.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFF5F6F8' } };
      (data.cells ? data.cells[i] : []).forEach(function (native, c) {
        if (!native) return;
        var cell = row.getCell(c + 1);
        if (native.fmt) cell.numFmt = native.fmt;
        cell.alignment = { horizontal: 'right' };
      });
    });

    var sums = totals(data);
    if (sums) {
      var totalRow = sheet.addRow(sums.map(function (sum, c) { return sum ? sum.value : (c === 0 ? labelsOf(meta).total : ''); }));
      totalRow.font = { bold: true };
      totalRow.border = { top: { style: 'medium', color: { argb: accent } } };
      sums.forEach(function (sum, c) {
        if (!sum) return;
        var cell = totalRow.getCell(c + 1);
        if (sum.fmt) cell.numFmt = sum.fmt;
        cell.alignment = { horizontal: 'right' };
      });
    }

    sheet.autoFilter = { from: { row: HEADER_ROW, column: 1 }, to: { row: HEADER_ROW, column: columns } };
    sheet.columns.forEach(function (col, i) {
      var max = String(data.headers[i] || '').length;
      data.body.forEach(function (r) { max = Math.max(max, String(r[i] || '').length); });
      col.width = Math.min(60, Math.max(10, max + 2));
    });
    // Impression : paysage, ajusté à la largeur, en-tête du tableau répété, pagination en pied de page.
    sheet.pageSetup = { orientation: 'landscape', paperSize: 9, fitToPage: true, fitToWidth: 1, fitToHeight: 0, printTitlesRow: HEADER_ROW + ':' + HEADER_ROW, margins: { left: 0.4, right: 0.4, top: 0.5, bottom: 0.6, header: 0.2, footer: 0.3 } };
    sheet.headerFooter = { oddFooter: '&L' + (meta.footer || meta.company || '') + '&R&P / &N' };
    return wb;
  }

  function pdfStyles(accent) {
    return {
      brand: { fontSize: 15, bold: true, color: accent },
      title: { fontSize: 12, bold: true, color: '#111827', margin: [0, 2, 0, 0] },
      meta: { fontSize: 8, color: '#5B6573', margin: [0, 6, 0, 10] },
      aside: { fontSize: 8, color: '#5B6573', alignment: 'right' },
      th: { bold: true, color: '#FFFFFF', fillColor: accent, fontSize: 8 },
      total: { bold: true, fontSize: 8 },
      h2: { fontSize: 11, bold: true, color: accent, margin: [0, 12, 0, 6] },
      label: { color: '#5B6573' }
    };
  }

  /**
   * Document pdfmake : en-tête (entreprise, titre, date), ligne des filtres, tableau paysage à en-tête répété,
   * chiffres alignés à droite, total, pied de page paginé.
   */
  function listDocDefinition(title, data, meta) {
    meta = meta || {};
    var accent = accentOf(meta);
    var widths = data.headers.map(function (h, c) { return data.numeric && data.numeric[c] ? 'auto' : '*'; });
    var right = function (c) { return data.numeric && data.numeric[c]; };
    var body = [data.headers.map(function (h, c) { return { text: h, style: 'th', alignment: right(c) ? 'right' : 'left' }; })]
      .concat(data.body.map(function (row) {
        return row.map(function (text, c) { return right(c) ? { text: text, alignment: 'right' } : text; });
      }));
    var sums = totals(data);
    if (sums) {
      body.push(sums.map(function (sum, c) {
        var text = sum ? (sum.type === 'money' ? Core.formatMoney(sum.value, meta.locale || 'fr') : (sum.type === 'stock' ? Core.formatStockAmount(sum.value, meta.locale || 'fr') : String(sum.value))) : (c === 0 ? labelsOf(meta).total : '');
        return { text: text, style: 'total', alignment: sum ? 'right' : 'left' };
      }));
    }
    var lastRow = body.length - 1;
    var summary = meta.summary || [];

    return {
      pageOrientation: 'landscape',
      pageSize: 'A4',
      pageMargins: [28, 30, 28, 38],
      defaultStyle: { fontSize: 8 },
      styles: pdfStyles(accent),
      info: { title: title, author: meta.company || 'J-HESABU' },
      footer: function (current, count) {
        return {
          margin: [28, 10, 28, 0], fontSize: 7, color: '#5B6573',
          columns: [{ text: meta.footer || meta.company || '' }, { text: current + ' / ' + count, alignment: 'right' }]
        };
      },
      content: [
        {
          // Avec un logo (meta.logo, data URL), il remplace le nom de l'entreprise.
          columnGap: 12,
          columns: (meta.logo ? [{ image: meta.logo, width: 118 }] : []).concat([
            meta.logo
              ? { text: title, style: 'title', fontSize: 14, margin: [0, 9, 0, 0] }
              : { stack: [{ text: meta.company || '', style: 'brand' }, { text: title, style: 'title' }] },
            { text: meta.subtitle || '', style: 'aside', width: 'auto', margin: [0, 6, 0, 0] }
          ])
        },
        { text: (meta.filters && meta.filters.length) || (meta.labels && meta.labels.filters) ? filtersLine(meta) : (meta.subtitle || ''), style: 'meta' }
      ].concat(summary.length ? [{
        // Résumé : une tuile par indicateur, sur une ligne, avant le détail.
        margin: [0, 0, 0, 12],
        table: {
          widths: summary.map(function () { return '*'; }),
          body: [summary.map(function (pair) {
            return { fillColor: '#F1F4FB', margin: [7, 6, 7, 6], stack: [
              { text: String(pair[0]).toUpperCase(), fontSize: 6.5, color: '#5B6573', characterSpacing: 0.3 },
              { text: String(pair[1]), fontSize: 12, bold: true, color: accent, margin: [0, 3, 0, 0] }
            ] };
          })]
        },
        layout: {
          hLineWidth: function () { return 0; },
          vLineWidth: function (i) { return i === 0 || i === summary.length ? 0 : 4; },
          vLineColor: function () { return '#FFFFFF'; },
          paddingLeft: function () { return 0; }, paddingRight: function () { return 0; },
          paddingTop: function () { return 0; }, paddingBottom: function () { return 0; }
        }
      }] : []).concat([
        {
          table: { headerRows: 1, widths: widths, body: body },
          layout: {
            hLineWidth: function (i) { return sums && i === lastRow ? 1.2 : 0.5; },
            hLineColor: function (i) { return sums && i === lastRow ? accent : '#DDE1E6'; },
            vLineWidth: function () { return 0; },
            paddingTop: function () { return 4; },
            paddingBottom: function () { return 4; },
            fillColor: function (rowIndex) { return rowIndex > 0 && rowIndex % 2 === 0 && !(sums && rowIndex === lastRow) ? '#F5F6F8' : null; }
          }
        }
      ])
    };
  }


  /**
   * Document pdfmake d'un contrat à signer (A4 portrait), à partir de son contenu déjà traduit : en-tête, parties,
   * véhicule, prestation et prix, échéancier, conditions, signatures. Même structure que la page imprimable.
   */
  function contractDocDefinition(data, accentColor) {
    var accent = accentOf({ accent: accentColor });
    var rowPad = data.compact ? 2 : 4; // corps réduit : lignes de tableau resserrées
    var line = { hLineWidth: function () { return 0.5; }, vLineWidth: function () { return 0; }, hLineColor: function () { return '#E3E7EC'; }, paddingTop: function () { return rowPad; }, paddingBottom: function () { return rowPad; } };
    var boxLayout = { hLineWidth: function () { return 0.7; }, vLineWidth: function () { return 0.7; }, hLineColor: function () { return '#D5DBE3'; }, vLineColor: function () { return '#D5DBE3'; }, paddingLeft: function () { return 8; }, paddingRight: function () { return 8; }, paddingTop: function () { return 6; }, paddingBottom: function () { return 6; } };
    var pairs = function (rows) {
      return { table: { widths: [120, '*'], body: rows.map(function (r) { return [{ text: r[0], color: '#5B6573' }, { text: r[1] }]; }) }, layout: line };
    };
    var party = function (p) {
      return { stack: [{ text: p.title, style: 'h2' }, { text: p.lines[0], bold: true }].concat(p.lines.slice(1).map(function (l) { return { text: l }; })) };
    };
    var figures = data.service.figures.map(function (f) { return { stack: [{ text: f[0].toUpperCase(), style: 'label' }, { text: f[1], style: 'figure' }] }; });
    if (data.service.price) {
      figures.push({ stack: [{ text: data.service.price[0].toUpperCase(), style: 'label', color: '#FFFFFF' }, { text: data.service.price[1], style: 'figure', color: '#FFFFFF' }], fillColor: accent });
    }
    // data.compact : corps du texte réduit (simulation) — toutes les tailles suivent le même rapport.
    var k = data.compact ? 0.86 : 1;
    var pt = function (size) { return Math.round(size * k * 10) / 10; };
    var content = [
      { columns: [
        { stack: [{ text: data.company, style: 'brand' }, { text: data.site, style: 'small' }] },
        { stack: [{ text: data.kind.toUpperCase(), style: 'label', alignment: 'right' }, { text: data.reference, style: 'ref', alignment: 'right' }, { text: data.issued, style: 'small', alignment: 'right' }], width: 'auto' }
      ] },
      { canvas: [{ type: 'line', x1: 0, y1: 0, x2: 515, y2: 0, lineWidth: 1.5, lineColor: accent }], margin: [0, 8, 0, 14] },
      { text: data.title, style: 'title', alignment: 'center' },
      data.lead ? { text: data.lead, style: 'small', alignment: 'center', margin: [0, 2, 0, 0] } : null,
      { table: { widths: ['*', '*'], body: [[party(data.provider), party(data.customer)]] }, layout: boxLayout, margin: [0, 12, 0, 0] },
      { text: data.vehicle.title, style: 'h2', margin: [0, 14, 0, 4] },
      pairs(data.vehicle.rows),
      { text: data.service.title, style: 'h2', margin: [0, 14, 0, 4] },
      { table: { widths: figures.map(function () { return '*'; }), body: [figures] }, layout: boxLayout, margin: [0, 0, 0, 6] },
      pairs(data.service.rows)
    ];
    // Détail d'une offre en plusieurs lignes (simulation en lot) : catégorie, formule, quantité, passages, prix.
    if (data.lines) {
      var from = data.lines.align || 2; // première colonne chiffrée
      var right = function (i) { return i >= from ? 'right' : 'left'; };
      content.push({ text: data.lines.title, style: 'h2', margin: [0, 14, 0, 4] });
      content.push({
        table: {
          // Colonnes de texte souples (elles se partagent la largeur et passent à la ligne), colonnes chiffrées au plus juste.
          headerRows: 1, widths: data.lines.head.map(function (h, i) { return i < from ? '*' : 'auto'; }),
          body: [data.lines.head.map(function (h, i) { return { text: h, color: '#5B6573', fontSize: pt(6.5), alignment: right(i) }; })]
            .concat(data.lines.rows.map(function (r) { return r.map(function (cell, i) { return { text: cell, alignment: right(i), noWrap: i >= from }; }); }))
            .concat([data.lines.total.map(function (cell, i) { return { text: cell, bold: true, alignment: right(i), noWrap: i >= from }; })])
        }, layout: line, fontSize: pt(7.5)
      });
    }
    if (data.schedule) {
      // Échéancier. Forme simple (contrat) : mois, passages, montant. Forme détaillée (simulation) : « align » donne la
      // première colonne chiffrée ; une phrase d'introduction et une ligne de total peuvent l'accompagner.
      var sFrom = data.schedule.align || 1;
      var sRight = function (i) { return i >= sFrom ? 'right' : 'left'; };
      var sBody = [data.schedule.head.map(function (h, i) { return { text: h, color: '#5B6573', alignment: sRight(i), fontSize: data.schedule.align ? pt(7) : undefined }; })]
        .concat(data.schedule.rows.map(function (r) { return r.map(function (cell, i) { return { text: cell, alignment: sRight(i), bold: !!data.schedule.align && i === 0 }; }); }));
      if (data.schedule.total) sBody.push(data.schedule.total.map(function (cell, i) {
        var merged = !!data.schedule.align && sFrom >= 2; // le libellé du total occupe les colonnes de texte
        return { text: cell, bold: true, alignment: sRight(i), fillColor: '#F1F6FB', colSpan: merged && i === 0 ? sFrom : undefined };
      }));
      content.push({ text: data.schedule.title, style: 'h2', margin: [0, 14, 0, 4] });
      if (data.schedule.intro) content.push({ text: data.schedule.intro, style: 'small', margin: [0, 0, 0, 4] });
      content.push({
        table: {
          headerRows: 1,
          widths: data.schedule.align
            ? data.schedule.head.map(function (h, i) { return i === 0 ? 52 : (i === 1 ? '*' : 'auto'); })
            : ['*'].concat(data.schedule.head.slice(1).map(function () { return 90; })),
          body: sBody
        }, layout: line
      });
      if (data.schedule.note) content.push({ text: '* ' + data.schedule.note, style: 'small', margin: [0, 3, 0, 0] });
    }    content.push({ unbreakable: true, stack: [
      { text: data.conditions.title, style: 'h2', margin: [0, 14, 0, 4] },
      { ol: data.conditions.items, fontSize: pt(8.5), lineHeight: 1.15 }
    ] });
    if (data.signatures && data.signatures.length) content.push({
      unbreakable: true, margin: [0, 20, 0, 0], columnGap: 24,
      columns: data.signatures.map(function (s) {
        return { stack: [{ text: s.title, bold: true }, { text: s.line, style: 'small' },
          { table: { widths: ['*'], heights: [62], body: [[{ text: s.box, fontSize: pt(7.5), color: '#7B8594' }]] }, layout: { hLineWidth: function () { return 0.7; }, vLineWidth: function () { return 0.7; }, hLineColor: function () { return '#9AA4B2'; }, vLineColor: function () { return '#9AA4B2'; }, hLineStyle: function () { return { dash: { length: 3 } }; }, vLineStyle: function () { return { dash: { length: 3 } }; } }, margin: [0, 4, 0, 0] }] };
      })
    });
    content.push({ text: data.footer, style: 'small', alignment: 'center', margin: [0, 12, 0, 0] });

    return {
      pageSize: 'A4', pageMargins: [40, 40, 40, 44],
      info: { title: data.kind + ' ' + data.reference, author: data.company },
      defaultStyle: { fontSize: pt(9.5), color: '#111827' },
      styles: {
        brand: { fontSize: pt(17), bold: true, color: accent }, ref: { fontSize: pt(14), bold: true },
        title: { fontSize: pt(14), bold: true }, small: { fontSize: pt(8.5), color: '#5B6573' },
        h2: { fontSize: pt(8.5), bold: true, color: accent, characterSpacing: .6 },
        label: { fontSize: pt(7), color: '#5B6573', characterSpacing: .4 }, figure: { fontSize: pt(13), bold: true }
      },
      footer: function (current, count) {
        return { margin: [40, 14, 40, 0], fontSize: 7, color: '#5B6573', columns: [{ text: data.company + ' · ' + data.reference }, { text: current + ' / ' + count, alignment: 'right' }] };
      },
      content: content.filter(Boolean)
    };
  }

  /**
   * Document pdfmake d'une facture (A4 portrait), à partir de son contenu déjà traduit : en-tête et tampon d'état,
   * client et détails, lignes, paiements, totaux et reste à payer. Même structure que la page d'aperçu.
   */
  function invoiceDocDefinition(data, accentColor) {
    var accent = accentOf({ accent: accentColor });
    var tones = { paid: ['#0E7A55', '#EDF9F3'], due: [accent, '#EEF3F8'], partial: ['#9A5B06', '#FFF6E5'], late: ['#B42318', '#FDECEA'], cancelled: ['#6B7280', '#F3F4F6'] };
    var tone = tones[data.state] || tones.due;
    var dueFill = { paid: '#0E7A55', late: '#B42318', cancelled: '#6B7280' }[data.state] || accent;
    var none = { hLineWidth: function () { return 0; }, vLineWidth: function () { return 0; }, paddingLeft: function () { return 0; }, paddingRight: function () { return 0; }, paddingTop: function () { return 2; }, paddingBottom: function () { return 2; } };
    var box = { hLineWidth: function (i, node) { return i === 0 || i === node.table.body.length ? 0.7 : 0.5; }, vLineWidth: function (i, node) { return i === 0 || i === node.table.widths.length ? 0.7 : 0; },
      hLineColor: function (i, node) { return i === 0 || i === node.table.body.length ? '#D5DBE3' : '#E8ECF1'; }, vLineColor: function () { return '#D5DBE3'; },
      paddingLeft: function () { return 9; }, paddingRight: function () { return 9; }, paddingTop: function () { return 5; }, paddingBottom: function () { return 5; } };
    var rows = { hLineWidth: function (i) { return i <= 1 ? 0 : 0.5; }, vLineWidth: function () { return 0; }, hLineColor: function () { return '#E3E7EC'; },
      paddingLeft: function () { return 8; }, paddingRight: function () { return 8; }, paddingTop: function () { return 6; }, paddingBottom: function () { return 6; } };
    var head = function (text, right) { return { text: text.toUpperCase(), color: '#FFFFFF', fillColor: accent, bold: true, fontSize: 7.5, characterSpacing: .5, alignment: right ? 'right' : 'left' }; };

    var content = [
      { columns: [
        // Avec un logo (data.logo, data URL), il remplace le nom de l'entreprise.
        { stack: [data.logo ? { image: data.logo, width: 150 } : { text: data.company, style: 'brand' }, data.site ? { text: data.site, style: 'small', margin: [0, data.logo ? 4 : 0, 0, 0] } : null].filter(Boolean) },
        { width: 'auto', stack: [
          { text: data.word.toUpperCase(), fontSize: 20, characterSpacing: 3, alignment: 'right' },
          { text: data.number, fontSize: 11, bold: true, color: '#374151', alignment: 'right', margin: [0, 2, 0, 5] },
          { columns: [{ text: '', width: '*' }, { width: 'auto', table: { body: [[{ text: data.stamp.toUpperCase(), color: tone[0], fillColor: tone[1], bold: true, fontSize: 7.5, characterSpacing: 1 }]] },
            layout: { hLineWidth: function () { return 1; }, vLineWidth: function () { return 1; }, hLineColor: function () { return tone[0]; }, vLineColor: function () { return tone[0]; },
              paddingLeft: function () { return 9; }, paddingRight: function () { return 9; }, paddingTop: function () { return 3; }, paddingBottom: function () { return 3; } } }] }
        ] }
      ] },
      { canvas: [{ type: 'line', x1: 0, y1: 0, x2: 515, y2: 0, lineWidth: 1.5, lineColor: accent }], margin: [0, 12, 0, 18] },
      { columnGap: 24, columns: [
        { stack: [{ text: data.customer.title.toUpperCase(), style: 'h2', margin: [0, 0, 0, 4] }, { text: data.customer.lines[0] || '', fontSize: 12.5, bold: true, margin: [0, 0, 0, 2] }]
          .concat(data.customer.lines.slice(1).map(function (l) { return { text: l, color: '#4B5563' }; })) },
        { table: { widths: ['auto', '*'], body: data.meta.map(function (m) {
          var fill = m[2] ? '#EEF3F8' : null;
          return [{ text: m[0], color: '#5B6573', fillColor: fill }, { text: m[1], bold: true, alignment: 'right', color: m[2] ? accent : '#111827', fillColor: fill }];
        }) }, layout: box }
      ] },
      { margin: [0, 22, 0, 0], table: { headerRows: 1, widths: [22, '*', 'auto', 'auto'],
        body: [[head(data.head[0]), head(data.head[1]), head(data.head[2], true), head(data.head[3], true)]].concat(data.lines.map(function (l, i) {
          var fill = i % 2 === 1 ? '#FAFBFC' : null;
          var color = l.credit ? '#0E7A55' : '#111827';
          return [
            { text: l.no, color: '#6B7280', fillColor: fill },
            { stack: [{ text: l.label, bold: true, color: color, italics: !!l.credit }].concat(l.sub ? [{ text: l.sub, fontSize: 8.5, color: '#6B7280', margin: [0, 1, 0, 0] }] : []), fillColor: fill },
            { text: l.visits, alignment: 'right', noWrap: true, fillColor: fill },
            { text: l.amount, alignment: 'right', noWrap: true, color: color, fillColor: fill }
          ];
        })) }, layout: rows },
      { canvas: [{ type: 'line', x1: 0, y1: 0, x2: 515, y2: 0, lineWidth: 0.5, lineColor: '#E3E7EC' }] }
    ];

    var notes = [];
    if (data.payments.rows.length) {
      notes.push({ text: data.payments.title.toUpperCase(), style: 'h2', margin: [0, 0, 0, 3] });
      notes.push({ table: { widths: [62, '*', 'auto'], body: data.payments.rows.map(function (p) {
        return [{ text: p[0], color: '#6B7280' }, { text: p[1], color: '#374151' }, { text: p[2], alignment: 'right', noWrap: true, color: '#374151' }];
      }) }, layout: none, fontSize: 9, margin: [0, 0, 0, 10] });
    }
    data.notes.forEach(function (note, i) {
      notes.push({ table: { widths: ['*'], body: [[{ text: note, fontSize: 9, color: i === 0 ? '#374151' : '#6B7280' }]] }, margin: [0, 0, 0, 4],
        layout: { hLineWidth: function () { return 0; }, vLineWidth: function (k) { return k === 0 ? 1.5 : 0; }, vLineColor: function () { return i === 0 ? accent : '#D5DBE3'; },
          paddingLeft: function () { return 8; }, paddingRight: function () { return 0; }, paddingTop: function () { return 0; }, paddingBottom: function () { return 0; } } });
    });
    content.push({ unbreakable: true, margin: [0, 16, 0, 0], columnGap: 24, columns: [
      { stack: notes },
      // Sans total (reçu d'une facture soldée), pas de tableau : pdfmake refuse un tableau vide.
      { width: 205, stack: (data.totals.length ? [
        { table: { widths: ['*', 'auto'], body: data.totals.map(function (r) { return [{ text: r[0], color: '#5B6573' }, { text: r[1], bold: true, alignment: 'right', noWrap: true }]; }) },
          layout: { hLineWidth: function () { return 0; }, vLineWidth: function () { return 0; }, paddingLeft: function () { return 10; }, paddingRight: function () { return 10; }, paddingTop: function () { return 4; }, paddingBottom: function () { return 4; } }, fontSize: 10 }
      ] : []).concat([
        { margin: [0, 4, 0, 0], table: { widths: ['*', 'auto'], body: [[{ text: data.due[0], color: '#FFFFFF', fillColor: dueFill }, { text: data.due[1], color: '#FFFFFF', fillColor: dueFill, bold: true, alignment: 'right', noWrap: true }]] },
          layout: { hLineWidth: function () { return 0; }, vLineWidth: function () { return 0; }, paddingLeft: function () { return 10; }, paddingRight: function () { return 10; }, paddingTop: function () { return 8; }, paddingBottom: function () { return 8; } }, fontSize: 12 }
      ]).concat(data.equivalents ? [
        // Reste à payer dans les autres monnaies, au taux du jour de l'impression.
        { text: data.equivalents.title, fontSize: 8, color: '#6B7280', margin: [10, 6, 10, 0] },
        { table: { widths: ['*', 'auto'], body: data.equivalents.rows.map(function (r) { return [{ text: r[0], color: '#6B7280', fontSize: 8.5 }, { text: r[1], bold: true, alignment: 'right', noWrap: true }]; }) },
          layout: { hLineWidth: function () { return 0; }, vLineWidth: function () { return 0; }, paddingLeft: function () { return 10; }, paddingRight: function () { return 10; }, paddingTop: function () { return 3; }, paddingBottom: function () { return 3; } }, fontSize: 10 }
      ] : []) }
    ] });

    // Cadres de signature (data.signatures : [[titre, précision]]) : nom, date, puis l'espace pour signer et tamponner.
    var signers = data.signatures || [];
    if (signers.length) {
      var gap = 16;
      var inner = (515 - gap * (signers.length - 1)) / signers.length - 22;
      var labels = data.sign || {};
      var dotted = function (label) {
        return { margin: [0, 9, 0, 0], columns: [
          { width: 'auto', text: label, fontSize: 8.5, color: '#4B5563' },
          { width: '*', margin: [5, 8, 0, 0], canvas: [{ type: 'line', x1: 0, y1: 0, x2: inner - 54, y2: 0, lineWidth: 0.6, lineColor: '#9AA3AF', dash: { length: 1.5, space: 2 } }] }
        ] };
      };
      content.push({ unbreakable: true, margin: [0, 26, 0, 0], columnGap: gap, columns: signers.map(function (s) {
        return { table: { widths: ['*'], heights: [14, 104], body: [
          [{ text: s[0].toUpperCase(), bold: true, fontSize: 8, color: '#FFFFFF', fillColor: accent, characterSpacing: .6 }],
          [{ stack: [
            s[1] ? { text: s[1], fontSize: 8.5, bold: true, color: '#111827' } : null,
            dotted(labels.name || ''),
            dotted(labels.date || ''),
            { text: labels.mark || '', fontSize: 7.5, color: '#9AA3AF', margin: [0, 12, 0, 0] }
          ].filter(Boolean) }]
        ] }, layout: { hLineWidth: function () { return 0.8; }, vLineWidth: function () { return 0.8; }, hLineColor: function () { return '#C7CEDA'; }, vLineColor: function () { return '#C7CEDA'; },
          paddingLeft: function () { return 11; }, paddingRight: function () { return 11; }, paddingTop: function (i) { return i === 0 ? 4 : 8; }, paddingBottom: function (i) { return i === 0 ? 4 : 8; } } };
      }) });
    }

    return {
      pageSize: 'A4', pageMargins: [40, 44, 40, 50],
      info: { title: data.word + ' ' + data.number, author: data.company },
      defaultStyle: { fontSize: 9.5, color: '#111827' },
      styles: {
        brand: { fontSize: 17, bold: true, color: accent }, small: { fontSize: 8.5, color: '#5B6573' },
        h2: { fontSize: 8, bold: true, color: accent, characterSpacing: .6 }
      },
      footer: function (current, count) {
        return { margin: [40, 16, 40, 0], fontSize: 7.5, color: '#6B7280', columns: [
          { text: data.company + (data.site ? ' — ' + data.site : '') }, { text: data.footer + (count > 1 ? ' · ' + current + ' / ' + count : ''), alignment: 'right' }
        ] };
      },
      content: content
    };
  }

  /**
   * Le même document sur un ticket de caisse : papier de 80 ou 58 mm (zone imprimable : 72 ou 48 mm), longueur selon le contenu,
   * noir sur blanc et sans aplat (une imprimante thermique n'a ni couleur ni gris). data : contenu d'invoiceDocDefinition ;
   * data.print : { site, address, message } ; data.by : [rôle, nom] remplace les cadres de signature, false les
   * supprime ; data.both : les deux colonnes chiffrées portent leur titre (commandé, livré).
   */
  function ticketDocDefinition(data, paper) {
    var MM = 72 / 25.4;
    var narrow = paper === 58;
    var margin = (narrow ? 5 : 4) * MM;
    var width = paper * MM - margin * 2;
    var size = narrow ? 7.5 : 9;
    var print = data.print || {};
    var bare = { hLineWidth: function () { return 0; }, vLineWidth: function () { return 0; }, paddingLeft: function () { return 0; }, paddingRight: function (i, node) { return i === node.table.widths.length - 1 ? 0 : 4; }, paddingTop: function () { return 1; }, paddingBottom: function () { return 1; } };
    var rule = function () { return { canvas: [{ type: 'line', x1: 0, y1: 0, x2: width, y2: 0, lineWidth: 0.7, dash: { length: 2, space: 2 } }], margin: [0, 5, 0, 5] }; };
    var center = function (text, more) { return Object.assign({ text: text, alignment: 'center' }, more); };
    // Libellé à gauche, valeur à droite. L'un des deux passe à la ligne : la somme (wide = false) reste entière.
    var pairs = function (rows, wide, more) {
      return Object.assign({ table: { widths: wide ? ['auto', '*'] : ['*', 'auto'], body: rows.map(function (r) { return [{ text: r[0] }, { text: r[1], bold: true, alignment: 'right', noWrap: !wide }]; }) }, layout: bare }, more);
    };
    var small = size - 1;

    var content = [data.logo ? { image: data.logo, width: narrow ? 90 : 120, alignment: 'center', margin: [0, 0, 0, 3] } : center(data.company, { bold: true, fontSize: size + 4 })];
    if (print.site) content.push(center(print.site, { bold: true }));
    if (print.address) content.push(center(print.address, { fontSize: small }));
    content.push(rule(), center(data.word.toUpperCase(), { bold: true, fontSize: size + 3 }), center(data.number, { bold: true, fontSize: size + 1 }), center(data.stamp, { fontSize: small }), rule());
    content.push(pairs(data.meta, true));
    content.push({ text: [data.customer.title + ' : ', { text: data.customer.lines[0] || '', bold: true }], margin: [0, 3, 0, 0] });
    if (data.customer.lines.length > 1) content.push({ text: data.customer.lines.slice(1).join(' · '), fontSize: small });
    content.push(rule());
    data.lines.forEach(function (l) {
      content.push({ unbreakable: true, margin: [0, 0, 0, 4], stack: [{ text: l.label, bold: true }]
        .concat(l.sub ? [{ text: l.sub, fontSize: small }] : [])
        .concat([pairs([[l.visits ? data.head[2] + ' : ' + l.visits : '', data.both ? data.head[3] + ' : ' + l.amount : l.amount]], false)]) });
    });
    content.push(rule());
    if (data.totals.length) content.push(pairs(data.totals, false));
    content.push(pairs([data.due], false, { fontSize: size + 2.5, bold: true, margin: [0, 3, 0, 0] }));
    if (data.equivalents) content.push(pairs(data.equivalents.rows, false, { fontSize: small, margin: [0, 3, 0, 0] }));
    if (data.payments.rows.length) {
      content.push(rule(), { text: data.payments.title, bold: true });
      content.push(pairs(data.payments.rows.map(function (p) { return [p[0] + ' · ' + p[1], p[2]]; }), false, { fontSize: small }));
    }
    content.push(rule());
    data.notes.forEach(function (n) { content.push(center(n, { fontSize: small, margin: [0, 0, 0, 3] })); });
    if (data.by) {
      content.push({ text: data.by[0] + ' : ' + data.by[1], margin: [0, 3, 0, 0] });
    } else if (data.by !== false) {
      (data.signatures || []).forEach(function (s) {
        content.push({ unbreakable: true, margin: [0, 6, 0, 0], stack: [{ text: s[0], bold: true }].concat(s[1] ? [{ text: s[1], fontSize: small }] : [])
          .concat([{ canvas: [{ type: 'line', x1: 0, y1: 0, x2: width, y2: 0, lineWidth: 0.7 }], margin: [0, 30, 0, 0] }]) });
      });
    }
    if (print.message) content.push(center(print.message, { bold: true, margin: [0, 8, 0, 0] }));

    return {
      pageSize: { width: paper * MM, height: 'auto' }, pageMargins: [margin, 8, margin, 14],
      info: { title: data.word + ' ' + data.number, author: data.company },
      defaultStyle: { fontSize: size, color: '#000000' },
      content: content
    };
  }

  /**
   * La police Roboto embarquée par pdfmake ne contient pas les espaces fines (U+202F séparateur de milliers
   * français, U+2009) : elles s'affichent en caractères parasites. On les remplace par l'espace insécable U+00A0
   * dans tout le document (textes, cellules, pieds de page générés).
   */
  var PDF_UNSUPPORTED_SPACES = /[   ]/g;
  function pdfSafe(node) {
    if (typeof node === 'string') return node.replace(PDF_UNSUPPORTED_SPACES, ' ').replace(/\u2192/g, '\u2013'); // la flèche « → » manque aussi à la police : tiret
    if (typeof node === 'function') {
      return function () { return pdfSafe(node.apply(this, arguments)); };
    }
    if (Array.isArray(node)) return node.map(pdfSafe);
    if (node && typeof node === 'object') {
      var out = {};
      Object.keys(node).forEach(function (k) {
        // Images (data URL) et couleurs : inchangées
        out[k] = k === 'image' ? node[k] : pdfSafe(node[k]);
      });
      return out;
    }
    return node;
  }

  /** Génère et télécharge un PDF après normalisation des caractères non pris en charge par la police. */
  function downloadPdf(pdfMake, doc, filename) {
    pdfMake.createPdf(pdfSafe(doc)).download(filename);
  }

  /** PDF généré en Blob (aperçu dans une modale avant téléchargement ou impression). */
  function pdfBlob(pdfMake, doc) {
    return new Promise(function (resolve, reject) {
      // pdfmake ne signale pas un échec de mise en page : sans cette écoute, l'attente ne finirait jamais.
      var fail = function (event) {
        if (!/pdfmake/i.test(String((event.reason && event.reason.stack) || event.reason))) return;
        window.removeEventListener('unhandledrejection', fail);
        reject(event.reason);
      };
      window.addEventListener('unhandledrejection', fail);
      pdfMake.createPdf(pdfSafe(doc)).getBlob(function (blob) {
        window.removeEventListener('unhandledrejection', fail);
        resolve(blob);
      });
    });
  }

  // --- Navigateur -----------------------------------------------------------

  function saveBlob(blob, filename) {
    var url = URL.createObjectURL(blob);
    var a = document.createElement('a');
    a.href = url;
    a.download = filename;
    document.body.appendChild(a);
    a.click();
    setTimeout(function () { URL.revokeObjectURL(url); a.remove(); }, 1000);
  }

  /*
   * Fiche d'un élément (fenêtre de détail d'une ligne) : plusieurs sections, chacune soit des faits
   * { title, facts: [[libellé, valeur]] }, soit un petit tableau { title, headers: [...], rows: [[...]] }.
   * sheet : { title, subtitle, sections }.
   */
  function sheetWorkbook(ExcelJS, sheetDef, meta) {
    meta = meta || {};
    var accent = 'FF' + accentOf(meta).slice(1);
    var wb = new ExcelJS.Workbook();
    wb.creator = meta.company || 'J-HESABU';
    wb.created = meta.date ? meta.date : new Date();
    var ws = wb.addWorksheet(String(sheetDef.title).slice(0, 31) || 'Fiche');
    var width = Math.max.apply(null, [2].concat(sheetDef.sections.map(function (s) { return s.headers ? s.headers.length : 2; })));
    var head = [meta.company || '', sheetDef.title, sheetDef.subtitle || '', meta.subtitle || ''];
    head.forEach(function (text, i) {
      var row = ws.addRow([text]);
      row.font = [{ bold: true, size: 15, color: { argb: accent } }, { bold: true, size: 12 }, { size: 10, color: { argb: 'FF5B6573' } }, { size: 9, color: { argb: 'FF5B6573' } }][i];
    });
    sheetDef.sections.forEach(function (section) {
      ws.addRow([]);
      var titleRow = ws.addRow([section.title]);
      titleRow.font = { bold: true, size: 11, color: { argb: accent } };
      if (section.facts) {
        section.facts.forEach(function (pair) {
          var row = ws.addRow([pair[0], pair[1]]);
          row.getCell(1).font = { color: { argb: 'FF5B6573' } };
          row.getCell(2).font = { bold: true };
        });
      } else {
        var header = ws.addRow(section.headers);
        header.font = { bold: true, color: { argb: 'FFFFFFFF' } };
        header.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: accent } };
        section.rows.forEach(function (r) { ws.addRow(r); });
      }
    });
    for (var c = 1; c <= width; c++) {
      var max = 10;
      ws.getColumn(c).eachCell({ includeEmpty: false }, function (cell, rowNumber) {
        if (rowNumber > head.length) max = Math.max(max, String(cell.value === null ? '' : cell.value).length + 2);
      });
      ws.getColumn(c).width = Math.min(50, max);
    }
    ws.pageSetup = { orientation: 'portrait', paperSize: 9, fitToPage: true, fitToWidth: 1, fitToHeight: 0 };
    ws.headerFooter = { oddFooter: '&L' + (meta.footer || meta.company || '') + '&R&P / &N' };
    return wb;
  }

  function sheetDocDefinition(sheetDef, meta) {
    meta = meta || {};
    var accent = accentOf(meta);
    var grid = { hLineWidth: function () { return 0.5; }, hLineColor: function () { return '#DDE1E6'; }, vLineWidth: function () { return 0; },
      paddingTop: function () { return 4; }, paddingBottom: function () { return 4; } };
    var content = [{
      columnGap: 12,
      columns: (meta.logo ? [{ image: meta.logo, width: 118 }] : []).concat([
        { stack: [meta.logo ? '' : { text: meta.company || '', style: 'brand' }, { text: sheetDef.title, style: 'title', fontSize: 14 },
          { text: sheetDef.subtitle || '', style: 'meta', margin: [0, 2, 0, 0] }] },
        { text: meta.subtitle || '', style: 'aside', width: 'auto', margin: [0, 6, 0, 0] }
      ])
    }];
    sheetDef.sections.forEach(function (section) {
      content.push({ text: section.title, style: 'h2' });
      if (section.facts) {
        content.push({ table: { widths: [150, '*'], body: section.facts.map(function (pair) {
          return [{ text: String(pair[0]), style: 'label' }, { text: String(pair[1]), bold: true }];
        }) }, layout: grid });
      } else {
        content.push({ table: { headerRows: 1, widths: section.headers.map(function () { return '*'; }),
          body: [section.headers.map(function (h) { return { text: h, style: 'th' }; })].concat(section.rows.map(function (r) { return r.map(String); })) },
        layout: grid });
      }
    });
    return {
      pageSize: 'A4', pageMargins: [36, 36, 36, 40], defaultStyle: { fontSize: 9 }, styles: pdfStyles(accent),
      info: { title: sheetDef.title, author: meta.company || 'J-HESABU' },
      footer: function (current, count) {
        return { margin: [36, 10, 36, 0], fontSize: 7, color: '#5B6573', columns: [{ text: meta.footer || meta.company || '' }, { text: current + ' / ' + count, alignment: 'right' }] };
      },
      content: content
    };
  }

  /*
   * Rapport de direction : chiffres clés en tête, puis plusieurs tableaux.
   * report : { title, subtitle, kpis: [[libellé, valeur, ton]], sections (PDF), sheets (Excel, une feuille chacun) } ;
   * tableau : { title, sheet, note, empty, columns: [{ title, width, right }], rows: [[cellule…]] } ;
   * cellule : texte, ou { text, sub, lines: [textes], tone, value, fmt } (value, fmt : valeur native pour Excel).
   */
  var REPORT_TONES = { success: '#0E7A55', warning: '#9A5B06', danger: '#B42318', muted: '#6B7280' };

  function reportWorkbook(ExcelJS, report, meta) {
    meta = Object.assign({}, meta, { summary: report.kpis.map(function (k) { return [k[0], k[1]]; }) });
    var accent = 'FF' + accentOf(meta).slice(1);
    var wb = new ExcelJS.Workbook();
    wb.creator = meta.company || 'J-HESABU';
    wb.created = meta.date ? meta.date : new Date();
    addSummarySheet(wb, report.title, meta, accent);
    report.sheets.forEach(function (part) {
      var count = part.columns.length;
      var sheet = wb.addWorksheet(String(part.sheet || part.title).slice(0, 31), { views: [{ state: 'frozen', ySplit: HEADER_ROW }] });
      [meta.company || '', report.title + ' — ' + part.title, meta.subtitle || '', part.note || filtersLine(meta), ''].forEach(function (text, i) {
        var row = sheet.addRow([text]);
        if (sheet.mergeCells && text !== '') sheet.mergeCells(i + 1, 1, i + 1, count);
        row.font = [{ bold: true, size: 15, color: { argb: accent } }, { bold: true, size: 12 }, { size: 9, color: { argb: 'FF5B6573' } }, { size: 9, italic: true, color: { argb: 'FF5B6573' } }, {}][i];
        if (i === 0) row.height = 24;
      });
      var header = sheet.addRow(part.columns.map(function (c) { return c.title; }));
      header.font = { bold: true, color: { argb: 'FFFFFFFF' } };
      header.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: accent } };
      header.alignment = { vertical: 'middle', wrapText: true };
      header.height = 22;
      if (!part.rows.length) sheet.addRow([part.empty || '—']).font = { italic: true, color: { argb: 'FF5B6573' } };
      part.rows.forEach(function (cells, i) {
        var row = sheet.addRow(cells.map(function (c) { return c && typeof c === 'object' ? (c.value !== undefined ? c.value : c.text) : c; }));
        if (i % 2 === 1) row.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FFF5F6F8' } };
        cells.forEach(function (c, n) {
          if (!c || typeof c !== 'object') return;
          var cell = row.getCell(n + 1);
          if (c.fmt) cell.numFmt = c.fmt;
          if (c.tone) cell.font = { bold: true, color: { argb: 'FF' + REPORT_TONES[c.tone].slice(1) } };
          if (part.columns[n].right) cell.alignment = { horizontal: 'right' };
        });
      });
      if (part.rows.length) sheet.autoFilter = { from: { row: HEADER_ROW, column: 1 }, to: { row: HEADER_ROW, column: count } };
      sheet.columns.forEach(function (col, n) {
        var max = part.rows.reduce(function (m, r) { var c = r[n]; return Math.max(m, String((c && typeof c === 'object' ? c.text : c) || '').length); }, part.columns[n].title.length + 2);
        col.width = Math.min(50, Math.max(11, max + 2));
      });
      sheet.pageSetup = { orientation: 'landscape', paperSize: 9, fitToPage: true, fitToWidth: 1, fitToHeight: 0, printTitlesRow: HEADER_ROW + ':' + HEADER_ROW, margins: { left: 0.4, right: 0.4, top: 0.5, bottom: 0.6, header: 0.2, footer: 0.3 } };
      sheet.headerFooter = { oddFooter: '&L' + (meta.footer || meta.company || '') + '&R&P / &N' };
    });
    return wb;
  }

  function reportDocDefinition(report, meta) {
    meta = meta || {};
    // Même en-tête et mêmes tuiles que les listes ; le tableau unique laisse la place aux sections.
    var doc = listDocDefinition(report.title, { headers: [''], body: [] }, Object.assign({}, meta, { summary: report.kpis }));
    doc.content.pop();
    var tiles = report.kpis.length ? doc.content[doc.content.length - 1].table.body[0] : [];
    tiles.forEach(function (tile, i) { if (REPORT_TONES[report.kpis[i][2]]) tile.stack[1].color = REPORT_TONES[report.kpis[i][2]]; });
    var cellOf = function (c, right) {
      var cell = c && typeof c === 'object' ? c : { text: c };
      var main = cell.lines ? { stack: cell.lines } : { text: String(cell.text === undefined || cell.text === null ? '' : cell.text), bold: !!(cell.tone || cell.sub), color: REPORT_TONES[cell.tone] };
      if (cell.sub) main = { stack: [main, { text: cell.sub, fontSize: 7, color: REPORT_TONES[cell.subTone] || '#5B6573' }] };
      if (right) main.alignment = 'right';
      return main;
    };
    report.sections.forEach(function (part) {
      var title = { text: part.title, style: 'h2', margin: [0, 10, 0, part.note ? 1 : 5] };
      var note = part.note ? { text: part.note, fontSize: 7.5, color: '#5B6573', margin: [0, 0, 0, 5] } : null;
      if (!part.rows.length) {
        doc.content.push({ unbreakable: true, stack: [title, { text: part.empty || '—', italics: true, color: '#5B6573' }] });
        return;
      }
      // Un titre ne reste jamais seul en bas de page (pageBreakBefore ci-dessous).
      title.headlineLevel = 1;
      doc.content.push(title);
      if (note) doc.content.push(note);
      doc.content.push({
        table: { headerRows: 1, keepWithHeaderRows: 1, dontBreakRows: true, widths: part.columns.map(function (c) { return c.width || '*'; }),
          body: [part.columns.map(function (c) { return { text: c.title, style: 'th', alignment: c.right ? 'right' : 'left' }; })]
            .concat(part.rows.map(function (r) { return r.map(function (c, n) { return cellOf(c, part.columns[n].right); }); })) },
        layout: { hLineWidth: function () { return 0.5; }, hLineColor: function () { return '#DDE1E6'; }, vLineWidth: function () { return 0; },
          paddingTop: function () { return 4; }, paddingBottom: function () { return 4; },
          fillColor: function (row) { return row > 0 && row % 2 === 0 ? '#F5F6F8' : null; } }
      });
    });
    doc.pageBreakBefore = function (node) { return node.headlineLevel === 1 && node.startPosition && node.startPosition.top > 480; };
    return doc;
  }

  function exportReportExcel(ExcelJS, report, meta) {
    return reportWorkbook(ExcelJS, report, meta).xlsx.writeBuffer().then(function (buffer) {
      api.saveBlob(new Blob([buffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }), Core.exportFileName(report.title, 'xlsx'));
    });
  }

  function exportSheetExcel(ExcelJS, sheetDef, meta) {
    return sheetWorkbook(ExcelJS, sheetDef, meta).xlsx.writeBuffer().then(function (buffer) {
      api.saveBlob(new Blob([buffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }),
        Core.exportFileName(sheetDef.title, 'xlsx'));
    });
  }

  function exportExcel(ExcelJS, title, data, meta) {
    return buildWorkbook(ExcelJS, title, data, meta).xlsx.writeBuffer().then(function (buffer) {
      api.saveBlob(new Blob([buffer], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' }),
        Core.exportFileName(title, 'xlsx'));
    });
  }

  function exportPdf(pdfMake, title, data, meta) {
    downloadPdf(pdfMake, listDocDefinition(title, data, meta), Core.exportFileName(title, 'pdf'));
  }


  // L'enregistrement passe par l'objet exporté : une page peut le remplacer (aperçu, essais).
  var api = {
    HEADER_ROW: HEADER_ROW,
    tableData: tableData,
    totals: totals,
    filtersLine: filtersLine,
    buildWorkbook: buildWorkbook,
    listDocDefinition: listDocDefinition,
    sheetWorkbook: sheetWorkbook,
    sheetDocDefinition: sheetDocDefinition,
    exportSheetExcel: exportSheetExcel,
    reportWorkbook: reportWorkbook,
    reportDocDefinition: reportDocDefinition,
    exportReportExcel: exportReportExcel,
    contractDocDefinition: contractDocDefinition,
    invoiceDocDefinition: invoiceDocDefinition,
    ticketDocDefinition: ticketDocDefinition,
    exportExcel: exportExcel,
    exportPdf: exportPdf,
    pdfSafe: pdfSafe,
    downloadPdf: downloadPdf,
    pdfBlob: pdfBlob,
    saveBlob: saveBlob
  };
  return api;
});
