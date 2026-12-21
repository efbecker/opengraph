/*
 * OpenGraph widget runtime — runs INSIDE <iframe sandbox="allow-scripts">.
 *
 * The iframe has an opaque origin: user code cannot read the parent DOM,
 * cookies or CSRF tokens, and the CSP blocks network access (connect-src 'none').
 * Data arrives exclusively through postMessage from the dashboard.
 *
 * Exposes the `og` SDK to each panel's JavaScript:
 *   og.data[alias]        -> { value, units, clock, name, host, history: [[ms, v], ...], ... }
 *   og.onUpdate(cb)       -> cb(og.data, og) on every refresh cycle
 *   og.echarts            -> ECharts instance bound to the widget container (lazy)
 *   og.chart(el, opts)    -> extra ECharts instance on any element
 *   og.formatBytes / formatBits / formatUptime / getSeverityColor / ...
 */
(function () {
  'use strict';

  var root = document.getElementById('og-root');
  var errBox = document.getElementById('og-error');
  var callbacks = [];
  var charts = [];
  var mainChart = null;
  var initialised = false;
  var styleEl = null;

  var SEVERITY = [
    { name: 'Not classified', color: '#97AAB3' },
    { name: 'Information', color: '#7499FF' },
    { name: 'Warning', color: '#FFC859' },
    { name: 'Average', color: '#FFA059' },
    { name: 'High', color: '#E97659' },
    { name: 'Disaster', color: '#E45959' },
  ];

  function post(msg) {
    try { window.parent.postMessage(msg, '*'); } catch (e) { /* ignore */ }
  }

  function showError(e) {
    var msg = e && e.stack ? String(e.stack).split('\n').slice(0, 4).join('\n') : String(e && e.message ? e.message : e);
    errBox.textContent = msg;
    errBox.style.display = 'block';
    post({ type: 'og:error', message: String(e && e.message ? e.message : e) });
  }

  function clearError() {
    errBox.style.display = 'none';
    errBox.textContent = '';
  }

  function scale(val, base, units, decimals) {
    var v = Number(val);
    if (!isFinite(v)) return '—';
    var neg = v < 0;
    v = Math.abs(v);
    var i = 0;
    while (v >= base && i < units.length - 1) { v /= base; i++; }
    var d = decimals == null ? (v >= 100 || i === 0 ? 0 : v >= 10 ? 1 : 2) : decimals;
    return (neg ? '-' : '') + v.toFixed(d) + ' ' + units[i];
  }

  var og = {
    version: '1.0',
    data: {},
    meta: {},
    root: root,
    lib: window.echarts,

    $: function (sel) { return root.querySelector(sel); },
    $$: function (sel) { return Array.prototype.slice.call(root.querySelectorAll(sel)); },

    onUpdate: function (cb) {
      if (typeof cb === 'function') callbacks.push(cb);
    },

    /** Creates an ECharts instance (dark, transparent) on an element or selector. */
    chart: function (target, opts) {
      var elx = typeof target === 'string' ? root.querySelector(target) : target;
      if (!elx) throw new Error('og.chart: elemento não encontrado: ' + target);
      if (!window.echarts) throw new Error('ECharts não carregado');
      var c = window.echarts.init(elx, 'dark', Object.assign({ renderer: 'canvas' }, opts || {}));
      charts.push(c);
      return c;
    },

    formatBytes: function (v, decimals) { return scale(v, 1024, ['B', 'KB', 'MB', 'GB', 'TB', 'PB'], decimals); },
    formatBits: function (v, decimals) { return scale(v, 1000, ['bps', 'Kbps', 'Mbps', 'Gbps', 'Tbps'], decimals); },
    formatNumber: function (v, decimals) {
      var n = Number(v);
      if (!isFinite(n)) return '—';
      return n.toLocaleString('pt-BR', { maximumFractionDigits: decimals == null ? 2 : decimals, minimumFractionDigits: decimals || 0 });
    },
    formatUptime: function (sec) {
      var s = Math.max(0, Math.floor(Number(sec) || 0));
      var d = Math.floor(s / 86400); s %= 86400;
      var h = Math.floor(s / 3600); s %= 3600;
      var m = Math.floor(s / 60);
      return (d ? d + 'd ' : '') + (d || h ? h + 'h ' : '') + m + 'm';
    },
    formatPercent: function (v, decimals) {
      var n = Number(v);
      return isFinite(n) ? n.toFixed(decimals == null ? 1 : decimals) + '%' : '—';
    },
    /** Formats a value using its Zabbix units (B, bps, %, s, uptime, ...). */
    formatValue: function (v, units) {
      if (v === null || v === undefined || v === '') return '—';
      if (typeof v === 'string' && !isFinite(Number(v))) return v;
      switch (units) {
        case 'B': return og.formatBytes(v);
        case 'Bps': return og.formatBytes(v) + '/s';
        case 'bps': return og.formatBits(v);
        case '%': return og.formatPercent(v);
        case 'uptime': case 's': return og.formatUptime(v);
        case 'unixtime': return new Date(Number(v) * 1000).toLocaleString('pt-BR');
        default: return og.formatNumber(v) + (units ? ' ' + units : '');
      }
    },
    timeAgo: function (unixSec) {
      var diff = Math.max(0, Math.floor(Date.now() / 1000 - Number(unixSec)));
      return og.formatUptime(diff);
    },
    getSeverityColor: function (priority) {
      var s = SEVERITY[Number(priority)];
      return s ? s.color : '#97AAB3';
    },
    getSeverityName: function (priority) {
      var s = SEVERITY[Number(priority)];
      return s ? s.name : 'Unknown';
    },
    /** Returns an SVG path "d" string for a sparkline of numbers or [ts, v] points. */
    sparkline: function (points, width, height, pad) {
      var vals = (points || []).map(function (p) { return Array.isArray(p) ? Number(p[1]) : Number(p); }).filter(isFinite);
      if (vals.length < 2) return '';
      pad = pad == null ? 2 : pad;
      var min = Math.min.apply(null, vals), max = Math.max.apply(null, vals);
      var span = max - min || 1;
      var stepX = (width - pad * 2) / (vals.length - 1);
      return vals.map(function (v, i) {
        var x = pad + i * stepX;
        var y = height - pad - ((v - min) / span) * (height - pad * 2);
        return (i ? 'L' : 'M') + x.toFixed(1) + ' ' + y.toFixed(1);
      }).join(' ');
    },
    /**
     * Grafana-style data frames of every metric: "query" metrics deliver frames as-is,
     * item metrics are converted (one frame per item, labels {host, item}).
     */
    frames: function (data) {
      return toFrames(data === undefined ? og.data : data);
    },
    /** Flat numeric series of every metric: [{ name, unit, points: [[ms, v]], last, labels, refId }]. */
    series: function (data) {
      var out = [];
      toFrames(data === undefined ? og.data : data).forEach(function (fr) {
        var tf = null;
        (fr.fields || []).forEach(function (f) { if (f.type === 'time' && !tf) tf = f; });
        (fr.fields || []).forEach(function (f) {
          if (f.type !== 'number') return;
          var pts = [];
          for (var i = 0; i < f.values.length; i++) {
            var v = f.values[i];
            if (v === null || v === undefined) continue;
            pts.push([tf ? tf.values[i] : Date.now(), Number(v)]);
          }
          out.push({
            name: (f.config && f.config.displayNameFromDS) || fr.name || f.name, unit: (f.config && f.config.unit) || '',
            points: pts, last: pts.length ? pts[pts.length - 1][1] : null, labels: f.labels || {}, refId: fr.refId,
          });
        });
      });
      return out;
    },
    /** Deterministic demo series (used by templates while no metric is bound). */
    demoSeries: function (n, base, amp, seed) {
      var out = [], now = Date.now(), s = seed || 1;
      for (var i = 0; i < n; i++) {
        s = (s * 9301 + 49297) % 233280;
        var r = s / 233280;
        out.push([now - (n - i) * 60000, Math.max(0, base + Math.sin(i / 5) * amp * 0.6 + (r - 0.5) * amp)]);
      }
      return out;
    },
  };

  function itemFrame(m, refId) {
    var pts = m.history && m.history.length ? m.history : (m.clock ? [[m.clock * 1000, m.value]] : []);
    var isNum = typeof m.value === 'number' || pts.some(function (p) { return typeof p[1] === 'number'; });
    return {
      refId: refId, name: m.name,
      fields: [
        { name: 'time', type: 'time', values: pts.map(function (p) { return p[0]; }), config: {} },
        { name: m.name, type: isNum ? 'number' : 'string', values: pts.map(function (p) { return p[1]; }),
          labels: { host: m.host || '', item: m.name || '', item_key: m.key || '' }, config: { displayNameFromDS: m.name, unit: m.units || '' } },
      ],
    };
  }

  function toFrames(data) {
    var out = [];
    Object.keys(data || {}).forEach(function (alias) {
      var m = data[alias];
      if (!m || typeof m !== 'object' || m.error) return;
      if (m.type === 'frames') {
        (m.frames || []).forEach(function (fr) { out.push(fr); });
      } else if (m.type === 'item' || (m.history && m.name)) {
        out.push(itemFrame(m, alias));
      } else if (m.type === 'items') {
        (m.items || []).forEach(function (it) { if (it && !it.error) out.push(itemFrame(it, alias)); });
      }
    });
    return out;
  }

  // ---------------------------------------------------------------------------
  // Grafana "HTML Graphics" (gapit-htmlgraphics-panel) compatibility runtime.
  // The panel's HTML/CSS live in a shadow root (htmlNode); onInit runs once and
  // onRender on every refresh with the same arguments as in Grafana.
  // ---------------------------------------------------------------------------
  var hg = null;

  function hgTheme() {
    return {
      isDark: true, isLight: false, name: 'Dark', type: 'dark',
      colors: {
        mode: 'dark', primary: { main: '#3d71d9', text: '#6e9fff' }, text: { primary: '#ccccdc', secondary: 'rgba(204,204,220,.65)' },
        background: { primary: '#181b1f', secondary: '#22252b', canvas: '#111217' }, border: { weak: 'rgba(204,204,220,.07)' },
        error: { main: '#d10e5c' }, warning: { main: '#ff9900' }, success: { main: '#1a7f4b' },
      },
      visualization: { getColorByName: function (c) { return c; } },
      spacing: function (n) { return (n || 1) * 8 + 'px'; },
    };
  }

  function hgTemplateSrv(vars) {
    return {
      replace: function (str) {
        return String(str === undefined || str === null ? '' : str).replace(/\$\{(\w+)(?::[^}]*)?\}|\[\[(\w+)\]\]|\$(\w+)/g, function (all, a, b, c) {
          var k = a || b || c;
          return Object.prototype.hasOwnProperty.call(vars, k) ? String(vars[k]) : all;
        });
      },
      getVariables: function () { return Object.keys(vars).map(function (k) { return { name: k, current: { value: vars[k], text: vars[k] } }; }); },
    };
  }

  function hgData(data, meta) {
    var now = Date.now();
    var secs = { '15m': 900, '1h': 3600, '6h': 21600, '24h': 86400, '7d': 604800, '30d': 2592000 }[meta.range] || 3600;
    var from = new Date(now - secs * 1000), to = new Date(now);
    return {
      state: 'Done',
      series: toFrames(data),
      timeRange: { from: from, to: to, raw: { from: 'now-' + meta.range, to: 'now' } },
      request: { range: { from: from, to: to }, interval: '1m', intervalMs: 60000 },
    };
  }

  function hgCompile(src, name) {
    // eslint-disable-next-line no-new-func
    return new Function('htmlNode', 'data', 'options', 'theme', 'codeData', 'customProperties', 'getTemplateSrv',
      'getLocationSrv', 'locationService', 'props', 'htmlGraphics', 'og', 'echarts',
      String(src || '') + '\n//# sourceURL=' + name);
  }

  function hgCall(fn, data) {
    if (!fn || !hg) return;
    var d = hgData(data || {}, og.meta || {});
    hg.args.data = d;
    hg.args.htmlGraphics.data = d;
    var a = hg.args;
    fn(a.htmlNode, d, a.options, a.theme, a.codeData, a.codeData, a.getTemplateSrv, a.getLocationSrv, a.locationService, a.props, a.htmlGraphics, og, window.echarts);
  }

  function initHtmlGraphics(code, meta) {
    root.innerHTML = '';
    var host = document.createElement('div');
    host.className = 'og-hg-host';
    host.style.cssText = 'position:absolute;inset:0;width:100%;height:100%;overflow:hidden;';
    root.appendChild(host);
    var shadow = host.attachShadow({ mode: 'open' });
    shadow.innerHTML = '<style>:host{display:block;color:#dbe4f0;font:14px/1.4 Inter,"Segoe UI",Roboto,system-ui,sans-serif}' +
      ' *{box-sizing:border-box}</style><style>' + (code.css || '') + '</style>' + (code.html || '');
    var codeData = {};
    try { codeData = code.codeData && code.codeData.trim() ? JSON.parse(code.codeData) : {}; } catch (e) { showError(new Error('codeData não é JSON válido: ' + e.message)); }
    var vars = (meta && meta.vars) || {};
    var noop = function () {};
    var args = {
      htmlNode: shadow,
      options: { codeData: code.codeData || '{}', html: code.html, css: code.css, onRender: code.js, onInit: code.init },
      theme: hgTheme(),
      codeData: codeData,
      getTemplateSrv: function () { return hgTemplateSrv(vars); },
      getLocationSrv: function () { return { update: noop }; },
      locationService: { partial: noop, push: noop, replace: noop, getSearchObject: function () { return {}; }, getLocation: function () { return { pathname: '/', search: '' }; } },
      props: { width: host.clientWidth, height: host.clientHeight, timeRange: null, replaceVariables: function (s) { return hgTemplateSrv(vars).replace(s); } },
    };
    args.htmlGraphics = { htmlNode: shadow, theme: args.theme, codeData: codeData, customProperties: codeData, props: args.props, getTemplateSrv: args.getTemplateSrv };
    hg = { args: args, onInit: null, onRender: null };
    hg.onInit = code.init && code.init.trim() ? hgCompile(code.init, 'onInit.js') : null;
    hg.onRender = code.js && code.js.trim() ? hgCompile(code.js, 'onRender.js') : null;
    if (hg.onInit) hgCall(hg.onInit, og.data);
  }

  function renderHtmlGraphics() {
    if (!hg) return;
    try {
      hg.args.props.width = root.clientWidth;
      hg.args.props.height = root.clientHeight;
      hgCall(hg.onRender, og.data);
      hg.args.htmlNode.dispatchEvent(new CustomEvent('panelupdate', { detail: hg.args.data }));
    } catch (e) { showError(e); }
  }

  Object.defineProperty(og, 'echarts', {
    get: function () {
      if (!mainChart) {
        var target = root.querySelector('[data-og-chart], #chart, .og-chart') || root;
        mainChart = og.chart(target);
      }
      return mainChart;
    },
  });

  function runCallbacks() {
    if (hg) { renderHtmlGraphics(); return; }
    for (var i = 0; i < callbacks.length; i++) {
      try { callbacks[i](og.data, og); } catch (e) { showError(e); }
    }
  }

  function dispose() {
    charts.forEach(function (c) { try { c.dispose(); } catch (e) { /* ignore */ } });
    charts = [];
    mainChart = null;
    callbacks = [];
  }

  function init(msg) {
    dispose();
    clearError();
    var code = msg.code || {};
    og.data = msg.data || {};
    // null data = still loading (dashboard); {} = render with demo data (editor)
    og.meta = msg.meta || {};
    if (!styleEl) { styleEl = document.createElement('style'); document.head.appendChild(styleEl); }
    styleEl.textContent = code.css || '';
    hg = null;
    if (og.meta.runtime === 'htmlgraphics') {
      styleEl.textContent = '';
      initialised = true;
      try { initHtmlGraphics(code, og.meta); } catch (e) { showError(e); return; }
      if (msg.data !== null && msg.data !== undefined) runCallbacks();
      return;
    }
    root.innerHTML = code.html || '';
    initialised = true;
    if (code.js && code.js.trim()) {
      try {
        // eslint-disable-next-line no-new-func
        var fn = new Function('og', 'echarts', 'root', '"use strict";\n' + code.js + '\n//# sourceURL=og-widget.js');
        fn(og, window.echarts, root);
      } catch (e) {
        showError(e);
        return;
      }
    }
    if (msg.data !== null && msg.data !== undefined) runCallbacks();
  }

  window.addEventListener('message', function (e) {
    if (e.source !== window.parent) return;
    var msg = e.data || {};
    if (msg.type === 'og:init') {
      init(msg);
    } else if (msg.type === 'og:data' && initialised) {
      og.data = msg.data || {};
      og.meta = msg.meta || og.meta;
      clearError();
      runCallbacks();
    }
  });

  var resizeTimer = null;
  window.addEventListener('resize', function () {
    clearTimeout(resizeTimer);
    resizeTimer = setTimeout(function () {
      charts.forEach(function (c) { try { c.resize(); } catch (e) { /* ignore */ } });
    }, 60);
  });

  // Keys pressed while a panel has focus never reach the dashboard page: forward the ones it needs.
  window.addEventListener('keydown', function (e) {
    if (['Escape', 'F11', 'ArrowLeft', 'ArrowRight', ' '].indexOf(e.key) >= 0 && !/^(INPUT|TEXTAREA|SELECT)$/.test((e.target && e.target.tagName) || '')) {
      if (e.key === 'F11') e.preventDefault();
      post({ type: 'og:key', key: e.key });
    }
  });
  var lastMove = 0;
  // A click on a panel: lets the TV player enter fullscreen (the user activation reaches it).
  window.addEventListener('pointerdown', function () { post({ type: 'og:click' }); }, true);
  window.addEventListener('mousemove', function () {
    var now = Date.now();
    if (now - lastMove > 300) { lastMove = now; post({ type: 'og:activity' }); }
  });

  window.addEventListener('error', function (e) { showError(e.error || e.message); });
  window.addEventListener('unhandledrejection', function (e) { showError(e.reason); });

  window.og = og;
  post({ type: 'og:ready' });
})();
