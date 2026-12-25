/*
 * Réinitialisation des données : un bloc coché coche ceux qu'il entraîne (verrouillés, « inclus automatiquement »),
 * le récapitulatif suit, et le bouton ne s'active qu'avec au moins un bloc, le mot de passe et le mot de confirmation.
 */
(function () {
  'use strict';
  var form = document.querySelector('[data-dr]');
  if (!form) return;
  var requires = JSON.parse(form.dataset.requires || '{}');
  var word = String(form.dataset.tWord || '').toUpperCase();
  var boxes = Array.prototype.slice.call(form.querySelectorAll('[data-dr-block]'));
  var chosen = {};
  boxes.forEach(function (b) { if (b.checked) chosen[b.value] = true; });

  function closure() {
    var set = {};
    var stack = Object.keys(chosen);
    while (stack.length) {
      var k = stack.pop();
      if (set[k]) continue;
      set[k] = true;
      (requires[k] || []).forEach(function (r) { stack.push(r); });
    }
    return set;
  }

  function update() {
    var set = closure();
    var list = form.querySelector('[data-dr-summary]');
    list.innerHTML = '';
    var n = 0;
    var autos = 0;
    boxes.forEach(function (b) {
      var auto = set[b.value] && !chosen[b.value];
      b.checked = !!set[b.value];
      b.disabled = auto;
      var card = b.closest('[data-dr-card]');
      card.classList.toggle('is-on', !!set[b.value]);
      card.classList.toggle('is-auto', auto);
      card.querySelector('.dr-card__auto').hidden = !auto;
      if (set[b.value]) {
        n++;
        if (auto) autos++;
        var li = document.createElement('li');
        li.innerHTML = '<span></span><strong></strong>';
        li.firstChild.textContent = card.querySelector('strong').textContent + (auto ? ' *' : '');
        li.lastChild.textContent = card.querySelector('.dr-card__count').textContent;
        list.appendChild(li);
      }
    });
    form.querySelector('[data-dr-empty]').hidden = n > 0;
    form.querySelector('[data-dr-note]').hidden = autos === 0;
    var ok = n > 0 && form.querySelector('#dr-password').value !== ''
      && form.querySelector('[data-dr-word]').value.trim().toUpperCase() === word;
    form.querySelector('[data-dr-go]').disabled = !ok;
  }

  boxes.forEach(function (b) {
    b.addEventListener('change', function () { if (b.checked) chosen[b.value] = true; else delete chosen[b.value]; update(); });
  });
  form.querySelectorAll('[data-dr-all]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var what = btn.dataset.drAll;
      chosen = {};
      boxes.forEach(function (b) {
        var group = b.closest('[data-dr-group]').dataset.drGroup;
        if (what === 'everything' || (what === 'transactions' && group === 'transactions')) chosen[b.value] = true;
      });
      update();
    });
  });
  // Saisie du mot de passe ou du mot de confirmation seulement : une case cochée passe par son propre « change ».
  form.addEventListener('input', function (e) { if (!e.target.matches('[data-dr-block]')) update(); });
  // Les cases verrouillées (disabled) ne partent pas : on les réactive à l'envoi. Le serveur recalcule de toute façon.
  form.addEventListener('submit', function () { boxes.forEach(function (b) { b.disabled = false; }); });
  update();
})();
