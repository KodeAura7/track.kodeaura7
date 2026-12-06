// "Import from file" on the project board: reads the chosen file in the browser and sends its text to the server.
(function () {
  'use strict';
  var dialog = document.getElementById('import-dialog');
  var btn = document.getElementById('import-btn');
  if (!dialog || !btn || typeof dialog.showModal !== 'function') return;
  btn.hidden = false;

  var file = document.getElementById('import-file');
  var go = document.getElementById('import-go');
  var err = document.getElementById('import-error');
  var form = document.getElementById('import-form');
  var result = document.getElementById('import-result');
  var summary = document.getElementById('import-summary');
  var skippedList = document.getElementById('import-skipped');
  var text = null;
  var xlsx = null; // base64 of an Excel file

  function reset() {
    file.value = ''; text = null; xlsx = null; go.disabled = true; err.hidden = true;
    form.hidden = false; result.hidden = true; skippedList.innerHTML = '';
  }
  function fail(msg) { err.textContent = msg; err.hidden = false; }

  btn.addEventListener('click', function () { reset(); dialog.showModal(); });
  dialog.querySelectorAll('[data-close-dialog]').forEach(function (b) { b.addEventListener('click', function () { dialog.close(); }); });
  document.getElementById('import-done').addEventListener('click', function () { window.location.reload(); });

  file.addEventListener('change', function () {
    err.hidden = true; text = null; xlsx = null; go.disabled = true;
    var f = file.files && file.files[0];
    if (!f) return;
    if (f.size > 1.5 * 1024 * 1024) { fail('That file is too big. Please keep it under 1.5 MB.'); return; }
    var reader = new FileReader();
    if (/\.xlsx$/i.test(f.name)) {
      reader.onload = function () {
        var bytes = new Uint8Array(reader.result), bin = '';
        for (var i = 0; i < bytes.length; i += 8192) bin += String.fromCharCode.apply(null, bytes.subarray(i, i + 8192));
        xlsx = btoa(bin); go.disabled = false;
      };
      reader.onerror = function () { fail("We couldn't read that file."); };
      reader.readAsArrayBuffer(f);
      return;
    }
    reader.onload = function () { text = String(reader.result || ''); go.disabled = text.trim() === ''; if (go.disabled) fail('That file is empty.'); };
    reader.onerror = function () { fail("We couldn't read that file."); };
    reader.readAsText(f);
  });

  go.addEventListener('click', function () {
    if (text === null && xlsx === null) return;
    go.disabled = true; var label = go.textContent; go.textContent = 'Importing...'; err.hidden = true;
    fetch('/api/projects/' + dialog.getAttribute('data-project-id') + '/tasks/import', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': dialog.getAttribute('data-csrf') },
      body: JSON.stringify(xlsx !== null ? { xlsx_base64: xlsx } : { content: text })
    }).then(function (r) { return r.json().catch(function () { return { ok: false, error: 'Something went wrong. Please try again.' }; }); })
      .then(function (d) {
        go.textContent = label;
        if (!d.ok) { go.disabled = false; fail(d.error || 'Something went wrong. Please try again.'); return; }
        form.hidden = true; result.hidden = false;
        var n = d.imported, s = d.skipped.length;
        summary.textContent = n + (n === 1 ? ' task' : ' tasks') + ' imported' + (s ? ', ' + s + ' skipped.' : '.');
        d.skipped.slice(0, 20).forEach(function (x) { var li = document.createElement('li'); li.textContent = 'Row ' + x.row + ': ' + x.reason; skippedList.appendChild(li); });
        if (s > 20) { var more = document.createElement('li'); more.textContent = '...and ' + (s - 20) + ' more.'; skippedList.appendChild(more); }
      })
      .catch(function () { go.textContent = label; go.disabled = false; fail('We could not reach the server. Please try again.'); });
  });
})();
