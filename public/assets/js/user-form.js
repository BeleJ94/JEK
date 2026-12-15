/*
 * Fiche utilisateur : récapitulatif en direct, rôle global (Direction, Audit) qui replie le périmètre, caisses
 * limitées aux sites cochés, mot de passe (afficher, générer, robustesse) et nom d'utilisateur proposé à la création.
 */
(function () {
  'use strict';
  var form = document.querySelector('[data-user-form]');
  if (!form) return;
  var $ = function (sel) { return form.querySelector(sel); };
  var $$ = function (sel) { return Array.prototype.slice.call(form.querySelectorAll(sel)); };
  var d = form.dataset;
  var page = document;
  var outs = function (key) { return Array.prototype.slice.call(page.querySelectorAll('[data-uf-out="' + key + '"]')); };
  var set = function (key, text) { outs(key).forEach(function (el) { el.textContent = text; }); };
  var input = function (key) { return $('[data-uf="' + key + '"]'); };

  var first = input('first'), last = input('last'), username = input('username'), email = input('email');
  var locale = input('locale'), password = input('password');

  function names() { return [first && first.value.trim(), last && last.value.trim()].filter(Boolean); }

  function identity() {
    var n = names();
    var full = n.join(' ');
    set('name', full || '—');
    var title = outs('title')[0];
    if (title) title.textContent = full || title.dataset.empty;
    var initials = n.map(function (p) { return p.charAt(0).toUpperCase(); }).join('');
    page.querySelectorAll('[data-uf-avatar]').forEach(function (el) {
      if (initials) el.textContent = initials;
    });
    // Création : nom d'utilisateur proposé (initiale du prénom + nom), tant qu'il n'a pas été saisi à la main.
    if (username && username.dataset.auto === '1' && n.length === 2) {
      username.value = (n[0].charAt(0) + n[1]).normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase().replace(/[^a-z0-9._-]/g, '').slice(0, 60);
    }
    set('login', (username && username.value.trim()) || (email && email.value.trim()) || '—');
    if (locale) set('locale', locale.options[locale.selectedIndex].text);
  }

  function role() {
    var checked = $('input[name="role"]:checked');
    if (!checked) return;
    set('role', checked.dataset.label);
    var global = checked.dataset.global === '1';
    var box = $('[data-uf-global]'), body = $('[data-uf-scope-body]');
    if (box) box.hidden = !global;
    if (body) body.classList.toggle('is-muted', global);
    scope();
  }

  function scope() {
    var checked = $('input[name="role"]:checked');
    if (checked && checked.dataset.global === '1') {
      set('sites', d.tEverything);
      set('accounts', d.tEverything);
      return;
    }
    var sites = $$('input[name="sites[]"]:checked');
    var siteIds = sites.map(function (s) { return s.value; });
    // Caisses : seules celles des sites cochés restent proposées (aucun site coché = tous).
    $$('.uf-acc-site').forEach(function (group) {
      var off = siteIds.length > 0 && siteIds.indexOf(group.dataset.site) === -1;
      group.classList.toggle('is-hidden', off);
      if (off) group.querySelectorAll('input').forEach(function (i) { i.checked = false; });
    });
    var accounts = $$('input[name="accounts[]"]:checked');
    var list = function (items) { return items.map(function (i) { return i.dataset.name; }).join(', '); };
    set('sites', sites.length ? list(sites) : d.tAllSites);
    set('accounts', accounts.length ? list(accounts) : d.tAllAccounts);
  }

  function strength(value) {
    if (!value) return null;
    var score = 0;
    if (value.length >= Number(d.min)) score++;
    if (value.length >= 12) score++;
    if (/[a-z]/.test(value) && /[A-Z]/.test(value)) score++;
    if (/\d/.test(value)) score++;
    if (/[^A-Za-z0-9]/.test(value)) score++;
    return value.length < Number(d.min) ? 0 : Math.min(3, Math.max(1, score - 1));
  }

  function meter() {
    var box = $('[data-uf-meter]');
    if (!box || !password) return;
    var s = strength(password.value);
    box.hidden = s === null;
    if (s === null) return;
    var labels = [d.tWeak, d.tWeak, d.tFair, d.tStrong];
    box.dataset.level = String(s);
    box.querySelector('small').textContent = labels[s];
  }

  var reveal = $('[data-uf-reveal]');
  if (reveal && password) {
    reveal.addEventListener('click', function () {
      var show = password.type === 'password';
      password.type = show ? 'text' : 'password';
      reveal.setAttribute('aria-label', show ? d.tHide : d.tShow);
      reveal.title = show ? d.tHide : d.tShow;
      reveal.setAttribute('aria-pressed', String(show));
    });
  }
  var generate = $('[data-uf-generate]');
  if (generate && password) {
    generate.addEventListener('click', function () {
      // Sans caractères ambigus (0/O, 1/l/I), pour pouvoir le dicter.
      var sets = ['abcdefghijkmnpqrstuvwxyz', 'ABCDEFGHJKLMNPQRSTUVWXYZ', '23456789', '#$%&*+-=?@'];
      var all = sets.join('');
      var bytes = new Uint32Array(14);
      window.crypto.getRandomValues(bytes);
      var chars = sets.map(function (set, i) { return set[bytes[i] % set.length]; });
      for (var i = sets.length; i < bytes.length; i++) chars.push(all[bytes[i] % all.length]);
      chars.sort(function () { return (window.crypto.getRandomValues(new Uint8Array(1))[0] & 1) ? 1 : -1; });
      password.value = chars.join('');
      password.type = 'text';
      if (reveal) reveal.setAttribute('aria-pressed', 'true');
      password.focus();
      password.select();
      meter();
    });
  }

  if (username) username.addEventListener('input', function () { username.dataset.auto = '0'; });
  form.addEventListener('input', function (e) {
    if (e.target === password) meter(); else identity();
  });
  form.addEventListener('change', function (e) {
    if (e.target.name === 'role') role();
    else if (e.target.name === 'sites[]' || e.target.name === 'accounts[]') scope();
    else identity();
  });
  $$('[data-uf-clear]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      $$('input[name="' + btn.dataset.ufClear + '"]').forEach(function (i) { i.checked = false; });
      scope();
    });
  });

  identity();
  role();
  meter();
})();
