/* Bezares Analytics: panel (sin dependencias). Mostrar contraseña, copiar código, filtros que se aplican solos,
   confirmar antes de borrar y «Ahora en la web» cada 30 s mientras la página está a la vista. */
(function () {
  'use strict';
  document.documentElement.classList.remove('no-js');
  document.documentElement.classList.add('js');

  document.addEventListener('click', function (e) {
    var copy = e.target.closest && e.target.closest('[data-copy]');
    if (copy) {
      var src = document.getElementById(copy.getAttribute('data-copy')), label = copy.dataset.label || (copy.dataset.label = copy.textContent);
      var note = function (t) { copy.textContent = t; setTimeout(function () { copy.textContent = label; }, 2500); };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(src.value).then(function () { note('✓ Copiado'); }, function () { src.select(); note('Pulsa Ctrl+C'); });
      } else { src.select(); note(document.execCommand('copy') ? '✓ Copiado' : 'Pulsa Ctrl+C'); }
      return;
    }
    var btn = e.target.closest && e.target.closest('.pw-toggle');
    if (!btn) return;
    var input = document.getElementById(btn.getAttribute('data-target'));
    if (!input) return;
    var show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    btn.textContent = show ? 'Ocultar' : 'Mostrar';
    btn.setAttribute('aria-pressed', show ? 'true' : 'false');
    btn.setAttribute('aria-label', show ? 'Ocultar contraseña' : 'Mostrar contraseña');
    input.focus();
  });

  // Periodo y robots: al cambiar se aplica (salvo «Personalizado», que espera a las fechas)
  document.addEventListener('change', function (e) {
    var el = e.target;
    if (!el.matches || !el.matches('[data-autosubmit]')) return;
    if (el.tagName === 'SELECT' && el.value === 'custom') return;
    if (el.form) el.form.submit();
  });

  document.addEventListener('submit', function (e) {
    var msg = e.target.getAttribute && e.target.getAttribute('data-confirm');
    if (msg && !window.confirm(msg)) e.preventDefault();
  });

  var box = document.querySelector('[data-web-live]');
  if (box) {
    var num = box.querySelector('[data-live-n]'), list = document.querySelector('[data-live-list]');
    var go = function () {
      if (document.hidden) return;
      fetch(box.getAttribute('data-web-live'), { credentials: 'same-origin', headers: { Accept: 'application/json' } })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (d) {
          if (!d) return;
          if (num) num.textContent = String(d.n);
          if (list && typeof d.html === 'string') list.innerHTML = d.html; // HTML del servidor, ya escapado
        })['catch'](function () {});
    };
    setInterval(go, 30000);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) go(); });
  }
})();
