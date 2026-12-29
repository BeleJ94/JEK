/*
 * Documents PDF d'une vente (facture, bon de livraison, avoir) : le bouton compose le document
 * (JEKExport.invoiceDocDefinition) à partir du contenu fourni par la page et l'ouvre dans la fenêtre d'aperçu, d'où il
 * se télécharge. Le contenu est relu à chaque clic : la fiche se met à jour après une livraison ou un encaissement.
 *  - [data-invoice-pdf] : la facture, contenu dans #invoice-pdf ;
 * Un document qui a un réglage d'impression (data.print : Administration › Impression) s'ouvre avec le choix A4 / ticket ;
 * un document tout juste créé ([data-fresh], ou adresse finissant par #clé) s'imprime d'office si la caisse le demande.
 *  - [data-doc-pdf="clé"] : un bon de livraison ou un avoir, contenu dans #documents-pdf ({ clé: contenu }).
 */
(function () {
  'use strict';
  function read(id) {
    var el = document.getElementById(id);
    return el ? JSON.parse(el.textContent) : null;
  }
  document.addEventListener('click', function (event) {
    var button = event.target.closest('[data-invoice-pdf], [data-doc-pdf]');
    if (!button || !window.JEK || !window.JEKExport) return;
    var data = button.hasAttribute('data-invoice-pdf') ? read('invoice-pdf') : (read('documents-pdf') || {})[button.getAttribute('data-doc-pdf')];
    if (!data) return;
    var fresh = button.dataset.fresh === '1';
    delete button.dataset.fresh;
    button.disabled = true;
    (data.print ? window.JEK.documentPreview(data, fresh && data.print.auto)
      : window.JEK.pdfPreview(data.title, function (logo) { data.logo = logo; return window.JEKExport.invoiceDocDefinition(data, window.JEK.config.accent); }))
      .catch(function () { if (window.Swal) window.Swal.fire({ icon: 'error', text: window.JEK.t('js.error_generic') }); })
      .then(function () { button.disabled = false; });
  });
  // Recette « Vente » : la fiche s'ouvre sur le reçu du paiement.
  var key = window.location.hash.slice(1);
  var born = /^receipt-\d+$/.test(key) && document.querySelector('[data-doc-pdf="' + key + '"]');
  if (born) {
    window.history.replaceState(null, '', window.location.pathname + window.location.search);
    born.dataset.fresh = '1';
    born.click();
  }
})();
