/* Administration › Impression : « Ticket d'essai » compose un reçu inventé avec les réglages affichés sur la ligne, même non enregistrés. */
(function () {
  'use strict';
  document.addEventListener('click', function (event) {
    var button = event.target.closest('[data-print-test]');
    var sample = document.getElementById('print-sample');
    if (!button || !sample || !window.JEK) return;
    var row = button.closest('[data-print-row]');
    var data = JSON.parse(sample.textContent);
    data.print = { format: row.querySelector('[data-print-format]').value, message: row.querySelector('[data-print-message]').value.trim(), site: row.dataset.site, address: '' };
    button.disabled = true;
    window.JEK.documentPreview(data, false)
      .catch(function () { window.JEK.alertError(); })
      .then(function () { button.disabled = false; });
  });
})();
