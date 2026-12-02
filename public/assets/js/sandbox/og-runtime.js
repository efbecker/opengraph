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

  window.addEventListener('error', function (e) { showError(e.error || e.message); });
  window.addEventListener('unhandledrejection', function (e) { showError(e.reason); });

  window.og = og;
  post({ type: 'og:ready' });
})();
