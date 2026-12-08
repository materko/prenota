/*
 * - Rezervácie – doplnky obrazoviek administrácie WordPressu (obrázok z knižnice, kontrola).
 * - Kalendár, editor a okno sú v admin-ui/calendar.js (window.RzvAdmin).
 * - Obrazovky CRUD vykreslí admin-ui/crud.js; prepínač vlastného času a strom „čo pracovník robí“ obsluhuje on.
 * - Tlačidlo výberu obrázka (.rzv-media-btn) z crud.js obsluhuje tento súbor delegovaním na document (wp.media).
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
