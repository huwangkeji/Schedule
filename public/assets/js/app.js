/* 排期本 · 启动、登录、页签与自动刷新 */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;

  var TABS = ['day', 'week', 'accounts', 'notes', 'memory', 'contents', 'dashboard', 'settings'];
  // 普通成员用不了这些页签（接口层也会拦），直接藏起来省得点了报错
  var MEMBER_HIDDEN_TABS = ['accounts', 'contents', 'dashboard'];

  function isMember() {
    return !!(App.state.user && App.state.user.role === 'member');
  }

  function applyRole() {
    var member = isMember();
    document.body.classList.toggle('is-member', member);
    App.$$('[data-tab]').forEach(function (btn) {
      if (MEMBER_HIDDEN_TABS.indexOf(btn.dataset.tab) !== -1) btn.hidden = member;
    });
  }
  var REFRESH_MS = 15000;

  var dom = {};
  var loaded = {};
  var refreshTimer = null;

  function byId(id) {
    return document.getElementById(id);
  }

  // ------------------------------------------------------------ 视图切换

  function showLogin(message) {
    dom.main.hidden = true;
    dom.login.hidden = false;
    dom.setupHint.hidden = !App.state.needsSetup;
    refreshLoginCard();
    if (message) {
      dom.loginError.textContent = message;
      dom.loginError.hidden = false;
    } else {
      dom.loginError.hidden = true;
    }
    setTimeout(function () { dom.loginName.focus(); }, 30);
  }

  /** 登录卡片上的提示与按钮：有没有等着绑定的微信、能不能扫码。 */
  function refreshLoginCard() {
    var pending = App.state.wechatPending || null;
    var wechatEnabled = !!(App.state.wechatLogin && App.state.wechatLogin.enabled);

    if (dom.wechatPending) {
      if (pending) {
        var who = pending.nickname ? '「' + pending.nickname + '」' : '';
        dom.wechatPending.textContent = '微信' + who + '还没绑定账号：请用账号密码登录一次完成绑定。';
        dom.wechatPending.hidden = false;
      } else {
        dom.wechatPending.hidden = true;
      }
    }
    dom.loginSubmit.textContent = pending ? '绑定并登录' : '登录';
    dom.loginExtra.hidden = !!pending;
    dom.loginWechat.hidden = !wechatEnabled;
  }

  function showMain() {
    dom.login.hidden = true;
    dom.main.hidden = false;
    dom.userName.textContent = App.state.user ? App.state.user.login : '';
    applyRole();
    if (isMember() && MEMBER_HIDDEN_TABS.indexOf(App.state.tab) !== -1) {
      App.state.tab = 'day';
    }
    switchTab(App.state.tab, true);
    // 告警缓存给看板的提醒条用；成员也能看告警
    if (App.alerts && App.alerts.refresh) App.alerts.refresh();
  }

  function applySession(res) {
    App.state.csrf = res.csrf_token || App.state.csrf;
    App.state.needsSetup = !!res.needs_setup;
    App.state.wechatLogin = res.wechat_login || null;
    App.state.wechatPending = res.wechat_pending || null;
    App.state.sessionFlags = res.session || null;
    if (res.today) App.state.today = res.today;
    if (res.authenticated) {
      App.state.user = res.user;
      if (res.preferences && typeof res.preferences === 'object') {
        App.state.prefs = Object.assign(App.state.prefs, res.preferences);
        App.applyPrefs();
        App.saveLocalPrefs();
      }
      if (!App.state.date) App.state.date = App.state.today;
    } else {
      App.state.user = null;
    }
    applySessionFlags();
  }

  async function switchTab(tab, force) {
    if (TABS.indexOf(tab) === -1) tab = 'day';
    if (isMember() && MEMBER_HIDDEN_TABS.indexOf(tab) !== -1) tab = 'day';
    App.state.tab = tab;

    App.$$('[data-tab]').forEach(function (btn) {
      var active = btn.dataset.tab === tab;
      btn.classList.toggle('is-active', active);
      btn.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    TABS.forEach(function (name) {
      var page = byId('page-' + name);
      if (page) page.hidden = name !== tab;
    });

    // 每次进入都从"今日排期"开始：打开就能勾，不用来回找页签
    var view = App.views[tab];
    if (!view || !view.load) return;
    if (tab === 'settings') {
      if (force || !loaded[tab]) {
        loaded[tab] = true;
        view.load();
      }
      return;
    }
    if (tab === 'notes' && loaded[tab] && !force) {
      await view.load({ soft: true });
      return;
    }
    loaded[tab] = true;
    await view.load();
  }

  App.switchTab = switchTab;

  // ------------------------------------------------------------ 自动刷新

  function busy() {
    var modalRoot = byId('modal-root');
    if (modalRoot && !modalRoot.hidden) return true;
    return Object.keys(App.state.savingRows).length > 0;
  }

  function tick() {
    if (document.hidden || !App.state.user) return;
    if (busy()) return;
    var tab = App.state.tab;
    if (tab === 'day') {
      App.views.day.load({ skipEnsure: true });
      // 提醒卡片自己判断要不要刷新（服务端 3 小时才重新生成）
      if (App.ai) App.ai.ensure(App.state.today);
    } else if (tab === 'week') {
      App.views.week.load(null, { skipEnsure: true });
    } else if (tab === 'notes') {
      App.views.notes.load({ soft: true });
    }
  }

  function startRefresh() {
    stopRefresh();
    refreshTimer = setInterval(tick, REFRESH_MS);
    if (App.notify) App.notify.start();
  }

  function stopRefresh() {
    if (refreshTimer) {
      clearInterval(refreshTimer);
      refreshTimer = null;
    }
    if (App.notify) App.notify.stop();
  }

  // ------------------------------------------------------------ 公共环境（网吧等公用电脑）

  var heartbeatTimer = null;
  var beaconBound = false;

  function isPublicEnv() {
    return !!(App.state.user && App.state.sessionFlags && App.state.sessionFlags.public_env);
  }

  /** 公共环境：页面开着就定期报到；页面一关就发信标，让服务端把这次登录作废。 */
  function applySessionFlags() {
    if (isPublicEnv()) {
      startHeartbeat();
      bindBeacon(App.state.sessionFlags.beacon_token);
    } else {
      stopHeartbeat();
    }
  }

  function startHeartbeat() {
    if (heartbeatTimer) return;
    // 15 秒一次：和页面自动刷新同一个节奏；别的标签页还开着时，关掉一个页面也不会被误判成走了
    heartbeatTimer = setInterval(function () {
      if (!App.state.user) return;
      App.api('POST', '/api/session/heartbeat').catch(function () {});
    }, 15000);
  }

  function stopHeartbeat() {
    if (heartbeatTimer) {
      clearInterval(heartbeatTimer);
      heartbeatTimer = null;
    }
  }

  function bindBeacon(token) {
    if (beaconBound || !token) return;
    beaconBound = true;
    window.addEventListener('pagehide', function () {
      if (!isPublicEnv()) return;
      var body = JSON.stringify({ token: token });
      try {
        if (navigator.sendBeacon) {
          navigator.sendBeacon('/api/session/beacon-logout', new Blob([body], { type: 'application/json' }));
        } else {
          fetch('/api/session/beacon-logout', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: body,
            keepalive: true,
            credentials: 'same-origin'
          });
        }
      } catch (err) {
        // 关页面时发不出去也没关系，服务端还有「多久没动静就掉线」兜底
      }
    });
  }

  /** 公共环境退出：把本机记住的偏好和筛选也清掉，别留给下一个人。 */
  function clearLocalForPublic() {
    try {
      window.localStorage.removeItem('pqb.prefs');
      window.localStorage.removeItem('pqb.filters');
    } catch (err) {
      // 忽略
    }
  }

  // ------------------------------------------------------------ 登录与会话

  App.onUnauthorized = function () {
    if (!App.state.user) return;
    var wasPublic = isPublicEnv();
    App.state.user = null;
    App.state.sessionFlags = null;
    stopRefresh();
    stopHeartbeat();
    if (wasPublic) clearLocalForPublic();
    loaded = {};
    showLogin('登录已过期，请重新登录');
  };

  App.logout = async function () {
    var wasPublic = isPublicEnv();
    try {
      await App.api('DELETE', '/api/session');
    } catch (err) {
      // 即使请求失败也回到登录页
    }
    App.state.user = null;
    App.state.csrf = null;
    App.state.sessionFlags = null;
    App.state.wechatPending = null;
    // 回到登录页就当重新开始：下次登录从「今日排期」进，别把上一个人的页签带给下一个人
    App.state.tab = 'day';
    App.state.day = null;
    App.state.week = null;
    App.state.lastOp = null;
    App.state.rowOverrides = {};
    App.state.unconfirmed = {};
    if (App.ai) App.ai.reset();
    if (App.views.dashboard && App.views.dashboard.reset) App.views.dashboard.reset();
    loaded = {};
    stopRefresh();
    stopHeartbeat();
    if (wasPublic) clearLocalForPublic();
    // 退出后重新拿一次会话信息：安全令牌要换新的，微信待绑定状态也要跟着刷新
    try {
      applySession(await App.api('GET', '/api/session'));
    } catch (err) {
      // 拿不到就按未登录处理
    }
    showLogin();
  };

  App.goDay = function (date, accountId) {
    if (date) {
      App.state.date = date;
      App.state.lastOp = null;
      App.state.unconfirmed = {};
    }
    switchTab('day', true).then(function () {
      if (accountId) {
        setTimeout(function () { App.views.day.focusAccount(accountId); }, 350);
      }
    });
  };

  function showError(message) {
    dom.loginError.textContent = message;
    dom.loginError.hidden = false;
  }

  /** 账号密码登录。opts.publicEnv = true 时走「公共环境」：不记账号、关浏览器掉线。 */
  async function doLogin(opts) {
    opts = opts || {};
    dom.loginError.hidden = true;
    var login = dom.loginName.value.trim();
    var password = dom.loginPassword.value;
    if (!login || !password) {
      showError('请填写登录名和密码');
      return;
    }

    var pending = App.state.wechatPending || null;
    dom.loginSubmit.disabled = true;
    dom.loginPublic.disabled = true;
    try {
      var res;
      if (pending && !opts.publicEnv) {
        // 扫码后第一次：账号密码登录一次，顺手把这个微信绑上。
        // 绑定接口要校验安全令牌，页面开久了令牌会过期，先换一张新的再提交
        try {
          var fresh = await App.api('GET', '/api/session');
          App.state.csrf = fresh.csrf_token || App.state.csrf;
        } catch (err) {
          // 拿不到新令牌就按原来那张试
        }
        res = await App.api('POST', '/api/wechat/bind', {
          login: login,
          password: password,
          remember: !!dom.remember.checked
        });
      } else {
        res = await App.api('POST', '/api/session', {
          login: login,
          password: password,
          remember: !!dom.remember.checked,
          public_env: !!opts.publicEnv
        });
      }
      applySession(res);
      App.state.date = App.state.today;
      loaded = {};
      dom.loginPassword.value = '';
      showMain();
      startRefresh();
    } catch (err) {
      showError(err.message || '登录失败');
    } finally {
      dom.loginSubmit.disabled = false;
      dom.loginPublic.disabled = false;
    }
  }

  async function submitLogin(e) {
    e.preventDefault();
    await doLogin({ publicEnv: false });
  }

  /** 微信扫码：跳到微信的二维码页，扫完微信会把浏览器带回 /api/wechat/callback。 */
  async function startWechatLogin() {
    dom.loginError.hidden = true;
    dom.loginWechat.disabled = true;
    try {
      var res = await App.api('GET', '/api/wechat/qr');
      if (res && res.url) {
        window.location.href = res.url;
        return;
      }
      showError('没有拿到扫码地址，请稍后再试');
    } catch (err) {
      showError(err.message || '微信扫码登录暂时不可用');
    } finally {
      dom.loginWechat.disabled = false;
    }
  }

  // ------------------------------------------------------------ 启动

  async function boot() {
    dom = {
      login: byId('login-view'),
      main: byId('main-view'),
      form: byId('login-form'),
      loginName: byId('login-name'),
      loginPassword: byId('login-password'),
      loginSubmit: byId('login-submit'),
      loginError: byId('login-error'),
      setupHint: byId('setup-hint'),
      remember: byId('login-remember'),
      loginExtra: byId('login-extra'),
      loginPublic: byId('login-public'),
      loginWechat: byId('login-wechat'),
      wechatPending: byId('wechat-pending'),
      userName: byId('user-name'),
      logoutBtn: byId('logout-btn')
    };

    App.loadLocalPrefs();

    dom.form.addEventListener('submit', submitLogin);
    dom.loginPublic.addEventListener('click', function () { doLogin({ publicEnv: true }); });
    dom.loginWechat.addEventListener('click', startWechatLogin);
    dom.logoutBtn.addEventListener('click', function () { App.logout(); });

    document.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('[data-tab]') : null;
      if (!btn) return;
      if (!App.state.user) return;
      switchTab(btn.dataset.tab, false);
    });

    document.addEventListener('visibilitychange', function () {
      if (document.hidden) return;
      tick();
      // 后台标签页的定时器会被浏览器降频，切回前台先补一次心跳，别被当成已经走了
      if (isPublicEnv()) {
        App.api('POST', '/api/session/heartbeat').catch(function () {});
      }
    });

    // 微信扫码回来时带在地址上的提示：显示一次就把地址清干净
    var flash = '';
    try {
      var params = new URLSearchParams(window.location.search);
      flash = params.get('wechat_msg') || '';
      if (flash || params.has('wechat')) {
        params.delete('wechat_msg');
        params.delete('wechat');
        var query = params.toString();
        window.history.replaceState(null, '', window.location.pathname + (query ? '?' + query : ''));
      }
    } catch (err) {
      // 老浏览器没有 URLSearchParams 就不管地址上的提示
    }

    try {
      var res = await App.api('GET', '/api/session');
      applySession(res);
      if (res.authenticated) {
        showMain();
        startRefresh();
      } else {
        showLogin(flash);
      }
    } catch (err) {
      showLogin('无法连接服务器，请确认服务已启动后刷新页面');
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
})();
