/*
 * JEK — fonctions utilitaires pures (navigateur + Node pour les tests).
 * Aucune dépendance au DOM ici.
 */
(function (root, factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory();
  } else {
    root.JEKCore = factory();
  }
})(typeof self !== 'undefined' ? self : this, function () {
  'use strict';

  /** Couleurs de la charte (mêmes valeurs que les variables CSS --accent et --st-*). */
  var COLORS = {
    accent: '#0231CF',
    accentLight: '#5B7FF0',
    success: '#1E7A4C',
    danger: '#B42318',
    info: '#0231CF',
    warning: '#B54708',
    muted: '#8D9098'
  };
  var TONES = ['success', 'danger', 'info', 'warning', 'muted', 'neutral'];

  function escapeHtml(value) {
    if (value === null || value === undefined) return '';
    return String(value)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#039;');
  }

  /** Traducteur sur un catalogue à plat ; paramètres :nom. Repli sur la clé. */
  function createTranslator(catalogue) {
    var dict = catalogue || {};
    return function t(key, params) {
      var text = Object.prototype.hasOwnProperty.call(dict, key) ? dict[key] : key;
      if (params) {
        Object.keys(params).forEach(function (name) {
          text = text.split(':' + name).join(String(params[name]));
        });
      }
      return text;
    };
  }

  function pad(n) {
    return n < 10 ? '0' + n : String(n);
  }

  /**
   * Formate une date SQL (« AAAA-MM-JJ » ou « AAAA-MM-JJ HH:MM:SS ») sans conversion de fuseau.
   */
  function formatDate(value, locale, withTime) {
    if (!value) return '';
    var m = /^(\d{4})-(\d{2})-(\d{2})(?:[ T](\d{2}):(\d{2}))?/.exec(String(value));
    if (!m) return '';
    var date = locale === 'en' ? m[1] + '-' + m[2] + '-' + m[3] : m[3] + '/' + m[2] + '/' + m[1];
    if (withTime && m[4] !== undefined) {
      date += ' ' + m[4] + ':' + m[5];
    }
    return date;
  }

  var currencySymbol = '$';

  /** Symbole monétaire (configuration APP_CURRENCY, transmis par la page). */
  function setCurrency(symbol) {
    if (symbol) currencySymbol = String(symbol);
  }

  function currency() {
    return currencySymbol;
  }

  function formatMoney(value, locale) {
    var out = formatNumber(value, locale, 2);
    return out === '' ? '' : out + ' ' + currencySymbol;
  }

  // Monnaies des caisses et des paiements (App\Domain\Currency) ; le dollar garde le symbole de l'application.
  var FOREIGN = { CDF: { symbol: 'FC', decimals: 0 }, EUR: { symbol: '€', decimals: 2 } };

  function currencySymbolOf(code) {
    return FOREIGN[code] ? FOREIGN[code].symbol : currencySymbol;
  }

  function formatCurrency(value, code, locale) {
    if (!FOREIGN[code]) return formatMoney(value, locale);
    var out = formatNumber(value, locale, FOREIGN[code].decimals);
    return out === '' ? '' : out + ' ' + FOREIGN[code].symbol;
  }

  /** Taux d'une monnaie un jour donné : le premier de la liste (du plus récent au plus ancien) déjà en vigueur, ou null. */
  function fxRate(table, code, day) {
    var list = (table[code] || {}).rates || [];
    for (var i = 0; i < list.length; i++) if (list[i][0] <= day) return Number(list[i][1]);
    return null;
  }

  function fxPerUsd(table, code, day) {
    var rate = fxRate(table, code, day);
    return rate ? (table[code].perUsd ? rate : 1 / rate) : 0;
  }

  function fxToUsd(table, code, amount, day) {
    if (!FOREIGN[code]) return Math.round(amount * 100) / 100;
    var per = fxPerUsd(table, code, day);
    return per ? Math.round(amount / per * 100) / 100 : 0;
  }

  /** Prix unitaire en dollars, non arrondi au centime (App\Domain\Currency::unitUsd). */
  function fxUnitUsd(table, code, amount, day) {
    if (!FOREIGN[code]) return amount;
    var per = fxPerUsd(table, code, day);
    return per ? Math.round(amount / per * 1e6) / 1e6 : 0;
  }

  /** up : somme à demander pour tout régler ; en francs, la plus ronde qui règle le montant au centime près. */
  function fxFromUsd(table, code, usd, day, up) {
    if (!FOREIGN[code]) return Math.round(usd * 100) / 100;
    var per = fxPerUsd(table, code, day);
    if (up && per && FOREIGN[code].decimals === 0) {
      var steps = [10000, 5000, 1000, 500, 100, 50, 10, 5, 1];
      for (var i = 0; i < steps.length; i++) {
        var nice = Math.round(usd * per / steps[i]) * steps[i];
        if (nice > 0 && Math.abs(nice / per - usd) <= 0.0049) return nice;
      }
    }
    var unit = Math.pow(10, FOREIGN[code].decimals);
    var scaled = Math.round(usd * per * unit * 10000) / 10000;
    return (up ? Math.ceil(scaled) : Math.round(scaled)) / unit;
  }

  /** « 1 $ = 2 800 FC » ou « 1 € = 1,08 $ ». */
  function fxSentence(table, code, rate, locale) {
    var perUsd = table[code] ? table[code].perUsd : code === 'CDF';
    var rounded = Math.round(rate * (perUsd ? 100 : 10000)) / (perUsd ? 100 : 10000);
    var digits = Math.max(perUsd ? 0 : 2, (String(rounded).split('.')[1] || '').length);
    var number = formatNumber(rounded, locale, digits);
    return perUsd ? '1 ' + currencySymbol + ' = ' + number + ' ' + currencySymbolOf(code) : '1 ' + currencySymbolOf(code) + ' = ' + number + ' ' + currencySymbol;
  }

  // Valeurs du stock : calculées en dollars, affichées dans la monnaie choisie (facteur, symbole, décimales du serveur).
  var stockCurrency = null;

  function setStockCurrency(view) {
    stockCurrency = view && Number(view.factor) > 0 ? view : null;
  }

  /** Valeur en dollars → valeur dans la monnaie choisie. */
  function stockValue(usd) {
    return stockCurrency ? Number(usd) * Number(stockCurrency.factor) : Number(usd);
  }

  /** Montant déjà dans la monnaie choisie (stockValue) : nombre et symbole. */
  function formatStockAmount(amount, locale) {
    if (!stockCurrency) return formatMoney(amount, locale);
    var out = formatNumber(amount, locale, Number(stockCurrency.decimals));
    return out === '' ? '' : out + ' ' + stockCurrency.symbol;
  }

  function formatStockValue(usd, locale) {
    return usd === null || usd === undefined || usd === '' ? '' : formatStockAmount(stockValue(usd), locale);
  }

  /** Format Excel de la monnaie choisie. */
  function stockExcelFormat() {
    var symbol = stockCurrency ? stockCurrency.symbol : currencySymbol;
    return (stockCurrency && Number(stockCurrency.decimals) === 0 ? '#,##0' : '#,##0.00') + '" ' + symbol.replace(/"/g, '') + '"';
  }

  function formatNumber(value, locale, decimals) {
    if (value === null || value === undefined || value === '') return '';
    var num = Number(value);
    if (!isFinite(num)) return '';
    var d = decimals === undefined ? (Math.round(num) === num ? 0 : 2) : decimals;
    var fixed = Math.abs(num).toFixed(d);
    var parts = fixed.split('.');
    var sep = locale === 'en' ? ',' : ' ';
    parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, sep);
    var out = parts.join(locale === 'en' ? '.' : ',');
    return (num < 0 ? '-' : '') + out;
  }

  /** Pastille HTML (échappée). tone : success | danger | info | warning | muted | neutral. */
  function badge(tone, text) {
    if (text === null || text === undefined || text === '') return '';
    var cls = TONES.indexOf(tone) === -1 ? 'neutral' : tone;
    return '<span class="badge badge--' + cls + '">' + escapeHtml(text) + '</span>';
  }

  /** Remplace {clé} dans un gabarit d'URL par les valeurs (encodées) de la ligne. */
  function fillUrl(template, row) {
    return String(template).replace(/\{(\w+)\}/g, function (_, key) {
      return encodeURIComponent(row[key] === undefined || row[key] === null ? '' : row[key]);
    });
  }

  /** Paramètres de filtres à partir de paires [nom, valeur] (FormData), valeurs vides ignorées. */
  function filtersFromEntries(entries) {
    var out = {};
    (entries || []).forEach(function (pair) {
      var name = pair[0];
      var value = pair[1];
      if (value === '' || value === null || value === undefined) return;
      out[name] = value;
    });
    return out;
  }

  /** Nom de fichier sûr et daté pour les exports. */
  function exportFileName(title, extension, now) {
    var d = now || new Date();
    var slug = String(title || 'export')
      .normalize('NFD').replace(/[̀-ͯ]/g, '')
      .toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '') || 'export';
    return 'jek-' + slug + '-' + d.getFullYear() + pad(d.getMonth() + 1) + pad(d.getDate()) + '.' + extension;
  }

  return {
    COLORS: COLORS,
    escapeHtml: escapeHtml,
    createTranslator: createTranslator,
    formatDate: formatDate,
    formatNumber: formatNumber,
    formatMoney: formatMoney,
    setCurrency: setCurrency,
    currency: currency,
    currencySymbolOf: currencySymbolOf,
    formatCurrency: formatCurrency,
    fxRate: fxRate,
    fxToUsd: fxToUsd,
    fxUnitUsd: fxUnitUsd,
    fxFromUsd: fxFromUsd,
    fxSentence: fxSentence,
    setStockCurrency: setStockCurrency,
    stockValue: stockValue,
    formatStockAmount: formatStockAmount,
    formatStockValue: formatStockValue,
    stockExcelFormat: stockExcelFormat,
    badge: badge,
    fillUrl: fillUrl,
    filtersFromEntries: filtersFromEntries,
    exportFileName: exportFileName
  };
});
