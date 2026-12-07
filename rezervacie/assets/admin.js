/*
 * - Rezervácie – doplnky obrazoviek administrácie WordPressu (obrázok z knižnice, hodiny, pracovník, kontrola).
 * - Kalendár, editor a okno sú v admin-ui/calendar.js (window.RzvAdmin).
 */
(function () {
  'use strict';
  var __ = wp.i18n.__;
  var A = window.RzvAdmin, api = A.api, h = A.h;

  document.addEventListener('click', function (e) {
    var mb = e.target.closest('.rzv-media-btn');
    if (mb && window.wp && wp.media) {
      e.preventDefault();
      var frame = wp.media({ title: __('Select image', 'rezervacie'), multiple: false, library: { type: 'image' } });
      frame.on('select', function () { document.getElementById(mb.getAttribute('data-target')).value = frame.state().get('selection').first().toJSON().url; });
      frame.open();
    }
  });
  document.addEventListener('change', function (e) {
    if (e.target.classList.contains('rzv-hours-custom')) {
      e.target.closest('.rzv-hours').querySelector('.rzv-hours-table').classList.toggle('is-disabled', !e.target.checked);
    }
  });

  /* Pracovník: čo robí (všetko / len vybrané / všetko okrem / ručne). */
  var skills = document.querySelector('.rzv-skills');
  if (skills) {
    var modeSel = document.querySelector(skills.getAttribute('data-mode'));
    var manualRow = document.querySelector('[name="f[services][]"]');
    manualRow = manualRow ? manualRow.closest('tr') : null;
    var syncSkills = function () {
      var m = modeSel ? modeSel.value : 'manual';
      var rules = m === 'allow' || m === 'deny';
      skills.closest('tr').style.display = rules ? '' : 'none';
      if (manualRow) manualRow.style.display = m === 'manual' ? '' : 'none';
      skills.className = 'rzv-skills rzv-skills--' + m;
      skills.querySelector('.rzv-skills__legend').textContent = m === 'allow'
        ? __('Check what the staff member DOES. They do not do anything else.', 'rezervacie')
        : __('Check what the staff member DOES NOT do. They do everything else – including services added later.', 'rezervacie');
      skills.querySelectorAll('.rzv-skills__catbox').forEach(function (cb) {
        cb.closest('li').classList.toggle('is-whole', cb.checked);
      });
    };
    if (modeSel) modeSel.addEventListener('change', syncSkills);
    skills.addEventListener('change', syncSkills);
    syncSkills();
  }

  /* Kontrola: rýchle doplnenie trvania / ceny. */
  document.addEventListener('submit', function (e) {
    var f = e.target.closest('.rzv-quickfix');
    if (!f) return;
    e.preventDefault();
    var btn = f.querySelector('button');
    btn.disabled = true;
    api('/admin/quickfix', { method: 'POST', body: { type: f.getAttribute('data-type'), id: +f.getAttribute('data-id'), field: f.getAttribute('data-field'), value: f.querySelector('input').value } })
      .then(function () {
        var tr = f.closest('tr');
        tr.classList.add('is-fixed');
        f.replaceWith(h('span', { class: 'rzv-fixed', text: '✓ ' + __('Filled in', 'rezervacie') }));
      })
      .catch(function (err) { btn.disabled = false; window.alert(err.message); });
  });

})();
