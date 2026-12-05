/*
 * Prenota – vloženie rezervačného formulára na ľubovoľný web (bez závislostí).
 *
 * Spôsob A – formulár priamo na stránke:
 *   <div data-prenota data-service="3"></div>
 *   <script src="https://VAS-WEB/wp-content/plugins/rezervacie/assets/embed.js" async></script>
 *   Atribúty: data-service, data-category, data-worker (ID), data-mode="vouchers" (poukážky),
 *   data-color="#c2185b" (iná farba ako v nastaveniach), data-preset="theme|light|dark|custom",
 *   data-radius (px), data-buttons="pill|round|square". Vzhľad počíta server ako pri shortcode.
 *
 * Spôsob B – iframe (weby, ktoré nedovolia vlastný skript na stránke):
 *   <iframe data-prenota-frame src="https://VAS-WEB/?prenota_frame=1&service=3"
 *           style="width:100%;border:0;height:900px" loading="lazy" title="Rezervácia"></iframe>
 *   S týmto skriptom na stránke sa iframe sám prispôsobí výške formulára. Bez skriptu má pevnú výšku.
 */
(function () {
  'use strict';
  if (window.PrenotaEmbed) { window.PrenotaEmbed.scan(); return; }

  var me = document.currentScript || (function () {
    var s = document.querySelectorAll('script[src*="embed.js"]');
    return s[s.length - 1];
  })();
  var src = me && me.src ? me.src : '';
  var site = (me && me.getAttribute('data-site')) || src.split('/wp-content/')[0];
  var api = (me && me.getAttribute('data-api')) || (site + '/wp-json/rzv/v1');
  var loaded = {};

  // Texty pred načítaním konfigurácie (jazyk stránky), kým sa nenačíta Frontend::i18n().
  var I18N = {
    sk: { loading: 'Načítavam…', error: 'Rezervačný formulár sa nepodarilo načítať.' },
    cs: { loading: 'Načítám…', error: 'Rezervační formulář se nepodařilo načíst.' },
    en: { loading: 'Loading…', error: 'The booking form could not be loaded.' }
  };
  var T = I18N[(document.documentElement.lang || '').slice(0, 2).toLowerCase()] || I18N.en;

  function load(url, type) {
    if (loaded[url]) return loaded[url];
    loaded[url] = new Promise(function (ok, fail) {
      var el;
      if (type === 'css') {
        el = document.createElement('link'); el.rel = 'stylesheet'; el.href = url;
      } else {
        el = document.createElement('script'); el.src = url; el.async = false;
      }
      el.onload = ok; el.onerror = function () { fail(new Error('Failed to load ' + url)); };
      document.head.appendChild(el);
    });
    return loaded[url];
  }

  function getConfig(q) {
    var url = api + '/embed/config?' + q;
    return fetch(url, { headers: { Accept: 'application/json' }, credentials: 'omit' }).then(function (r) {
      if (r.status === 404 && api.indexOf('/wp-json/') > 0) {
        // WordPress bez pekných adries: REST beží cez ?rest_route=
        api = site + '/?rest_route=/rzv/v1';
        return fetch(api + '/embed/config&' + q, { headers: { Accept: 'application/json' }, credentials: 'omit' });
      }
      return r;
    }).then(function (r) {
      if (!r.ok) throw new Error('HTTP ' + r.status);
      return r.json();
    });
  }

  function query(el) {
    var p = new URLSearchParams();
    ['service', 'category', 'worker', 'mode', 'preset', 'radius', 'buttons'].forEach(function (k) {
      var v = el.getAttribute('data-' + k);
      if (v) p.set(k, v);
    });
    var accent = el.getAttribute('data-color') || el.getAttribute('data-accent');
    if (accent) p.set('accent', accent);
    // odkaz z e-mailu (správa rezervácie, výsledok platby) môže viesť aj na stránku s vloženým formulárom
    var here = new URLSearchParams(location.search);
    ['rzv_manage', 'rzv_paid', 'rzv_pay'].forEach(function (k) { if (here.get(k)) p.set(k, here.get(k)); });
    return p.toString();
  }

  function mount(el) {
    if (el._prenota) return;
    el._prenota = true;
    if (!el.innerHTML.trim()) el.innerHTML = '<div class="rzv-loading">' + T.loading + '</div>';
    getConfig(query(el)).then(function (d) {
      String(d['class'] || 'rzv-widget').split(/\s+/).forEach(function (c) { if (c) el.classList.add(c); });
      (d.style || '').split(';').forEach(function (r) {
        var i = r.indexOf(':');
        if (i > 0) el.style.setProperty(r.slice(0, i).trim(), r.slice(i + 1).trim());
      });
      if (d.css && !document.getElementById('prenota-css')) {
        var st = document.createElement('style'); st.id = 'prenota-css'; st.textContent = d.css;
        document.head.appendChild(st);
      }
      el.setAttribute('data-config', JSON.stringify(d.config));
      return load(d.assets.css, 'css').then(function () {
        return load(d.assets.qrcode, 'js');
      }).then(function () {
        return load(d.assets.widget, 'js');
      });
    }).then(function () {
      if (!el._rzv && window.RzvWidget) el._rzv = new window.RzvWidget(el);
    }).catch(function (e) {
      el.innerHTML = '';
      var p = document.createElement('p');
      p.className = 'rzv-error';
      p.textContent = T.error + (e && e.message ? ' (' + e.message + ')' : '');
      el.appendChild(p);
    });
  }

  // iframe: výška podľa obsahu
  window.addEventListener('message', function (e) {
    var d = e.data;
    if (!d || typeof d !== 'object' || (d.type !== 'prenota:height' && d.type !== 'prenota:scroll')) return;
    document.querySelectorAll('iframe[data-prenota-frame]').forEach(function (f) {
      if (f.contentWindow !== e.source) return;
      if (d.type === 'prenota:height' && d.height > 0) f.style.height = (d.height + 4) + 'px';
      if (d.type === 'prenota:scroll') f.scrollIntoView({ behavior: 'smooth', block: 'start' });
    });
  });

  function scan() {
    document.querySelectorAll('[data-prenota]').forEach(mount);
  }

  window.PrenotaEmbed = { scan: scan, mount: mount };
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', scan); else scan();
})();
