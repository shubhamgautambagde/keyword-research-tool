// Progressive enhancement: confirm destructive submits, select-all, copy selected.
document.addEventListener('submit', function (ev) {
  var msg = ev.target.getAttribute && ev.target.getAttribute('data-confirm');
  if (msg && !window.confirm(msg)) ev.preventDefault();
});
document.addEventListener('change', function (ev) {
  if (ev.target.matches && ev.target.matches('[data-select-all]')) {
    var form = ev.target.closest('form');
    if (!form) return;
    form.querySelectorAll('input[name="ids[]"]').forEach(function (cb) { cb.checked = ev.target.checked; });
  }
});
document.addEventListener('click', function (ev) {
  if (!(ev.target.matches && ev.target.matches('[data-copy-selected]'))) return;
  var form = ev.target.closest('form');
  var words = [];
  if (form) form.querySelectorAll('input[name="ids[]"]:checked').forEach(function (cb) {
    words.push(cb.getAttribute('data-kw') || '');
  });
  if (!words.length) { window.alert('Select at least one keyword first.'); return; }
  var text = words.join('\n');
  if (navigator.clipboard && navigator.clipboard.writeText) {
    navigator.clipboard.writeText(text).then(function () {
      ev.target.textContent = 'Copied ' + words.length + ' keywords';
    });
  } else {
    window.prompt('Copy selected keywords:', text);
  }
});
