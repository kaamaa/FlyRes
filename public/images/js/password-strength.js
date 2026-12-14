/*
 * Passwort-Staerke-Anzeige (Rot/Gelb/Gruen) fuer das moderne Web.
 * Rechnet dasselbe wie src/Security/PasswordPolicy.php (Server prueft verbindlich).
 * Wortlisten und Grenzwerte kommen vom Server (data-pw-config), damit sie nur dort gepflegt werden.
 * tests/Unit/PasswordPolicyTest.php vergleicht beide Rechnungen.
 *
 * Einbinden: <input type="password" data-pw-strength data-pw-config="{{ password_policy_config()|json_encode }}"
 *                   data-pw-personal='["Nutzername", ...]' data-pw-fields="firstname,lastname,username,email">
 * (Feldnamen = Formularfelder mit eigenen Daten, werden beim Tippen mitgelesen; der Vereinsname
 *  kommt aus der Konfiguration.)
 */
(function (root) {
  'use strict';

  function chars(s) { return Array.from(s); }

  function personalWords(personal) {
    var words = [];
    (personal || []).forEach(function (v) {
      v = String(v == null ? '' : v).trim().toLowerCase();
      if (v.indexOf('@') >= 0) { v = v.slice(0, v.indexOf('@')); }
      v.split(/[^\p{L}\p{N}]+/u).forEach(function (w) {
        if (chars(w).length >= 4 && words.indexOf(w) < 0) { words.push(w); }
      });
    });
    return words;
  }

  function sequenceLength(cfg, lower, i) {
    var best = 0;
    cfg.sequences.forEach(function (seq) {
      var fwd = chars(seq);
      [fwd, fwd.slice().reverse()].forEach(function (s) {
        var pos = s.indexOf(lower[i]);
        if (pos < 0) { return; }
        var len = 1;
        while (i + len < lower.length && s[pos + len] === lower[i + len]) { len++; }
        if (len >= 4 && len > best) { best = len; }
      });
    });
    return best;
  }

  function collapse(cfg, cs, words) {
    var lower = cs.map(function (c) { return c.toLowerCase(); });
    var out = [], i = 0;
    while (i < cs.length) {
      var skip = 0;
      words.forEach(function (w) {
        var len = chars(w).length;
        if (len > skip && lower.slice(i, i + len).join('') === w) { skip = len; }
      });
      skip = Math.max(skip, sequenceLength(cfg, lower, i));
      out.push(cs[i]);
      i += Math.max(1, skip);
    }
    return out;
  }

  function entropy(cs) {
    if (!cs.length) { return 0; }
    var unique = cs.filter(function (c, k) { return cs.indexOf(c) === k; });
    var control = 0, digit = 0, upper = 0, lower = 0, symbol = 0, other = 0;
    unique.forEach(function (c) {
      var o = c.codePointAt(0);
      if (o < 32 || o === 127) { control = 33; }
      else if (o >= 48 && o <= 57) { digit = 10; }
      else if (o >= 65 && o <= 90) { upper = 26; }
      else if (o >= 97 && o <= 122) { lower = 26; }
      else if (o >= 128) { other = 128; }
      else { symbol = 33; }
    });
    var pool = control + digit + upper + lower + symbol + other;
    var n = unique.length;
    return n * Math.log2(pool) + (cs.length - n) * (n > 1 ? Math.log2(n) : 0);
  }

  function score(cfg, pw, personal) {
    return entropy(collapse(cfg, chars(pw), cfg.commonWords.concat(personalWords(personal))));
  }

  /** {level: 0 rot | 1 gelb | 2 gruen, score, message} */
  function check(cfg, pw, personal) {
    var lower = pw.toLowerCase();
    if (chars(pw).length < cfg.minLength) {
      return { level: 0, score: 0, message: 'Noch zu kurz – mindestens ' + cfg.minLength + ' Zeichen.' };
    }
    var own = personalWords(personal).filter(function (w) { return lower.indexOf(w) >= 0; });
    if (own.length) {
      return { level: 0, score: 0, message: 'Enthält deine eigenen Daten („' + own[0] + '“) – leicht zu erraten.' };
    }
    var s = score(cfg, pw, personal);
    if (s < cfg.scoreOk) {
      return { level: 0, score: s, message: 'Leicht zu erraten. Tipp: ein kurzer Satz oder mehrere Wörter.' };
    }
    if (s < cfg.scoreStrong) {
      return { level: 1, score: s, message: 'In Ordnung. Etwas länger wäre noch besser.' };
    }
    return { level: 2, score: s, message: 'Starkes Passwort.' };
  }

  var api = { score: score, check: check, personalWords: personalWords };

  if (typeof module !== 'undefined' && module.exports) { module.exports = api; return; }
  root.FrPassword = api;

  function bind(input) {
    var cfg = JSON.parse(input.getAttribute('data-pw-config'));
    var fixed = JSON.parse(input.getAttribute('data-pw-personal') || '[]');
    if (cfg.clientName) { fixed.push(cfg.clientName); }
    var fields = (input.getAttribute('data-pw-fields') || '').split(',').filter(Boolean);
    var meter = document.createElement('div');
    meter.className = 'fr-pwmeter';
    meter.setAttribute('aria-live', 'polite');
    meter.innerHTML = '<div class="fr-pwbar"><span></span><span></span><span></span></div><div class="fr-pwtxt"></div>';
    var row = input.closest('.fr-frow');
    if (row) { row.appendChild(meter); } else { input.insertAdjacentElement('afterend', meter); }

    function update() {
      var pw = input.value.trim();   // der Server speichert getrimmt
      if (!pw) { meter.removeAttribute('data-level'); meter.querySelector('.fr-pwtxt').textContent = ''; return; }
      var personal = fixed.slice();
      fields.forEach(function (name) {
        var el = input.form && input.form.elements[name];
        if (el && el.value) { personal.push(el.value); }
      });
      var r = check(cfg, pw, personal);
      meter.setAttribute('data-level', String(r.level));
      meter.querySelector('.fr-pwtxt').textContent = r.message;
    }
    input.addEventListener('input', update);
    update();
  }

  document.addEventListener('DOMContentLoaded', function () {
    document.querySelectorAll('input[data-pw-strength]').forEach(bind);
  });
})(this);
