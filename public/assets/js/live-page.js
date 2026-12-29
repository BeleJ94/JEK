/**
 * Fiche « vivante » : ses formulaires s'enregistrent sans recharger la page.
 *  - la fiche est entourée de [data-live-page] ; un formulaire [data-live] y est envoyé en arrière-plan, après la
 *    fenêtre de confirmation habituelle (app.js) ;
 *  - succès : message discret, puis la fiche est relue du serveur et remplacée sur place — les volets gardent leur
 *    état et les saisies en cours ailleurs sont conservées ; l'événement « live:refreshed » permet aux scripts de la
 *    page de reprendre leurs comportements ;
 *  - [data-live-stay] : écran de saisie qui reste tel quel après l'enregistrement (pas de relecture) ; une réponse
 *    « redirect » mène à une autre page (l'objet de l'écran a été remplacé) ;
 *  - refus (saisie invalide, session expirée, connexion coupée) : alerte, la saisie reste en place.
 */
(function () {
  'use strict';

  var page = document.querySelector('[data-live-page]');
  if (!page) return;
  var slice = function (list) { return Array.prototype.slice.call(list); };
  var busy = false;

  function notify(icon, message, sticky) {
    if (!window.Swal) { if (icon === 'error') window.alert(message); return; }
    if (icon === 'error') { window.Swal.fire({ icon: 'error', text: message, confirmButtonText: 'OK' }); return; }
    if (sticky) { window.Swal.fire({ icon: 'success', text: message, confirmButtonText: 'OK' }); return; }
    window.Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: message, showConfirmButton: false, timer: 4200, timerProgressBar: true });
  }

  /** Message d'un refus du serveur : erreurs de saisie (une par champ), sinon l'erreur générale. */
  function failure(data) {
    var list = [];
    Object.keys((data && data.errors) || {}).forEach(function (key) { list = list.concat(data.errors[key]); });
    return list.length ? list.join(' ') : ((data && data.error) || page.dataset.tError);
  }

  /** Saisies en cours hors du formulaire envoyé : elles sont reportées sur la fiche rafraîchie. */
  function drafts(except) {
    var kept = {};
    slice(page.querySelectorAll('input[name]:not([type=hidden]):not([type=checkbox]):not([type=radio]):not([type=file])')).forEach(function (input) {
      // Un montant va avec sa monnaie, qui n'est pas reportée : il reprend la valeur du serveur.
      if (!except.contains(input) && !input.hasAttribute('data-fx-amount') && input.value !== input.defaultValue) kept[input.name] = input.value;
    });
    return kept;
  }

  /** Repère d'un volet d'une lecture à l'autre : son identifiant, sinon son titre. */
  function foldKey(fold) {
    var summary = fold.querySelector('summary');
    return fold.id || (summary ? summary.textContent.replace(/\s+/g, ' ').trim() : '');
  }

  function refresh(form) {
    var opened = {};
    slice(page.querySelectorAll('details')).forEach(function (fold) { opened[foldKey(fold)] = fold.open; });
    var kept = drafts(form);
    return fetch(window.location.href, { headers: { Accept: 'text/html' }, credentials: 'same-origin' })
      .then(function (response) { return response.text(); })
      .then(function (html) {
        var fresh = new DOMParser().parseFromString(html, 'text/html').querySelector('[data-live-page]');
        if (!fresh) { window.location.reload(); return; }
        page.replaceChildren.apply(page, slice(document.importNode(fresh, true).childNodes));
        slice(page.querySelectorAll('details')).forEach(function (fold) { if (foldKey(fold) in opened) fold.open = opened[foldKey(fold)]; });
        Object.keys(kept).forEach(function (name) {
          var input = slice(page.querySelectorAll('input[name]')).filter(function (el) { return el.name === name && el.type !== 'hidden'; })[0];
          if (input) input.value = kept[name];
        });
        if (window.lucide) window.lucide.createIcons();
        document.dispatchEvent(new CustomEvent('live:refreshed'));
      });
  }

  /** Envoi d'un formulaire de la fiche ; url : adresse d'envoi si elle diffère de celle du formulaire. */
  function send(form, url, submitter) {
    if (busy) return;
    busy = true;
    page.classList.add('is-sending');
    var body = new FormData(form);
    if (submitter && submitter.name) body.append(submitter.name, submitter.value);
    fetch(url || form.getAttribute('action'), {
      method: 'POST', body: body, credentials: 'same-origin',
      headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }
    })
      .then(function (response) { return response.json().catch(function () { return {}; }).then(function (data) { return { ok: response.ok, data: data }; }); })
      .then(function (result) {
        if (!result.ok || !result.data.ok) { notify('error', failure(result.data)); return null; }
        if (result.data.redirect) { window.location.href = result.data.redirect; return null; }
        // Écran de saisie [data-live-stay] : ce qui est affiché est ce qui vient d'être enregistré, rien à relire.
        if (form.hasAttribute('data-live-stay')) { notify('success', result.data.message, result.data.sticky === true); return null; }
        return refresh(form).then(function () {
          notify('success', result.data.message, result.data.sticky === true);
          // Document né de l'enregistrement (facture partielle) : ouvert aussitôt dans la fenêtre d'aperçu.
          var open = result.data.document && page.querySelector('[data-doc-pdf="' + result.data.document + '"]');
          if (open) { open.dataset.fresh = '1'; open.click(); }
        });
      })
      .catch(function () { notify('error', page.dataset.tError); })
      .then(function () { busy = false; page.classList.remove('is-sending'); });
  }
  window.JEKLive = { send: send, notify: notify, page: page };

  // Formulaire sans fenêtre de confirmation (data-no-confirm) : envoyé tel quel. Les autres passent par app.js.
  page.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form.matches || !form.matches('[data-live][data-no-confirm]')) return;
    event.preventDefault();
    send(form, null, event.submitter);
  });
})();
