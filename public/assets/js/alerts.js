/* 排期本 · 主动告警（设置页卡片 + 看板提醒条） */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;

  var root = null;
  var listBox = null;
  var headBox = null;
  var state = { alerts: [], unread: 0, rules: null, ready: true, note: '', scanning: false };

  var STATUS_LABELS = {
    sent: '已推送',
    in_app: '只在站内',
    pending: '等渠道',
    deferred: '免打扰中',
    failed: '推送失败'
  };

  var STATUS_CLASS = {
    sent: 'badge badge-today',
    in_app: 'badge badge-muted',
    pending: 'badge badge-muted',
    deferred: 'badge badge-warn',
    failed: 'badge badge-danger'
  };

  function fmtTime(value) {
    if (!value) return '';
    return String(value).replace('T', ' ').slice(0, 16);
  }

  // ------------------------------------------------------------ 加载

  async function refresh() {
    try {
      var res = await App.api('GET', '/api/alerts?limit=50');
      state.alerts = res.alerts || [];
      state.unread = res.unread_count || 0;
      state.rules = res.rules || null;
      state.ready = res.ready !== false;
      state.note = '';
      App.alerts.cache = state.alerts;
    } catch (err) {
      state.alerts = [];
      state.unread = 0;
      state.ready = false;
      state.note = err.message || '告警加载失败';
      App.alerts.cache = [];
    }
    paint();
  }

  // ------------------------------------------------------------ 渲染

  function paint() {
    if (!root) return;
    App.clear(headBox);
    App.clear(listBox);

    if (!state.ready) {
      headBox.appendChild(el('div', { class: 'notice notice-warn', text: state.note || '告警表还没建好：请在 phpMyAdmin 里执行 database/migrations/011_alerts.sql' }));
      return;
    }

    var rules = state.rules || {};
    headBox.appendChild(el('div', { class: 'muted', text:
      '规则：某个账号连续 ' + (rules.streak_days || 3) + ' 天有漏发、某个钟点连续 ' + (rules.hour_misses || 3) +
      ' 次漏发、启用中的模型通道最近 ' + (rules.ai_fails || 3) + ' 次调用全失败。' +
      '同一条提醒 ' + (rules.dedupe_hours || 24) + ' 小时内不重复发；没配企微 / 飞书 / 邮件时只在站内显示。' }));

    headBox.appendChild(el('div', { class: 'field-row' },
      el('span', { class: state.unread ? 'badge badge-danger' : 'badge badge-muted', text: state.unread ? '未读 ' + state.unread + ' 条' : '没有未读' }),
      el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: state.scanning ? '扫描中…' : '立即扫描',
        disabled: state.scanning,
        onClick: scan
      }),
      el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: '全部标记已读',
        disabled: !state.unread,
        onClick: function () { ack({ all: true }); }
      })
    ));

    if (!state.alerts.length) {
      listBox.appendChild(el('div', { class: 'muted', text: '目前没有告警。' }));
      return;
    }

    state.alerts.forEach(function (a) {
      var channels = (a.channels || []).map(function (c) {
        return (c.ok ? '✓ ' : '✗ ') + (c.name || c.type || '渠道') + (c.message ? '：' + c.message : '');
      });
      listBox.appendChild(el('div', { class: 'alert-item' + (a.read_at ? '' : ' is-unread') },
        el('div', { class: 'alert-head' },
          el('span', { class: 'badge badge-muted', text: a.type_label || a.alert_type }),
          el('strong', { class: 'alert-title', text: a.title }),
          el('span', { class: STATUS_CLASS[a.status] || 'badge badge-muted', text: STATUS_LABELS[a.status] || a.status })
        ),
        el('div', { class: 'alert-body', text: a.body || '' }),
        channels.length ? el('div', { class: 'muted', text: channels.join('；') }) : null,
        a.error_message ? el('div', { class: 'form-error', text: '推送失败：' + a.error_message }) : null,
        el('div', { class: 'alert-foot' },
          el('span', { class: 'muted', text: '发现于 ' + fmtTime(a.first_seen_at) + (a.sent_count > 1 ? '，已发 ' + a.sent_count + ' 次' : '') }),
          a.read_at
            ? el('span', { class: 'muted', text: '已读' })
            : el('button', { type: 'button', class: 'btn btn-ghost btn-sm', text: '标记已读', onClick: function () { ack({ ids: [a.id] }); } })
        )
      ));
    });
  }

  // ------------------------------------------------------------ 操作

  async function scan() {
    state.scanning = true;
    paint();
    try {
      var res = await App.api('POST', '/api/alerts/scan', {});
      var msg = '扫描完成：发现 ' + (res.detected || 0) + ' 条，已推送 ' + (res.sent || 0) + ' 条，站内 ' + (res.in_app || 0) + ' 条';
      if (res.deferred) msg += '，免打扰中 ' + res.deferred + ' 条';
      if (res.failed) msg += '，推送失败 ' + res.failed + ' 条';
      if (res.skipped) msg += '，' + res.skipped + ' 条 24 小时内已发过';
      App.toast(msg, res.failed ? 'warn' : undefined, { duration: 7000 });
    } catch (err) {
      App.toast(err.message || '扫描失败', 'error');
    } finally {
      state.scanning = false;
      await refresh();
    }
  }

  async function ack(payload) {
    try {
      var res = await App.api('POST', '/api/alerts/ack', payload);
      App.toast('已标记 ' + (res.updated || 0) + ' 条为已读');
    } catch (err) {
      App.toast(err.message || '操作失败', 'error');
    }
    await refresh();
  }

  // ------------------------------------------------------------ 对外

  App.alerts = {
    cache: [],
    refresh: refresh,
    focus: function () {
      if (!root) return;
      root.scrollIntoView({ behavior: 'smooth', block: 'start' });
      root.classList.add('is-highlight');
      setTimeout(function () { root.classList.remove('is-highlight'); }, 2200);
    }
  };

  App.alertsSettings = {
    build: function () {
      root = el('section', { class: 'card settings-card', id: 'alerts-card' }, el('h3', { text: '主动告警' }));
      headBox = el('div', { class: 'form' });
      listBox = el('div', { class: 'alert-list' });
      root.appendChild(headBox);
      root.appendChild(listBox);
      return root;
    },
    refresh: refresh
  };
})();
