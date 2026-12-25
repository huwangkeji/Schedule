/* 排期本 · 到点推送提醒 */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;

  var POLL_MS = 30000;
  var pollTimer = null;
  var polling = false;

  var TYPE_LABELS = {
    browser: '浏览器通知',
    wecom: '企业微信群机器人',
    feishu: '飞书群机器人',
    email: '邮件'
  };

  var EVENT_LABELS = { upcoming: '到点', overdue: '逾期', test: '渠道测试' };
  var STATUS_LABELS = { sent: '已发', pending: '待展示', failed: '失败', skipped: '跳过' };

  // ------------------------------------------------------------ 页面取提醒

  function permission() {
    if (typeof Notification === 'undefined') return 'unsupported';
    return Notification.permission;
  }

  async function requestPermission() {
    if (typeof Notification === 'undefined') {
      App.toast('这个浏览器不支持系统通知，提醒会退回站内提示', 'error');
      return 'unsupported';
    }
    var result;
    try {
      result = await Notification.requestPermission();
    } catch (err) {
      result = Notification.permission;
    }
    if (result === 'granted') {
      App.toast('浏览器通知已开启');
    } else if (result === 'denied') {
      App.toast('浏览器通知被拒绝了：提醒会退回站内提示，想恢复要到浏览器地址栏左侧的锁图标里放开', 'error');
    }
    return result;
  }

  async function pollOnce() {
    if (!App.state.user || document.hidden || polling) return;
    polling = true;
    try {
      var res = await App.api('GET', '/api/notifications/pending');
      var list = (res && res.pending) || [];
      if (!list.length) return;
      var ids = [];
      list.forEach(function (item) {
        ids.push(item.id);
        showOne(item);
      });
      // 展示完就回执：服务端记成已发，避免下次再弹一遍
      try {
        await App.api('POST', '/api/notifications/ack', { ids: ids });
      } catch (err) {
        // 回执失败也没关系，最多重弹一次
      }
    } catch (err) {
      // 表还没建好或网络抖动：安静跳过，别刷屏
    } finally {
      polling = false;
    }
  }

  function showOne(item) {
    var go = function () {
      if (item.date && App.goDay) App.goDay(item.date, item.account_id);
    };
    if (permission() === 'granted') {
      try {
        var note = new Notification(item.title || '排期本', {
          body: item.body || '',
          tag: 'pqb-' + item.id
        });
        note.onclick = function () {
          window.focus();
          go();
          note.close();
        };
        return;
      } catch (err) {
        // 有的浏览器（无头、旧内核）弹不出来，退回站内提示
      }
    }
    App.toast((item.title || '排期本') + '：' + (item.body || ''), '', {
      duration: 15000,
      action: { label: '去看', onClick: go }
    });
  }

  function start() {
    stop();
    pollOnce();
    pollTimer = setInterval(pollOnce, POLL_MS);
  }

  function stop() {
    if (pollTimer) {
      clearInterval(pollTimer);
      pollTimer = null;
    }
  }

  App.notify = {
    start: start,
    stop: stop,
    poll: pollOnce,
    permission: permission,
    requestPermission: requestPermission
  };

  // ------------------------------------------------------------ 设置页卡片

  var root = null;
  var state = { settings: null, channels: [], logs: [], error: '' };

  function card(title, children) {
    return el('section', { class: 'card settings-card' }, el('h3', { text: title }), children);
  }

  function field(label, control, hint) {
    return el('label', { class: 'field' },
      el('span', { class: 'field-label', text: label }),
      control,
      hint ? el('span', { class: 'field-hint', text: hint }) : null
    );
  }

  function select(options, value) {
    var node = el('select', { class: 'input' });
    options.forEach(function (opt) {
      node.appendChild(el('option', { value: String(opt.value), text: opt.label, selected: String(opt.value) === String(value) }));
    });
    node.value = String(value);
    return node;
  }

  function build() {
    root = el('div', { class: 'notify-settings' });
    paint();
    refresh();
    return root;
  }

  function paint() {
    if (!root) return;
    App.clear(root);
    root.appendChild(card('到点推送提醒', settingsBody()));
    root.appendChild(card('通知渠道', channelsBody()));
    root.appendChild(card('最近推送记录', logsBody()));
  }

  async function refresh() {
    if (!root) return;
    try {
      var res = await App.api('GET', '/api/notifications/settings');
      state.settings = res.settings;
      var ch = await App.api('GET', '/api/notifications/channels');
      state.channels = ch.channels || [];
      var lg = await App.api('GET', '/api/notifications/logs?limit=30');
      state.logs = lg.logs || [];
      state.error = '';
    } catch (err) {
      state.error = err.message || '读取推送设置失败';
    }
    paint();
  }

  // ---- 提醒设置 ----

  function settingsBody() {
    if (state.error) {
      return el('div', { class: 'form' }, el('div', { class: 'form-error', text: state.error }));
    }
    var s = state.settings || { lead_minutes: 0, overdue_minutes: 30, dnd_enabled: false, dnd_start: '23:00', dnd_end: '07:00' };

    var lead = select([
      { value: 0, label: '准点提醒' },
      { value: 5, label: '提前 5 分钟' },
      { value: 15, label: '提前 15 分钟' },
      { value: 30, label: '提前 30 分钟' }
    ], s.lead_minutes);

    var overdue = select([
      { value: 15, label: '过点 15 分钟没勾' },
      { value: 30, label: '过点 30 分钟没勾' },
      { value: 60, label: '过点 60 分钟没勾' }
    ], s.overdue_minutes);

    var dndOn = el('input', { type: 'checkbox', checked: !!s.dnd_enabled });
    var dndStart = el('input', { type: 'time', class: 'input', value: s.dnd_start || '23:00' });
    var dndEnd = el('input', { type: 'time', class: 'input', value: s.dnd_end || '07:00' });
    var dndRow = el('div', { class: 'field-row' },
      el('span', { class: 'muted', text: '从' }), dndStart,
      el('span', { class: 'muted', text: '到' }), dndEnd
    );
    function syncDnd() { dndRow.hidden = !dndOn.checked; }
    dndOn.addEventListener('change', syncDnd);
    syncDnd();

    var save = el('button', {
      type: 'button',
      class: 'btn btn-primary btn-sm',
      text: '保存提醒设置',
      onClick: async function () {
        save.disabled = true;
        try {
          await App.api('PATCH', '/api/notifications/settings', {
            lead_minutes: Number(lead.value),
            overdue_minutes: Number(overdue.value),
            dnd_enabled: dndOn.checked,
            dnd_start: dndStart.value || '23:00',
            dnd_end: dndEnd.value || '07:00'
          });
          App.toast('提醒设置已保存');
          refresh();
        } catch (err) {
          App.toast(err.message || '保存失败', 'error');
        } finally {
          save.disabled = false;
        }
      }
    });

    return el('div', { class: 'form' },
      field('到点提醒', lead, '每个账号当天第一个还没勾的时间格快到点时提醒一次。'),
      field('逾期提醒', overdue, '过点这么久还没勾，再提醒一次；勾掉了就不再提醒。'),
      el('label', { class: 'checkbox' }, dndOn, el('span', { text: '启用免打扰时段（这段时间内不推任何提醒）' })),
      dndRow,
      el('div', { class: 'field-hint', text: '免打扰时段内不记推送记录，时段结束后还在窗口里的会补发。跨零点可以填 23:00 到 07:00。' }),
      el('div', { class: 'field-row' }, save),
      el('div', { class: 'field-hint', text: '推送由服务器的计划任务每分钟扫一次（bin/notify.php），不是靠页面定时器；页面关着，企微、飞书和邮件照样能收到。' })
    );
  }

  // ---- 渠道 ----

  function channelsBody() {
    var list = el('div', { class: 'notify-channels' });

    if (!state.channels.length) {
      list.appendChild(el('div', { class: 'muted', text: '还没有通知渠道。加一个企微或飞书群机器人最省事：手机上直接能收到。' }));
    }

    state.channels.forEach(function (ch) {
      var toggle = el('input', {
        type: 'checkbox',
        checked: !!ch.enabled,
        onChange: async function () {
          try {
            await App.api('PATCH', '/api/notifications/channels/' + ch.id, { enabled: toggle.checked });
            App.toast(toggle.checked ? '已启用「' + ch.name + '」' : '已停用「' + ch.name + '」');
            refresh();
          } catch (err) {
            toggle.checked = !toggle.checked;
            App.toast(err.message || '操作失败', 'error');
          }
        }
      });

      var testNote = '';
      if (ch.last_test_at) {
        testNote = (ch.last_test_ok ? '上次测试通过' : '上次测试失败：' + (ch.last_test_message || '未知原因')) + '（' + ch.last_test_at + '）';
      }

      list.appendChild(el('div', { class: 'notify-channel' + (ch.enabled ? '' : ' is-off') },
        el('label', { class: 'checkbox' }, toggle, el('span', { class: 'notify-channel-name', text: ch.name })),
        el('span', { class: 'tag', text: TYPE_LABELS[ch.type] || ch.type }),
        el('span', { class: 'notify-channel-summary muted', text: summaryOf(ch) }),
        testNote ? el('div', { class: 'notify-channel-test' + (ch.last_test_ok ? ' is-ok' : ' is-bad'), text: testNote }) : null,
        el('div', { class: 'field-row' },
          el('button', { type: 'button', class: 'btn btn-sm', text: '测试', onClick: function () { runTest({ id: ch.id }, '「' + ch.name + '」'); } }),
          el('button', { type: 'button', class: 'btn btn-sm', text: '编辑', onClick: function () { openChannelModal(ch); } }),
          el('button', {
            type: 'button',
            class: 'btn btn-ghost btn-sm',
            text: '删除',
            onClick: async function () {
              var ok = await App.confirm('删除通知渠道「' + ch.name + '」？以后不再往这里推。', { danger: true, confirmText: '删除' });
              if (!ok) return;
              try {
                await App.api('DELETE', '/api/notifications/channels/' + ch.id);
                App.toast('已删除');
                refresh();
              } catch (err) {
                App.toast(err.message || '删除失败', 'error');
              }
            }
          })
        )
      ));
    });

    var perm = permission();
    var permBox = el('div', { class: 'notify-perm' });
    if (perm === 'granted') {
      permBox.appendChild(el('span', { class: 'muted', text: '浏览器通知：已授权，页面开着时会弹系统通知。' }));
    } else if (perm === 'denied') {
      permBox.appendChild(el('span', { class: 'muted', text: '浏览器通知：已被拒绝，提醒会退回站内提示。要恢复请到浏览器地址栏左侧的锁图标里放开通知权限。' }));
    } else if (perm === 'unsupported') {
      permBox.appendChild(el('span', { class: 'muted', text: '浏览器通知：这个浏览器不支持，提醒会退回站内提示。' }));
    } else {
      permBox.appendChild(el('span', { class: 'muted', text: '浏览器通知：还没授权，点右边按钮开启（不授权也能用站内提示）。' }));
      permBox.appendChild(el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: '开启浏览器通知',
        onClick: async function () {
          await requestPermission();
          paint();
        }
      }));
    }

    return el('div', { class: 'form' },
      list,
      el('div', { class: 'field-row' },
        el('button', { type: 'button', class: 'btn btn-primary btn-sm', text: '添加渠道…', onClick: function () { openChannelModal(null); } })
      ),
      permBox,
      el('div', { class: 'field-hint', text: 'Webhook 地址和邮箱密码加密存放，页面只回显掩码，备份导出时不会带上。' })
    );
  }

  function summaryOf(ch) {
    var c = ch.config || {};
    if (ch.type === 'browser') return '页面打开时弹系统通知';
    if (ch.type === 'wecom' || ch.type === 'feishu') return c.url || '还没填 Webhook 地址';
    if (ch.type === 'email') {
      if (!c.host) return '还没填 SMTP';
      return c.host + ':' + c.port + ' → ' + c.to;
    }
    return '';
  }

  async function runTest(payload, label) {
    var node = App.toast('正在测试' + label + '…', '', { duration: 12000 });
    try {
      var res = await App.api('POST', '/api/notifications/channels/test', payload);
      node.remove();
      App.toast(res.message || (res.ok ? '测试通过' : '测试失败'), res.ok ? '' : 'error', { duration: 8000 });
      refresh();
      return res;
    } catch (err) {
      node.remove();
      App.toast(err.message || '测试失败', 'error', { duration: 8000 });
      return null;
    }
  }

  function openChannelModal(existing) {
    var type = existing ? existing.type : 'wecom';
    var isEdit = !!existing;

    var typeSel = select([
      { value: 'wecom', label: '企业微信群机器人' },
      { value: 'feishu', label: '飞书群机器人' },
      { value: 'email', label: '邮件（SMTP）' },
      { value: 'browser', label: '浏览器通知（页面打开时弹）' }
    ], type);
    if (isEdit) typeSel.disabled = true;

    var name = el('input', { type: 'text', class: 'input', maxlength: 64, value: existing ? existing.name : '', placeholder: '不填就用类型名' });
    var url = el('input', { type: 'url', class: 'input', placeholder: isEdit ? '不修改就留空' : 'https://qyapi.weixin.qq.com/cgi-bin/webhook/send?key=…' });
    var host = el('input', { type: 'text', class: 'input', value: (existing && existing.config && existing.config.host) || '', placeholder: 'smtp.qq.com' });
    var port = el('input', { type: 'number', class: 'input', min: 1, max: 65535, value: String((existing && existing.config && existing.config.port) || 465) });
    var security = select([
      { value: 'ssl', label: 'SSL（端口 465）' },
      { value: 'tls', label: 'STARTTLS（端口 587）' },
      { value: 'none', label: '不加密（端口 25）' }
    ], (existing && existing.config && existing.config.security) || 'ssl');
    var username = el('input', { type: 'text', class: 'input', value: (existing && existing.config && existing.config.username) || '', placeholder: '通常是发件邮箱' });
    var password = el('input', { type: 'password', class: 'input', autocomplete: 'new-password', placeholder: isEdit ? '不修改就留空' : '邮箱的 SMTP 授权码' });
    var from = el('input', { type: 'email', class: 'input', value: (existing && existing.config && existing.config.from) || '', placeholder: '发件邮箱' });
    var to = el('input', { type: 'text', class: 'input', value: (existing && existing.config && existing.config.to) || '', placeholder: '收件邮箱，多个用逗号隔开' });
    var enabled = el('input', { type: 'checkbox', checked: existing ? !!existing.enabled : true });

    var hookBox = el('div', { class: 'form' },
      existing && existing.config && existing.config.url
        ? el('div', { class: 'muted', text: '当前：' + existing.config.url })
        : null,
      field('Webhook 地址', url, (type === 'feishu'
        ? '飞书群里「设置 → 群机器人 → 添加机器人」复制出来的地址'
        : '企微群里「群设置 → 群机器人 → 添加机器人」复制出来的地址') + '，必须 https://，不能填服务器本机或内网地址。')
    );

    var mailBox = el('div', { class: 'form' },
      field('SMTP 服务器', host),
      el('div', { class: 'field-row' },
        field('端口', port),
        field('加密方式', security)
      ),
      field('用户名', username, '没有就留空。'),
      field('密码', password, 'QQ 邮箱、163 邮箱要填「SMTP 授权码」，不是登录密码。'),
      field('发件人', from),
      field('收件人', to)
    );

    var browserBox = el('div', { class: 'form' },
      el('div', { class: 'muted', text: '浏览器通知不需要填任何东西：页面打开时弹系统通知，页面关着就收不到。手机上想收到，用企微或飞书机器人更靠谱。' })
    );

    var configWrap = el('div');
    function syncType() {
      type = typeSel.value;
      App.clear(configWrap);
      if (type === 'wecom' || type === 'feishu') configWrap.appendChild(hookBox);
      else if (type === 'email') configWrap.appendChild(mailBox);
      else configWrap.appendChild(browserBox);
    }
    typeSel.addEventListener('change', syncType);
    syncType();

    function collect() {
      var config = {};
      if (type === 'wecom' || type === 'feishu') {
        if (url.value.trim() !== '') config.url = url.value.trim();
      } else if (type === 'email') {
        config.host = host.value.trim();
        config.port = Number(port.value || 465);
        config.security = security.value;
        config.username = username.value.trim();
        config.from = from.value.trim();
        config.to = to.value.trim();
        if (password.value !== '') config.password = password.value;
      }
      return {
        type: type,
        name: name.value.trim(),
        enabled: enabled.checked,
        config: config
      };
    }

    var modal = App.modal({
      title: isEdit ? '编辑通知渠道' : '添加通知渠道',
      wide: true,
      body: el('div', { class: 'form' },
        field('渠道类型', typeSel),
        field('名称', name, '自己认得就行，比如「我的企微群」。'),
        configWrap,
        el('label', { class: 'checkbox' }, enabled, el('span', { text: '启用这个渠道' }))
      ),
      buttons: [
        {
          label: '测试一下',
          class: 'btn-sm',
          onClick: async function (m) {
            m.setBusy(true);
            var payload = collect();
            if (isEdit) payload.id = existing.id;
            await runTest(payload, '这个渠道');
            m.setBusy(false);
          }
        },
        {
          label: isEdit ? '保存' : '添加',
          class: 'btn-primary btn-sm',
          onClick: async function (m) {
            m.setBusy(true);
            try {
              var payload = collect();
              if (isEdit) {
                await App.api('PATCH', '/api/notifications/channels/' + existing.id, payload);
              } else {
                await App.api('POST', '/api/notifications/channels', payload);
              }
              App.toast(isEdit ? '渠道已保存' : '渠道已添加');
              m.close();
              refresh();
            } catch (err) {
              App.toast(err.message || '保存失败', 'error', { duration: 8000 });
              m.setBusy(false);
            }
          }
        }
      ]
    });
    return modal;
  }

  // ---- 推送记录 ----

  function logsBody() {
    var list = el('div', { class: 'notify-logs' });
    if (!state.logs.length) {
      list.appendChild(el('div', { class: 'muted', text: '还没有推送记录。渠道配好、计划任务跑起来之后，这里会记下每一条提醒和失败原因。' }));
    }
    state.logs.forEach(function (log) {
      var status = log.status || 'pending';
      list.appendChild(el('div', { class: 'notify-log is-' + status },
        el('div', { class: 'notify-log-head' },
          el('span', { class: 'notify-log-time', text: log.created_at || '' }),
          el('span', { class: 'tag', text: EVENT_LABELS[log.event] || log.event }),
          el('span', { class: 'tag', text: TYPE_LABELS[log.channel_type] || log.channel_type }),
          log.account_name ? el('span', { class: 'muted', text: log.account_name + (log.plan_date ? ' · ' + log.plan_date : '') }) : null,
          el('span', { class: 'notify-status is-' + status, text: STATUS_LABELS[status] || status })
        ),
        el('div', { class: 'notify-log-body', text: log.title + (log.body ? '：' + log.body.replace(/\n/g, ' / ') : '') }),
        log.error_message ? el('div', { class: 'notify-log-error', text: '失败原因：' + log.error_message }) : null
      ));
    });

    return el('div', { class: 'form' },
      list,
      el('div', { class: 'field-row' },
        el('button', { type: 'button', class: 'btn btn-sm', text: '刷新记录', onClick: refresh })
      ),
      el('div', { class: 'field-hint', text: '同一个时间格、同一事件、同一渠道只会推一次；失败的不会反复重试，改好渠道后可以在这里看原因。' })
    );
  }

  App.notifySettings = { build: build, refresh: refresh };
})();
