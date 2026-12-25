/*
 * Import des référentiels en AJAX :
 *  - dépôt du fichier (clic ou glisser-déposer) → envoi avec progression → vérification à blanc côté serveur ;
 *  - aperçu : une carte par feuille (à créer, à mettre à jour, ignorées, erreurs), tableau filtrable des lignes ;
 *  - validation (confirmation) → import réel → résultat et mots de passe provisoires (copier, imprimer).
 */
(function () {
  'use strict';
  var root = document.querySelector('[data-im]');
  if (!root) return;
  var T = JSON.parse(document.getElementById('import-text').textContent);
  var $ = function (sel) { return root.querySelector(sel); };
  /** Transforme n'importe quel message (texte, objet {text, hint, header}, liste) en phrase lisible. */
  function toText(v) {
    if (v === null || v === undefined) return '';
    if (typeof v === 'string' || typeof v === 'number') return String(v);
    if (Array.isArray(v)) return v.map(toText).filter(Boolean).join(' ');
    if (typeof v === 'object') {
      if (v.text !== undefined || v.message !== undefined) {
        return [v.header ? v.header + ' :' : '', toText(v.text !== undefined ? v.text : v.message), v.hint ? '— ' + toText(v.hint) : ''].filter(Boolean).join(' ');
      }
      return Object.keys(v).map(function (k) { return toText(v[k]); }).filter(Boolean).join(' ');
    }
    return String(v);
  }
  var esc = function (s) { return toText(s).replace(/[&<>"']/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]; }); };
  var icons = function () { if (window.lucide) window.lucide.createIcons(); };
  var fileInput = $('[data-im-file]');
  var form = $('[data-im-form]');
  var drop = $('[data-im-drop]');
  var state = { result: null, sheet: null, filter: 'all', query: '' };
  var STATUS = ['create', 'update', 'skip', 'error'];

  // ---- Étapes et messages
  function step(n) {
    root.querySelectorAll('[data-im-steps] li').forEach(function (li) {
      var s = Number(li.dataset.step);
      li.classList.toggle('is-active', s === n);
      li.classList.toggle('is-done', s < n);
    });
  }
  function showError(message) {
    $('[data-im-error]').hidden = !message;
    $('[data-im-error-text]').textContent = toText(message);
  }

  // ---- Chargement
  var loader = {
    open: function (title, steps) {
      $('[data-im-loader-title]').textContent = title;
      $('[data-im-loader-steps]').innerHTML = steps.map(function (s, i) { return '<li data-i="' + i + '"><span></span>' + esc(s) + '</li>'; }).join('');
      this.progress(0, 0);
      $('[data-im-loader]').hidden = false;
    },
    progress: function (pct, stepIndex) {
      $('[data-im-loader-bar]').style.width = Math.max(4, Math.min(100, pct)) + '%';
      root.querySelectorAll('[data-im-loader-steps] li').forEach(function (li) {
        var i = Number(li.dataset.i);
        li.classList.toggle('is-done', i < stepIndex);
        li.classList.toggle('is-active', i === stepIndex);
      });
    },
    close: function () { $('[data-im-loader]').hidden = true; }
  };

  function send(url, data, onUpload) {
    return new Promise(function (resolve, reject) {
      var xhr = new XMLHttpRequest();
      xhr.open('POST', url);
      xhr.setRequestHeader('X-Requested-With', 'XMLHttpRequest');
      xhr.setRequestHeader('Accept', 'application/json');
      if (onUpload) xhr.upload.addEventListener('progress', function (e) { if (e.lengthComputable) onUpload(e.loaded / e.total); });
      xhr.onload = function () {
        var json = null;
        try { json = JSON.parse(xhr.responseText); } catch (e) { /* réponse non JSON */ }
        if (json && xhr.status < 500) resolve({ status: xhr.status, json: json });
        else reject(new Error(json ? [toText(json.error || json.message), toText(json.errors)].filter(Boolean).join(' ') || T.failed : T.failed));
      };
      xhr.onerror = function () { reject(new Error(T.failed)); };
      xhr.send(data);
    });
  }

  // ---- Vérification
  function check(file) {
    showError(null);
    if (!/\.xlsx$/i.test(file.name) || file.size > 10 * 1024 * 1024) { showError(T.xlsx_only); return; }
    $('[data-im-name]').hidden = false;
    $('[data-im-name]').textContent = file.name + ' · ' + Math.max(1, Math.round(file.size / 1024)) + ' Ko';
    var data = new FormData(form);
    data.set('file', file);
    loader.open(file.name, [T.sending, T.reading, T.checking]);
    var timer = null;
    send(root.dataset.checkUrl, data, function (ratio) {
      loader.progress(ratio * 45, 0);
      if (ratio >= 1 && !timer) {
        // Envoi fini : lecture puis vérification côté serveur.
        var pct = 45;
        loader.progress(pct, 1);
        timer = setInterval(function () { pct = Math.min(95, pct + (95 - pct) * 0.08); loader.progress(pct, pct > 70 ? 2 : 1); }, 180);
      }
    }).then(function (res) {
      clearInterval(timer);
      loader.progress(100, 3);
      setTimeout(function () {
        loader.close();
        if (res.json.error) { showError(res.json.error); return; }
        state.result = res.json;
        state.filter = res.json.ok ? 'all' : 'error';
        renderPreview();
      }, 250);
    }).catch(function (err) { clearInterval(timer); loader.close(); showError(err.message); });
  }

  // ---- Aperçu
  function counts(rows) {
    var c = { create: 0, update: 0, skip: 0, error: 0 };
    rows.forEach(function (r) { c[r.status] = (c[r.status] || 0) + 1; });
    return c;
  }
  function badge(status) { return '<span class="im-badge im-badge--' + status + '">' + esc(T[status]) + '</span>'; }

  function renderPreview() {
    var r = state.result;
    var sheets = Object.keys(r.preview || {});
    if (!sheets.length) { showError(T.nothing); return; }
    $('[data-im-upload]').hidden = true;
    $('[data-im-preview]').hidden = false;
    step(2);
    var all = { create: 0, update: 0, skip: 0, error: 0 };
    sheets.forEach(function (s) { var c = counts(r.preview[s].rows); STATUS.forEach(function (k) { all[k] += c[k]; }); });
    var total = all.create + all.update + all.skip + all.error;
    $('[data-im-verdict]').innerHTML = '<div class="im-verdict__box ' + (r.ok ? 'is-ok' : 'is-ko') + '">'
      + '<i data-lucide="' + (r.ok ? 'check-circle-2' : 'alert-octagon') + '"></i>'
      + '<div><strong>' + esc(r.ok ? T.ready.replace(':n', total) : T.blocked.replace(':n', r.errors.length)) + '</strong>'
      + '<span class="muted">' + esc(r.name) + '</span></div>'
      + '<div class="im-verdict__figs">' + STATUS.map(function (k) { return '<span class="im-fig im-fig--' + k + '"><b>' + all[k] + '</b>' + esc(T[k]) + '</span>'; }).join('') + '</div></div>'
      + errorList(sheets);
    $('[data-im-sheets]').innerHTML = sheets.map(function (s) {
      var c = counts(r.preview[s].rows);
      return '<button type="button" class="im-sheet' + (c.error ? ' has-error' : '') + '" data-sheet="' + esc(s) + '">'
        + '<span class="im-sheet__name">' + esc(s) + '</span><span class="im-sheet__n">' + r.preview[s].rows.length + ' ' + esc(T.rows) + '</span>'
        + '<span class="im-sheet__mini">' + STATUS.filter(function (k) { return c[k]; }).map(function (k) { return '<i class="im-dot im-dot--' + k + '"></i>' + c[k]; }).join(' ') + '</span></button>';
    }).join('');
    var first = sheets.find(function (s) { return counts(r.preview[s].rows).error; }) || sheets[0];
    selectSheet(first);
    $('[data-im-run]').disabled = !r.ok;
    $('[data-im-bar-info]').innerHTML = r.ok
      ? '<i data-lucide="check"></i>' + esc(all.create + ' ' + T.create.toLowerCase() + ' · ' + all.update + ' ' + T.update.toLowerCase())
      : '<i data-lucide="x"></i>' + esc(T.blocked.replace(':n', r.errors.length));
    $('[data-im-bar-info]').className = 'im-bar__info ' + (r.ok ? 'is-ok' : 'is-ko');
    icons();
  }

  function selectSheet(name) {
    state.sheet = name;
    root.querySelectorAll('.im-sheet').forEach(function (b) { b.classList.toggle('is-active', b.dataset.sheet === name); });
    var c = counts(state.result.preview[name].rows);
    $('[data-im-sheet-title]').textContent = name;
    var filters = [['all', T.all, state.result.preview[name].rows.length]].concat(STATUS.filter(function (k) { return c[k]; }).map(function (k) { return [k, T[k], c[k]]; }));
    if (!filters.some(function (f) { return f[0] === state.filter; })) state.filter = 'all';
    $('[data-im-filters]').innerHTML = filters.map(function (f) {
      return '<button type="button" class="im-filter' + (f[0] === state.filter ? ' is-active' : '') + '" data-filter="' + f[0] + '">' + esc(f[1]) + ' <b>' + f[2] + '</b></button>';
    }).join('');
    renderTable();
  }

  function renderTable() {
    var sheet = state.result.preview[state.sheet];
    var q = state.query.toLowerCase();
    var rows = sheet.rows.filter(function (r) {
      return (state.filter === 'all' || r.status === state.filter) && (!q || r.cells.join(' ').toLowerCase().indexOf(q) >= 0 || r.messages.map(function (m) { return m.text; }).join(' ').toLowerCase().indexOf(q) >= 0);
    });
    var head = '<thead><tr><th class="num">' + esc(T.line) + '</th><th>' + esc(T.status) + '</th>' + sheet.columns.map(function (c) { return '<th>' + esc(c) + '</th>'; }).join('') + '</tr></thead>';
    var body = rows.length ? rows.map(function (r) {
      var bad = {};
      r.messages.forEach(function (m) { if (m.col !== null && m.col !== undefined) bad[m.col] = m.text; });
      return '<tr class="im-row im-row--' + r.status + '" id="im-l-' + r.line + '"><td class="num muted">' + r.line + '</td><td class="nowrap">' + badge(r.status) + '</td>'
        + r.cells.map(function (v, i) {
          var cls = bad[i] !== undefined ? ' class="im-cell-bad" title="' + esc(bad[i]) + '"' : '';
          return '<td' + cls + '>' + (v === '' ? '<span class="muted">' + (bad[i] !== undefined ? esc(T.empty) : '—') + '</span>' : esc(v)) + '</td>';
        }).join('') + '</tr>'
        + (r.messages.length ? '<tr class="im-msg im-msg--' + r.status + '"><td></td><td colspan="' + (sheet.columns.length + 1) + '">' + r.messages.map(function (m) { return message(m, r); }).join('') + '</td></tr>' : '');
    }).join('') : '<tr><td colspan="' + (sheet.columns.length + 2) + '" class="muted im-empty">' + esc(T.nothing) + '</td></tr>';
    $('[data-im-table]').innerHTML = head + '<tbody>' + body + '</tbody>';
    icons();
  }

  /** Bloc d'explication d'une erreur : colonne, valeur lue, cause, conseil. */
  function message(m, row) {
    var value = m.col !== null && m.col !== undefined ? row.cells[m.col] : null;
    return '<div class="im-why"><i data-lucide="' + (row.status === 'error' ? 'alert-circle' : 'info') + '"></i><div>'
      + (m.header ? '<span class="im-why__where">' + esc(T.col) + ' <b>' + esc(m.header) + '</b>'
        + (value !== null ? ' · ' + esc(T.value_read) + ' : <code>' + (value === '' ? esc(T.empty) : esc(value)) + '</code>' : '') + '</span>' : '')
      + '<span class="im-why__text">' + esc(m.text) + '</span>'
      + (m.hint ? '<span class="im-why__fix"><i data-lucide="lightbulb"></i><b>' + esc(T.how_fix) + ' :</b> ' + esc(m.hint) + '</span>' : '')
      + '</div></div>';
  }

  /** Toutes les erreurs du fichier, cliquables : ouvre la feuille et montre la ligne. */
  function errorList(sheets) {
    var items = [];
    sheets.forEach(function (s) {
      state.result.preview[s].rows.forEach(function (r) {
        if (r.status !== 'error') return;
        r.messages.forEach(function (m) { items.push({ sheet: s, line: r.line, header: m.header, text: m.text }); });
      });
    });
    if (!items.length) return '';
    return '<details class="im-allerr" open><summary><i data-lucide="list-x"></i>' + esc(T.all_errors) + ' <b>' + items.length + '</b></summary><ul>'
      + items.slice(0, 300).map(function (it) {
        return '<li><button type="button" data-goto-sheet="' + esc(it.sheet) + '" data-goto-line="' + it.line + '"><span class="im-allerr__where">' + esc(it.sheet) + ' · ' + esc(T.line).toLowerCase() + ' ' + it.line
          + (it.header ? ' · ' + esc(it.header) : '') + '</span><span>' + esc(it.text) + '</span></button></li>';
      }).join('') + '</ul></details>';
  }

  // ---- Import
  function run() {
    var go = function () {
      loader.open(state.result.name, [T.reading, T.checking, T.saving]);
      var pct = 5;
      var timer = setInterval(function () { pct = Math.min(95, pct + (95 - pct) * 0.07); loader.progress(pct, pct < 30 ? 0 : (pct < 60 ? 1 : 2)); }, 180);
      send(root.dataset.runUrl, new FormData($('[data-im-run-form]'))).then(function (res) {
        clearInterval(timer);
        loader.progress(100, 3);
        setTimeout(function () {
          loader.close();
          if (!res.json.committed) {
            showError(res.json.error || T.failed);
            if (res.json.preview) { state.result = res.json; renderPreview(); }
            return;
          }
          renderDone(res.json);
        }, 250);
      }).catch(function (err) { clearInterval(timer); loader.close(); showError(err.message); });
    };
    if (window.Swal) {
      window.Swal.fire({ icon: 'question', title: T.confirm_title, text: T.confirm_text, showCancelButton: true, confirmButtonText: T.confirm_ok, cancelButtonText: T.cancel, reverseButtons: true })
        .then(function (a) { if (a.isConfirmed) go(); });
    } else if (window.confirm(T.confirm_text)) {
      go();
    }
  }

  function renderDone(r) {
    step(3);
    root.querySelectorAll('[data-im-steps] li').forEach(function (li) { li.classList.add('is-done'); li.classList.remove('is-active'); });
    $('[data-im-preview]').hidden = true;
    showError(null);
    var stats = Object.keys(r.stats).filter(function (s) { var x = r.stats[s]; return x.created + x.updated + x.skipped > 0; });
    var html = '<div class="dr-done__head"><i data-lucide="check-circle-2"></i><div><strong>' + esc(T.done) + '</strong><p class="muted">' + esc(r.name) + '</p></div></div>'
      + '<table class="table im-stats"><thead><tr><th>' + esc(T.sheet) + '</th><th class="num">' + esc(T.created) + '</th><th class="num">' + esc(T.updated) + '</th><th class="num">' + esc(T.skipped) + '</th></tr></thead><tbody>'
      + stats.map(function (s) { var x = r.stats[s]; return '<tr><td>' + esc(s) + '</td><td class="num">' + x.created + '</td><td class="num">' + x.updated + '</td><td class="num">' + (x.skipped || '—') + '</td></tr>'; }).join('')
      + '</tbody></table>';
    if (r.passwords && r.passwords.length) {
      html += '<div class="im-pass-box" data-im-pass><h3 class="im-sub"><i data-lucide="key-round"></i>' + esc(T.passwords) + '</h3><p class="muted small">' + esc(T.passwords_hint) + '</p>'
        + '<table class="table im-pass"><thead><tr><th>' + esc(T.login) + '</th><th>' + esc(T.name) + '</th><th>' + esc(T.password) + '</th></tr></thead><tbody>'
        + r.passwords.map(function (p) { return '<tr><td><strong>' + esc(p.login) + '</strong></td><td>' + esc(p.name) + '</td><td><code class="im-code">' + esc(p.password) + '</code></td></tr>'; }).join('')
        + '</tbody></table><div class="im-pass-actions"><button type="button" class="btn" data-im-copy><i data-lucide="copy"></i>' + esc(T.copy) + '</button>'
        + '<button type="button" class="btn" data-im-print><i data-lucide="printer"></i>' + esc(T.print) + '</button></div></div>';
    }
    var done = $('[data-im-done]');
    done.innerHTML = html;
    done.hidden = false;
    icons();
    var pass = r.passwords || [];
    var copy = done.querySelector('[data-im-copy]');
    if (copy) copy.addEventListener('click', function () {
      var txt = pass.map(function (p) { return p.login + '\t' + p.name + '\t' + p.password; }).join('\n');
      (navigator.clipboard ? navigator.clipboard.writeText(txt) : Promise.reject()).then(function () { copy.innerHTML = esc(T.copied); }, function () {});
    });
    var print = done.querySelector('[data-im-print]');
    if (print) print.addEventListener('click', function () { document.body.classList.add('im-printing'); window.print(); document.body.classList.remove('im-printing'); });
  }

  function reset() {
    state.result = null;
    form.reset();
    $('[data-im-name]').hidden = true;
    $('[data-im-preview]').hidden = true;
    $('[data-im-upload]').hidden = false;
    showError(null);
    step(1);
  }

  // ---- Événements
  fileInput.addEventListener('change', function () { if (fileInput.files[0]) check(fileInput.files[0]); });
  form.addEventListener('submit', function (e) { e.preventDefault(); if (fileInput.files[0]) check(fileInput.files[0]); });
  ['dragenter', 'dragover'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
  ['dragleave', 'drop'].forEach(function (ev) { drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('is-over'); }); });
  drop.addEventListener('drop', function (e) { var f = e.dataTransfer && e.dataTransfer.files[0]; if (f) check(f); });
  root.addEventListener('click', function (e) {
    var sheet = e.target.closest('.im-sheet');
    if (sheet) { selectSheet(sheet.dataset.sheet); return; }
    var go = e.target.closest('[data-goto-sheet]');
    if (go) {
      state.filter = 'error';
      state.query = '';
      $('[data-im-search]').value = '';
      selectSheet(go.dataset.gotoSheet);
      var tr = document.getElementById('im-l-' + go.dataset.gotoLine);
      if (tr) { tr.scrollIntoView({ block: 'center', behavior: 'smooth' }); tr.classList.add('im-flash'); setTimeout(function () { tr.classList.remove('im-flash'); }, 1600); }
      return;
    }
    var filter = e.target.closest('.im-filter');
    if (filter) { state.filter = filter.dataset.filter; selectSheet(state.sheet); return; }
    if (e.target.closest('[data-im-reset]')) reset();
  });
  $('[data-im-search]').addEventListener('input', function (e) { state.query = e.target.value; renderTable(); });
  $('[data-im-run-form]').addEventListener('submit', function (e) { e.preventDefault(); run(); });
})();
