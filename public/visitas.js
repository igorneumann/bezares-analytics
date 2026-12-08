/* Bezares Analytics: visitas de tu web. Uso: <script src="https://analytics.bezares.com/visitas.js" defer></script>
   Sin cookies ni nada guardado en el navegador: el servidor reconoce la visita con un resumen que cambia cada día.
   No cuenta a quien tiene Do Not Track o Global Privacy Control. Conversiones propias: bzaConversion('Nombre').
   Para dejar de contar en esta página (p. ej. si se retira el consentimiento): bzaStop(). */
(function () {
  'use strict';
  if (window.__bzaVisitas) return;
  window.__bzaVisitas = 1;
  var s = document.currentScript || document.querySelector('script[src*="/visitas.js"]'), n = navigator;
  if (!s || !/^https?:$/.test(location.protocol)) return;
  var url = new URL(s.src, location.href).origin + '/visitas', path = '', first = true, shown = 0, since = Date.now(), tz = '', off = false;
  if (n.doNotTrack === '1' || window.doNotTrack === '1' || n.globalPrivacyControl) {
    // no se cuenta: solo un aviso sin datos de la visita, para que el panel pueda decir por qué faltan visitas
    try { fetch(url, { method: 'POST', body: '{"t":"n"}', keepalive: true, mode: 'no-cors', credentials: 'omit' })['catch'](function () {}); } catch (e) {}
    return;
  }
  try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
  function send(d) {
    if (off) return;
    var b = JSON.stringify(d);
    try {
      if (window.fetch) fetch(url, { method: 'POST', body: b, keepalive: true, mode: 'no-cors', credentials: 'omit' })['catch'](function () {});
      else if (n.sendBeacon) n.sendBeacon(url, b);
    } catch (e) {}
  }
  function secs() { return Math.round((shown + (document.hidden ? 0 : Date.now() - since)) / 1000); }
  function ref() {
    try { var h = document.referrer ? new URL(document.referrer).hostname : ''; return h && h !== location.hostname ? h : ''; } catch (e) { return ''; }
  }
  function utm() {
    var o = {}, q = new URLSearchParams(location.search);
    ['source', 'medium', 'campaign'].forEach(function (k) { var v = q.get('utm_' + k); if (v) o[k] = v.slice(0, 80); });
    return o;
  }
  function page() {
    var p = location.pathname;
    if (p === path) return;
    if (path) send({ t: 'x', u: path, s: secs() });
    path = p; shown = 0; since = Date.now();
    // pantalla e idioma en todas las páginas: si dos envíos llegan a la vez, el que crea la visita también los lleva
    var d = { t: 'p', u: p, w: screen.width || window.innerWidth || document.documentElement.clientWidth || 0, l: n.language || (n.languages && n.languages[0]) || '' };
    if (first) { d.r = ref(); d.q = utm(); d.z = tz; }
    if (first && n.webdriver) d.b = 1; // navegador manejado por un programa: la visita cuenta como sospechosa
    send(d);
    first = false;
  }
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { shown += Date.now() - since; send({ t: 'x', u: path, s: secs() }); } else since = Date.now();
  });
  window.addEventListener('pagehide', function () { if (!document.hidden) send({ t: 'x', u: path, s: secs() }); });
  window.addEventListener('pageshow', function (e) { if (e.persisted) { path = ''; page(); } });
  setInterval(function () { if (!document.hidden && path) send({ t: 'h', u: path, s: secs() }); }, 30000);
  // aplicaciones de una sola página: cada cambio de dirección es una página vista
  ['pushState', 'replaceState'].forEach(function (m) {
    var o = history[m];
    if (o) history[m] = function () { var r = o.apply(this, arguments); setTimeout(page, 0); return r; };
  });
  window.addEventListener('popstate', function () { setTimeout(page, 0); });

  /* ---------- conversiones ---------- */
  function conv(k, l) { if (path) send({ t: 'c', u: path, k: k || 'custom', n: String(l || '').slice(0, 80) }); }
  // el chat de Bezares Chat y cualquier otro script avisan con el evento
  document.addEventListener('bza:conversion', function (e) { var d = e.detail || {}; conv(d.kind, d.label); });
  window.bzaConversion = function (l) { conv('custom', l); };
  window.bzaStop = function () { off = true; };
  // formularios de WordPress: Contact Form 7 (evento del navegador) y los que avisan con jQuery
  function title(el) {
    var f = el && el.closest ? el.closest('form') || el : el;
    return f && f.getAttribute ? (f.getAttribute('aria-label') || f.getAttribute('name') || f.getAttribute('data-formid') || f.id || '') : '';
  }
  document.addEventListener('wpcf7mailsent', function (e) { conv('form', title(e.target)); });
  function jq() {
    var $ = window.jQuery;
    if (!$ || !$.fn || !$.fn.on) return;
    $(document).on('wpformsAjaxSubmitSuccess submit_success nfFormSubmitResponse', function (e) { conv('form', title(e.target)); }); // WPForms, Elementor, Ninja Forms
    $(document).on('gform_confirmation_loaded', function (e, id) { conv('form', id ? 'gform_' + id : ''); }); // Gravity Forms
  }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', jq); else jq();
  // una página que el navegador carga por adelantado (al escribir en la barra de direcciones) no es una visita hasta que se ve
  if (document.prerendering) document.addEventListener('prerenderingchange', page, { once: true }); else page();
})();
