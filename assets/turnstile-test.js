(function () {
  'use strict';
  var c = window.SBSPAMGUARDTSTest;
  if (!c) return;
  var button = document.getElementById('sbspamguard-ts-test-button');
  var box = document.getElementById('sbspamguard-ts-test-widget');
  var result = document.getElementById('sbspamguard-ts-test-result');
  var status = document.getElementById('sbspamguard-ts-test-status');
  if (!button || !box || !result || !status) return;
  var form = button.closest('form'), widget = null, generation = 0, ownedScript = null, timer = null;
  function show(message) { result.textContent = message; }
  function stop() { clearTimeout(timer); timer = null; button.disabled = !c.hasKeys; }
  function cleanup() {
    if (widget !== null && window.turnstile) { try { window.turnstile.remove(widget); } catch (e) {} }
    widget = null; box.textContent = '';
  }
  function fail(gen, message) { if (gen !== generation) return; generation++; stop(); cleanup(); show(message); }
  function render(gen) {
    if (gen !== generation) return;
    clearTimeout(timer); show(c.complete);
    try {
      widget = window.turnstile.render(box, {
        sitekey: c.siteKey, action: 'sbg_admin_test', theme: 'auto', appearance: 'always', 'response-field': false,
        'refresh-expired': 'manual', 'refresh-timeout': 'manual', retry: 'never',
        callback: function (token) {
          if (gen !== generation) return;
          // Ignore subsequent widget callbacks once this one-time token is submitted.
          var request = ++generation;
          show(c.verifying);
          var body = new URLSearchParams({action: 'sbspamguard_ts_test', nonce: c.nonce, token: token});
          var controller = new AbortController();
          timer = setTimeout(function () { controller.abort(); }, 20000);
          fetch(c.ajax, {method: 'POST', credentials: 'same-origin', body: body, signal: controller.signal})
            .then(function (r) { return r.json(); })
            .then(function (r) {
              if (request !== generation) return;
              if (!r || !r.data || typeof r.data.message !== 'string') throw Error('response');
              stop(); cleanup(); status.textContent = r.success ? c.passed : c.failed;
              show(r.data.message + ' ' + c.refresh);
            }).catch(function () { fail(request, c.requestFailed); });
        },
        'expired-callback': function () { fail(gen, c.expired); },
        'timeout-callback': function () { fail(gen, c.expired); },
        'error-callback': function (code) {
          var key = String(code || '');
          var msg = /^(110100|110110|400020|400070)$/.test(key) ? c.badSiteKey : /^(110200|400021)$/.test(key) ? c.badHostname : key === '200500' ? c.iframeError : c.genericError;
          fail(gen, msg + (/^[0-9]{6}$/.test(key) ? ' (' + key + ')' : ''));
          return true;
        }
      });
    } catch (e) { fail(gen, c.loadFailed); }
  }
  function load(gen) {
    var started = false;
    function ready() {
      if (gen !== generation || started || !window.turnstile || typeof window.turnstile.render !== 'function') return;
      started = true; render(gen);
    }
    function check() {
      if (gen !== generation || started) return;
      if (window.turnstile && typeof window.turnstile.render === 'function') {
        if (typeof window.turnstile.ready === 'function') {
          started = true;
          try { window.turnstile.ready(function () { started = false; ready(); }); }
          catch (e) { fail(gen, c.loadFailed); }
        } else ready();
      }
    }
    timer = setTimeout(function () { if (gen === generation) { if (ownedScript) { ownedScript.remove(); ownedScript = null; } fail(gen, c.loadFailed); } }, 15000);
    if (window.turnstile) { check(); return; }
    var existing = document.querySelector('script[src*="challenges.cloudflare.com/turnstile/v0/api.js"]');
    if (existing) { existing.addEventListener('load', check, {once:true}); return; }
    window.sbspamguardTurnstileTestReady = ready;
    var script = document.createElement('script'); ownedScript = script;
    script.setAttribute('data-cfasync','false'); script.async = true;
    script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js?render=explicit&onload=sbspamguardTurnstileTestReady';
    script.onload = check;
    script.onerror = function () { script.remove(); ownedScript = null; fail(gen, c.loadFailed); };
    document.head.appendChild(script);
  }
  button.addEventListener('click', function () {
    var site = form && form.querySelector('[name="site_key"]'), secret = form && form.querySelector('[name="secret_key"]');
    if (!c.hasKeys || !site || site.value.trim() !== c.siteKey || (secret && secret.value.trim())) { show(c.saveFirst); return; }
    cleanup(); button.disabled = true; show(c.loading); load(++generation);
  });
}());
