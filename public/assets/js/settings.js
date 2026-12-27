/* 排期本 · 系统设置 */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;
  App.views = App.views || {};

  var page = null;

  function isMember() {
    return !!(App.state.user && App.state.user.role === 'member');
  }

  function buildShell() {
    page = document.getElementById('page-settings');
    App.clear(page);
    var member = isMember();
    page.appendChild(el('div', { class: 'section-head' }, el('h2', { text: '系统设置' })));
    page.appendChild(el('div', { class: 'settings-grid' },
      displayCard(),
      themeCard(),
      passwordCard(),
      wechatCard(),
      member ? null : backupCard(),
      aboutCard()
    ));
    if (!member && App.aiSettings) page.appendChild(App.aiSettings.build());
    if (!member && App.notifySettings) page.appendChild(App.notifySettings.build());
    if (!member && App.holidaySettings) page.appendChild(App.holidaySettings.build());
    if (App.alertsSettings) page.appendChild(App.alertsSettings.build());
    if (!member && App.icalSettings) page.appendChild(App.icalSettings.build());
    if (!member && App.openApiSettings) page.appendChild(App.openApiSettings.build());
    if (!member && App.adminSettings) page.appendChild(App.adminSettings.build());
  }

  function refreshCards() {
    var member = isMember();
    if (!member && App.aiSettings) App.aiSettings.refresh();
    if (!member && App.notifySettings) App.notifySettings.refresh();
    if (!member && App.holidaySettings) App.holidaySettings.refresh();
    if (App.alertsSettings) App.alertsSettings.refresh();
    if (!member && App.icalSettings) App.icalSettings.refresh();
    if (!member && App.openApiSettings) App.openApiSettings.refresh();
    if (!member && App.adminSettings) App.adminSettings.refresh();
  }

  function card(title, children) {
    return el('section', { class: 'card settings-card' }, el('h3', { text: title }), children);
  }

  var THEMES = [
    { value: 'light', name: '浅色', desc: '纸感暖色底，白天看着舒服（默认）' },
    { value: 'dark', name: '深色', desc: '夜里排期、写便签不刺眼' },
    { value: 'auto', name: '跟随系统', desc: '按电脑或手机的深浅色设置自动切换' }
  ];

  function themeCard() {
    var list = el('div', { class: 'theme-list' });

    function paint() {
      App.clear(list);
      var current = App.state.prefs.theme || 'light';
      THEMES.forEach(function (item) {
        var active = current === item.value;
        list.appendChild(el('button', {
          type: 'button',
          class: 'theme-item' + (active ? ' is-active' : ''),
          'data-theme-choice': item.value,
          onClick: function () {
            if (active) return;
            App.setTheme(item.value);
            App.toast('已切换为「' + item.name + '」');
            paint();
          }
        },
          el('span', { class: 'theme-name', text: item.name }),
          el('span', { class: 'theme-desc', text: item.desc }),
          el('span', { class: 'theme-mark', text: active ? '当前使用' : '' })
        ));
      });
    }

    paint();
    return card('主题外观', el('div', { class: 'form' },
      list,
      el('p', { class: 'muted', text: '主题跟着账号走，换电脑登录也是这个样式。' })
    ));
  }

  function kv(label, value) {
    return el('div', { class: 'kv' }, el('span', { text: label }), el('span', { text: value }));
  }

  function displayCard() {
    var compact = el('input', {
      type: 'checkbox',
      checked: !!App.state.prefs.compact,
      onChange: function () {
        App.state.prefs.compact = compact.checked;
        App.applyPrefs();
        App.saveLocalPrefs();
        App.saveServerPrefs();
        App.toast(compact.checked ? '已切换为紧凑显示' : '已恢复常规显示');
      }
    });

    var body = el('div', { class: 'form' },
      kv('当前登录', (App.state.user && App.state.user.login) || '—'),
      kv('今天', App.formatDateCN(App.state.today || '')),
      el('label', { class: 'checkbox' }, compact, el('span', { text: '紧凑显示（屏幕上放更多账号）' })),
      el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: '退出登录',
        onClick: function () { if (App.logout) App.logout(); }
      })
    );
    return card('显示与账号', body);
  }

  function passwordCard() {
    var current = el('input', { type: 'password', class: 'input', autocomplete: 'current-password' });
    var next = el('input', { type: 'password', class: 'input', autocomplete: 'new-password' });
    var again = el('input', { type: 'password', class: 'input', autocomplete: 'new-password' });
    var error = el('div', { class: 'form-error', hidden: true });

    var form = el('form', { class: 'form' },
      // 浏览器要求密码表单带一个用户名输入框（可以隐藏），否则控制台报警告
      el('input', {
        type: 'text',
        autocomplete: 'username',
        value: (App.state.user && App.state.user.login) || '',
        hidden: true,
        'aria-hidden': 'true',
        tabindex: '-1'
      }),
      el('label', { class: 'field' }, el('span', { class: 'field-label', text: '当前密码' }), current),
      el('label', { class: 'field' }, el('span', { class: 'field-label', text: '新密码（至少 8 位）' }), next),
      el('label', { class: 'field' }, el('span', { class: 'field-label', text: '再输一次新密码' }), again),
      error,
      el('button', { type: 'submit', class: 'btn btn-primary btn-sm', text: '修改密码' })
    );

    form.addEventListener('submit', async function (e) {
      e.preventDefault();
      error.hidden = true;
      if (next.value.length < 8) {
        error.textContent = '新密码至少 8 位';
        error.hidden = false;
        return;
      }
      if (next.value !== again.value) {
        error.textContent = '两次输入的新密码不一致';
        error.hidden = false;
        return;
      }
      try {
        var res = await App.api('PATCH', '/api/password', {
          current_password: current.value,
          new_password: next.value
        });
        if (res && res.csrf_token) App.state.csrf = res.csrf_token;
        current.value = next.value = again.value = '';
        App.toast('密码已修改');
      } catch (err) {
        error.textContent = err.message || '修改失败';
        error.hidden = false;
      }
    });

    return card('修改密码', form);
  }

  function wechatCard() {
    var status = el('div', { class: 'muted', text: '正在读取绑定情况…' });
    var actions = el('div', { class: 'field-row' });

    function paint(res) {
      App.clear(actions);
      if (!res.enabled) {
        status.textContent = '还没有配置微信扫码登录：需要在服务器的 .env 里填写 WECHAT_APPID 和 WECHAT_SECRET（微信开放平台网站应用）。';
        return;
      }
      if (res.bound) {
        status.textContent = '已绑定微信' + (res.nickname ? '「' + res.nickname + '」' : '')
          + (res.bound_at ? '（' + res.bound_at + '）' : '');
        actions.appendChild(el('button', { type: 'button', class: 'btn btn-sm', text: '解绑', onClick: unbind }));
      } else {
        status.textContent = '还没有绑定微信。';
        actions.appendChild(el('button', { type: 'button', class: 'btn btn-primary btn-sm', text: '扫码绑定', onClick: startBind }));
      }
    }

    async function refresh() {
      try {
        paint(await App.api('GET', '/api/wechat/binding'));
      } catch (err) {
        status.textContent = err.message || '读取绑定情况失败';
      }
    }

    function startBind() {
      App.api('GET', '/api/wechat/qr?mode=bind').then(function (res) {
        if (res && res.url) window.location.href = res.url;
      }).catch(function (err) {
        App.toast(err.message || '拿不到扫码地址', 'error');
      });
    }

    async function unbind() {
      var ok = await App.confirm('解绑后就不能再用微信扫码登录这个账号了，确定吗？');
      if (!ok) return;
      try {
        await App.api('DELETE', '/api/wechat/binding');
        App.toast('已解绑微信');
        refresh();
      } catch (err) {
        App.toast(err.message || '解绑失败', 'error');
      }
    }

    refresh();

    return card('微信扫码登录', el('div', { class: 'form' },
      status,
      actions,
      el('div', { class: 'field-hint', text: '绑定后可以直接用微信扫码登录。一个账号只能绑一个微信，一个微信也只能绑一个账号。' })
    ));
  }

  function backupCard() {
    var fileInput = el('input', { type: 'file', accept: '.json,application/json', hidden: true });
    var status = el('div', { class: 'muted', text: '导出的是全部账号、规则、排期、勾选和便签，不含密码。' });

    fileInput.addEventListener('change', function () {
      var file = fileInput.files && fileInput.files[0];
      fileInput.value = '';
      if (file) readBackupFile(file, status);
    });

    var body = el('div', { class: 'form' },
      status,
      el('div', { class: 'field-row' },
        el('button', { type: 'button', class: 'btn btn-primary btn-sm', text: '导出备份', onClick: exportBackup }),
        el('button', { type: 'button', class: 'btn btn-sm', text: '从备份恢复…', onClick: function () { fileInput.click(); } })
      ),
      fileInput,
      el('div', { class: 'field-hint', text: '恢复会覆盖当前全部数据，系统会先自动备份一份当前数据。' })
    );
    return card('数据备份与恢复', body);
  }

  function aboutCard() {
    var body = el('div', { class: 'form' },
      kv('系统', '排期本 · 多账号定时发布管理'),
      kv('版本', 'V1.7.2'),
      kv('时间', '北京时间（Asia/Shanghai）'),
      kv('自动刷新', '每 15 秒同步一次当前页面'),
      el('div', { class: 'field-hint', text: '排期只是提醒和记录，系统不会替你登录任何平台，也不会自动发布内容。' })
    );
    return card('关于', body);
  }

  // ------------------------------------------------------------ 导出

  async function exportBackup() {
    try {
      var data = await App.api('GET', '/api/backup/export');
      var text = JSON.stringify(data, null, 2);
      var blob = new Blob([text], { type: 'application/json;charset=utf-8' });
      var url = URL.createObjectURL(blob);
      var name = 'paiqiben-backup-' + (App.state.today || 'export') + '.json';
      var link = el('a', { href: url, download: name });
      document.body.appendChild(link);
      link.click();
      link.remove();
      setTimeout(function () { URL.revokeObjectURL(url); }, 3000);
      App.toast('备份已导出：' + name);
    } catch (err) {
      App.toast(err.message || '导出失败', 'error');
    }
  }

  // ------------------------------------------------------------ 恢复

  function readBackupFile(file, statusEl) {
    var reader = new FileReader();
    reader.onerror = function () { App.toast('读取文件失败', 'error'); };
    reader.onload = async function () {
      var parsed;
      try {
        parsed = JSON.parse(String(reader.result));
      } catch (err) {
        App.toast('这不是合法的 JSON 备份文件', 'error');
        return;
      }
      var check;
      try {
        check = await App.api('POST', '/api/backup/restore/preview', { file: parsed });
      } catch (err) {
        App.toast(err.message || '校验失败', 'error');
        return;
      }
      showRestorePreview(parsed, check, statusEl);
    };
    reader.readAsText(file, 'utf-8');
  }

  var TABLE_LABELS = {
    platforms: '平台',
    accounts: '账号',
    rules: '时间规则',
    day_plans: '每日排期',
    slots: '时间格',
    notes: '便签',
    content_library: '内容库',
    slot_contents: '时间格内容'
  };

  function showRestorePreview(file, check, statusEl) {
    var body = el('div', { class: 'form' });

    if (!check.ok) {
      body.appendChild(el('div', { class: 'notice notice-error', text: '备份文件校验未通过，没有改动任何数据。' }));
      check.errors.forEach(function (message) {
        body.appendChild(el('div', { class: 'muted', text: '· ' + message }));
      });
      App.modal({
        title: '无法恢复',
        body: body,
        buttons: [{ label: '关闭', onClick: function (m) { m.close(); } }]
      });
      return;
    }

    body.appendChild(el('div', { text: '备份时间：' + (check.exported_at || '未知') }));
    var table = el('div', { class: 'preview-box' });
    Object.keys(TABLE_LABELS).forEach(function (key) {
      // 老备份里没有内容库和内容槽这两段：不显示「当前 0 → 备份 0」误导人
      if (!(check.overwrite && key in check.overwrite)) return;
      var row = check.overwrite[key];
      table.appendChild(kv(TABLE_LABELS[key], '当前 ' + row.current + ' → 备份 ' + row.incoming));
    });
    body.appendChild(table);
    body.appendChild(el('div', { class: 'notice notice-warn', text: '确认后，当前数据会被备份文件整体覆盖。系统会先把现有数据另存一份，出错时自动回滚。' }));

    App.modal({
      title: '确认恢复备份',
      body: body,
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '确认覆盖并恢复',
          class: 'btn-danger',
          onClick: async function (m) {
            m.setBusy(true);
            try {
              var res = await App.api('POST', '/api/backup/restore/apply', {
                file: file,
                confirm: true,
                request_id: App.requestId('restore')
              });
              m.close();
              showRestoreDone(res, statusEl);
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '恢复失败，数据未改动', 'error');
            }
          }
        }
      ]
    });
  }

  function showRestoreDone(res, statusEl) {
    var body = el('div', { class: 'form' },
      el('div', { class: 'notice notice-ok', text: '恢复完成。' }),
      res.pre_restore_backup
        ? el('div', { class: 'muted', text: '恢复前的数据已另存到服务器：' + res.pre_restore_backup })
        : null,
      el('div', { class: 'muted', text: '页面会重新加载以显示新数据。' })
    );

    App.modal({
      title: '恢复完成',
      body: body,
      dismissible: false,
      buttons: [
        { label: '重新加载', class: 'btn-primary', onClick: function () { window.location.reload(); } }
      ]
    });

    if (statusEl) statusEl.textContent = '上次恢复：' + new Date().toLocaleString('zh-CN');
  }

  var builtFor = null;

  App.views.settings = {
    load: function () {
      // 换人登录（角色可能不同）要重建，别把上一个管理员的卡片留给成员
      var who = App.state.user ? App.state.user.id + ':' + App.state.user.role : 'none';
      if (!page || builtFor !== who) {
        buildShell();
        builtFor = who;
        refreshCards();
      } else {
        refreshCards();
      }
      App.setSync('idle');
    },
    render: function () {
      buildShell();
    }
  };
})();
