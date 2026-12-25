/* 排期本 · 前端核心：状态、接口封装、DOM 工具、提示与弹层 */
(function () {
  'use strict';

  var App = (window.PQB = window.PQB || {});

  App.state = {
    csrf: null,
    user: null,
    prefs: { compact: false, theme: 'light' },
    tab: 'day',
    today: null,
    date: null,
    day: null,
    week: null,
    weekStart: null,
    accounts: [],
    platforms: [],
    notes: [],
    filters: { q: '', onlyPending: false, platform: 'all' },
    savingRows: {},
    rowOverrides: {},
    unconfirmed: {},
    lastOp: null,
    requestSeq: 0,
    online: true
  };

  // ------------------------------------------------------------ DOM 工具

  App.el = function (tag, attrs) {
    var node = document.createElement(tag);
    if (attrs) {
      Object.keys(attrs).forEach(function (key) {
        var value = attrs[key];
        if (value === null || value === undefined || value === false) return;
        if (key === 'class') {
          node.className = value;
        } else if (key === 'text') {
          node.textContent = value;
        } else if (key === 'dataset') {
          Object.keys(value).forEach(function (dk) {
            node.dataset[dk] = value[dk];
          });
        } else if (key.slice(0, 2) === 'on' && typeof value === 'function') {
          node.addEventListener(key.slice(2).toLowerCase(), value);
        } else if (key === 'disabled' || key === 'hidden' || key === 'checked' || key === 'selected' || key === 'required') {
          if (value) node[key] = true;
        } else if (key === 'value') {
          node.value = value;
        } else {
          node.setAttribute(key, value);
        }
      });
    }
    for (var i = 2; i < arguments.length; i++) {
      appendChild(node, arguments[i]);
    }
    return node;
  };

  function appendChild(node, child) {
    if (child === null || child === undefined || child === false) return;
    if (Array.isArray(child)) {
      child.forEach(function (c) { appendChild(node, c); });
      return;
    }
    if (child instanceof Node) {
      node.appendChild(child);
      return;
    }
    node.appendChild(document.createTextNode(String(child)));
  }
  App.append = appendChild;

  App.clear = function (node) {
    while (node && node.firstChild) node.removeChild(node.firstChild);
  };

  App.$ = function (sel, root) {
    return (root || document).querySelector(sel);
  };

  App.$$ = function (sel, root) {
    return Array.prototype.slice.call((root || document).querySelectorAll(sel));
  };

  // ------------------------------------------------------------ 工具函数

  App.pad2 = function (n) {
    return (n < 10 ? '0' : '') + n;
  };

  App.requestId = function (prefix) {
    var rand;
    if (window.crypto && window.crypto.randomUUID) {
      rand = window.crypto.randomUUID();
    } else {
      rand = Date.now().toString(36) + '-' + Math.random().toString(36).slice(2, 12);
    }
    return (prefix || 'req') + '-' + rand;
  };

  App.debounce = function (fn, wait) {
    var timer = null;
    return function () {
      var args = arguments;
      var self = this;
      clearTimeout(timer);
      timer = setTimeout(function () {
        fn.apply(self, args);
      }, wait);
    };
  };

  /** 复制到剪贴板：优先用系统接口，老浏览器退回「选中再复制」。 */
  App.copyText = function (text) {
    var value = String(text === null || text === undefined ? '' : text);
    if (navigator.clipboard && navigator.clipboard.writeText) {
      return navigator.clipboard.writeText(value).catch(function () { return fallbackCopy(value); });
    }
    return fallbackCopy(value);
  };

  function fallbackCopy(value) {
    return new Promise(function (resolve, reject) {
      var area = document.createElement('textarea');
      area.value = value;
      area.setAttribute('readonly', '');
      area.style.position = 'fixed';
      area.style.opacity = '0';
      document.body.appendChild(area);
      area.select();
      var ok = false;
      try { ok = document.execCommand('copy'); } catch (err) { ok = false; }
      area.remove();
      if (ok) resolve(); else reject(new Error('copy failed'));
    });
  }

  App.addDays = function (dateStr, days) {
    var parts = dateStr.split('-');
    var d = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
    d.setDate(d.getDate() + days);
    return d.getFullYear() + '-' + App.pad2(d.getMonth() + 1) + '-' + App.pad2(d.getDate());
  };

  App.formatDateCN = function (dateStr) {
    if (!dateStr) return '';
    var parts = dateStr.split('-');
    return Number(parts[0]) + '年' + Number(parts[1]) + '月' + Number(parts[2]) + '日';
  };

  App.weekdayOf = function (dateStr) {
    var parts = dateStr.split('-');
    var d = new Date(Number(parts[0]), Number(parts[1]) - 1, Number(parts[2]));
    var n = d.getDay();
    return n === 0 ? 7 : n;
  };

  App.weekdayLabel = function (dateStr) {
    return ['星期一', '星期二', '星期三', '星期四', '星期五', '星期六', '星期日'][App.weekdayOf(dateStr) - 1];
  };

  App.rowKey = function (accountId, date) {
    return accountId + '|' + date;
  };

  App.setSync = function (mode) {
    var dot = document.getElementById('sync-dot');
    if (!dot) return;
    dot.classList.toggle('is-busy', mode === 'busy');
    dot.classList.toggle('is-off', mode === 'off');
    dot.title = mode === 'busy' ? '正在同步' : mode === 'off' ? '离线' : '自动刷新中';
  };

  // ------------------------------------------------------------ 接口封装

  function ApiError(status, code, message, details) {
    this.name = 'ApiError';
    this.status = status;
    this.code = code || 'error';
    this.message = message || '请求失败';
    this.details = details || {};
  }
  ApiError.prototype = Object.create(Error.prototype);
  App.ApiError = ApiError;

  App.api = async function (method, path, body) {
    var headers = { Accept: 'application/json' };
    var init = { method: method, headers: headers, credentials: 'same-origin' };
    if (body !== undefined && body !== null) {
      headers['Content-Type'] = 'application/json';
      init.body = JSON.stringify(body);
    }
    if (App.state.csrf && method !== 'GET') {
      headers['X-CSRF-Token'] = App.state.csrf;
    }

    var res;
    try {
      res = await fetch(path, init);
    } catch (err) {
      App.state.online = false;
      App.setSync('off');
      throw new ApiError(0, 'network', '网络连接失败，尚未确认保存');
    }
    App.state.online = true;

    var data = null;
    try {
      data = await res.json();
    } catch (err) {
      data = null;
    }

    if (res.status === 401) {
      if (App.onUnauthorized) App.onUnauthorized();
      throw new ApiError(401, 'unauthorized', (data && data.error && data.error.message) || '登录已失效');
    }
    if (!res.ok) {
      var e = (data && data.error) || {};
      throw new ApiError(res.status, e.code, e.message || '请求失败', e.details);
    }
    return data;
  };

  // ------------------------------------------------------------ 提示条

  App.toast = function (message, type, options) {
    options = options || {};
    var root = document.getElementById('toast-root');
    var node = App.el('div', { class: 'toast' + (type ? ' is-' + type : '') });
    node.appendChild(App.el('span', { text: message }));
    node.appendChild(App.el('span', { class: 'spacer' }));
    if (options.action && typeof options.action.onClick === 'function') {
      node.appendChild(App.el('button', {
        type: 'button',
        text: options.action.label,
        onClick: function () {
          node.remove();
          options.action.onClick();
        }
      }));
    }
    node.appendChild(App.el('button', { type: 'button', text: '关闭', onClick: function () { node.remove(); } }));
    root.appendChild(node);
    var duration = options.duration || (type === 'error' ? 6000 : 3500);
    setTimeout(function () {
      if (node.parentNode) node.remove();
    }, duration);
    return node;
  };

  // ------------------------------------------------------------ 弹层

  App.modal = function (options) {
    var root = document.getElementById('modal-root');
    var body = App.el('div', { class: 'modal-body' });
    if (options.body) App.append(body, options.body);

    var footer = App.el('div', { class: 'modal-footer' });
    (options.buttons || []).forEach(function (btn) {
      footer.appendChild(App.el('button', {
        type: 'button',
        class: 'btn ' + (btn.class || ''),
        text: btn.label,
        disabled: btn.disabled,
        onClick: function () { btn.onClick && btn.onClick(api); }
      }));
    });

    var card = App.el('div', { class: 'modal-card' + (options.wide ? ' is-wide' : '') },
      App.el('div', { class: 'modal-header' },
        App.el('h3', { text: options.title || '' }),
        App.el('button', { type: 'button', class: 'btn btn-ghost btn-sm', text: '关闭', onClick: function () { api.close(); } })
      ),
      body,
      footer
    );

    root.textContent = '';
    root.appendChild(card);
    root.hidden = false;

    function onKey(e) {
      if (e.key === 'Escape') api.close();
    }
    document.addEventListener('keydown', onKey);

    var api = {
      root: root,
      body: body,
      close: function () {
        document.removeEventListener('keydown', onKey);
        root.hidden = true;
        root.textContent = '';
        if (options.onClose) options.onClose();
      },
      setBusy: function (busy) {
        App.$$('button', footer).forEach(function (b) { b.disabled = busy; });
      }
    };

    root.onclick = function (e) {
      if (e.target === root && options.dismissible !== false) api.close();
    };

    return api;
  };

  App.confirm = function (message, options) {
    options = options || {};
    return new Promise(function (resolve) {
      // 只认第一次结果：按钮先定结果再关闭，否则 onClose 会抢先 resolve(false)
      var settled = false;
      function done(value) {
        if (settled) return;
        settled = true;
        resolve(value);
      }
      App.modal({
        title: options.title || '请确认',
        body: App.el('div', { text: message }),
        buttons: [
          { label: options.cancelText || '取消', onClick: function (m) { done(false); m.close(); } },
          {
            label: options.confirmText || '确认',
            class: options.danger ? 'btn-danger' : 'btn-primary',
            onClick: function (m) { done(true); m.close(); }
          }
        ],
        onClose: function () { done(false); }
      });
    });
  };

  // ------------------------------------------------------------ 偏好

  var THEMES = { light: true, dark: true, auto: true };
  var darkQuery = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

  /** 主题取值 → 实际要用的浅色/深色（跟随系统时看系统设置）。 */
  App.resolveTheme = function (value) {
    var theme = THEMES[value] ? value : 'light';
    if (theme === 'auto') {
      return darkQuery && darkQuery.matches ? 'dark' : 'light';
    }
    return theme;
  };

  App.applyPrefs = function () {
    document.body.classList.toggle('compact', !!App.state.prefs.compact);

    var resolved = App.resolveTheme(App.state.prefs.theme);
    var root = document.documentElement;
    if (root.getAttribute('data-theme') !== resolved) {
      root.setAttribute('data-theme', resolved);
    }
    var meta = document.querySelector('meta[name="theme-color"]');
    if (meta) {
      meta.setAttribute('content', resolved === 'dark' ? '#1b1916' : '#f6f2ea');
    }
  };

  /** 切换主题：立刻生效，记到本地和账号偏好里。 */
  App.setTheme = function (value) {
    if (!THEMES[value]) {
      return false;
    }
    App.state.prefs.theme = value;
    App.applyPrefs();
    App.saveLocalPrefs();
    App.saveServerPrefs();
    return true;
  };

  if (darkQuery) {
    var onSystemChange = function () {
      if (App.state.prefs.theme === 'auto') {
        App.applyPrefs();
      }
    };
    if (darkQuery.addEventListener) {
      darkQuery.addEventListener('change', onSystemChange);
    } else if (darkQuery.addListener) {
      darkQuery.addListener(onSystemChange);
    }
  }

  App.loadLocalPrefs = function () {
    try {
      var raw = window.localStorage.getItem('pqb.prefs');
      if (raw) {
        var parsed = JSON.parse(raw);
        if (parsed && typeof parsed === 'object') {
          App.state.prefs = Object.assign(App.state.prefs, parsed);
        }
      }
      var filters = window.localStorage.getItem('pqb.filters');
      if (filters) {
        var f = JSON.parse(filters);
        if (f && typeof f === 'object') {
          App.state.filters = Object.assign(App.state.filters, f);
        }
      }
    } catch (err) {
      // 忽略损坏的本地存储
    }
    App.applyPrefs();
  };

  App.saveLocalPrefs = function () {
    try {
      window.localStorage.setItem('pqb.prefs', JSON.stringify(App.state.prefs));
    } catch (err) {
      // 忽略
    }
  };

  App.saveLocalFilters = function () {
    try {
      window.localStorage.setItem('pqb.filters', JSON.stringify(App.state.filters));
    } catch (err) {
      // 忽略
    }
  };

  App.saveServerPrefs = function () {
    return App.api('PATCH', '/api/preferences', { preferences: App.state.prefs }).catch(function () {
      // 偏好保存失败不阻塞使用
    });
  };
})();
