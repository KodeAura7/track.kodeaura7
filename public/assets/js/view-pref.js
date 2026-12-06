// Runs while the board page is still being parsed, so the remembered Board/List choice is applied
// before anything is painted (no flash of the wrong view). Skipped when the URL names a view (?view=).
(function () {
  'use strict';
  var page = document.currentScript && document.currentScript.parentElement;
  if (!page || page.getAttribute('data-forced-view') === '1') return;
  try {
    var saved = localStorage.getItem('ka7.boardView');
    if (saved === 'board' || saved === 'list') page.setAttribute('data-view', saved);
  } catch (e) { /* storage blocked: keep the default */ }
})();
