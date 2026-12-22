(function () {
  'use strict';
  function normalize(s) {
    var node = document.createElement('template');
    node.innerHTML = String(s || '');
    return (node.content.textContent || '').toLocaleLowerCase();
  }
  function escapeRegex(s) { return s.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'); }
  function detect(text, words) {
    var normalized = normalize(text), found = [];
    (words || []).forEach(function (word) {
      word = String(word || '').trim();
      if (!word) return;
      // Match the server's word boundary behavior for Latin letters/digits.
      var pattern = escapeRegex(word.toLocaleLowerCase()).replace(/\s+/g, '\\s+');
      try {
        if (new RegExp('(^|[^A-Za-z0-9_])(?:' + pattern + ')(?=$|[^A-Za-z0-9_])', 'iu').test(normalized)) found.push(word);
      } catch (e) { /* Server validation remains authoritative. */ }
    });
    return found;
  }
  document.addEventListener('submit', function (event) {
    var form = event.target;
    if (!form || !form.matches || !form.matches('form.sbfe-form')) return;
    if (!window.SBSPAMGUARDSBFE || !Array.isArray(window.SBSPAMGUARDSBFE.words)) return;
    var title = form.querySelector('[name="sbfe_title"]');
    var body = form.querySelector('[name="sbfe_content"]');
    var content = body ? body.value : '';
    if (window.tinymce) {
      var editor = window.tinymce.get('sbfe_content');
      if (editor && !editor.isHidden()) content = editor.getContent();
    }
    var matches = detect((title ? title.value : '') + ' ' + content, window.SBSPAMGUARDSBFE.words);
    if (matches.length) {
      event.preventDefault();
      event.stopImmediatePropagation();
      window.alert(window.SBSPAMGUARDSBFE.warning + matches.join(', '));
      if (title && detect(title.value, window.SBSPAMGUARDSBFE.words).length) title.focus();
    }
  }, true);
}());
