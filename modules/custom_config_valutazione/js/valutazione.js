/**
 * Riquadro di valutazione: mostra i motivi coerenti con il voto e invia senza ricaricare.
 * Senza JavaScript il modulo funziona comunque (invio normale e ritorno alla pagina).
 */
(function () {
  'use strict';
  // Nessun errore deve fermare gli altri script dello stesso file aggregato.
  try {
  document.querySelectorAll('.custom-config-valutazione').forEach(function (box) {
    if (box.dataset.ccvPronto) {
      return;
    }
    box.dataset.ccvPronto = '1';
    var form = box.querySelector('.ccv-form');
    var grazie = box.querySelector('.ccv-grazie');
    if (!form || !grazie) {
      return;
    }
    var gruppi = box.querySelectorAll('.ccv-motivi');
    var aggiorna = function () {
      var scelto = form.querySelector('input[name="voto"]:checked');
      var polarita = scelto ? (parseInt(scelto.value, 10) >= 4 ? 'positiva' : 'negativa') : '';
      gruppi.forEach(function (g) {
        var attivo = g.dataset.polarita === polarita;
        g.hidden = !attivo;
        if (!attivo) {
          g.querySelectorAll('input').forEach(function (i) { i.checked = false; });
        }
      });
    };
    form.addEventListener('change', aggiorna);
    aggiorna();
    form.addEventListener('submit', function (ev) {
      if (!window.fetch || !window.FormData) {
        return;
      }
      ev.preventDefault();
      var bottone = form.querySelector('button[type="submit"]');
      bottone.disabled = true;
      fetch(form.action, {
        method: 'POST',
        body: new FormData(form),
        headers: {'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest'},
        credentials: 'same-origin'
      }).then(function (r) { return r.json(); }).then(function (d) {
        if (d.esito === 'limite') {
          grazie.textContent = 'Hai già valutato questa pagina: grazie!';
        }
        if (d.esito === 'ok' || d.esito === 'limite') {
          form.hidden = true;
          grazie.hidden = false;
          grazie.focus && grazie.setAttribute('tabindex', '-1');
          grazie.focus && grazie.focus();
        }
        else {
          bottone.disabled = false;
        }
      }).catch(function () { bottone.disabled = false; });
    });
  });
  }
  catch (e) {
    if (window.console) {
      window.console.error(e);
    }
  }
})();
