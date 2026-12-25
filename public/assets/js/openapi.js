/* 排期本 · 开放接口与 Webhook（设置页卡片，仅管理员） */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;

  var root = null;
  var keysBox = null;
  var hooksBox = null;
  var logsBox = null;
  var state = {
    keys: [],
    scopes: [],
    hooks: [],
    events: [],
    deliveries: [],
    pendingCount: 0,
    maxAttempts: 5,
    freshKey: null,
    freshSecret: null,
    filterHook: 0,
    filterStatus: '',
    note: ''
  };

  var DELIVERY_LABELS = { sent: '已送达', pending: '待重试', failed: '已放弃' };
  var DELIVERY_CLASS = { sent: 'badge badge-today', pending: 'badge badge-warn', failed: 'badge badge-danger' };

  function fmt(value) {
    if (!value) return '—';
    return String(value).replace('T', ' ').slice(0, 16);
  }

  // ------------------------------------------------------------ 加载

  async function refresh() {
    try {
      var res = await Promise.all([
        App.api('GET', '/api/open/keys'),
        App.api('GET', '/api/open/webhooks'),
        App.api('GET', '/api/open/deliveries?limit=30' + (state.filterHook ? '&webhook_id=' + state.filterHook : '') +
          (state.filterStatus ? '&status=' + state.filterStatus : ''))
      ]);
      state.keys = res[0].keys || [];
      state.scopes = res[0].scopes || [];
      state.hooks = res[1].webhooks || [];
      state.events = res[1].events || [];
      state.deliveries = res[2].deliveries || [];
      state.pendingCount = res[2].pending_count || 0;
      state.maxAttempts = res[2].max_attempts || 5;
      state.note = '';
    } catch (err) {
      state.note = err.message || '开放接口加载失败';
    }
    paint();
  }

  // ------------------------------------------------------------ 渲染

  function paint() {
    if (!root) return;
    if (state.note) {
      App.clear(keysBox);
      keysBox.appendChild(el('div', { class: 'notice notice-warn', text: state.note }));
      App.clear(hooksBox);
      App.clear(logsBox);
      return;
    }
    paintKeys();
    paintHooks();
    paintLogs();
  }

  function paintKeys() {
    App.clear(keysBox);
    keysBox.appendChild(el('div', { class: 'muted', text:
      'API Key 用来让别的程序读写排期：只读 Key 只能查，写入 Key 还能勾选时间格。' +
      'Key 只在创建时显示一次，系统里只存哈希，丢了就重新建一个。' }));

    if (state.freshKey) {
      keysBox.appendChild(el('div', { class: 'notice notice-ok', text: '新 Key 只显示这一次，请马上复制保存。' }));
      keysBox.appendChild(el('div', { class: 'field' },
        el('span', { class: 'field-label', text: state.freshKey.name + '（' + (state.freshKey.scope_label || '') + '）' }),
        el('div', { class: 'field-row' },
          el('input', { type: 'text', class: 'input', value: state.freshKey.key, readonly: true }),
          el('button', {
            type: 'button',
            class: 'btn btn-sm',
            text: '复制',
            onClick: function () {
              App.copyText(state.freshKey.key).then(function () { App.toast('已复制'); })
                .catch(function () { App.toast('复制失败，请手动复制', 'error'); });
            }
          })
        )
      ));
    }

    if (!state.keys.length) {
      keysBox.appendChild(el('div', { class: 'muted', text: '还没有 API Key。' }));
    }
    state.keys.forEach(function (k) {
      keysBox.appendChild(el('div', { class: 'model-row' + (k.revoked ? ' is-revoked' : '') },
        el('div', { class: 'model-main' },
          el('div', { class: 'model-name' },
            el('strong', { text: k.name }),
            el('span', { class: 'badge badge-muted', text: k.scope_label || k.scope }),
            k.revoked ? el('span', { class: 'badge badge-danger', text: '已吊销' }) : null
          ),
          el('div', { class: 'model-sub', text: k.key_prefix + ' · 创建于 ' + fmt(k.created_at) +
            (k.last_used_at ? ' · 最近用过 ' + fmt(k.last_used_at) : ' · 还没用过') })
        ),
        k.revoked ? null : el('div', { class: 'model-actions' },
          el('button', {
            type: 'button',
            class: 'btn btn-ghost btn-sm',
            text: '吊销',
            onClick: function () { revokeKey(k); }
          })
        )
      ));
    });

    keysBox.appendChild(el('div', { class: 'field-row' },
      el('button', { type: 'button', class: 'btn btn-primary btn-sm', text: '新建 API Key', onClick: function () { openKeyModal(); } })
    ));
  }

  function paintHooks() {
    App.clear(hooksBox);
    hooksBox.appendChild(el('div', { class: 'muted', text:
      'Webhook 会在排期变更、勾选变更时把事件推到你自己的地址；' +
      '请求头带 X-Paiqiben-Signature（HMAC-SHA256），失败会按 1、5、30、120、360 分钟重试，最多 ' + state.maxAttempts + ' 次。' }));

    if (state.freshSecret) {
      hooksBox.appendChild(el('div', { class: 'notice notice-ok', text: '签名密钥只显示这一次，用来校验推送确实来自排期本。' }));
      hooksBox.appendChild(el('div', { class: 'field' },
        el('span', { class: 'field-label', text: state.freshSecret.name + ' 的签名密钥' }),
        el('div', { class: 'field-row' },
          el('input', { type: 'text', class: 'input', value: state.freshSecret.secret, readonly: true }),
          el('button', {
            type: 'button',
            class: 'btn btn-sm',
            text: '复制',
            onClick: function () {
              App.copyText(state.freshSecret.secret).then(function () { App.toast('已复制'); })
                .catch(function () { App.toast('复制失败，请手动复制', 'error'); });
            }
          })
        )
      ));
    }

    if (!state.hooks.length) {
      hooksBox.appendChild(el('div', { class: 'muted', text: '还没有 Webhook。' }));
    }
    state.hooks.forEach(function (h) {
      hooksBox.appendChild(el('div', { class: 'model-row' + (h.enabled ? '' : ' is-revoked') },
        el('div', { class: 'model-main' },
          el('div', { class: 'model-name' },
            el('strong', { text: h.name }),
            (h.event_labels || []).map(function (label) { return el('span', { class: 'badge badge-muted', text: label }); }),
            h.enabled ? null : el('span', { class: 'badge badge-warn', text: '已停用' }),
            h.pending_count ? el('span', { class: 'badge badge-warn', text: '待重试 ' + h.pending_count }) : null
          ),
          el('div', { class: 'model-sub', text: h.url }),
          h.last_error ? el('div', { class: 'form-error', text: '最近一次失败：' + h.last_error }) : null
        ),
        el('div', { class: 'model-actions' },
          el('button', { type: 'button', class: 'btn btn-sm', text: '测试', onClick: function () { testHook(h); } }),
          el('button', { type: 'button', class: 'btn btn-sm', text: '编辑', onClick: function () { openHookModal(h); } }),
          el('button', { type: 'button', class: 'btn btn-ghost btn-sm', text: '删除', onClick: function () { removeHook(h); } })
        )
      ));
    });

    hooksBox.appendChild(el('div', { class: 'field-row' },
      el('button', { type: 'button', class: 'btn btn-primary btn-sm', text: '新建 Webhook', onClick: function () { openHookModal(null); } })
    ));
  }

  function paintLogs() {
    App.clear(logsBox);

    var hookSel = el('select', { class: 'input input-sm' });
    hookSel.appendChild(el('option', { value: '0', text: '全部地址', selected: !state.filterHook }));
    state.hooks.forEach(function (h) {
      hookSel.appendChild(el('option', { value: String(h.id), text: h.name, selected: state.filterHook === h.id }));
    });
    hookSel.addEventListener('change', function () {
      state.filterHook = Number(hookSel.value) || 0;
      refresh();
    });

    var statusSel = el('select', { class: 'input input-sm' });
    [['', '全部状态'], ['sent', '已送达'], ['pending', '待重试'], ['failed', '已放弃']].forEach(function (pair) {
      statusSel.appendChild(el('option', { value: pair[0], text: pair[1], selected: state.filterStatus === pair[0] }));
    });
    statusSel.addEventListener('change', function () {
      state.filterStatus = statusSel.value;
      refresh();
    });

    logsBox.appendChild(el('div', { class: 'field-row' },
      el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '地址' }), hookSel),
      el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '状态' }), statusSel),
      el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: '重试到期的推送' + (state.pendingCount ? '（' + state.pendingCount + '）' : ''),
        disabled: !state.pendingCount,
        onClick: retryNow
      })
    ));

    if (!state.deliveries.length) {
      logsBox.appendChild(el('div', { class: 'muted', text: '还没有投递记录。' }));
      return;
    }

    state.deliveries.forEach(function (d) {
      logsBox.appendChild(el('div', { class: 'model-row' },
        el('div', { class: 'model-main' },
          el('div', { class: 'model-name' },
            el('strong', { text: d.webhook_name || ('#' + d.webhook_id) }),
            el('span', { class: 'badge badge-muted', text: d.event_label || d.event }),
            el('span', { class: DELIVERY_CLASS[d.status] || 'badge badge-muted', text: DELIVERY_LABELS[d.status] || d.status }),
            el('span', { class: 'muted', text: '第 ' + d.attempts + ' 次' })
          ),
          el('div', { class: 'model-sub', text: fmt(d.created_at) + (d.sent_at ? ' · 送达于 ' + fmt(d.sent_at) : '') +
            (d.status === 'pending' && d.next_retry_at ? ' · 下次重试 ' + fmt(d.next_retry_at) : '') }),
          d.last_error ? el('div', { class: 'form-error', text: '失败原因：' + d.last_error }) : null
        )
      ));
    });
  }

  // ------------------------------------------------------------ 操作

  function openKeyModal() {
    var name = el('input', { type: 'text', class: 'input', maxlength: 64, placeholder: '例如：家里电脑的脚本' });
    var scope = el('select', { class: 'input' });
    state.scopes.forEach(function (s) {
      scope.appendChild(el('option', { value: s.value, text: s.label, selected: s.value === 'read' }));
    });
    App.modal({
      title: '新建 API Key',
      body: el('div', { class: 'form' },
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '名称' }), name),
        el('label', { class: 'field' },
          el('span', { class: 'field-label', text: '权限' }),
          scope,
          el('span', { class: 'field-hint', text: '只读：只能查排期；读写：还能勾选 / 取消勾选时间格。' })
        )
      ),
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '创建',
          class: 'btn-primary',
          onClick: async function (m) {
            if (!name.value.trim()) {
              App.toast('请填写名称', 'error');
              return;
            }
            m.setBusy(true);
            try {
              var res = await App.api('POST', '/api/open/keys', { name: name.value.trim(), scope: scope.value });
              state.freshKey = res.key;
              m.close();
              App.toast('Key 已创建，请马上复制保存');
              refresh();
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '创建失败', 'error');
            }
          }
        }
      ]
    });
    setTimeout(function () { name.focus(); }, 60);
  }

  async function revokeKey(key) {
    var ok = await App.confirm('吊销后，用这个 Key 的程序会立刻访问不了。确定吗？', { confirmText: '吊销', danger: true });
    if (!ok) return;
    try {
      await App.api('DELETE', '/api/open/keys/' + key.id);
      if (state.freshKey && state.freshKey.id === key.id) state.freshKey = null;
      App.toast('已吊销');
    } catch (err) {
      App.toast(err.message || '吊销失败', 'error');
    }
    refresh();
  }

  function openHookModal(hook) {
    var isEdit = !!hook;
    var name = el('input', { type: 'text', class: 'input', maxlength: 64, value: isEdit ? hook.name : '', placeholder: '例如：我的机器人' });
    var url = el('input', { type: 'text', class: 'input', maxlength: 500, value: isEdit ? hook.url : '', placeholder: 'https://example.com/hook' });
    var secret = el('input', { type: 'text', class: 'input', maxlength: 200, placeholder: isEdit ? '留空表示不改' : '留空自动生成' });
    var enabled = el('input', { type: 'checkbox', checked: isEdit ? !!hook.enabled : true });
    var boxes = state.events.map(function (ev) {
      var input = el('input', { type: 'checkbox', checked: isEdit ? (hook.events || []).indexOf(ev.value) !== -1 : true });
      return { value: ev.value, input: input, node: el('label', { class: 'checkbox' }, input, el('span', { text: ev.label })) };
    });

    App.modal({
      title: isEdit ? '编辑 Webhook · ' + hook.name : '新建 Webhook',
      body: el('div', { class: 'form' },
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '名称' }), name),
        el('label', { class: 'field' },
          el('span', { class: 'field-label', text: '推送地址' }),
          url,
          el('span', { class: 'field-hint', text: '必须是 https，且不能指向服务器本机或内网地址。' })
        ),
        el('div', { class: 'field' },
          el('span', { class: 'field-label', text: '订阅事件' }),
          el('div', { class: 'checklist' }, boxes.map(function (b) { return b.node; }))
        ),
        el('label', { class: 'field' },
          el('span', { class: 'field-label', text: '签名密钥' }),
          secret,
          el('span', { class: 'field-hint', text: '8 到 200 位；用来算 HMAC-SHA256 签名，验明推送来自排期本。' })
        ),
        isEdit ? el('label', { class: 'checkbox' }, enabled, el('span', { text: '启用' })) : null
      ),
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: isEdit ? '保存' : '创建',
          class: 'btn-primary',
          onClick: async function (m) {
            var events = boxes.filter(function (b) { return b.input.checked; }).map(function (b) { return b.value; });
            if (!name.value.trim()) {
              App.toast('请填写名称', 'error');
              return;
            }
            if (!url.value.trim()) {
              App.toast('请填写推送地址', 'error');
              return;
            }
            if (!events.length) {
              App.toast('至少订阅一个事件', 'error');
              return;
            }
            var payload = { name: name.value.trim(), url: url.value.trim(), events: events };
            if (secret.value.trim()) payload.secret = secret.value.trim();
            if (isEdit) payload.enabled = enabled.checked;
            m.setBusy(true);
            try {
              var res;
              if (isEdit) {
                res = await App.api('PATCH', '/api/open/webhooks/' + hook.id, payload);
              } else {
                res = await App.api('POST', '/api/open/webhooks', payload);
                if (res.webhook && res.webhook.secret) {
                  state.freshSecret = { name: res.webhook.name, secret: res.webhook.secret };
                }
              }
              m.close();
              App.toast(isEdit ? '已保存' : '已创建，请保存签名密钥');
              refresh();
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '保存失败', 'error');
            }
          }
        }
      ]
    });
    setTimeout(function () { name.focus(); }, 60);
  }

  async function testHook(hook) {
    try {
      var res = await App.api('POST', '/api/open/webhooks/' + hook.id + '/test', {});
      var r = res.result || {};
      if (r.ok) {
        App.toast('测试推送成功' + (r.status ? '（HTTP ' + r.status + '）' : ''));
      } else {
        App.toast('测试推送失败：' + (r.message || r.last_error || r.status || '对方没接住'), 'error', { duration: 7000 });
      }
    } catch (err) {
      App.toast(err.message || '测试失败', 'error');
    }
    refresh();
  }

  async function removeHook(hook) {
    var ok = await App.confirm('删除后，这个地址不再收到推送，投递记录也会一起清掉。确定吗？', { confirmText: '删除', danger: true });
    if (!ok) return;
    try {
      await App.api('DELETE', '/api/open/webhooks/' + hook.id);
      if (state.freshSecret && state.freshSecret.name === hook.name) state.freshSecret = null;
      if (state.filterHook === hook.id) state.filterHook = 0;
      App.toast('已删除');
    } catch (err) {
      App.toast(err.message || '删除失败', 'error');
    }
    refresh();
  }

  async function retryNow() {
    try {
      var res = await App.api('POST', '/api/open/webhooks/retry', {});
      App.toast('重试了 ' + (res.checked || 0) + ' 条：成功 ' + (res.sent || 0) + '，失败 ' + (res.failed || 0));
    } catch (err) {
      App.toast(err.message || '重试失败', 'error');
    }
    refresh();
  }

  // ------------------------------------------------------------ 对外

  App.openApiSettings = {
    build: function () {
      root = el('section', { class: 'card settings-card', id: 'openapi-card' }, el('h3', { text: '开放接口与 Webhook' }));
      keysBox = el('div', { class: 'form' });
      hooksBox = el('div', { class: 'form' });
      logsBox = el('div', { class: 'form' });
      root.appendChild(el('details', { class: 'settings-sub', open: true },
        el('summary', { text: 'API Key' }), keysBox));
      root.appendChild(el('details', { class: 'settings-sub' },
        el('summary', { text: 'Webhook' }), hooksBox));
      root.appendChild(el('details', { class: 'settings-sub' },
        el('summary', { text: '投递记录' }), logsBox));
      root.appendChild(el('div', { class: 'field-hint', text:
        '接口：GET /api/v1/day?date=2026-12-24、GET /api/v1/week?start=2026-12-22、' +
        'PATCH /api/v1/slots/{id}（body：checked、version、request_id）。' +
        '鉴权：Authorization: Bearer <Key> 或 X-API-Key: <Key>。' }));
      return root;
    },
    refresh: refresh
  };
})();
