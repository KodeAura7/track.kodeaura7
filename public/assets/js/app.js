// Small progressive enhancements. The site works without this file.
(function () {
  'use strict';

  // Show / Hide password button (hidden in HTML until JS is available).
  document.querySelectorAll('[data-toggle-password]').forEach(function (btn) {
    var input = document.getElementById(btn.getAttribute('data-toggle-password'));
    if (!input) return;
    btn.hidden = false;
    btn.addEventListener('click', function () {
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      btn.textContent = show ? 'Hide' : 'Show';
    });
  });

  // Stop double submits: primary button shows a spinner and is disabled after submit.
  document.querySelectorAll('form').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      // Forms handled by fetch (preventDefault in a later listener) manage their own button state.
      var btn = form.querySelector('button[type="submit"].btn-primary');
      if (!btn || btn.disabled) return;
      var text = form.getAttribute('data-loading');
      // Run after the other submit listeners and after the browser has collected the form data.
      setTimeout(function () {
        if (e.defaultPrevented) return;
        if (text) btn.textContent = text;
        btn.classList.add('is-loading');
        btn.disabled = true;
      }, 0);
    });
  });
  // Back/forward cache: restore buttons.
  window.addEventListener('pageshow', function (e) {
    if (!e.persisted) return;
    document.querySelectorAll('.btn.is-loading').forEach(function (b) { b.disabled = false; b.classList.remove('is-loading'); });
  });
})();
