/* 排期本 · 管理卡片：用户与权限、操作日志、规则模板、特殊日历、标签 */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;

  var state = {
    users: [],
    logs: [],
    logOffset: 0,
    logLimit: 30,
    logFilter: { action: '', target_type: '', from: '', to: '' },
    templates: [],
    overrides: [],
    calFrom: null,
    calTo: null,
    tags: [],
    accounts: [],
    notes: {}
  };

  var boxes = {};

  function fmt(value) {
    if (!value) return '—';
    return String(value).replace('T', ' ').slice(0, 16);
  }

  // 子块做成可折叠：设置页卡片多，全摊开要滚很久；第一块默认展开
  function sub(title, box, open) {
    return el('details', { class: 'settings-sub', open: open ? true : null },
      el('summary', { text: title }),
      box
    );
  }

  function note(key, node) {
    App.clear(boxes[key]);
    boxes[key].appendChild(node);
  }

  function failed(key, err) {
    note(key, el('div', { class: 'notice notice-warn', text: err.message || '加载失败' }));
  }

  // ------------------------------------------------------------ 用户与权限

  async function loadUsers() {
    try {
      var res = await App.api('GET', '/api/users');
      state.users = res.users || [];
      paintUsers();
    } catch (err) {
      failed('users', err);
    }
  }

  function paintUsers() {
    var box = boxes.users;
    App.clear(box);
    box.appendChild(el('div', { class: 'muted', text: '成员只能看排期、勾选、发提醒；看板、目标、报表、订阅和开放接口只有管理员能用。' }));

    // 停用的人默认不显示：测试账号、离职的人留在列表里只会碍眼
    var disabledCount = state.users.filter(function (u) { return u.status === 'disabled'; }).length;
    if (disabledCount > 0) {
      var toggle = el('input', { type: 'checkbox', checked: state.showDisabledUsers === true });
      toggle.addEventListener('change', function () {
        state.showDisabledUsers = toggle.checked;
        paintUsers();
      });
      box.appendChild(el('label', { class: 'checkbox', style: 'margin:8px 0' },
        toggle,
        el('span', { text: '显示已停用的用户（' + disabledCount + ' 个）' })
      ));
    }

    var visible = state.users.filter(function (u) {
      return u.status !== 'disabled' || state.showDisabledUsers === true;
    });
    if (visible.length === 0) {
      box.appendChild(el('div', { class: 'muted', text: '没有可显示的用户。' }));
    }
    visible.forEach(function (u) {
      var isSelf = App.state.user && App.state.user.id === u.id;
      box.appendChild(el('div', { class: 'model-row' + (u.status === 'disabled' ? ' is-revoked' : '') },
        el('div', { class: 'model-main' },
          el('div', { class: 'model-name' },
            el('strong', { text: u.login }),
            u.display_name ? el('span', { class: 'muted', text: '（' + u.display_name + '）' }) : null,
            el('span', { class: u.role === 'admin' ? 'badge badge-today' : 'badge badge-muted', text: u.role_label || u.role }),
            u.status === 'disabled' ? el('span', { class: 'badge badge-danger', text: '已停用' }) : null,
            isSelf ? el('span', { class: 'badge badge-muted', text: '你自己' }) : null
          ),
          el('div', { class: 'model-sub', text: '创建于 ' + fmt(u.created_at) + '，最近登录 ' + fmt(u.last_login_at) })
        ),
        el('div', { class: 'model-actions' },
          el('button', { type: 'button', class: 'btn btn-sm', text: '编辑', onClick: function () { openUserModal(u); } })
        )
      ));
    });
    box.appendChild(el('div', { class: 'field-row' },
      el('button', { type: 'button', class: 'btn btn-primary btn-sm', text: '新增用户', onClick: function () { openUserModal(null); } })
    ));
  }

  function openUserModal(user) {
    var isEdit = !!user;
    var login = el('input', { type: 'text', class: 'input', maxlength: 64, value: isEdit ? user.login : '', placeholder: '3 到 64 个字符' });
    var password = el('input', { type: 'password', class: 'input', autocomplete: 'new-password', placeholder: isEdit ? '留空表示不改密码' : '至少 8 位' });
    var displayName = el('input', { type: 'text', class: 'input', maxlength: 64, value: isEdit && user.display_name ? user.display_name : '' });
    var role = el('select', { class: 'input' },
      el('option', { value: 'admin', text: '管理员', selected: isEdit && user.role === 'admin' }),
      el('option', { value: 'member', text: '成员', selected: !isEdit || user.role === 'member' })
    );
    var status = el('select', { class: 'input' },
      el('option', { value: 'active', text: '正常', selected: !isEdit || user.status !== 'disabled' }),
      el('option', { value: 'disabled', text: '停用', selected: isEdit && user.status === 'disabled' })
    );

    var body = el('div', { class: 'form' },
      el('label', { class: 'field' }, el('span', { class: 'field-label', text: '登录名' }), login,
        isEdit ? el('span', { class: 'field-hint', text: '登录名建好后不能改' }) : null),
      el('label', { class: 'field' }, el('span', { class: 'field-label', text: isEdit ? '重置密码' : '密码' }), password),
      el('label', { class: 'field' }, el('span', { class: 'field-label', text: '显示名（可留空）' }), displayName),
      el('div', { class: 'field-row' },
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '角色' }), role),
        isEdit ? el('label', { class: 'field' }, el('span', { class: 'field-label', text: '状态' }), status) : null
      )
    );

    App.modal({
      title: isEdit ? '编辑用户 · ' + user.login : '新增用户',
      body: body,
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: isEdit ? '保存' : '创建',
          class: 'btn-primary',
          onClick: async function (m) {
            if (!isEdit && login.value.trim().length < 3) {
              App.toast('登录名至少 3 个字符', 'error');
              return;
            }
            if (!isEdit && password.value.length < 8) {
              App.toast('密码至少 8 位', 'error');
              return;
            }
            m.setBusy(true);
            try {
              if (isEdit) {
                var payload = { display_name: displayName.value.trim(), role: role.value, status: status.value };
                if (password.value) payload.password = password.value;
                await App.api('PATCH', '/api/users/' + user.id, payload);
              } else {
                await App.api('POST', '/api/users', {
                  login: login.value.trim(),
                  password: password.value,
                  role: role.value,
                  display_name: displayName.value.trim()
                });
              }
              m.close();
              App.toast(isEdit ? '已保存' : '用户已创建');
              loadUsers();
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '保存失败', 'error');
            }
          }
        }
      ]
    });
    setTimeout(function () { (isEdit ? displayName : login).focus(); }, 60);
  }

  // ------------------------------------------------------------ 操作日志

  async function loadLogs(append) {
    var f = state.logFilter;
    var q = '/api/audit-logs?limit=' + state.logLimit + '&offset=' + (append ? state.logOffset : 0);
    if (f.action) q += '&action=' + encodeURIComponent(f.action);
    if (f.target_type) q += '&target_type=' + encodeURIComponent(f.target_type);
    if (f.from) q += '&from=' + f.from;
    if (f.to) q += '&to=' + f.to;
    try {
      var res = await App.api('GET', q);
      state.logs = append ? state.logs.concat(res.logs || []) : (res.logs || []);
      state.logOffset = state.logs.length;
      paintLogs();
    } catch (err) {
      failed('logs', err);
    }
  }

  function paintLogs() {
    var box = boxes.logs;
    App.clear(box);

    var f = state.logFilter;
    var action = el('input', { type: 'text', class: 'input input-sm', value: f.action, placeholder: '动作关键字，如 account' });
    var type = el('select', { class: 'input input-sm' });
    ['', 'user', 'account', 'plan', 'slot', 'tag', 'calendar', 'goal', 'report', 'ical', 'webhook', 'api_key', 'platform', 'rule_template', 'backup'].forEach(function (t) {
      type.appendChild(el('option', { value: t, text: t || '全部对象', selected: f.target_type === t }));
    });
    var from = el('input', { type: 'date', class: 'input input-sm', value: f.from });
    var to = el('input', { type: 'date', class: 'input input-sm', value: f.to });

    function apply() {
      state.logFilter = { action: action.value.trim(), target_type: type.value, from: from.value, to: to.value };
      state.logOffset = 0;
      loadLogs(false);
    }
    action.addEventListener('change', apply);
    type.addEventListener('change', apply);
    from.addEventListener('change', apply);
    to.addEventListener('change', apply);

    box.appendChild(el('div', { class: 'field-row' },
      el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '动作' }), action),
      el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '对象' }), type),
      el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '从' }), from),
      el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '到' }), to)
    ));

    if (!state.logs.length) {
      box.appendChild(el('div', { class: 'muted', text: '没有符合条件的日志。' }));
      return;
    }

    state.logs.forEach(function (log) {
      var detail = null;
      if (log.before || log.after) {
        detail = el('details', { class: 'log-detail' },
          el('summary', { text: '看变更前后' }),
          log.before ? el('pre', { class: 'log-json', text: '改之前：' + JSON.stringify(log.before, null, 2) }) : null,
          log.after ? el('pre', { class: 'log-json', text: '改之后：' + JSON.stringify(log.after, null, 2) }) : null
        );
      }
      box.appendChild(el('div', { class: 'log-row' },
        el('div', { class: 'log-head' },
          el('span', { class: 'badge badge-muted', text: log.action }),
          el('strong', { text: log.user_login || '（系统）' }),
          el('span', { class: 'muted', text: fmt(log.created_at) + ' · ' + (log.ip || '') })
        ),
        el('div', { class: 'log-summary', text: log.summary || (log.target_type + ' #' + log.target_id) }),
        detail
      ));
    });

    if (state.logs.length >= state.logLimit) {
      box.appendChild(el('div', { class: 'field-row' },
        el('button', { type: 'button', class: 'btn btn-sm', text: '加载更多', onClick: function () { loadLogs(true); } })
      ));
    }
  }

  // ------------------------------------------------------------ 规则模板

  async function loadTemplates() {
    try {
      var res = await App.api('GET', '/api/rule-templates');
      state.templates = res.templates || [];
      paintTemplates();
    } catch (err) {
      failed('templates', err);
    }
  }

  function paintTemplates() {
    var box = boxes.templates;
    App.clear(box);
    box.appendChild(el('div', { class: 'muted', text: '把常用的时间规则存成模板，改账号规则时可以一键填入。' }));
    if (!state.templates.length) {
      box.appendChild(el('div', { class: 'muted', text: '还没有模板。' }));
    }
    state.templates.forEach(function (t) {
      box.appendChild(el('div', { class: 'model-row' },
        el('div', { class: 'model-main' },
          el('div', { class: 'model-name' }, el('strong', { text: t.name })),
          el('div', { class: 'model-sub', text: t.summary || '' }),
          t.note ? el('div', { class: 'muted', text: '备注：' + t.note }) : null
        ),
        el('div', { class: 'model-actions' },
          el('button', { type: 'button', class: 'btn btn-sm', text: '编辑', onClick: function () { openTemplateModal(t); } }),
          el('button', { type: 'button', class: 'btn btn-ghost btn-sm', text: '删除', onClick: function () { removeTemplate(t); } })
        )
      ));
    });
    box.appendChild(el('div', { class: 'field-row' },
      el('button', { type: 'button', class: 'btn btn-primary btn-sm', text: '新建模板', onClick: function () { openTemplateModal(null); } })
    ));
  }

  function openTemplateModal(tpl) {
    var isEdit = !!tpl;
    var name = el('input', { type: 'text', class: 'input', maxlength: 64, value: isEdit ? tpl.name : '', placeholder: '例如：每天 3 条早中晚' });
    var noteInput = el('input', { type: 'text', class: 'input', maxlength: 255, value: isEdit && tpl.note ? tpl.note : '', placeholder: '可留空' });
    var editor = App.ruleForm.build(isEdit ? tpl.config : {});

    App.modal({
      title: isEdit ? '编辑模板 · ' + tpl.name : '新建规则模板',
      wide: true,
      body: el('div', { class: 'form' },
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '模板名称' }), name),
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '备注' }), noteInput),
        editor.node
      ),
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '保存',
          class: 'btn-primary',
          onClick: async function (m) {
            if (!name.value.trim()) {
              App.toast('请填写模板名称', 'error');
              return;
            }
            m.setBusy(true);
            try {
              await App.api('POST', '/api/rule-templates', {
                name: name.value.trim(),
                note: noteInput.value.trim(),
                config: editor.read()
              });
              m.close();
              App.toast('模板已保存');
              loadTemplates();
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

  async function removeTemplate(tpl) {
    var ok = await App.confirm('删除模板「' + tpl.name + '」？已经填进账号规则的不受影响。', { confirmText: '删除', danger: true });
    if (!ok) return;
    try {
      await App.api('DELETE', '/api/rule-templates/' + tpl.id);
      App.toast('已删除');
    } catch (err) {
      App.toast(err.message || '删除失败', 'error');
    }
    loadTemplates();
  }

  // ------------------------------------------------------------ 特殊日历

  function calRange() {
    var from = state.calFrom || App.state.today;
    var to = state.calTo || App.addDays(App.state.today, 60);
    return { from: from, to: to };
  }

  async function loadCalendar() {
    var range = calRange();
    try {
      var res = await App.api('GET', '/api/calendar?from=' + range.from + '&to=' + range.to);
      state.overrides = res.overrides || [];
      paintCalendar();
    } catch (err) {
      failed('calendar', err);
    }
  }

  function accountName(id) {
    if (!id) return '全部账号';
    var found = (state.accounts || []).filter(function (a) { return a.id === id; })[0];
    return found ? found.name : '#' + id;
  }

  function paintCalendar() {
    var box = boxes.calendar;
    App.clear(box);
    var range = calRange();

    var from = el('input', { type: 'date', class: 'input input-sm', value: range.from });
    var to = el('input', { type: 'date', class: 'input input-sm', value: range.to });
    from.addEventListener('change', function () { state.calFrom = from.value; loadCalendar(); });
    to.addEventListener('change', function () { state.calTo = to.value; loadCalendar(); });

    box.appendChild(el('div', { class: 'muted', text: '某一天不排、或者多排几条，都可以在这里单独安排；过去的日期只能看，不能改。' }));
    box.appendChild(el('div', { class: 'field-row' },
      el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '从' }), from),
      el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '到' }), to)
    ));

    if (!state.overrides.length) {
      box.appendChild(el('div', { class: 'muted', text: '这个区间没有特殊安排。' }));
    }
    state.overrides.forEach(function (o) {
      var cfg = o.config || {};
      var detail = '';
      if (o.type === 'boost') {
        detail = '加更到 ' + (cfg.count || '?') + ' 条' +
          (cfg.start !== undefined ? '，' + App.ruleForm.minuteToTime(cfg.start) + ' 起' : '') +
          (cfg.end !== undefined ? '，到 ' + App.ruleForm.minuteToTime(cfg.end) : '');
      } else if (o.type === 'custom') {
        detail = '当天单独安排：' + (cfg.mode === 'manual' ? (cfg.times || []).map(App.ruleForm.minuteToTime).join('、') : (cfg.count || '?') + ' 条');
      }
      box.appendChild(el('div', { class: 'model-row' },
        el('div', { class: 'model-main' },
          el('div', { class: 'model-name' },
            el('strong', { text: o.date }),
            el('span', { class: 'badge badge-muted', text: accountName(o.account_id) }),
            el('span', { class: 'badge badge-warn', text: o.type_label || o.type })
          ),
          detail ? el('div', { class: 'model-sub', text: detail }) : null,
          o.note ? el('div', { class: 'muted', text: '备注：' + o.note }) : null
        ),
        el('div', { class: 'model-actions' },
          el('button', { type: 'button', class: 'btn btn-ghost btn-sm', text: '删除', onClick: function () { removeOverride(o); } })
        )
      ));
    });

    box.appendChild(el('div', { class: 'field-row' },
      el('button', { type: 'button', class: 'btn btn-primary btn-sm', text: '新增特殊安排', onClick: function () { openOverrideModal(); } })
    ));
  }

  function openOverrideModal() {
    var date = el('input', { type: 'date', class: 'input', min: App.state.today, value: App.addDays(App.state.today, 1) });
    var account = el('select', { class: 'input' });
    account.appendChild(el('option', { value: '0', text: '全部账号' }));
    (state.accounts || []).forEach(function (a) {
      if (a.status === 'archived') return;
      account.appendChild(el('option', { value: String(a.id), text: a.name }));
    });
    var type = el('select', { class: 'input' },
      el('option', { value: 'holiday', text: '节假日停更（这一天不排）' }),
      el('option', { value: 'boost', text: '大促加更（多排几条）' }),
      el('option', { value: 'custom', text: '自定义当天（单独一套时间）' })
    );
    var noteInput = el('input', { type: 'text', class: 'input', maxlength: 255, placeholder: '可留空' });

    var boostCount = el('input', { type: 'number', class: 'input', min: '1', max: '100', value: '5' });
    var boostStart = el('input', { type: 'time', class: 'input', value: '08:00' });
    var boostEnd = el('input', { type: 'time', class: 'input', value: '21:00' });
    var boostWrap = el('div', { class: 'form' },
      el('div', { class: 'field-row' },
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '当天条数' }), boostCount),
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '开始（可留空）' }), boostStart),
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '结束（可留空）' }), boostEnd)
      ),
      el('div', { class: 'field-hint', text: '留空就沿用账号自己的开始、结束时间，只把条数改掉。' })
    );

    var customEditor = App.ruleForm.build({});
    var customWrap = el('div', { class: 'form' }, customEditor.node);
    var holidayWrap = el('div', { class: 'muted', text: '这一天不排任何时间；已经排好的格子在重新生成时会被清掉（已勾的不动）。' });

    var typeWrap = el('div', { class: 'form' });
    function syncType() {
      App.clear(typeWrap);
      if (type.value === 'boost') typeWrap.appendChild(boostWrap);
      else if (type.value === 'custom') typeWrap.appendChild(customWrap);
      else typeWrap.appendChild(holidayWrap);
    }
    type.addEventListener('change', syncType);
    syncType();

    App.modal({
      title: '新增特殊安排',
      wide: true,
      body: el('div', { class: 'form' },
        el('div', { class: 'field-row' },
          el('label', { class: 'field' }, el('span', { class: 'field-label', text: '日期' }), date),
          el('label', { class: 'field' }, el('span', { class: 'field-label', text: '账号' }), account)
        ),
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '类型' }), type),
        typeWrap,
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '备注' }), noteInput)
      ),
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '保存',
          class: 'btn-primary',
          onClick: async function (m) {
            if (!date.value) {
              App.toast('请选择日期', 'error');
              return;
            }
            var payload = {
              date: date.value,
              account_id: Number(account.value) || 0,
              type: type.value,
              note: noteInput.value.trim()
            };
            if (type.value === 'boost') {
              payload.config = {
                count: Number(boostCount.value),
                start: boostStart.value || null,
                end: boostEnd.value || null
              };
            } else if (type.value === 'custom') {
              payload.config = customEditor.read();
            }
            m.setBusy(true);
            try {
              await App.api('POST', '/api/calendar', payload);
              m.close();
              App.toast('已保存；重新生成这一天的排期后生效');
              loadCalendar();
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '保存失败', 'error');
            }
          }
        }
      ]
    });
  }

  async function removeOverride(o) {
    var ok = await App.confirm('删除 ' + o.date + '（' + accountName(o.account_id) + '）的特殊安排？', { confirmText: '删除', danger: true });
    if (!ok) return;
    try {
      await App.api('DELETE', '/api/calendar/' + o.id);
      App.toast('已删除');
    } catch (err) {
      App.toast(err.message || '删除失败', 'error');
    }
    loadCalendar();
  }

  // ------------------------------------------------------------ 标签

  async function loadTags() {
    try {
      var res = await App.api('GET', '/api/tags');
      state.tags = res.tags || [];
      paintTags();
    } catch (err) {
      failed('tags', err);
    }
  }

  function paintTags() {
    var box = boxes.tags;
    App.clear(box);
    box.appendChild(el('div', { class: 'muted', text: '标签用来给账号分组，比如「三农」「本地」「矩阵号」；排期页和看板都能按标签筛选。' }));
    if (!state.tags.length) {
      box.appendChild(el('div', { class: 'muted', text: '还没有标签。' }));
    }
    state.tags.forEach(function (t) {
      box.appendChild(el('div', { class: 'model-row' },
        el('div', { class: 'model-main' },
          el('div', { class: 'model-name' },
            el('strong', { text: t.name }),
            el('span', { class: 'badge badge-muted', text: (t.account_count || 0) + ' 个账号' })
          )
        ),
        el('div', { class: 'model-actions' },
          el('button', { type: 'button', class: 'btn btn-sm', text: '改名', onClick: function () { openTagModal(t); } }),
          el('button', { type: 'button', class: 'btn btn-sm', text: '合并到…', onClick: function () { openMergeModal(t); } }),
          el('button', { type: 'button', class: 'btn btn-ghost btn-sm', text: '删除', onClick: function () { removeTag(t); } })
        )
      ));
    });
    box.appendChild(el('div', { class: 'field-row' },
      el('button', { type: 'button', class: 'btn btn-primary btn-sm', text: '新增标签', onClick: function () { openTagModal(null); } })
    ));
  }

  function openTagModal(tag) {
    var isEdit = !!tag;
    var name = el('input', { type: 'text', class: 'input', maxlength: 32, value: isEdit ? tag.name : '', placeholder: '例如：三农' });
    App.modal({
      title: isEdit ? '改标签名' : '新增标签',
      body: el('div', { class: 'form' }, el('label', { class: 'field' }, el('span', { class: 'field-label', text: '名称' }), name)),
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '保存',
          class: 'btn-primary',
          onClick: async function (m) {
            if (!name.value.trim()) {
              App.toast('请填写名称', 'error');
              return;
            }
            m.setBusy(true);
            try {
              if (isEdit) {
                await App.api('PATCH', '/api/tags/' + tag.id, { name: name.value.trim() });
              } else {
                await App.api('POST', '/api/tags', { name: name.value.trim() });
              }
              m.close();
              App.toast('已保存');
              loadTags();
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

  function openMergeModal(source) {
    var others = state.tags.filter(function (t) { return t.id !== source.id; });
    if (!others.length) {
      App.toast('只有一个标签，没法合并', 'error');
      return;
    }
    var target = el('select', { class: 'input' });
    others.forEach(function (t) {
      target.appendChild(el('option', { value: String(t.id), text: t.name }));
    });
    App.modal({
      title: '把「' + source.name + '」合并到别的标签',
      body: el('div', { class: 'form' },
        el('div', { text: '合并后，原来打了「' + source.name + '」的账号会改成打目标标签，「' + source.name + '」这个标签会消失。' }),
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '目标标签' }), target)
      ),
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '合并',
          class: 'btn-danger',
          onClick: async function (m) {
            m.setBusy(true);
            try {
              var res = await App.api('POST', '/api/tags/merge', { source_id: source.id, target_id: Number(target.value) });
              m.close();
              App.toast('已合并，' + (res.moved || 0) + ' 个账号改到新标签');
              loadTags();
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '合并失败', 'error');
            }
          }
        }
      ]
    });
  }

  async function removeTag(tag) {
    var ok = await App.confirm('删除标签「' + tag.name + '」？账号不会受影响，只是少了个分组。', { confirmText: '删除', danger: true });
    if (!ok) return;
    try {
      await App.api('DELETE', '/api/tags/' + tag.id);
      App.toast('已删除');
    } catch (err) {
      App.toast(err.message || '删除失败', 'error');
    }
    loadTags();
  }

  // ------------------------------------------------------------ 对外

  App.adminSettings = {
    build: function () {
      var root = el('section', { class: 'card settings-card', id: 'admin-card' }, el('h3', { text: '用户、日志与规则管理' }));
      ['users', 'logs', 'templates', 'calendar', 'tags'].forEach(function (key) {
        boxes[key] = el('div', { class: 'form' });
      });
      root.appendChild(sub('用户与权限', boxes.users, true));
      root.appendChild(sub('操作日志', boxes.logs));
      root.appendChild(sub('规则模板', boxes.templates));
      root.appendChild(sub('特殊日历', boxes.calendar));
      root.appendChild(sub('标签', boxes.tags));
      return root;
    },
    refresh: async function () {
      try {
        var res = await App.api('GET', '/api/accounts');
        state.accounts = res.accounts || [];
      } catch (err) {
        state.accounts = [];
      }
      await Promise.all([loadUsers(), loadLogs(false), loadTemplates(), loadCalendar(), loadTags()]);
    }
  };
})();
