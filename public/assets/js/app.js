/*
 * JEK — comportements d'interface (jQuery, DataTables, SweetAlert2, Lucide).
 * Aucun script inline : configuration et traductions sont lues depuis des blocs JSON.
 */
(function ($, Core, Tables, Exporter) {
  'use strict';

  function readJson(id) {
    var el = document.getElementById(id);
    if (!el) return {};
    try { return JSON.parse(el.textContent); } catch (e) { return {}; }
  }

  var config = readJson('jek-config');
  var t = Core.createTranslator(readJson('jek-i18n'));
  var locale = config.locale || 'fr';
  Core.setCurrency(config.currency);
  Core.setStockCurrency(config.stockCurrency);
  var csrf = $('meta[name="csrf-token"]').attr('content');

  window.JEK = { t: t, locale: locale, config: config };

  // Tous les appels AJAX portent le jeton CSRF et s'identifient comme AJAX (réponses JSON).
  $.ajaxSetup({ headers: { 'X-CSRF-Token': csrf, 'X-Requested-With': 'XMLHttpRequest' } });

  function icons() {
    if (window.lucide) window.lucide.createIcons();
  }

  function alertError(message) {
    return Swal.fire({ icon: 'error', title: t('js.error'), text: message || t('js.error_generic'), confirmButtonColor: Core.COLORS.accent });
  }

  function ajaxError(xhr) {
    var json = xhr && xhr.responseJSON;
    if (json && json.errors) {
      alertError(Object.keys(json.errors).map(function (k) { return json.errors[k]; }).join('\n'));
    } else {
      alertError(json && json.error);
    }
  }

  var loadedScripts = {};
  function loadScript(src) {
    if (!loadedScripts[src]) {
      loadedScripts[src] = new Promise(function (resolve, reject) {
        var s = document.createElement('script');
        s.src = src;
        s.onload = resolve;
        s.onerror = function () { reject(new Error('load ' + src)); };
        document.head.appendChild(s);
      });
    }
    return loadedScripts[src];
  }

  /*
   * Moteur PDF (pdfmake + polices, ~2 Mo) : les deux fichiers se téléchargent EN PARALLÈLE (préchargement), puis
   * s'exécutent dans l'ordre. Le préchargement part dès que la page est au repos s'il y a un bouton PDF, ou au survol
   * d'un tel bouton : au clic, le moteur est le plus souvent déjà là. Le logo des en-têtes se charge en même temps.
   */
  var pdfWarm = false;
  function warmPdf() {
    if (pdfWarm) return;
    pdfWarm = true;
    [config.assets.pdfmake, config.assets.vfs].forEach(function (src) {
      var link = document.createElement('link');
      link.rel = 'preload';
      link.as = 'script';
      link.href = src;
      document.head.appendChild(link);
    });
    loadLogo();
  }
  function loadPdfMake() {
    warmPdf();
    return loadScript(config.assets.pdfmake).then(function () { return loadScript(config.assets.vfs); })
      .then(function () { return window.pdfMake; });
  }
  var PDF_TRIGGERS = '[data-invoice-pdf], [data-doc-pdf], [data-export="pdf"], [data-sheet-export="pdf"], [data-audit-report="pdf"], [data-treasury-report="pdf"], [data-daybook-print], [data-preview-frame]';
  $(document).on('pointerenter focusin touchstart', PDF_TRIGGERS, warmPdf);
  $(function () {
    if (!document.querySelector(PDF_TRIGGERS + ', table[data-row-modal]')) return;
    var idle = window.requestIdleCallback || function (fn) { return setTimeout(fn, 1500); };
    idle(warmPdf, { timeout: 4000 });
  });

  /*
   * Fenêtre d'attente pendant la préparation d'un PDF : document animé et trois étapes (moteur, mise en page,
   * ouverture). Elle s'ouvre au clic et cède la place à l'aperçu. pdfLoader() renvoie { step(n) }.
   */
  function pdfLoader(title, labels) {
    var steps = labels || [t('js.pdf_step_engine'), t('js.pdf_step_layout'), t('js.pdf_step_open')];
    Swal.fire({
      html: '<div class="pdf-loader" role="status" aria-live="polite">'
        + '<div class="pdf-loader__doc" aria-hidden="true"><span></span><span></span><span></span><span></span><i class="pdf-loader__scan"></i></div>'
        + '<p class="pdf-loader__title">' + Core.escapeHtml(t('js.pdf_loading')) + '</p>'
        + (title ? '<p class="pdf-loader__doc-name">' + Core.escapeHtml(title) + '</p>' : '')
        + '<ol class="pdf-loader__steps">' + steps.map(function (s, i) {
          return '<li data-step="' + i + '"' + (i === 0 ? ' class="is-active"' : '') + '><span class="pdf-loader__dot"></span>' + Core.escapeHtml(s) + '</li>';
        }).join('') + '</ol>'
        + '<div class="pdf-loader__bar"><span></span></div></div>',
      width: 380,
      showConfirmButton: false,
      allowOutsideClick: false,
      allowEscapeKey: false,
      customClass: { popup: 'pdf-loader-modal' }
    });
    return {
      step: function (n) {
        var popup = Swal.getPopup();
        if (!popup || !popup.querySelector('.pdf-loader')) return;
        popup.querySelectorAll('[data-step]').forEach(function (li) {
          var i = Number(li.dataset.step);
          li.className = i < n ? 'is-done' : (i === n ? 'is-active' : '');
        });
        popup.querySelector('.pdf-loader__bar span').style.width = Math.round((n + 1) / popup.querySelectorAll('[data-step]').length * 100) + '%';
      }
    };
  }
  // Laisse le navigateur peindre l'étape avant un calcul bloquant (mise en page du PDF).
  function nextFrame() {
    return new Promise(function (resolve) { requestAnimationFrame(function () { setTimeout(resolve, 0); }); });
  }

  /*
   * Aperçu PDF complet avec attente : build(logo) compose le document une fois le moteur prêt.
   * Moteur et logo se chargent en parallèle ; en cas d'erreur la fenêtre d'attente se ferme sur un message.
   */
  function pdfPreview(title, build) {
    var loader = pdfLoader(title);
    return Promise.all([loadLogo(), loadPdfMake()])
      .then(function (r) {
        loader.step(1);
        return nextFrame().then(function () { return Exporter.pdfBlob(r[1], build(r[0])); });
      })
      .then(function (blob) {
        loader.step(2);
        return nextFrame().then(function () { return previewBlob(title, blob); });
      })
      .catch(function (e) { Swal.close(); throw e; });
  }

  /*
   * Aperçu d'un document de vente avec le choix du format : A4 ou ticket de 80 ou 58 mm (data.print.format est proposé).
   * « Imprimer » ouvre l'impression du navigateur sur le document affiché ; autoPrint l'ouvre d'office (paiement enregistré).
   */
  function documentPreview(data, autoPrint) {
    var title = data.title;
    var loader = pdfLoader(title);
    var formats = ['a4', '80', '58'];
    var current = formats.indexOf(data.print.format) === -1 ? 'a4' : data.print.format;
    var engine, blob, url, asked = 0;
    var compose = function (format) {
      return Exporter.pdfBlob(engine, format === 'a4' ? Exporter.invoiceDocDefinition(data, config.accent) : Exporter.ticketDocDefinition(data, Number(format)));
    };
    var label = function (icon, text) { return '<i data-lucide="' + icon + '"></i><span>' + Core.escapeHtml(text) + '</span>'; };
    var print = function () {
      var frame = Swal.getPopup() && Swal.getPopup().querySelector('iframe');
      if (!frame) return;
      frame.contentWindow.focus();
      frame.contentWindow.print();
    };
    var show = function (popup, first) {
      if (url) URL.revokeObjectURL(url);
      url = URL.createObjectURL(blob);
      popup.classList.toggle('is-ticket', current !== 'a4');
      popup.querySelectorAll('[data-print-pick]').forEach(function (b) { b.setAttribute('aria-pressed', String(b.dataset.printPick === current)); });
      var frame = popup.querySelector('iframe');
      if (first && autoPrint) frame.addEventListener('load', function () { setTimeout(print, 300); }, { once: true });
      frame.src = url + '#toolbar=0&view=FitH';
    };
    return Promise.all([loadLogo(), loadPdfMake()])
      .then(function (r) { data.logo = r[0]; engine = r[1]; loader.step(1); return nextFrame(); })
      .then(function () { return compose(current); })
      .then(function (b) { blob = b; loader.step(2); return nextFrame(); })
      .then(function () {
        Swal.fire({
          title: title,
          html: '<div class="print-pick" role="group" aria-label="' + Core.escapeHtml(t('js.print_format')) + '">' + formats.map(function (f) {
            return '<button type="button" class="btn btn--sm" data-print-pick="' + f + '" aria-pressed="false">' + Core.escapeHtml(t({ a4: 'js.print_a4', 80: 'js.print_80', 58: 'js.print_58' }[f])) + '</button>';
          }).join('') + '</div><iframe class="pdf-preview" title="' + Core.escapeHtml(title) + '"></iframe>',
          width: 'min(1100px, 96vw)',
          showCancelButton: true, showDenyButton: true,
          confirmButtonText: label('printer', t('js.print')), denyButtonText: label('download', t('js.download')), cancelButtonText: label('x', t('js.export_close')),
          reverseButtons: true, buttonsStyling: false,
          customClass: { popup: 'pdf-modal', htmlContainer: 'pdf-modal__body', actions: 'doc-actions', confirmButton: 'btn doc-btn doc-btn--print', denyButton: 'btn doc-btn doc-btn--download', cancelButton: 'btn doc-btn doc-btn--close' },
          didOpen: function (popup) {
            icons();
            show(popup, true);
            popup.addEventListener('click', function (e) {
              var pick = e.target.closest('[data-print-pick]');
              if (!pick || pick.dataset.printPick === current) return;
              var turn = ++asked;
              var format = pick.dataset.printPick;
              compose(format).then(function (b) {
                if (turn !== asked || Swal.getPopup() !== popup) return; // un autre format a été demandé, ou la fenêtre est fermée
                current = format;
                blob = b;
                show(popup, false);
              }).catch(function () { alertError(); });
            });
          },
          // La fenêtre reste ouverte après l'impression ou le téléchargement.
          preConfirm: function () { print(); return false; },
          preDeny: function () { Exporter.saveBlob(blob, Core.exportFileName(title, 'pdf')); return false; },
          didDestroy: function () { setTimeout(function () { URL.revokeObjectURL(url); }, 2000); }
        });
      })
      .catch(function (e) { Swal.close(); throw e; });
  }
  window.JEK.documentPreview = documentPreview;

  /** Logo de l'entreprise en data URL (en-tête des PDF), chargé une fois ; null s'il est indisponible. */
  var logoData = null;
  function loadLogo() {
    if (!logoData) {
      logoData = !config.assets.logo ? Promise.resolve(null) : fetch(config.assets.logo)
        .then(function (r) { return r.ok ? r.blob() : Promise.reject(); })
        .then(function (blob) {
          return new Promise(function (resolve) {
            var reader = new FileReader();
            reader.onload = function () { resolve(reader.result); };
            reader.onerror = function () { resolve(null); };
            reader.readAsDataURL(blob);
          });
        })
        .catch(function () { return null; });
    }
    return logoData;
  }

  // ---------------------------------------------------------------- Navigation
  $(document).on('click', '[data-toggle-sidebar]', function () {
    var open = $('#sidebar').toggleClass('is-open').hasClass('is-open');
    $(this).attr('aria-expanded', open ? 'true' : 'false');
  });
  $(document).on('keydown', function (e) {
    if (e.key === 'Escape') $('#sidebar').removeClass('is-open');
  });

  // Menu réductible en icônes (mémorisé sur ce poste)
  function setMini(on) {
    document.body.classList.toggle('sidebar-mini', on);
    $('[data-sidebar-mini]').attr('aria-pressed', on ? 'true' : 'false');
    try { localStorage.setItem('jek.sidebarMini', on ? '1' : '0'); } catch (e) { /* stockage indisponible */ }
  }

  // Menus déroulants de la barre horizontale : un clic ouvre ou ferme, un seul ouvert à la fois ; Échap, un clic
  // ailleurs ou la sortie du focus referment. Flèche bas : premier lien du menu.
  function closeMenus(except) {
    $('[data-hnav].is-open').each(function () {
      if (this === except) return;
      $(this).removeClass('is-open').children('button').attr('aria-expanded', 'false');
    });
  }
  $(document).on('click', '[data-hnav] > button', function () {
    var group = this.parentNode;
    closeMenus(group);
    var open = $(group).toggleClass('is-open').hasClass('is-open');
    this.setAttribute('aria-expanded', open ? 'true' : 'false');
  });
  $(document).on('keydown', '[data-hnav]', function (e) {
    var links = $(this).find('.hnav__menu a');
    var index = links.index(document.activeElement);
    if (e.key === 'Escape') { closeMenus(null); $(this).children('button').trigger('focus'); return; }
    if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
    e.preventDefault();
    if (!$(this).hasClass('is-open')) $(this).children('button').trigger('click');
    links.eq(e.key === 'ArrowDown' ? Math.min(links.length - 1, index + 1) : Math.max(0, index - 1)).trigger('focus');
  });
  $(document).on('click', function (e) { if (!$(e.target).closest('[data-hnav]').length) closeMenus(null); });

  // Barre trop étroite : les dernières entrées passent dans « Plus » au lieu d'être coupées ; un groupe déplacé
  // y apparaît avec son titre puis ses liens. Recalculé à chaque redimensionnement.
  function fitNav() {
    var list = document.querySelector('.hnav__list');
    var more = list && list.querySelector('[data-hnav-more]');
    if (!more) return;
    var items = Array.prototype.filter.call(list.children, function (li) { return li !== more; });
    var menu = more.querySelector('.hnav__menu');
    items.forEach(function (li) { li.hidden = false; });
    more.hidden = true; menu.innerHTML = '';
    if (window.matchMedia('(max-width: 860px)').matches || list.scrollWidth <= list.clientWidth) return;
    more.hidden = false;
    var moved = [];
    for (var i = items.length - 1; i > 0 && list.scrollWidth > list.clientWidth; i--) { items[i].hidden = true; moved.unshift(items[i]); }
    var active = false;
    moved.forEach(function (li) {
      var head = li.querySelector(':scope > .hnav__link');
      if (head && head.tagName === 'A') {
        var a = document.createElement('a');
        a.href = head.getAttribute('href');
        if (head.hasAttribute('aria-current')) { a.setAttribute('aria-current', 'page'); active = true; }
        a.innerHTML = '<span class="hnav__icon">' + (head.querySelector('[data-lucide], svg') || {}).outerHTML + '</span><span class="hnav__label"><strong class="nav__text"></strong></span>';
        a.querySelector('strong').textContent = head.querySelector('.nav__text').textContent;
        var item = document.createElement('li'); item.appendChild(a); menu.appendChild(item);
      } else {
        var title = document.createElement('li'); title.className = 'hnav__menu-title';
        title.textContent = head ? head.textContent.trim() : '';
        menu.appendChild(title);
        li.querySelectorAll('.hnav__menu > li').forEach(function (sub) {
          var copy = sub.cloneNode(true);
          if (copy.querySelector('[aria-current]')) active = true;
          menu.appendChild(copy);
        });
      }
    });
    more.querySelector('.hnav__link').classList.toggle('is-active', active);
  }
  fitNav();
  var fitTimer;
  $(window).on('resize', function () { clearTimeout(fitTimer); fitTimer = setTimeout(fitNav, 80); });
  if (document.fonts && document.fonts.ready) document.fonts.ready.then(fitNav);
  $(document).on('focusin', function (e) { if (!$(e.target).closest('[data-hnav]').length) closeMenus(null); });  $(document).on('click', '[data-sidebar-mini]', function () { setMini(!document.body.classList.contains('sidebar-mini')); });


  // ---------------------------------------------------------------- Confirmation de toute soumission
  /*
   * Avant d'envoyer une saisie : fenêtre sobre avec le titre de l'action et le résumé des champs renseignés
   * (libellé → valeur affichée, pas la valeur technique). « Modifier » revient au formulaire sans rien perdre.
   * Exclus : navigation (connexion, déconnexion, langue), formulaires de recherche (GET),
   * et formulaires marqués data-no-confirm. Les actions de suppression / archivage ont un bouton rouge.
   */
  var NO_CONFIRM = /\/(login|logout|locale|site)$/;
  var DANGER = /\/(delete|archive|end)$/;
  var MAX_ROWS = 12;

  function clean(text) { return String(text || '').replace(/\s+/g, ' ').trim(); }

  /** Libellé lisible d'un champ : son <label> (premier texte), sinon aria-label, placeholder ou titre de colonne. */
  function fieldLabel(el) {
    if (el.type === 'radio') {
      // Groupe de choix : libellé du champ (.label) ou du groupe (aria-label).
      var field = el.closest('.field');
      var group = el.closest('[role=radiogroup], [aria-label]');
      return clean((field && field.querySelector('.label') || {}).textContent)
        || clean(group ? group.getAttribute('aria-label') : '') || el.name;
    }
    var label = el.labels && el.labels[0];
    if (label) {
      if (el.type === 'checkbox') return clean(label.textContent) || el.name;
      // Libellé composé (texte + champ + aide) : on garde le premier texte, sans l'aide ni l'aperçu.
      var part = label.querySelector('span, .label');
      var text = clean(part && !part.contains(el) ? part.textContent : label.childNodes[0] && label.childNodes[0].textContent);
      if (text) return text;
    }
    return clean(el.getAttribute('aria-label') || el.getAttribute('placeholder') || el.title || el.name);
  }

  /** Valeur affichée : texte de l'option, « Oui » pour une case cochée, noms des fichiers… */
  function fieldValue(el) {
    if (el.tagName === 'SELECT') {
      return Array.prototype.filter.call(el.options, function (o) { return o.selected && o.value !== ''; }).map(function (o) { return clean(o.textContent); }).join(', ');
    }
    if (el.type === 'checkbox') return el.checked ? t('js.yes') : '';
    if (el.type === 'radio') return el.checked ? clean((el.closest('label') || {}).textContent || el.value) : '';
    if (el.type === 'file') return Array.prototype.map.call(el.files || [], function (f) { return f.name; }).join(', ');
    if (el.type === 'password') return el.value ? '••••••' : '';
    if (el.type === 'date' && el.value) return Core.formatDate(el.value, locale);
    var v = clean(el.value);
    return v.length > 140 ? v.slice(0, 137) + '…' : v;
  }

  function summaryRows(form) {
    var rows = [];
    Array.prototype.forEach.call(form.elements, function (el) {
      if (!el.name || el.disabled || el.name === '_csrf' || /^(hidden|submit|button|reset)$/.test(el.type) || el.tagName === 'BUTTON' || el.tagName === 'FIELDSET') return;
      if (el.closest('[hidden]') && !el.closest('[data-confirm-parked]')) return; // champ d'une section masquée
      var value = fieldValue(el);
      if (value === '') return;
      rows.push([fieldLabel(el), value]);
    });
    return rows;
  }

  function actionTitle(form, submitter) {
    var text = form.dataset.confirmTitle || (submitter && clean(submitter.textContent || submitter.value || submitter.title || submitter.getAttribute('aria-label')));
    var page = clean($('.page-header h1').first().text());
    return text && page ? text + ' · ' + page : (text || page || t('js.confirm_title'));
  }

  /*
   * Nature de l'action, qui fixe le libellé, la couleur et l'icône du bouton de confirmation :
   * create (nouvel élément), save (modification), activate / deactivate (interrupteurs), danger (suppression…).
   * Déclarable sur le formulaire (data-confirm-kind), sinon déduite de l'adresse et des champs envoyés.
   */
  var KINDS = {
    create: { label: 'js.confirm_create', icon: 'plus', btn: 'btn--primary', back: 'js.confirm_back' },
    save: { label: 'js.confirm_save', icon: 'check', btn: 'btn--primary', back: 'js.confirm_back' },
    apply: { label: 'js.confirm_apply', icon: 'check', btn: 'btn--primary', back: 'js.confirm_cancel' },
    activate: { label: 'js.confirm_activate', icon: 'toggle-right', btn: 'btn--success', back: 'js.confirm_cancel' },
    deactivate: { label: 'js.confirm_deactivate', icon: 'toggle-left', btn: 'btn--warning', back: 'js.confirm_cancel' },
    danger: { label: 'js.confirm_danger', icon: 'trash-2', btn: 'btn--danger', back: 'js.confirm_cancel' }
  };
  function actionKind(form) {
    if (form.dataset.confirmKind && KINDS[form.dataset.confirmKind]) return form.dataset.confirmKind;
    var action = (form.getAttribute('action') || '').split('?')[0];
    if (DANGER.test(action)) return 'danger';
    // Interrupteur (seul champ : is_active) : activation ou désactivation.
    var active = form.querySelector('input[type=hidden][name=is_active]');
    var visible = Array.prototype.some.call(form.elements, function (el) { return el.name && el.name !== '_csrf' && el.type !== 'hidden' && !/^(submit|button)$/.test(el.type); });
    if (active && !visible) return active.value === '1' ? 'activate' : 'deactivate';
    return /\/\d+(\/[a-z-]+)?$/.test(action) ? 'save' : 'create';
  }

  /**
   * Fenêtre de confirmation : résout true (confirmé) ou false (retour au formulaire).
   * options : { title, message, kind, danger, rows, confirmLabel }
   */
  function confirmSubmit(form, options) {
    options = options || {};
    var rows = options.rows || summaryRows(form);
    var kind = options.kind || (options.danger ? 'danger' : (options.danger === false && actionKind(form) === 'danger' ? 'save' : actionKind(form)));
    var k = KINDS[kind];
    var list = rows.slice(0, MAX_ROWS).map(function (r) {
      return '<div><dt>' + Core.escapeHtml(r[0]) + '</dt><dd>' + Core.escapeHtml(r[1]) + '</dd></div>';
    }).join('');
    var more = rows.length > MAX_ROWS ? '<p class="confirm-more">' + Core.escapeHtml(t('js.confirm_more', { n: rows.length - MAX_ROWS })) + '</p>' : '';
    var message = options.message || form.dataset.confirm || '';
    var label = options.confirmLabel || form.dataset.confirmOk || t(k.label);
    return Swal.fire({
      title: options.title || actionTitle(form, options.submitter),
      html: (message ? '<p class="confirm-lead">' + Core.escapeHtml(message) + '</p>' : '')
        + (list ? '<dl class="confirm-summary">' + list + '</dl>' + more : (message ? '' : '<p class="confirm-lead">' + Core.escapeHtml(t('js.confirm_no_fields')) + '</p>')),
      customClass: {
        popup: 'confirm-popup confirm-popup--' + kind,
        actions: 'confirm-actions',
        confirmButton: 'btn ' + k.btn,
        cancelButton: 'btn btn--ghost confirm-back'
      },
      buttonsStyling: false,
      showCancelButton: true,
      confirmButtonText: '<i data-lucide="' + k.icon + '"></i>' + Core.escapeHtml(label),
      cancelButtonText: '<i data-lucide="arrow-left"></i>' + Core.escapeHtml(t(k.back)),
      reverseButtons: true,
      // Action irréversible : le focus est sur « Annuler », Entrée ne supprime pas par mégarde.
      focusConfirm: kind !== 'danger',
      focusCancel: kind === 'danger',
      returnFocus: false,
      didOpen: icons
    }).then(function (res) { return !!res.isConfirmed; });
  }
  window.JEK.loadPdfMake = loadPdfMake;
  window.JEK.loadLogo = loadLogo;
  window.JEK.confirmSubmit = confirmSubmit;
  window.JEK.summaryRows = summaryRows;

  /** Envoi après confirmation, en conservant le bouton utilisé (formulaire à plusieurs boutons d'envoi). */
  function submitConfirmed(form, submitter) {
    // Fiche vivante : envoi en arrière-plan, la fiche se met à jour sur place (live-page.js).
    if (form.hasAttribute('data-live') && window.JEKLive && window.JEKLive.page.contains(form)) {
      $(form).trigger('jek:confirmed');
      window.JEKLive.send(form, null, submitter);
      return;
    }
    if (submitter && submitter.name) {
      $('<input type="hidden">').attr('name', submitter.name).val(submitter.value).appendTo(form);
    }
    form.dataset.confirmed = '1';
    $(form).trigger('jek:confirmed');
    form.submit();
  }

  $(document).on('submit', 'form', function (e) {
    var form = this;
    var method = (form.getAttribute('method') || 'get').toLowerCase();
    if (form.dataset.confirmed === '1' || method !== 'post' || form.hasAttribute('data-no-confirm')
      || NO_CONFIRM.test((form.getAttribute('action') || '').split('?')[0])) return;
    e.preventDefault();
    var submitter = e.originalEvent && e.originalEvent.submitter;
    confirmSubmit(form, { submitter: submitter }).then(function (ok) {
      if (ok) submitConfirmed(form, submitter);
      else $(form).trigger('jek:cancelled');
    });
  });

  // Dialogues de saisie : le contenu vient d'un <template> contenant un formulaire.
  // Le formulaire est mis de côté pendant la confirmation ; « Modifier » le rouvre avec les valeurs saisies.
  var parking = $('<div data-confirm-parked hidden></div>').appendTo(document.body)[0];
  function openFormDialog(content) {
    Swal.fire({
      html: content,
      showCancelButton: true,
      confirmButtonText: t('js.save'),
      cancelButtonText: t('js.cancel'),
      confirmButtonColor: Core.COLORS.accent,
      reverseButtons: true,
      focusConfirm: false,
      didOpen: function (popup) {
        icons();
        var first = popup.querySelector('input:not([type=hidden]), select, textarea');
        if (first) first.focus();
      },
      preConfirm: function () {
        var form = Swal.getHtmlContainer().querySelector('form');
        if (!form.reportValidity()) return false;
        var rows = summaryRows(form);
        var title = clean((Swal.getHtmlContainer().querySelector('.dialog-title, h2, h3') || {}).textContent);
        parking.appendChild(form);
        return { form: form, rows: rows, title: title };
      }
    }).then(function (res) {
      if (!res.isConfirmed || !res.value) return;
      var form = res.value.form;
      confirmSubmit(form, { rows: res.value.rows, title: res.value.title || undefined }).then(function (ok) {
        if (ok) { submitConfirmed(form); return; }
        openFormDialog(form);
      });
    });
  }
  $(document).on('click', '[data-open]', function () {
    var tpl = document.querySelector(this.dataset.open);
    if (tpl) openFormDialog(tpl.innerHTML);
  });

  // Aperçu d'un document du site dans une fenêtre (data-preview-frame="adresse") : « Imprimer » imprime le document
  // affiché, pas la page qui l'entoure ; un lien l'ouvre dans un onglet.
  $(document).on('click', '[data-preview-frame]', function () {
    var title = this.dataset.previewTitle || '';
    var source = this.dataset.previewData; // contenu du document en données, pour en produire le PDF
    var label = function (icon, text) { return '<i data-lucide="' + icon + '"></i><span>' + Core.escapeHtml(text) + '</span>'; };
    Swal.fire({
      title: title,
      html: '<iframe class="pdf-preview doc-preview" src="' + Core.escapeHtml(this.dataset.previewFrame) + '" title="' + Core.escapeHtml(title) + '"></iframe>',
      width: 'min(980px, 96vw)',
      showCancelButton: true,
      showDenyButton: !!source,
      confirmButtonText: label('printer', t('js.print')),
      denyButtonText: label('download', t('js.download')),
      cancelButtonText: label('x', t('js.export_close')),
      reverseButtons: true,
      buttonsStyling: false,
      customClass: { popup: 'pdf-modal', htmlContainer: 'pdf-modal__body', actions: 'doc-actions', confirmButton: 'btn doc-btn doc-btn--print', denyButton: 'btn doc-btn doc-btn--download', cancelButton: 'btn doc-btn doc-btn--close' },
      didOpen: function () { icons(); },
      // La fenêtre reste ouverte après l'impression ou le téléchargement.
      preConfirm: function () {
        var frame = Swal.getPopup().querySelector('iframe');
        frame.contentWindow.focus();
        frame.contentWindow.print();
        return false;
      },
      preDeny: function () {
        var button = Swal.getDenyButton();
        button.disabled = true;
        $.getJSON(source)
          .then(function (data) {
            return Promise.all([loadLogo(), loadPdfMake()]).then(function (r) {
              data.logo = r[0];
              var pdfMake = r[1];
              return Exporter.pdfBlob(pdfMake, data.doc === 'invoice' ? Exporter.invoiceDocDefinition(data, config.accent) : Exporter.contractDocDefinition(data, config.accent)).then(function (blob) { Exporter.saveBlob(blob, data.file); });
            });
          })
          .fail(ajaxError)
          .catch(function () { alertError(); })
          .always(function () { button.disabled = false; });
        return false;
      }
    });
  });

  // Impression de la page (contrat à signer) : la mise en forme d'impression masque les éléments [data-no-print].
  $(document).on('click', '[data-print]', function () { window.print(); });

  // Fenêtre d'information (data-modal="#id-du-template") : fiche en lecture, fermée par la croix, Échap ou un clic à côté.
  $(document).on('keydown', '[data-modal][role="button"]', function (e) {
    if (e.key !== 'Enter' && e.key !== ' ') return;
    e.preventDefault();
    this.click();
  });
  $(document).on('click', '[data-modal]', function () {
    var tpl = document.querySelector(this.dataset.modal);
    if (!tpl) return;
    Swal.fire({
      html: tpl.innerHTML,
      showConfirmButton: false,
      showCloseButton: true,
      width: 440,
      padding: 0,
      customClass: { popup: 'info-modal', htmlContainer: 'info-modal__body' },
      didOpen: function () { icons(); }
    });
  });

  // ---------------------------------------------------------------- DataTables
  function dtLanguage() {
    return {
      processing: t('js.dt.processing'),
      search: t('js.dt.search'),
      lengthMenu: t('js.dt.length'),
      info: t('js.dt.info'),
      infoEmpty: t('js.dt.info_empty'),
      infoFiltered: t('js.dt.info_filtered'),
      zeroRecords: t('js.dt.zero'),
      emptyTable: t('js.dt.empty'),
      loadingRecords: t('js.dt.loading'),
      paginate: { first: '«', last: '»', next: '›', previous: '‹' }
    };
  }

  function filtersFor(name) {
    var form = document.querySelector('form[data-filters-for="' + name + '"]');
    if (!form) return {};
    var entries = [];
    new FormData(form).forEach(function (value, key) { entries.push([key, value]); });
    return Core.filtersFromEntries(entries);
  }

  var tables = {};
  var definitions = Tables.definitions(t, locale, config.base || '');
  var can = config.can || {};
  Object.keys(definitions).forEach(function (name) {
    var def = definitions[name];
    var before = def.columns;
    def.columns = before.filter(function (col) { return !col.perm || can[col.perm]; });
    // Le tri par défaut désigne une colonne par sa position : on la retrouve après le retrait des colonnes non autorisées.
    if (def.order) {
      def.order = def.order.map(function (o) { return [def.columns.indexOf(before[o[0]]), o[1]]; }).filter(function (o) { return o[0] >= 0; });
    }
  });

  // Présentation commune : tableaux compacts, 15 lignes par défaut, recherche + longueur en tête.
  var DT_PAGE = 15;
  var DT_LENGTHS = [15, 25, 50, 100];
  var DT_LAYOUT = { topStart: 'search', topEnd: 'pageLength', bottomStart: 'info', bottomEnd: 'paging' };

  function dtSearchPlaceholder(api) {
    $(api.table().container()).find('.dt-search input').attr('placeholder', t('js.dt.search_placeholder'));
  }

  $('table[data-table]').each(function () {
    var $table = $(this);
    var name = $table.data('table');
    var def = definitions[name];
    if (!def) return;
    var rowLink = $table.data('row-link');

    // data-page-length : tableau court (tableau de bord), sans choix du nombre de lignes.
    var short = Number($table.data('page-length')) || 0;
    // data-hide-columns="a,b" : colonnes inutiles sur cette page (ex. le client sur la fiche du client).
    var hidden = String($table.data('hide-columns') || '').split(',').filter(Boolean);

    $table.addClass('compact');
    tables[name] = $table.DataTable({
      serverSide: true,
      processing: true,
      searchDelay: 350,
      pageLength: short || DT_PAGE,
      lengthMenu: DT_LENGTHS,
      layout: short ? { topStart: 'search', topEnd: null, bottomStart: 'info', bottomEnd: 'paging' } : DT_LAYOUT,
      autoWidth: false,
      order: def.order,
      language: dtLanguage(),
      ajax: {
        url: $table.data('source'),
        data: function (params) { return $.extend(params, filtersFor(name)); },
        error: ajaxError
      },
      columns: def.columns.map(function (col) {
        return {
          data: col.data,
          name: col.data,
          title: col.title,
          orderable: col.orderable !== false,
          visible: hidden.indexOf(col.data) < 0,
          className: col.className || '',
          defaultContent: '',
          render: function (data, type, row) {
            return type === 'display' ? Tables.cellHtml(col, row) : Tables.cellText(col, row);
          }
        };
      }),
      createdRow: function (row, data) {
        if (rowLink) {
          $(row).addClass('row-link').attr('data-href', Core.fillUrl(rowLink, data)).attr('tabindex', '0');
        }
      },
      drawCallback: function () { icons(); },
      initComplete: function () { dtSearchPlaceholder(this.api()); }
    });
  });

  // Tableaux statiques longs (table.table de plus de 15 lignes) : pagination / tri / recherche côté client.
  $('table.table').each(function () {
    var $table = $(this);
    var rows = $table.children('tbody').children('tr').length;
    if (!$table.children('thead').length || rows <= DT_PAGE || $table.is('[data-no-dt]')) return;
    var numeric = [];
    var unsortable = [];
    $table.find('thead th').each(function (i) {
      if ($(this).hasClass('num')) numeric.push(i);
      if (!$.trim($(this).text())) unsortable.push(i);
    });
    $table.addClass('compact').DataTable({
      pageLength: DT_PAGE,
      lengthMenu: DT_LENGTHS,
      layout: DT_LAYOUT,
      autoWidth: false,
      order: [],
      language: dtLanguage(),
      columnDefs: [
        { targets: numeric, className: 'dt-right' },
        { targets: unsortable, orderable: false, searchable: false }
      ],
      initComplete: function () { dtSearchPlaceholder(this.api()); }
    });
  });

  // Barres de filtres : compteur de filtres actifs + réinitialisation.
  function refreshFilterState($form) {
    var n = 0;
    $form.find('[data-filter]').each(function () {
      if (this.type === 'hidden') return;
      if (this.type === 'checkbox' ? this.checked : this.value !== '') n++;
    });
    $form.find('[data-filters-count]').text(n ? t('js.dt.active_filters', { n: n }) : '').prop('hidden', !n);
    $form.find('[data-filters-reset]').prop('hidden', !n);
  }

  $('form.filters').each(function () {
    var $form = $(this);
    if (!$form.find('[data-filter]').length) return;
    $form.addClass('filters--compact').append(
      '<div class="filters__tools">'
      + '<span class="filters__count" data-filters-count hidden></span>'
      + '<button type="button" class="btn btn--sm btn--ghost" data-filters-reset hidden><i data-lucide="rotate-ccw"></i>' + Core.escapeHtml(t('js.dt.reset')) + '</button>'
      + '</div>'
    );
    refreshFilterState($form);
  });
  icons();

  $(document).on('change', 'form.filters [data-filter]', function () { refreshFilterState($(this).closest('form')); });

  $(document).on('click', '[data-filters-reset]', function () {
    var $form = $(this).closest('form');
    $form.find('[data-filter]').each(function () {
      if (this.type === 'checkbox') this.checked = false;
      else if (this.type !== 'hidden') this.value = '';
    });
    refreshFilterState($form);
    var name = $form.data('filters-for');
    if (name && tables[name]) tables[name].ajax.reload();
    else $form.trigger('submit');
  });

  /**
   * Résumé d'une ligne de liste dans une fenêtre : ses colonnes en « libellé : valeur », son état en badge, puis
   * « Voir plus » vers la page complète. Construit à partir de la définition de la table, donc toujours à jour
   * avec ses colonnes ; previewIcon et previewSub (jek-tables.js) précisent l'icône et le sous-titre.
   */
  function previewRow(def, row, href) {
    var columns = def.columns.filter(function (c) { return c.export !== false; });
    var status = columns.filter(function (c) { return c.data === 'status'; })[0];
    var facts = columns.slice(1).filter(function (c) { return c !== status; }).map(function (c) {
      var value = typeof c.html === 'function' ? c.html(row) : Core.escapeHtml(Tables.cellText(c, row));
      return '<div><dt>' + Core.escapeHtml(c.title) + '</dt><dd>' + (value === '' ? '—' : value) + '</dd></div>';
    }).join('');
    var sub = typeof def.previewSub === 'function' ? def.previewSub(row) : '';
    Swal.fire({
      html: '<article class="vcard vcard--row"><header class="vcard__head"><span class="vcard__icon"><i data-lucide="' + (def.previewIcon || 'file-text') + '"></i></span>'
        + '<div><h2 class="vcard__title">' + Core.escapeHtml(Tables.cellText(columns[0], row)) + '</h2>' + (sub ? '<p class="vcard__sub">' + Core.escapeHtml(sub) + '</p>' : '') + '</div>'
        + (status ? (typeof status.html === 'function' ? status.html(row) : '') : '') + '</header>'
        + '<dl class="vcard__facts">' + facts + '</dl>'
        + '<footer class="vcard__actions"><a class="btn btn--primary" href="' + Core.escapeHtml(href) + '">' + Core.escapeHtml(t('js.see_more')) + '<i data-lucide="arrow-right"></i></a></footer></article>',
      showConfirmButton: false, showCloseButton: true, width: 460, padding: 0,
      customClass: { popup: 'info-modal', htmlContainer: 'info-modal__body' },
      didOpen: function (popup) { icons(); var more = popup.querySelector('.vcard__actions a'); if (more) more.focus(); }
    });
  }

  /**
   * Fenêtre de détail d'un élément, avec ses actions : Excel, PDF (fiche à plusieurs sections) et « Voir plus de détails ».
   * spec : { icon, title, sub, badge (HTML), body (HTML), href, sheet: { title, subtitle, sections } | function () → sheet,
   *          wide (bool), onOpen(popup) }.
   */
  function openSheet(spec) {
    var esc = Core.escapeHtml;
    Swal.fire({
      html: '<article class="vcard vcard--row vcard--sheet"><header class="vcard__head"><span class="vcard__icon"><i data-lucide="' + (spec.icon || 'file-text') + '"></i></span>'
        + '<div><h2 class="vcard__title">' + esc(spec.title) + '</h2>' + (spec.sub ? '<p class="vcard__sub">' + esc(spec.sub) + '</p>' : '') + '</div>'
        + (spec.badge || '') + '</header>'
        + '<div class="vcard__body">' + (spec.body || '') + '</div>'
        + '<footer class="vcard__actions">'
        + '<button type="button" class="btn btn--sm" data-sheet-export="excel"><i data-lucide="file-spreadsheet"></i>' + esc(t('js.export_excel')) + '</button>'
        + '<button type="button" class="btn btn--sm" data-sheet-export="pdf"><i data-lucide="file-text"></i>' + esc(t('js.export_pdf')) + '</button>'
        + (spec.href ? '<a class="btn btn--primary btn--sm vcard__more" href="' + esc(spec.href) + '">' + esc(t('js.see_more_details')) + '<i data-lucide="arrow-right"></i></a>' : '')
        + '</footer></article>',
      showConfirmButton: false, showCloseButton: true, width: spec.wide ? 640 : 520, padding: 0,
      customClass: { popup: 'info-modal', htmlContainer: 'info-modal__body' },
      didOpen: function (popup) {
        icons();
        popup.querySelectorAll('[data-sheet-export]').forEach(function (button) {
          button.addEventListener('click', function () { exportSheet(spec, button.dataset.sheetExport, button); });
        });
        if (spec.onOpen) spec.onOpen(popup);
        var more = popup.querySelector('.vcard__more');
        if (more) more.focus();
      }
    });
  }

  function exportSheet(spec, kind, button) {
    var sheet = typeof spec.sheet === 'function' ? spec.sheet() : spec.sheet;
    var meta = {
      company: config.company, accent: config.accent, locale: locale, footer: config.company + ' · ' + config.app,
      subtitle: t('js.export_date', { date: Core.formatDate(new Date().toISOString().slice(0, 10), locale) })
    };
    button.disabled = true;
    var job = kind === 'excel'
      ? loadScript(config.assets.exceljs).then(function () { return Exporter.exportSheetExcel(window.ExcelJS, sheet, meta); })
      // L'aperçu PDF remplace la fenêtre de détail.
      : pdfPreview(sheet.title, function (logo) { meta.logo = logo; return Exporter.sheetDocDefinition(sheet, meta); });
    Promise.resolve(job).catch(function () { alertError(); }).then(function () { button.disabled = false; });
  }

  /** Briques HTML du corps d'une fenêtre de détail (textes échappés ici). */
  var sheetParts = {
    /** Faits : [[libellé, texte]]. */
    facts: function (pairs) {
      return '<dl class="vcard__facts vcard__facts--compact">' + pairs.map(function (p) {
        return '<div><dt>' + Core.escapeHtml(p[0]) + '</dt><dd>' + Core.escapeHtml(p[1]) + '</dd></div>';
      }).join('') + '</dl>';
    },
    /** Chiffres clés : [[libellé, valeur, ton (danger | warning | success | info)]]. */
    tiles: function (tiles) {
      return '<div class="sheet-tiles">' + tiles.map(function (x) {
        return '<div class="sheet-tile' + (x[2] ? ' sheet-tile--' + x[2] : '') + '"><span>' + Core.escapeHtml(x[0]) + '</span><strong>' + Core.escapeHtml(x[1]) + '</strong></div>';
      }).join('') + '</div>';
    },
    /** Petit tableau : en-têtes, lignes de textes, colonnes numériques (alignées à droite). */
    table: function (headers, rows, numeric) {
      var cell = function (tag, text, i) { return '<' + tag + (numeric && numeric[i] ? ' class="num"' : '') + '>' + Core.escapeHtml(text) + '</' + tag + '>'; };
      return '<table class="sheet-table"><thead><tr>' + headers.map(function (h, i) { return cell('th', h, i); }).join('') + '</tr></thead><tbody>'
        + rows.map(function (r) { return '<tr>' + r.map(function (c, i) { return cell('td', c, i); }).join('') + '</tr>'; }).join('') + '</tbody></table>';
    },
    section: function (title, inner) {
      return '<section class="sheet-section"><h3>' + Core.escapeHtml(title) + '</h3>' + inner + '</section>';
    }
  };

  window.JEK.rowModals = window.JEK.rowModals || {};
  window.JEK.openSheet = openSheet;
  window.JEK.sheetParts = sheetParts;
  /** Export direct d'une fiche sans fenêtre (rapport d'audit) : JEK.exportSheet({ sheet }, 'excel' | 'pdf', bouton). */
  window.JEK.exportSheet = exportSheet;

  $(document).on('click keydown', 'tr.row-link', function (e) {
    if (e.type === 'keydown' && e.key !== 'Enter') return;
    if ($(e.target).closest('a, button, input, select').length) return;
    // Listes marquées data-row-modal : le résumé d'abord, la page complète derrière « Voir plus ».
    var $table = $(this).closest('table[data-row-modal]');
    var name = $table.data('table');
    // Une page peut fournir sa propre fenêtre pour une liste (JEK.rowModals[nom](ligne, adresse)).
    if ($table.length && tables[name] && window.JEK.rowModals[name]) {
      window.JEK.rowModals[name](tables[name].row(this).data(), this.dataset.href);
      return;
    }
    if ($table.length && tables[name] && definitions[name]) {
      previewRow(definitions[name], tables[name].row(this).data(), this.dataset.href);
      return;
    }
    window.location.href = this.dataset.href;
  });

  // Filtres : rechargement de la table ou soumission (formulaires GET classiques).
  $(document).on('change', '[data-filter]', function () {
    var form = $(this).closest('form');
    var name = form.data('filters-for');
    if (name && tables[name]) {
      tables[name].ajax.reload();
    } else if (form.length) {
      form.trigger('submit');
    }
  });

  // ---------------------------------------------------------------- Exports
  $(document).on('click', '[data-export]', function () {
    var name = this.dataset.exportTable;
    if (!tables[name] || !definitions[name]) return;
    exportTable(tables[name], definitions[name], $('table[data-table="' + name + '"]').data('source'), this.dataset.exportTitle, this.dataset.export, this);
  });

  /**
   * Filtres appliqués à une liste, en clair : « Statut : Actif », « Zone : Centre »… et la recherche saisie.
   * Repris en tête des exports pour qu'un document dise toujours ce qu'il contient.
   */
  function describeFilters(table) {
    var out = [];
    var name = $(table.table().node()).data('table');
    var form = document.querySelector('form[data-filters-for="' + name + '"]');
    if (form) {
      form.querySelectorAll('[data-filter]').forEach(function (field) {
        if (field.type === 'hidden' || (field.type === 'checkbox' ? !field.checked : field.value === '')) return;
        var label = form.querySelector('label[for="' + field.id + '"]');
        var value = field.tagName === 'SELECT' ? field.selectedOptions[0].textContent.trim()
          : (field.type === 'date' ? Core.formatDate(field.value, locale) : (field.type === 'checkbox' ? '' : field.value));
        out.push((label ? label.textContent.trim() : field.name) + (value !== '' ? ' : ' + value : ''));
      });
    }
    var search = table.search();
    if (search) out.push(t('js.export_search') + ' : ' + search);
    return out;
  }

  /** Rapport à plusieurs tableaux (JEKExport.reportDocDefinition) : PDF en aperçu, ou classeur Excel. filters : filtres en clair. */
  window.JEK.alertError = alertError;
  window.JEK.listFilters = function (name) { return tables[name] ? describeFilters(tables[name]) : []; };
  window.JEK.exportReport = function (report, kind, filters) {
    var meta = {
      company: config.company, accent: config.accent, locale: locale, footer: config.company + ' · ' + config.app, filters: filters,
      subtitle: t('js.export_date', { date: Core.formatDate(new Date().toISOString().slice(0, 10), locale) }) + (report.subtitle ? ' — ' + report.subtitle : ''),
      labels: { filters: t('js.export_filters'), none: t('js.export_no_filter'), summary: t('js.export_summary'), indicator: t('js.export_indicator'), value: t('js.export_value') }
    };
    return kind === 'excel'
      ? loadScript(config.assets.exceljs).then(function () { return Exporter.exportReportExcel(window.ExcelJS, report, meta); })
      : pdfPreview(report.title, function (logo) { meta.logo = logo; return Exporter.reportDocDefinition(report, meta); });
  };

  /** Aperçu d'un PDF dans une fenêtre : le document s'affiche tel qu'il sera enregistré, puis se télécharge sur demande. */
  function previewPdf(pdfMake, title, doc) {
    return Exporter.pdfBlob(pdfMake, doc).then(function (blob) { return previewBlob(title, blob); });
  }
  function previewBlob(title, blob) {
    {
      var url = URL.createObjectURL(blob);
      return Swal.fire({
        title: title,
        html: '<iframe class="pdf-preview" src="' + url + '#toolbar=0&view=FitH" title="' + Core.escapeHtml(title) + '"></iframe>',
        width: 'min(1100px, 96vw)',
        showCancelButton: true,
        confirmButtonText: t('js.export_download'),
        cancelButtonText: t('js.export_close'),
        confirmButtonColor: Core.COLORS.accent,
        reverseButtons: true,
        customClass: { popup: 'pdf-modal', htmlContainer: 'pdf-modal__body' }
      }).then(function (result) {
        if (result.isConfirmed) Exporter.saveBlob(blob, Core.exportFileName(title, 'pdf'));
        setTimeout(function () { URL.revokeObjectURL(url); }, 2000);
      });
    }
  }

  // « Plus de filtres » : les filtres métiers supplémentaires se déplient ; le bouton dit combien sont actifs.
  function refreshMoreFilters(form) {
    var panel = form.querySelector('[data-filters-more]');
    var button = form.querySelector('[data-filters-toggle]');
    if (!panel || !button) return;
    var active = Array.prototype.filter.call(panel.querySelectorAll('[data-filter]'), function (field) {
      return field.type === 'checkbox' ? field.checked : field.value !== '';
    }).length;
    var badge = button.querySelector('[data-filters-more-count]');
    badge.textContent = active || '';
    badge.hidden = !active;
    button.classList.toggle('is-active', active > 0);
    button.setAttribute('aria-expanded', String(!panel.hidden));
  }
  $('form.filters').each(function () {
    var panel = this.querySelector('[data-filters-more]');
    // Ouvert d'emblée si un filtre supplémentaire est déjà renseigné (lien, retour arrière).
    if (panel && Array.prototype.some.call(panel.querySelectorAll('[data-filter]'), function (f) { return f.type === 'checkbox' ? f.checked : f.value !== ''; })) panel.hidden = false;
    refreshMoreFilters(this);
  });
  $(document).on('click', '[data-filters-toggle]', function () {
    var form = this.closest('form');
    var panel = form.querySelector('[data-filters-more]');
    panel.hidden = !panel.hidden;
    refreshMoreFilters(form);
  });
  $(document).on('change', 'form.filters [data-filter]', function () { refreshMoreFilters(this.closest('form')); });
  $(document).on('click', '[data-filters-reset]', function () { var form = this.closest('form'); setTimeout(function () { refreshMoreFilters(form); }, 0); });

  /** Export Excel / PDF de toutes les lignes correspondant aux filtres et au tri courants d'une DataTable. */
  function exportTable(table, def, source, title, kind, button) {
    var params = $.extend(table.ajax.params(), { start: 0, length: -1, draw: 0 });
    button.disabled = true;

    $.getJSON(source, params)
      .then(function (json) {
        // Colonnes d'interface (cases de sélection…) exclues des exports.
        var data = Exporter.tableData(def.columns.filter(function (c) { return c.export !== false; }), json.data || [], locale);
        var meta = {
          // Valeurs du stock dans une autre monnaie que le dollar : le taux utilisé figure sur le document.
          subtitle: t('js.export_meta', { count: json.recordsFiltered, date: Core.formatDate(new Date().toISOString().slice(0, 10), locale) })
            + (config.stockCurrency && config.stockCurrency.note && def.columns.some(function (c) { return c.xl && c.xl.type === 'stock'; }) ? ' · ' + config.stockCurrency.note : ''),
          company: config.company, accent: config.accent, locale: locale,
          filters: describeFilters(table),
          labels: { filters: t('js.export_filters'), none: t('js.export_no_filter'), total: t('js.export_total'),
            summary: t('js.export_summary'), detail: t('js.export_detail'), indicator: t('js.export_indicator'), value: t('js.export_value') },
          footer: config.company + ' · ' + config.app
        };
        // Résumé : les totaux affichés au-dessus de la liste ([data-report-totals]), recalculés pour ces filtres.
        var zone = document.querySelector('[data-report-totals="' + $(table.table().node()).data('table') + '"]');
        if (zone && json.totals) {
          meta.summary = Array.prototype.map.call(zone.querySelectorAll('[data-report-total]'), function (el) {
            var label = el.parentElement.querySelector('dt, .kpi__label');
            var value = json.totals[el.dataset.reportTotal];
            return value === undefined ? null : [label ? label.textContent.trim() : el.dataset.reportTotal, String(value)];
          }).filter(Boolean);
        }
        if (json.recordsFiltered > json.data.length) {
          meta.subtitle += ' — ' + t('js.export_truncated', { count: json.data.length });
        }
        if (kind === 'excel') {
          return loadScript(config.assets.exceljs).then(function () { return Exporter.exportExcel(window.ExcelJS, title, data, meta); });
        }
        return pdfPreview(title, function (logo) { meta.logo = logo; return Exporter.listDocDefinition(title, data, meta); });
      })
      .fail(ajaxError)
      .catch(function () { alertError(); })
      .always(function () { button.disabled = false; });
  }

  // ---------------------------------------------------------------- Fenêtre de détail (KPI, graphiques, notifications)
  // Spécification : { table, source, title, params, page, row, chips: [{label, params}] }
  var drillState = null;

  function closeDrill() {
    if (!drillState) return;
    drillState.table.destroy();
    drillState.$root.remove();
    $('body').removeClass('has-drill');
    if (drillState.opener) drillState.opener.focus();
    drillState = null;
  }

  function openDrill(spec, opener) {
    var def = definitions[spec.table];
    if (!def) return;
    closeDrill();
    var esc = Core.escapeHtml;
    var chips = (spec.chips || []).map(function (c, i) {
      return '<button type="button" class="chip-btn" data-drill-chip="' + i + '" aria-pressed="' + (i === 0 ? 'true' : 'false') + '">' + esc(c.label) + '</button>';
    }).join('');
    var html = '<div class="drill" role="dialog" aria-modal="true" aria-labelledby="drill-title">'
      + '<div class="drill__backdrop" data-drill-close></div>'
      + '<div class="drill__panel" tabindex="-1">'
      + '<header class="drill__head">'
      + '<div class="drill__title"><h2 id="drill-title">' + esc(spec.title) + '</h2><span class="drill__count" data-drill-count>…</span></div>'
      + '<div class="drill__actions">'
      + '<button type="button" class="btn btn--sm" data-drill-export="excel"><i data-lucide="file-spreadsheet"></i>Excel</button>'
      + '<button type="button" class="btn btn--sm" data-drill-export="pdf"><i data-lucide="file-text"></i>PDF</button>'
      + (spec.page ? '<a class="btn btn--sm btn--ghost" href="' + esc(spec.page) + '" title="' + esc(t('js.open_list')) + '"><i data-lucide="external-link"></i><span class="drill__hide-sm">' + esc(t('js.open_list')) + '</span></a>' : '')
      + '<button type="button" class="icon-btn icon-btn--lg" data-drill-close aria-label="' + esc(t('js.close')) + '"><i data-lucide="x"></i></button>'
      + '</div></header>'
      + (chips ? '<div class="drill__filters"><div class="chips">' + chips + '</div></div>' : '')
      + '<div class="drill__body"><table class="display compact drill__table" style="width:100%"></table></div>'
      + '</div></div>';
    var $root = $(html).appendTo('body');
    $('body').addClass('has-drill');
    icons();

    var state = { $root: $root, spec: spec, def: def, chip: (spec.chips && spec.chips[0]) ? spec.chips[0].params : {}, opener: opener || null };
    state.table = $root.find('table').DataTable({
      serverSide: true,
      processing: true,
      searchDelay: 300,
      pageLength: DT_PAGE,
      lengthMenu: DT_LENGTHS,
      order: def.order,
      language: dtLanguage(),
      layout: DT_LAYOUT,
      ajax: {
        url: spec.source,
        data: function (p) {
          return $.extend(p, spec.params, state.chip);
        },
        error: ajaxError
      },
      columns: def.columns.map(function (col) {
        return {
          data: col.data, name: col.data, title: col.title, orderable: col.orderable !== false,
          className: col.className || '', defaultContent: '',
          render: function (data, type, row) { return type === 'display' ? Tables.cellHtml(col, row) : Tables.cellText(col, row); }
        };
      }),
      createdRow: function (row, data) {
        if (spec.row) $(row).addClass('row-link').attr('data-href', Core.fillUrl(spec.row, data)).attr('tabindex', '0');
      },
      drawCallback: function () {
        var info = this.api().page.info();
        $root.find('[data-drill-count]').text(t('js.rows_count', { n: Core.formatNumber(info.recordsDisplay, locale, 0) }));
      },
      initComplete: function () { $root.find('.dt-search input').attr('placeholder', t('js.search_in')).trigger('focus'); }
    });
    drillState = state;

    $root.on('click', '[data-drill-close]', closeDrill);
    $root.on('click', '[data-drill-chip]', function () {
      var chip = spec.chips[Number(this.dataset.drillChip)];
      state.chip = chip ? chip.params : {};
      $root.find('[data-drill-chip]').attr('aria-pressed', 'false');
      $(this).attr('aria-pressed', 'true');
      state.table.ajax.reload();
    });
    $root.on('click', '[data-drill-export]', function () {
      var suffix = $root.find('[data-drill-chip][aria-pressed="true"]').text();
      var title = spec.title + (suffix && suffix !== t('js.all') ? ' — ' + suffix : '');
      exportTable(state.table, def, spec.source, title, this.dataset.drillExport, this);
    });
  }

  window.JEK.drill = openDrill;
  window.JEK.previewPdf = previewPdf;
  window.JEK.pdfPreview = pdfPreview;
  window.JEK.pdfLoader = pdfLoader;

  // Fenêtres de saisie <dialog> sur toutes les pages : [data-dialog-open="id"] ouvre, [data-dialog-close] ferme.
  $(document).on('click', '[data-dialog-open]', function () {
    var dlg = document.getElementById(this.dataset.dialogOpen);
    if (!dlg || dlg.open) return;
    dlg.showModal();
    if (window.lucide) window.lucide.createIcons();
  });
  $(document).on('click', '[data-dialog-close]', function () {
    var dlg = this.closest('dialog');
    if (dlg && dlg.open) dlg.close();
  });
  // Un aperçu PDF demandé depuis une fenêtre <dialog> s'ouvre devant : la fenêtre se ferme d'abord.
  document.addEventListener('click', function (e) {
    var trigger = e.target.closest && e.target.closest('dialog [data-doc-pdf], dialog [data-invoice-pdf], dialog [data-file-preview]');
    if (trigger) trigger.closest('dialog').close();
  }, true);
  // Zone de dépôt d'un fichier (label.rs-drop) : affiche le nom du fichier choisi.
  $(document).on('change', '.rs-drop input[type=file]', function () {
    var label = this.parentElement.querySelector('[data-drop-label]');
    if (label && this.files[0]) { label.textContent = this.files[0].name; this.parentElement.classList.add('is-filled'); }
  });

  /*
   * Aperçu d'un fichier déposé (bon signé : PDF ou photo) dans la fenêtre d'aperçu, au lieu d'un nouvel onglet :
   * <a href="…/signed" data-file-preview data-file-name="bon.pdf" data-file-title="…">. Le fichier est lu une fois
   * (blob), affiché en cadre (PDF) ou en image, et se télécharge sous son nom d'origine. Ctrl/Cmd-clic garde l'onglet.
   */
  $(document).on('click', 'a[data-file-preview]', function (e) {
    if (e.ctrlKey || e.metaKey || e.shiftKey || e.button === 1) return;
    e.preventDefault();
    var link = this;
    var title = link.dataset.fileTitle || link.textContent.trim();
    var name = link.dataset.fileName || 'document';
    var loader = pdfLoader(title, [t('js.file_step_fetch'), t('js.pdf_step_open')]);
    fetch(link.href, { credentials: 'same-origin' })
      .then(function (r) { return r.ok ? r.blob() : Promise.reject(new Error(String(r.status))); })
      .then(function (blob) {
        loader.step(1);
        var url = URL.createObjectURL(blob);
        var image = /^image\//.test(blob.type);
        return nextFrame().then(function () {
          return Swal.fire({
            title: title,
            html: image
              ? '<div class="file-preview"><img src="' + url + '" alt="' + Core.escapeHtml(name) + '"></div>'
              : '<iframe class="pdf-preview" src="' + url + '#view=FitH" title="' + Core.escapeHtml(title) + '"></iframe>',
            width: 'min(1100px, 96vw)',
            showCancelButton: true,
            confirmButtonText: t('js.export_download'),
            cancelButtonText: t('js.export_close'),
            confirmButtonColor: Core.COLORS.accent,
            reverseButtons: true,
            customClass: { popup: 'pdf-modal', htmlContainer: 'pdf-modal__body' }
          }).then(function (result) {
            if (result.isConfirmed) Exporter.saveBlob(blob, name);
            setTimeout(function () { URL.revokeObjectURL(url); }, 2000);
          });
        });
      })
      .catch(function () { Swal.close(); alertError(); });
  });
  $(document).on('click', '[data-drill]', function (e) {
    e.preventDefault();
    var spec;
    try { spec = JSON.parse(this.dataset.drill); } catch (err) { return; }
    openDrill(spec, this);
  });
  $(document).on('keydown', function (e) {
    if (e.key === 'Escape' && drillState && !Swal.isVisible()) closeDrill();
  });

  // ---------------------------------------------------------------- Notifications (cloche) et pastilles du menu
  /*
   * - Couleur selon la gravité : rouge = bloquant (bad), orange = à prévoir (warn), gris = information (info).
   * - « Nouveau » : compteur en hausse depuis la dernière consultation (mémorisé par utilisateur, dans ce navigateur).
   * - Actualisation chaque minute (en pause onglet masqué) ; toast discret quand un point bloquant augmente.
   * - Panneau groupé : À traiter maintenant / À prévoir / Information.
   */
  $('[data-notifications]').each(function () {
    var $root = $(this);
    var $panel = $root.find('[data-notif-panel]');
    var $list = $root.find('[data-notif-list]');
    var $badge = $root.find('[data-notif-badge]');
    var RANK = { bad: 3, warn: 2, info: 1 };
    var GROUPS = [['bad', 'js.notif_group_bad'], ['warn', 'js.notif_group_warn'], ['info', 'js.notif_group_info']];
    var storeKey = 'bac.notif.seen.' + ($root.data('user') || '0');
    var items = [];
    var previous = null; // compteurs de l'actualisation précédente (toasts)

    function readSeen() { try { return JSON.parse(localStorage.getItem(storeKey) || '{}'); } catch (e) { return {}; } }
    function writeSeen(map) { try { localStorage.setItem(storeKey, JSON.stringify(map)); } catch (e) { /* stockage indisponible */ } }
    function isNew(it, seen) { return (seen[it.key] || 0) < it.count; }

    function navBadges(counts, levels) {
      $('[data-nav-badge]').each(function () {
        var keys = this.dataset.navBadge.split(' ');
        var total = keys.reduce(function (sum, key) { return sum + (counts[key] || 0); }, 0);
        var level = keys.reduce(function (best, key) { return counts[key] && RANK[levels[key]] > RANK[best] ? levels[key] : best; }, 'info');
        this.hidden = total === 0;
        this.textContent = total > 99 ? '99+' : String(total);
        this.className = 'nav__badge nav__badge--' + level;
        this.title = { bad: t('js.notif_level_bad'), warn: t('js.notif_level_warn'), info: t('js.notif_level_info') }[level];
      });
    }

    function render(json) {
      items = json.items || [];
      var seen = readSeen();
      var counts = {};
      var levels = {};
      items.forEach(function (it) { counts[it.key] = it.count; levels[it.key] = it.level; });
      navBadges(counts, levels);

      // Cloche : nombre de nouveautés ; sinon un point de la gravité la plus haute s'il reste des points ouverts.
      var fresh = items.filter(function (it) { return isNew(it, seen); });
      var top = items.reduce(function (best, it) { return RANK[it.level] > RANK[best] ? it.level : best; }, 'info');
      $badge.prop('hidden', !items.length)
        .text(fresh.length ? (fresh.length > 9 ? '9+' : fresh.length) : '')
        .attr('class', 'notif__badge notif__badge--' + top + (fresh.length ? '' : ' notif__badge--dot'));
      $root.toggleClass('has-items', items.length > 0);
      $root.find('[data-notif-scope]').text(' · ' + $root.data('scope'));

      if (!items.length) {
        $list.html('<p class="notif__empty"><i data-lucide="check-circle-2"></i>' + Core.escapeHtml(t('js.notif_none')) + '</p>');
      } else {
        $list.html(GROUPS.map(function (g) {
          var group = items.map(function (it, i) { return [it, i]; }).filter(function (p) { return p[0].level === g[0]; });
          if (!group.length) return '';
          return '<section class="notif__group notif__group--' + g[0] + '"><h3>' + Core.escapeHtml(t(g[1])) + '<span>' + group.length + '</span></h3><ul>'
            + group.map(function (p) {
              var it = p[0];
              return '<li><button type="button" class="notif__item notif__item--' + it.level + (isNew(it, seen) ? ' is-new' : '') + '" data-notif-item="' + p[1] + '">'
                + '<span class="notif__icon"><i data-lucide="' + Core.escapeHtml(it.icon) + '"></i></span>'
                + '<span class="notif__label">' + Core.escapeHtml(it.label) + (isNew(it, seen) ? '<em>' + Core.escapeHtml(t('js.notif_new')) + '</em>' : '') + '</span>'
                + '<i data-lucide="chevron-right" class="notif__chev"></i></button></li>';
            }).join('') + '</ul></section>';
        }).join(''));
      }
      icons();

      // Toast : point bloquant apparu ou en hausse depuis la dernière actualisation (pas au chargement de la page).
      if (previous) {
        var rising = items.filter(function (it) { return it.level === 'bad' && it.count > (previous[it.key] || 0); });
        // Une seule fenêtre SweetAlert à la fois : jamais de toast par-dessus une saisie ou une confirmation en cours.
        if (rising.length && Swal.isVisible()) return;
        if (rising.length) {
          toast.fire({
            icon: 'warning',
            title: rising[0].label + (rising.length > 1 ? ' (+' + (rising.length - 1) + ')' : ''),
            text: t('js.notif_toast_hint'),
            timer: 7000,
            didOpen: function (el) {
              el.style.cursor = 'pointer';
              el.addEventListener('click', function () { Swal.close(); openPanel(); });
            }
          });
        }
      }
      previous = counts;
    }

    function load() { return $.getJSON($root.data('url')).then(render); }
    function markSeen() {
      var map = {};
      items.forEach(function (it) { map[it.key] = it.count; });
      writeSeen(map);
      render({ items: items });
    }
    function openPanel() {
      $panel.prop('hidden', false);
      $root.find('[data-notif-toggle]').attr('aria-expanded', 'true');
    }

    setTimeout(load, 400);
    setInterval(function () { if (!document.hidden) load(); }, 60000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) load(); });

    $root.on('click', '[data-notif-toggle]', function (e) {
      e.stopPropagation();
      var open = $panel.prop('hidden');
      $panel.prop('hidden', !open);
      $(this).attr('aria-expanded', open ? 'true' : 'false');
      if (open) load();
      // Fermeture du panneau : ce qui a été vu n'est plus « nouveau ».
      else markSeen();
    });
    $root.on('click', '[data-notif-seen]', function (e) { e.stopPropagation(); markSeen(); });
    $root.on('click', '[data-notif-item]', function () {
      var it = items[Number(this.dataset.notifItem)];
      var seen = readSeen();
      seen[it.key] = it.count;
      writeSeen(seen);
      $panel.prop('hidden', true);
      render({ items: items });
      if (it.drill) openDrill(it.drill, $root.find('[data-notif-toggle]')[0]);
      else if (it.link) window.location.href = it.link;
    });
    $(document).on('click', function (e) {
      if (!$panel.prop('hidden') && !$(e.target).closest('[data-notifications]').length) {
        $panel.prop('hidden', true);
        markSeen();
      }
    });
    $(document).on('keydown', function (e) {
      if (e.key === 'Escape' && !$panel.prop('hidden')) { $panel.prop('hidden', true); markSeen(); }
    });
  });

  // ---------------------------------------------------------------- Notifications discrètes
  var toast = Swal.mixin({ toast: true, position: 'top-end', showConfirmButton: false, timer: 2600, timerProgressBar: true });

  // ---------------------------------------------------------------- Recherche instantanée dans un tableau simple
  $(document).on('input', '[data-table-search]', function () {
    var q = this.value.trim().toLowerCase();
    $(this.dataset.tableSearch).find('tbody tr').each(function () {
      this.hidden = q !== '' && this.textContent.toLowerCase().indexOf(q) === -1;
    });
  });

  // ---------------------------------------------------------------- Indicateurs cliquables → filtre du tableau
  $(document).on('click', '[data-set-filter]', function () {
    var $select = $('form.filters [name="' + this.dataset.setFilter + '"]').first();
    $select.val(this.dataset.value).trigger('change');
    // Le tableau de la même carte que le filtre (une page peut en avoir plusieurs), sinon le premier de la page.
    var card = $select.closest('.card')[0];
    var table = (card && card.querySelector('table[data-table]')) || document.querySelector('.card table[data-table]');
    if (table) table.scrollIntoView({ behavior: 'smooth', block: 'start' });
  });

  // ---------------------------------------------------------------- Impression et envoi automatique des sélecteurs
  $(document).on('click', '[data-print]', function () { window.print(); });
  $(document).on('change', 'select[data-autosubmit], input[data-autosubmit]', function () { this.form.submit(); });

  // ---------------------------------------------------------------- Zones de texte extensibles (Ctrl+Entrée pour envoyer)
  $(document).on('input', 'textarea[data-autogrow]', function () {
    this.style.height = 'auto';
    this.style.height = Math.min(this.scrollHeight + 2, 320) + 'px';
  });
  $(document).on('keydown', 'textarea[data-autogrow]', function (e) {
    if (e.key === 'Enter' && (e.ctrlKey || e.metaKey) && this.value.trim()) {
      e.preventDefault();
      $(this).closest('form').trigger('submit');
    }
  });

  // ---------------------------------------------------------------- Menus « … »
  $(document).on('click', '[data-menu-toggle]', function (e) {
    e.stopPropagation();
    var $list = $(this).siblings('.menu__list');
    var open = $list.prop('hidden');
    $('.menu__list').prop('hidden', true);
    $('[data-menu-toggle]').attr('aria-expanded', 'false');
    $list.prop('hidden', !open);
    $(this).attr('aria-expanded', open ? 'true' : 'false');
  });
  $(document).on('click', function () { $('.menu__list').prop('hidden', true); $('[data-menu-toggle]').attr('aria-expanded', 'false'); });
  $(document).on('keydown', function (e) { if (e.key === 'Escape') $('.menu__list').prop('hidden', true); });

  // ---------------------------------------------------------------- Curseurs : valeur affichée, champ envoyé seulement si touché
  $(document).on('input', '[data-range]', function () {
    if (this.dataset.name && !this.name) this.name = this.dataset.name;
    $('[data-range-output="#' + this.id + '"]').text(this.value + ' %');
  });

  // ---------------------------------------------------------------- Visionneuse photo
  $(document).on('click', '[data-lightbox]', function () {
    Swal.fire({
      imageUrl: this.dataset.lightbox,
      imageAlt: this.dataset.caption || '',
      text: this.dataset.caption || '',
      showConfirmButton: false,
      showCloseButton: true,
      width: 'min(1100px, 96vw)',
      padding: '0.75rem',
      customClass: { popup: 'lightbox' }
    });
  });

  // ---------------------------------------------------------------- Photos : compression dans le navigateur puis envoi
  function compressImage(file, maxSide, quality) {
    return new Promise(function (resolve) {
      if (!/^image\/(jpeg|png|webp)$/.test(file.type)) { resolve(file); return; }
      var img = new Image();
      var url = URL.createObjectURL(file);
      img.onload = function () {
        var scale = Math.min(1, maxSide / Math.max(img.width, img.height));
        if (scale === 1 && file.size < 1.5 * 1024 * 1024) { URL.revokeObjectURL(url); resolve(file); return; }
        var canvas = document.createElement('canvas');
        canvas.width = Math.round(img.width * scale);
        canvas.height = Math.round(img.height * scale);
        canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
        URL.revokeObjectURL(url);
        canvas.toBlob(function (blob) {
          resolve(blob ? new File([blob], file.name.replace(/\.\w+$/, '') + '.jpg', { type: 'image/jpeg' }) : file);
        }, 'image/jpeg', quality);
      };
      img.onerror = function () { URL.revokeObjectURL(url); resolve(file); };
      img.src = url;
    });
  }
  function uploadPhotos(url, files) {
    files = Array.prototype.filter.call(files, function (f) { return /^image\//.test(f.type); });
    if (!files.length) return;
    // Confirmation : photos qui vont être ajoutées (nom, poids).
    var rows = files.map(function (f, i) { return [t('js.photo_n', { n: i + 1 }), f.name + ' · ' + Core.formatNumber(f.size / 1048576, locale, 1) + ' Mo']; });
    confirmSubmit(document.createElement('form'), { title: t('js.photos_confirm', { n: files.length }), rows: rows, kind: 'create', confirmLabel: t('js.photos_send') }).then(function (ok) {
      if (ok) sendPhotos(url, files);
    });
  }
  function sendPhotos(url, files) {
    Swal.fire({ title: t('js.uploading', { n: files.length }), allowOutsideClick: false, didOpen: function () { Swal.showLoading(); } });
    files.reduce(function (chain, file) {
      return chain.then(function () {
        return compressImage(file, 1600, 0.82).then(function (blob) {
          var data = new FormData();
          data.append('photo', blob, blob.name || file.name);
          data.append('_csrf', csrf);
          return $.ajax({ url: url, method: 'POST', data: data, processData: false, contentType: false });
        });
      });
    }, Promise.resolve()).then(function () {
      window.location.reload();
    }).catch(function (xhr) { Swal.close(); ajaxError(xhr); });
  }
  $(document).on('change', '[data-photo-upload] input[type=file]', function () {
    uploadPhotos($(this).closest('[data-photo-upload]').data('url'), this.files);
    this.value = '';
  });
  $('[data-photo-drop]').each(function () {
    var $zone = $(this);
    var url = $('[data-photo-upload]').data('url');
    if (!url) return;
    $zone.on('dragover', function (e) { e.preventDefault(); $zone.addClass('is-dragover'); })
      .on('dragleave drop', function () { $zone.removeClass('is-dragover'); })
      .on('drop', function (e) { e.preventDefault(); uploadPhotos(url, e.originalEvent.dataTransfer.files); });
  });

  // Afficher / masquer un mot de passe
  $(document).on('click', '[data-toggle-password]', function () {
    var $btn = $(this);
    var input = document.getElementById($btn.data('toggle-password'));
    if (!input) return;
    var show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    $btn.attr({ 'aria-pressed': String(show), 'aria-label': $btn.data(show ? 'label-hide' : 'label-show') });
    $btn.html('<i data-lucide="' + (show ? 'eye-off' : 'eye') + '"></i>');
    icons();
    input.focus();
  });

  icons();
})(window.jQuery, window.JEKCore, window.JEKTables, window.JEKExport);

// Case « Afficher les mots de passe » : bascule les champs mot de passe du même formulaire.
document.addEventListener('change', function (e) {
  var box = e.target.closest && e.target.closest('[data-show-passwords]');
  if (!box) return;
  box.form.querySelectorAll('input[name*="password"]').forEach(function (i) { i.type = box.checked ? 'text' : 'password'; });
});
