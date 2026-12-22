/* Import des référentiels : affiche le nom du fichier choisi dans la zone de dépôt. */
(function () {
  'use strict';
  var input = document.querySelector('.im-drop input[type=file]');
  var label = document.querySelector('[data-im-name]');
  if (!input || !label) return;
  input.addEventListener('change', function () {
    if (input.files && input.files[0]) {
      label.textContent = input.files[0].name;
      input.closest('.im-drop').classList.add('is-chosen');
    }
  });
})();
