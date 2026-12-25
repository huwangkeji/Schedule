/* 排期本 · 日历订阅（iCal） */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;

  var root = null;
  var body = null;
  var state = { status: null, fresh: null, busy: false };

  async function refresh() {
    try {
      state.status = await App.api('GET', '/api/ical');
    } catch (err) {
      state.status = { ready: false, note: err.message || '订阅状态读取失败' };
    }
    paint();
  }

  function paint() {
    if (!root) return;
    App.clear(body);

    var st = state.status || {};
    if (st.ready === false) {
      body.appendChild(el('div', { class: 'notice notice-warn', text: st.note || '订阅功能还没准备好：请先执行 010_open.sql' }));
      return;
    }

    body.appendChild(el('div', { class: 'muted', text:
      '把订阅地址加到手机或电脑的日历里，未来 ' + (st.days || 30) + ' 天的排期会自动同步；已经勾过的会标成 [已发]。' +
      '订阅地址相当于一把钥匙，别发到公开的地方。' }));

    body.appendChild(el('div', { class: 'kv' },
      el('span', { text: '当前状态' }),
      el('span', { text: st.active ? '已启用（生成于 ' + fmt(st.created_at) + '）' : '未启用' })
    ));
    if (st.active && st.last_used_at) {
      body.appendChild(el('div', { class: 'kv' }, el('span', { text: '最近同步' }), el('span', { text: fmt(st.last_used_at) })));
    }

    if (state.fresh) {
      body.appendChild(el('div', { class: 'notice notice-ok', text: '订阅地址只显示这一次，请先复制保存。' }));
      body.appendChild(addressRow('https 地址', state.fresh.url));
      body.appendChild(addressRow('webcal 地址', state.fresh.webcal_url));
    }

    body.appendChild(el('div', { class: 'field-row' },
      el('button', {
        type: 'button',
        class: 'btn btn-primary btn-sm',
        text: st.active ? '重新生成（旧地址立刻失效）' : '生成订阅地址',
        disabled: state.busy,
        onClick: rotate
      }),
      st.active ? el('button', {
        type: 'button',
        class: 'btn btn-ghost btn-sm',
        text: '停用订阅',
        disabled: state.busy,
        onClick: revoke
      }) : null
    ));

    if (st.active && !state.fresh) {
      body.appendChild(el('div', { class: 'field-hint', text: '地址只在生成时显示一次；忘了就重新生成一个。' }));
    }
  }

  function addressRow(label, value) {
    var input = el('input', { type: 'text', class: 'input', value: value, readonly: true });
    return el('div', { class: 'field' },
      el('span', { class: 'field-label', text: label }),
      el('div', { class: 'field-row' },
        input,
        el('button', {
          type: 'button',
          class: 'btn btn-sm',
          text: '复制',
          onClick: function () {
            App.copyText(value).then(function () {
              App.toast('已复制');
            }).catch(function () {
              input.select();
              App.toast('复制失败，请手动复制', 'error');
            });
          }
        })
      )
    );
  }

  function fmt(value) {
    if (!value) return '—';
    return String(value).replace('T', ' ').slice(0, 16);
  }

  async function rotate() {
    if (state.status && state.status.active) {
      var ok = await App.confirm('重新生成后，现在用的订阅地址会立刻失效，日历里要重新添加一次。确定吗？', {
        confirmText: '重新生成'
      });
      if (!ok) return;
    }
    state.busy = true;
    paint();
    try {
      state.fresh = await App.api('POST', '/api/ical/rotate', {});
      App.toast('订阅地址已生成');
    } catch (err) {
      App.toast(err.message || '生成失败', 'error');
    } finally {
      state.busy = false;
      await refresh();
    }
  }

  async function revoke() {
    var ok = await App.confirm('停用后，日历里已经加过的订阅会停止更新。确定吗？', { confirmText: '停用', danger: true });
    if (!ok) return;
    state.busy = true;
    paint();
    try {
      await App.api('DELETE', '/api/ical');
      state.fresh = null;
      App.toast('订阅已停用');
    } catch (err) {
      App.toast(err.message || '停用失败', 'error');
    } finally {
      state.busy = false;
      await refresh();
    }
  }

  App.icalSettings = {
    build: function () {
      root = el('section', { class: 'card settings-card', id: 'ical-card' }, el('h3', { text: '日历订阅（iCal）' }));
      body = el('div', { class: 'form' });
      root.appendChild(body);
      return root;
    },
    refresh: refresh
  };
})();
