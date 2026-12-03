/**
 * Liste intelligente : une liste déroulante <select data-smart> devient un champ avec recherche.
 *
 * On tape quelques lettres (accents ignorés), les propositions se filtrent ; chacune montre son libellé et une
 * précision (option[data-hint]). Flèches, Entrée et Échap au clavier. Le <select> d'origine reste la valeur envoyée
 * et reçoit un événement « change » : le reste de la page ne voit pas la différence.
 * Après avoir changé les options ou leurs précisions, envoyer « smart:refresh » sur le <select>.
 */
(function (Core) {
  'use strict';

  var esc = Core.escapeHtml;
  function plain(text) { return String(text).normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase(); }

  function enhance(select, index) {
    var wrap = document.createElement('div');
    wrap.className = 'smart';
    var input = document.createElement('input');
    var listId = (select.id || 'smart-' + index) + '-list';
    input.type = 'text';
    input.className = 'input smart__input';
    input.id = (select.id || 'smart-' + index) + '-smart';
    input.autocomplete = 'off';
    input.placeholder = select.dataset.smartPlaceholder || '';
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    input.setAttribute('aria-controls', listId);
    var list = document.createElement('ul');
    list.className = 'smart__list';
    list.id = listId;
    list.hidden = true;
    list.setAttribute('role', 'listbox');
    var hint = document.createElement('span');
    hint.className = 'smart__hint';

    select.parentNode.insertBefore(wrap, select);
    wrap.appendChild(input);
    wrap.appendChild(hint);
    wrap.appendChild(list);
    wrap.appendChild(select);
    // Le <select> reste dans la page (valeur envoyée, contrôle « obligatoire ») mais n'est plus manipulé directement.
    select.classList.add('smart__native');
    select.tabIndex = -1;
    select.setAttribute('aria-hidden', 'true');
    var label = select.id ? document.querySelector('label[for="' + select.id + '"]') : null;
    if (label) label.htmlFor = input.id;

    var shown = [];
    var active = -1;

    function options() {
      return Array.prototype.filter.call(select.options, function (o) { return o.value !== ''; });
    }
    function labelOf(option) { return option.dataset.label || option.textContent.trim(); }
    function current() { return select.value === '' ? null : select.selectedOptions[0]; }

    /** Remet dans le champ le choix en cours (ou rien). */
    function sync() {
      var option = current();
      input.value = option ? labelOf(option) : '';
      hint.textContent = option ? (option.dataset.hint || '') : '';
      wrap.classList.toggle('has-value', !!option);
    }

    function draw(query) {
      var q = plain(query || '');
      shown = options().filter(function (o) { return q === '' || plain(labelOf(o) + ' ' + (o.dataset.hint || '')).indexOf(q) !== -1; });
      active = shown.indexOf(current());
      if (active === -1 && q !== '' && shown.length) active = 0;
      list.innerHTML = shown.length === 0
        ? '<li class="smart__none">' + esc(select.dataset.smartEmpty || '—') + '</li>'
        : shown.map(function (o, i) {
          return '<li role="option" id="' + listId + '-' + i + '" data-i="' + i + '" class="smart__option' + (o === current() ? ' is-selected' : '') + (i === active ? ' is-active' : '') + '"'
            + ' aria-selected="' + (o === current()) + '"><strong>' + esc(labelOf(o)) + '</strong>' + (o.dataset.hint ? '<span>' + esc(o.dataset.hint) + '</span>' : '') + '</li>';
        }).join('');
      input.setAttribute('aria-activedescendant', active >= 0 ? listId + '-' + active : '');
    }

    function open(query) {
      draw(query);
      list.hidden = false;
      wrap.classList.add('is-open');
      input.setAttribute('aria-expanded', 'true');
    }
    function close() {
      list.hidden = true;
      wrap.classList.remove('is-open');
      input.setAttribute('aria-expanded', 'false');
    }

    function choose(option) {
      var value = option ? option.value : '';
      var changed = select.value !== value;
      select.value = value;
      sync();
      close();
      if (changed) select.dispatchEvent(new Event('change', { bubbles: true }));
    }

    function move(step) {
      if (list.hidden) { open(''); return; }
      if (!shown.length) return;
      active = (active + step + shown.length) % shown.length;
      Array.prototype.forEach.call(list.children, function (li, i) { li.classList.toggle('is-active', i === active); });
      input.setAttribute('aria-activedescendant', listId + '-' + active);
      list.children[active].scrollIntoView({ block: 'nearest' });
    }

    input.addEventListener('focus', function () { input.select(); open(''); });
    input.addEventListener('click', function () { if (list.hidden) open(''); });
    input.addEventListener('input', function (event) {
      event.stopPropagation(); // la saisie de recherche n'est pas une modification du formulaire
      hint.textContent = '';
      open(input.value);
    });
    input.addEventListener('change', function (event) { event.stopPropagation(); });
    input.addEventListener('keydown', function (event) {
      if (event.key === 'ArrowDown') { event.preventDefault(); move(1); }
      else if (event.key === 'ArrowUp') { event.preventDefault(); move(-1); }
      else if (event.key === 'Enter') {
        if (!list.hidden) { event.preventDefault(); if (active >= 0 && shown[active]) choose(shown[active]); }
      } else if (event.key === 'Escape') {
        if (!list.hidden) { event.preventDefault(); event.stopPropagation(); sync(); close(); }
      }
    });
    // Sortie du champ : texte effacé = choix retiré ; sinon le choix en cours est réaffiché.
    input.addEventListener('blur', function () {
      if (input.value.trim() === '' && current()) { choose(null); return; }
      sync();
      close();
    });
    list.addEventListener('mousedown', function (event) {
      event.preventDefault(); // le champ garde le focus
      var li = event.target.closest('[data-i]');
      if (li) choose(shown[Number(li.dataset.i)]);
    });
    select.addEventListener('smart:refresh', function () { sync(); if (!list.hidden) draw(''); });
    select.addEventListener('invalid', function () { wrap.classList.add('is-invalid'); });
    select.addEventListener('change', function () { wrap.classList.remove('is-invalid'); sync(); });
    select.addEventListener('focus', function () { input.focus(); });

    sync();
  }

  var count = 0;
  /** Transforme une liste ajoutée après coup (ligne de tableau dupliquée). */
  window.JEKSmart = { enhance: function (select) { if (!select.classList.contains('smart__native')) enhance(select, 'n' + (++count)); } };
  // Les listes d'un gabarit <template> ne sont pas dans la page : elles sont transformées à leur insertion.
  Array.prototype.forEach.call(document.querySelectorAll('select[data-smart]'), enhance);
})(window.JEKCore);
