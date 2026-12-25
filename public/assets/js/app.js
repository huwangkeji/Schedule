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
    if (message) {
      dom.loginError.textContent = message;
      dom.loginError.hidden = false;
    } else {
      dom.loginError.hidden = true;
    }
    setTimeout(function () { dom.loginName.focus(); }, 30);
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

  // ------------------------------------------------------------ 登录与会话

  App.onUnauthorized = function () {
    if (!App.state.user) return;
    App.state.user = null;
    stopRefresh();
    loaded = {};
    showLogin('登录已过期，请重新登录');
  };

  App.logout = async function () {
    try {
      await App.api('DELETE', '/api/session');
    } catch (err) {
      // 即使请求失败也回到登录页
    }
    App.state.user = null;
    App.state.csrf = null;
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

  async function submitLogin(e) {
    e.preventDefault();
    dom.loginError.hidden = true;
    var login = dom.loginName.value.trim();
    var password = dom.loginPassword.value;
    if (!login || !password) {
      dom.loginError.textContent = '请填写登录名和密码';
      dom.loginError.hidden = false;
      return;
    }

    dom.loginSubmit.disabled = true;
    try {
      var res = await App.api('POST', '/api/session', { login: login, password: password });
      applySession(res);
      App.state.date = App.state.today;
      loaded = {};
      dom.loginPassword.value = '';
      showMain();
      startRefresh();
    } catch (err) {
      dom.loginError.textContent = err.message || '登录失败';
      dom.loginError.hidden = false;
    } finally {
      dom.loginSubmit.disabled = false;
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
      userName: byId('user-name'),
      logoutBtn: byId('logout-btn')
    };

    App.loadLocalPrefs();

    dom.form.addEventListener('submit', submitLogin);
    dom.logoutBtn.addEventListener('click', function () { App.logout(); });

    document.addEventListener('click', function (e) {
      var btn = e.target.closest ? e.target.closest('[data-tab]') : null;
      if (!btn) return;
      if (!App.state.user) return;
      switchTab(btn.dataset.tab, false);
    });

    document.addEventListener('visibilitychange', function () {
      if (!document.hidden) tick();
    });

    try {
      var res = await App.api('GET', '/api/session');
      applySession(res);
      if (res.authenticated) {
        showMain();
        startRefresh();
      } else {
        showLogin();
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
