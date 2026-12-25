/* 排期本 · 账号管理 */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;
  App.views = App.views || {};

  var page = null;
  var els = null;
  var data = { accounts: [], platforms: [] };
  var dragState = null;
  var templates = [];
  var tags = [];

  var MODE_LABELS = { even: '均分', fixed: '固定间隔', random: '随机间隔', manual: '指定时间' };
  var STATUS_LABELS = { active: '启用中', paused: '已暂停', archived: '已归档' };

  function minuteToTime(minute) {
    return App.pad2(Math.floor(minute / 60)) + ':' + App.pad2(minute % 60);
  }

  function field(label, control, hint) {
    return el('label', { class: 'field' },
      el('span', { class: 'field-label', text: label }),
      control,
      hint ? el('span', { class: 'field-hint', text: hint }) : null
    );
  }

  function checkboxRow(label, input, hint) {
    return el('div', { class: 'field' },
      el('label', { class: 'checkbox' }, input, el('span', { text: label })),
      hint ? el('span', { class: 'field-hint', text: hint }) : null
    );
  }

  function buildShell() {
    page = document.getElementById('page-accounts');
    App.clear(page);
    els = {
      head: el('div', { class: 'section-head' }),
      bar: el('div', { class: 'platform-bar' }),
      body: el('div')
    };
    page.append(els.head, els.bar, els.body);
  }

  async function load() {
    if (!page) buildShell();
    App.setSync('busy');
    try {
      var res = await App.api('GET', '/api/accounts');
      data.accounts = res.accounts || [];
      data.platforms = res.platforms || [];
      App.state.accounts = data.accounts;
      App.state.platforms = data.platforms;
      // 模板和标签只是辅助：取不到也不影响账号页
      var extra = await Promise.all([
        App.api('GET', '/api/rule-templates').catch(function () { return { templates: [] }; }),
        App.api('GET', '/api/tags').catch(function () { return { tags: [] }; })
      ]);
      templates = extra[0].templates || [];
      tags = extra[1].tags || [];
      render();
    } catch (err) {
      if (err.status !== 401) App.toast(err.message || '加载失败', 'error');
    } finally {
      App.setSync(App.state.online ? 'idle' : 'off');
    }
  }

  // ------------------------------------------------------------ 渲染

  function render() {
    if (!page) buildShell();

    App.clear(els.head);
    els.head.append(
      el('h2', { text: '账号管理' }),
      el('div', { class: 'spacer' }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '复制规则', onClick: openCopyRules }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '批量改规则', onClick: openBatchRules }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '新增平台', onClick: function () { openPlatformModal(null); } }),
      el('button', { type: 'button', class: 'btn btn-primary btn-sm', text: '新增账号', onClick: function () { openAccountModal(null); } })
    );

    App.clear(els.bar);
    data.platforms.forEach(function (platform) {
      var pill = el('span', { class: 'platform-pill' },
        el('span', { text: platform.name }),
        el('span', { class: 'muted', text: String(platform.active_count) }),
        el('button', { type: 'button', title: '改名', text: '✎', onClick: function () { openPlatformModal(platform); } })
      );
      if (platform.account_count === 0) {
        pill.appendChild(el('button', { type: 'button', title: '删除平台', text: '✕', onClick: function () { deletePlatform(platform); } }));
      }
      els.bar.appendChild(pill);
    });

    App.clear(els.body);
    if (!data.accounts.length) {
      els.body.appendChild(el('div', { class: 'card empty' },
        el('h3', { text: '还没有账号' }),
        el('p', { text: '先添加账号并设置每天的发布时间，系统会自动生成排期。' }),
        el('button', { type: 'button', class: 'btn btn-primary', text: '新增第一个账号', onClick: function () { openAccountModal(null); } })
      ));
      return;
    }

    data.platforms.forEach(function (platform) {
      var accounts = data.accounts.filter(function (a) { return a.platform_id === platform.id; });
      if (!accounts.length) return;
      els.body.appendChild(renderPlatform(platform, accounts));
    });

    var orphans = data.accounts.filter(function (a) {
      return !data.platforms.some(function (p) { return p.id === a.platform_id; });
    });
    if (orphans.length) {
      els.body.appendChild(renderPlatform({ id: 0, name: '未分组' }, orphans));
    }
  }

  function renderPlatform(platform, accounts) {
    var section = el('section', { class: 'group' });
    section.appendChild(el('div', { class: 'group-header' },
      el('span', { text: platform.name }),
      el('span', { class: 'count', text: accounts.length + ' 个账号' }),
      el('span', { class: 'spacer', style: 'flex:1' }),
      el('span', { class: 'muted', text: '可拖动排序，或用 ↑ ↓' })
    ));

    var list = el('div', { class: 'account-list' });
    accounts.forEach(function (account, index) {
      list.appendChild(renderAccount(account, index, accounts, platform));
    });
    section.appendChild(list);
    enableDrag(list, platform);
    return section;
  }

  function renderAccount(account, index, siblings, platform) {
    var card = el('div', {
      class: 'card account-card' + (account.status !== 'active' ? ' is-off' : ''),
      draggable: 'true',
      dataset: { id: String(account.id) }
    });

    var badgeClass = account.status === 'active' ? 'badge' : 'badge badge-muted';
    var title = el('div', { class: 'account-title' },
      el('span', { text: account.name }),
      el('span', { class: badgeClass, text: STATUS_LABELS[account.status] || account.status })
    );

    var ruleText;
    if (account.rule_summary) {
      ruleText = account.rule_summary;
    } else if (account.status === 'archived') {
      ruleText = '已归档，规则已停用' +
        (account.rule_state === 'future' ? '（原定 ' + account.rule_from + ' 起生效）' : '');
    } else if (account.rule_state === 'future') {
      ruleText = '规则从 ' + account.rule_from + ' 起生效：' + (account.rule_next_summary || '');
    } else {
      ruleText = '还没有时间规则，点「编辑」设置';
    }

    var mine = tags.filter(function (t) { return (t.account_ids || []).indexOf(account.id) !== -1; });
    var main = el('div', { class: 'account-main' },
      title,
      el('div', { class: 'account-rule', text: ruleText }),
      mine.length
        ? el('div', { class: 'account-tags' }, mine.map(function (t) {
            return el('span', { class: 'badge badge-muted', text: t.name });
          }))
        : null,
      account.memo ? el('div', { class: 'account-memo', text: '备注：' + account.memo }) : null
    );

    var actions = el('div', { class: 'account-actions' },
      el('button', { type: 'button', class: 'btn btn-sm', text: '编辑', onClick: function () { openAccountModal(account); } }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '应用到某天', onClick: function () { applyToDate(account); } }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '规则记录', onClick: function () { openRules(account); } }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '标签', onClick: function () { openTagModal(account); } })
    );

    if (account.status === 'active') {
      actions.appendChild(el('button', {
        type: 'button', class: 'btn btn-sm', text: '重排未来',
        title: '按当前规则把未来的排期重排一遍（勾过的、手动改过的不动）',
        onClick: function () { openReplan(account); }
      }));
      actions.appendChild(el('button', { type: 'button', class: 'btn btn-sm', text: '暂停', onClick: function () { stopAccount(account, 'pause'); } }));
      actions.appendChild(el('button', { type: 'button', class: 'btn btn-sm', text: '归档', onClick: function () { stopAccount(account, 'archive'); } }));
    } else {
      actions.appendChild(el('button', { type: 'button', class: 'btn btn-sm', text: '恢复', onClick: function () { resumeAccount(account); } }));
      if (account.status === 'archived') {
        actions.appendChild(el('button', {
          type: 'button', class: 'btn btn-danger btn-sm', text: '彻底删除',
          title: '连同规则、全部排期和记忆一起删掉，删了找不回来',
          onClick: function () { removeAccount(account); }
        }));
      }
    }

    actions.appendChild(el('button', {
      type: 'button', class: 'btn btn-ghost btn-sm', text: '↑', title: '上移',
      disabled: index === 0,
      onClick: function () { move(platform, siblings, index, -1); }
    }));
    actions.appendChild(el('button', {
      type: 'button', class: 'btn btn-ghost btn-sm', text: '↓', title: '下移',
      disabled: index === siblings.length - 1,
      onClick: function () { move(platform, siblings, index, 1); }
    }));

    card.append(main, actions);
    return card;
  }

  // ------------------------------------------------------------ 排序

  async function saveOrder(platform, ids) {
    try {
      var res = await App.api('POST', '/api/accounts/reorder', { platform_id: platform.id, ordered_ids: ids });
      data.accounts = res.accounts || data.accounts;
      App.state.accounts = data.accounts;
      render();
    } catch (err) {
      App.toast(err.message || '排序失败', 'error');
      load();
    }
  }

  function move(platform, siblings, index, delta) {
    var ids = siblings.map(function (a) { return a.id; });
    var target = index + delta;
    if (target < 0 || target >= ids.length) return;
    var tmp = ids[index];
    ids[index] = ids[target];
    ids[target] = tmp;
    saveOrder(platform, ids);
  }

  function enableDrag(list, platform) {
    list.addEventListener('dragstart', function (e) {
      var card = e.target.closest ? e.target.closest('.account-card') : null;
      if (!card) return;
      dragState = { platformId: platform.id, id: Number(card.dataset.id) };
      card.classList.add('is-dragging');
      if (e.dataTransfer) {
        e.dataTransfer.effectAllowed = 'move';
        try { e.dataTransfer.setData('text/plain', card.dataset.id); } catch (err) { /* 忽略 */ }
      }
    });

    list.addEventListener('dragend', function () {
      dragState = null;
      App.$$('.account-card.is-dragging', list).forEach(function (c) { c.classList.remove('is-dragging'); });
    });

    list.addEventListener('dragover', function (e) {
      if (!dragState || dragState.platformId !== platform.id) return;
      e.preventDefault();
      if (e.dataTransfer) e.dataTransfer.dropEffect = 'move';
    });

    list.addEventListener('drop', function (e) {
      if (!dragState || dragState.platformId !== platform.id) return;
      e.preventDefault();
      var target = e.target.closest ? e.target.closest('.account-card') : null;
      var fromId = dragState.id;
      dragState = null;
      if (!target) return;
      var toId = Number(target.dataset.id);
      if (!toId || toId === fromId) return;
      var ids = data.accounts.filter(function (a) { return a.platform_id === platform.id; }).map(function (a) { return a.id; });
      var from = ids.indexOf(fromId);
      var to = ids.indexOf(toId);
      if (from < 0 || to < 0) return;
      ids.splice(from, 1);
      ids.splice(to, 0, fromId);
      saveOrder(platform, ids);
    });
  }

  // ------------------------------------------------------------ 平台

  function openPlatformModal(platform) {
    var input = el('input', { type: 'text', class: 'input', maxlength: 64, value: platform ? platform.name : '', placeholder: '例如：今日头条' });
    var modal = App.modal({
      title: platform ? '修改平台名称' : '新增平台',
      body: el('div', { class: 'form' }, field('平台名称', input, '同一个平台下账号名称不能重复')),
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '保存',
          class: 'btn-primary',
          onClick: async function (m) {
            var name = input.value.trim();
            if (!name) {
              App.toast('请填写平台名称', 'error');
              return;
            }
            m.setBusy(true);
            try {
              if (platform) {
                await App.api('PATCH', '/api/platforms/' + platform.id, { name: name });
              } else {
                await App.api('POST', '/api/platforms', { name: name });
              }
              m.close();
              App.toast('已保存');
              await load();
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '保存失败', 'error');
            }
          }
        }
      ]
    });
    setTimeout(function () { input.focus(); }, 60);
    return modal;
  }

  /** 按当前规则重排未来一段时间：规则改了但旧排期还在时用。 */
  function openReplan(account) {
    var today = App.state.today;
    var daysInput = el('input', { type: 'number', class: 'input', min: '1', max: '366', value: '30' });
    var fromInput = el('input', { type: 'date', class: 'input', min: today, value: App.addDays(today, 1) });

    var body = el('div', { class: 'form' },
      el('label', { class: 'field' }, el('span', { class: 'field-label', text: '从哪天开始' }), fromInput),
      el('label', { class: 'field' }, el('span', { class: 'field-label', text: '重排几天（1–366）' }), daysInput),
      el('div', { class: 'field-hint', text: '勾选过、手动改过、设成「当日不排」的日子不会动；新规则排不出来的日子保持原样；没有规则覆盖的日子也不动。' })
    );

    App.modal({
      title: '按当前规则重排 · ' + account.name,
      body: body,
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '开始重排',
          class: 'btn-primary',
          onClick: async function (m) {
            var days = Number(daysInput.value);
            if (!isFinite(days) || days < 1 || days > 366) {
              App.toast('天数要在 1 到 366 之间', 'warn');
              return;
            }
            if (!fromInput.value || fromInput.value < today) {
              App.toast('开始日期不能早于今天', 'warn');
              return;
            }
            m.setBusy(true);
            try {
              var res = await App.api('POST', '/api/accounts/' + account.id + '/replan', {
                days: days,
                from: fromInput.value
              });
              m.close();
              var done = (res.rebuilt || []).length + (res.created || []).length;
              var msg = '已按当前规则重排 ' + done + ' 天';
              if (res.kept) msg += '，另有 ' + res.kept + ' 天动过没碰';
              if ((res.failed || []).length) msg += '；有 ' + res.failed.length + ' 天按新规则排不出来，保留了原样';
              if ((res.no_rule || []).length) msg += '；有 ' + res.no_rule.length + ' 天没有规则，没动';
              App.toast(msg, (res.failed || []).length ? 'warn' : undefined, { duration: 8000 });
              if (App.ai && App.ai.invalidate) App.ai.invalidate();
              await load();
              if (App.views.day && App.state.tab === 'day') App.views.day.load({ skipEnsure: true });
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '重排失败', 'error');
            }
          }
        }
      ]
    });
  }

  /** 彻底删除：只对已归档账号开放，删完不可恢复。 */
  async function removeAccount(account) {
    var ok = await App.confirm(
      '彻底删除「' + account.name + '」？\n\n这个账号的规则、全部排期和记忆都会一起删掉，删了找不回来。\n只是想停用的话，用「暂停」或「归档」就行。',
      { title: '彻底删除账号', confirmText: '彻底删除', danger: true }
    );
    if (!ok) return;
    try {
      await App.api('DELETE', '/api/accounts/' + account.id);
      App.toast('已彻底删除「' + account.name + '」');
      if (App.ai && App.ai.invalidate) App.ai.invalidate();
      await load();
      if (App.views.day && App.state.tab === 'day') App.views.day.load({ skipEnsure: true });
    } catch (err) {
      App.toast(err.message || '删除失败', 'error');
    }
  }

  async function deletePlatform(platform) {
    var ok = await App.confirm('确定删除平台「' + platform.name + '」吗？只有没有任何账号的平台才能删除。', {
      title: '删除平台',
      confirmText: '删除',
      danger: true
    });
    if (!ok) return;
    try {
      await App.api('DELETE', '/api/platforms/' + platform.id);
      App.toast('已删除');
      await load();
    } catch (err) {
      App.toast(err.message || '删除失败', 'error');
    }
  }

  // ------------------------------------------------------------ 暂停 / 恢复 / 归档

  function stopAccount(account, action) {
    var dateInput = el('input', { type: 'date', class: 'input', value: App.state.today });
    var isPause = action === 'pause';
    var body = el('div', { class: 'form' },
      el('div', { text: isPause
        ? '暂停后，从所选日期起不再自动生成排期；已有排期和已勾选记录全部保留。'
        : '归档后账号不再出现在日常清单里，历史排期和勾选记录保留。' }),
      el('div', { class: 'notice notice-warn', text: '暂停或归档期间的空档不会补排，恢复时从新选的日期继续。' }),
      field('从哪一天开始', dateInput)
    );

    App.modal({
      title: isPause ? '暂停账号' : '归档账号',
      body: body,
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: isPause ? '确认暂停' : '确认归档',
          class: 'btn-danger',
          onClick: async function (m) {
            if (!dateInput.value) {
              App.toast('请选择日期', 'error');
              return;
            }
            m.setBusy(true);
            try {
              await App.api('POST', '/api/accounts/' + account.id + '/' + action, { from_date: dateInput.value });
              m.close();
              App.toast(isPause ? '已暂停' : '已归档');
              await load();
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '操作失败', 'error');
            }
          }
        }
      ]
    });
  }

  function resumeAccount(account) {
    var dateInput = el('input', { type: 'date', class: 'input', value: App.state.today });
    App.modal({
      title: '恢复账号',
      body: el('div', { class: 'form' },
        el('div', { text: '恢复后沿用原来的时间规则，从所选日期起重新生成排期。' }),
        el('div', { class: 'notice notice-warn', text: '暂停期间的空档不会补排。' }),
        field('从哪一天开始', dateInput)
      ),
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '确认恢复',
          class: 'btn-primary',
          onClick: async function (m) {
            if (!dateInput.value) {
              App.toast('请选择日期', 'error');
              return;
            }
            m.setBusy(true);
            try {
              await App.api('POST', '/api/accounts/' + account.id + '/resume', { from_date: dateInput.value });
              m.close();
              App.toast('已恢复');
              await load();
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '恢复失败', 'error');
            }
          }
        }
      ]
    });
  }

  // ------------------------------------------------------------ 应用到某天 / 规则记录

  function applyToDate(account) {
    var dateInput = el('input', { type: 'date', class: 'input', value: App.state.today });
    App.modal({
      title: '把规则应用到某一天',
      body: el('div', { class: 'form' },
        el('div', { text: '按账号「' + account.name + '」当前生效的规则重新生成所选日期的时间，已勾选的格子保持不变。' }),
        field('目标日期', dateInput)
      ),
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '预览时间',
          class: 'btn-primary',
          onClick: function (m) {
            if (!dateInput.value) {
              App.toast('请选择日期', 'error');
              return;
            }
            var date = dateInput.value;
            m.close();
            App.views.day.openPreview('apply', [account.id], date);
          }
        }
      ]
    });
  }

  async function openRules(account) {
    var res;
    try {
      res = await App.api('GET', '/api/rules?account_id=' + account.id);
    } catch (err) {
      App.toast(err.message || '加载失败', 'error');
      return;
    }
    var rules = res.rules || [];
    var body = el('div', { class: 'form' });
    if (!rules.length) {
      body.appendChild(el('div', { class: 'muted', text: '这个账号还没有规则记录。' }));
    }
    rules.forEach(function (rule) {
      var range = rule.valid_to ? (rule.valid_from + ' 至 ' + rule.valid_to) : (rule.valid_from + ' 起长期有效');
      body.appendChild(el('div', { class: 'preview-box' },
        el('div', null, el('strong', { text: range })),
        el('div', { class: 'muted', text: MODE_LABELS[rule.mode] || rule.mode }),
        el('div', { text: rule.summary })
      ));
    });
    App.modal({
      title: '规则记录 · ' + account.name,
      body: body,
      buttons: [{ label: '关闭', onClick: function (m) { m.close(); } }]
    });
  }

  // ------------------------------------------------------------ 新增 / 编辑账号

  function openAccountModal(account) {
    var isEdit = !!account;
    var cfg = (account && account.rule && account.rule.config) || {};
    var f = {};

    f.platform = el('select', { class: 'input' });
    data.platforms.forEach(function (p) {
      f.platform.appendChild(el('option', {
        value: String(p.id),
        text: p.name,
        selected: isEdit && account.platform_id === p.id
      }));
    });
    f.platform.appendChild(el('option', { value: '__new__', text: '＋ 新建平台…' }));
    if (!isEdit && !data.platforms.length) f.platform.value = '__new__';

    f.platformName = el('input', { type: 'text', class: 'input', maxlength: 64, placeholder: '例如：今日头条' });
    var platformNameField = field('新平台名称', f.platformName);
    platformNameField.hidden = f.platform.value !== '__new__';
    f.platform.addEventListener('change', function () {
      platformNameField.hidden = f.platform.value !== '__new__';
    });

    f.name = el('input', { type: 'text', class: 'input', maxlength: 64, value: isEdit ? account.name : '', placeholder: '例如：头条 A' });
    f.effective = el('input', {
      type: 'date',
      class: 'input',
      min: App.state.today,
      value: isEdit ? App.addDays(App.state.today, 1) : App.state.today
    });
    f.daily = el('input', { type: 'checkbox', checked: cfg.daily_repeat === undefined ? true : !!cfg.daily_repeat });

    f.memo = el('input', { type: 'text', class: 'input', maxlength: 255, value: isEdit && account.memo ? account.memo : '', placeholder: '可留空' });

    var ruleEditor = App.ruleForm.build(cfg);

    function templatePicker() {
      var sel = el('select', { class: 'input' }, el('option', { value: '', text: '从模板填入…（可选）' }));
      templates.forEach(function (t) {
        sel.appendChild(el('option', { value: String(t.id), text: t.name }));
      });
      sel.addEventListener('change', function () {
        var tpl = templates.filter(function (t) { return String(t.id) === sel.value; })[0];
        sel.value = '';
        if (!tpl) return;
        var fresh = App.ruleForm.build(tpl.config || {});
        ruleEditor.node.replaceWith(fresh.node);
        ruleEditor = fresh;
        previewState.signature = null;
        App.toast('已填入模板「' + tpl.name + '」，确认后点「预览时间」');
      });
      return el('div', { class: 'field' },
        el('span', { class: 'field-label', text: '规则模板' }),
        sel,
        el('span', { class: 'field-hint', text: templates.length ? '填入后还能接着改；模板本身不会被改动。' : '还没有模板，可以到系统设置里建。' })
      );
    }

    var ruleWrap = el('div', { class: 'form' },
      templates.length ? templatePicker() : null,
      ruleEditor.node
    );

    f.changeRule = el('input', { type: 'checkbox', checked: true });
    var changeRuleRow = checkboxRow('同时修改时间规则', f.changeRule, '取消勾选则只改名称、平台和备注，不动排期');
    changeRuleRow.hidden = !isEdit;
    f.changeRule.addEventListener('change', function () {
      ruleWrap.hidden = !f.changeRule.checked;
    });

    var previewBox = el('div', { class: 'preview-box' }, el('div', { class: 'muted', text: '点「预览时间」查看生效日当天会排出的时间。' }));

    var metaWrap = el('div', { class: 'form' },
      field(isEdit ? '新规则生效日期' : '生效日期', f.effective, isEdit ? '默认从明天生效，之前的排期不受影响' : '从这一天开始自动生成排期'),
      checkboxRow('每天重复', f.daily, '取消勾选则只在生效日当天排一次')
    );

    f.changeRule.addEventListener('change', function () {
      metaWrap.hidden = !f.changeRule.checked;
    });

    var body = el('div', { class: 'form' },
      el('div', { class: 'field-row' }, field('平台', f.platform), platformNameField),
      field('账号名称', f.name),
      changeRuleRow,
      metaWrap,
      ruleWrap,
      field('备注', f.memo),
      previewBox
    );

    var previewState = { signature: null, minutes: null, ok: false };

    function readPayload() {
      var platformValue = f.platform.value;
      var name = f.name.value.trim();
      if (!name) throw new Error('请填写账号名称');
      if (platformValue === '__new__' && !f.platformName.value.trim()) throw new Error('请填写新平台名称');

      var config = ruleEditor.read();
      config.daily_repeat = f.daily.checked;
      if (config.mode === 'manual' && !(config.times || []).length) {
        throw new Error('请至少填写一个发布时间');
      }

      return {
        platform_id: platformValue === '__new__' ? null : Number(platformValue),
        platform_name: platformValue === '__new__' ? f.platformName.value.trim() : null,
        name: name,
        effective_date: f.effective.value || App.state.today,
        config: config,
        memo: f.memo.value.trim(),
        change_rule: !isEdit || f.changeRule.checked
      };
    }

    function renderPreview(result) {
      App.clear(previewBox);
      var item = result.items && result.items[0];
      if (!item) {
        previewBox.appendChild(el('div', { class: 'muted', text: '没有预览结果' }));
        return;
      }
      if (item.errors && item.errors.length) {
        item.errors.forEach(function (error) {
          previewBox.appendChild(el('div', { class: 'notice notice-error' },
            error.message,
            error.suggestion ? el('div', { text: '建议：' + error.suggestion }) : null
          ));
        });
        return;
      }
      previewBox.appendChild(el('div', { text: App.formatDateCN(result.date) + ' 将排 ' + item.proposed.times.length + ' 条：' }));
      var times = el('div', { class: 'preview-times' });
      item.proposed.times.forEach(function (t) {
        times.appendChild(el('span', { class: 'preview-time is-added', text: t }));
      });
      previewBox.appendChild(times);
      if (item.shift) {
        previewBox.appendChild(el('div', { class: 'muted', text: '已含错峰偏移 ' + item.shift + ' 分钟' }));
      } else if (ruleEditor.isStagger()) {
        previewBox.appendChild(el('div', { class: 'muted', text: '这是第 1 个参与错峰的账号，时间不平移' }));
      }
      previewBox.appendChild(el('div', { class: 'muted', text: '确认无误后点「保存」。' }));
    }

    async function doPreview() {
      var payload;
      try {
        payload = readPayload();
      } catch (err) {
        App.toast(err.message, 'error');
        return false;
      }
      try {
        var result = await App.api('POST', '/api/plans/preview', {
          operation: 'rule',
          date: payload.effective_date,
          accounts: [{ account_id: isEdit ? account.id : null, config: payload.config }]
        });
        renderPreview(result);
        var item = result.items && result.items[0];
        previewState.signature = JSON.stringify(payload);
        previewState.ok = !!(item && item.ok);
        previewState.minutes = previewState.ok ? item.proposed.minutes : null;
        return previewState.ok;
      } catch (err) {
        App.toast(err.message || '预览失败', 'error');
        return false;
      }
    }

    async function save(modal) {
      var payload;
      try {
        payload = readPayload();
      } catch (err) {
        App.toast(err.message, 'error');
        return;
      }

      var wantRule = payload.change_rule;
      if (wantRule && previewState.signature !== JSON.stringify(payload)) {
        var ok = await doPreview();
        if (ok) {
          App.toast('已生成预览，确认无误后再次点「保存」');
        } else {
          App.toast('预览未通过，请按提示修改', 'error');
        }
        return;
      }

      modal.setBusy(true);
      try {
        var request = {
          platform_id: payload.platform_id,
          platform_name: payload.platform_name,
          name: payload.name,
          memo: payload.memo
        };
        if (wantRule) {
          request.effective_date = payload.effective_date;
          request.config = payload.config;
          request.initial_minutes = previewState.minutes;
        }
        var res;
        if (isEdit) {
          res = await App.api('PATCH', '/api/accounts/' + account.id, request);
        } else {
          res = await App.api('POST', '/api/accounts', request);
        }
        modal.close();
        App.state.rowOverrides = {};
        var msg = isEdit
          ? (wantRule ? '已保存，新规则从 ' + payload.effective_date + ' 生效' : '已保存')
          : '账号已添加';
        var rp = (res && res.replanned) || null;
        var warn = false;
        if (rp) {
          var rebuilt = rp.rebuilt || [];
          var failed = rp.failed || [];
          if (rebuilt.length) {
            msg += '；已按新规则重排 ' + rebuilt.length + ' 天';
            if (rp.kept) msg += '（另有 ' + rp.kept + ' 天已经动过，没碰）';
          } else if (rp.kept) {
            msg += '；已有的 ' + rp.kept + ' 天排期已经动过，没重排';
          }
          if (failed.length) {
            warn = true;
            msg += '；有 ' + failed.length + ' 天按新规则排不出来，保留了原样';
          }
        }
        App.toast(msg, warn ? 'warn' : undefined, { duration: 8000 });
        if (App.ai && App.ai.invalidate) App.ai.invalidate();
        await load();
        if (App.views.day && App.state.tab === 'day') App.views.day.load({ skipEnsure: false });
      } catch (err) {
        modal.setBusy(false);
        App.toast(err.message || '保存失败', 'error');
      }
    }

    var modal = App.modal({
      title: isEdit ? '编辑账号 · ' + account.name : '新增账号',
      wide: true,
      body: body,
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        { label: '预览时间', onClick: function () { doPreview(); } },
        { label: isEdit ? '保存' : '保存并生成排期', class: 'btn-primary', onClick: function (m) { save(m); } }
      ]
    });
    setTimeout(function () { f.name.focus(); }, 60);
    return modal;
  }

  // ------------------------------------------------------------ 标签

  function openTagModal(account) {
    var boxes = tags.map(function (t) {
      var input = el('input', { type: 'checkbox', checked: (t.account_ids || []).indexOf(account.id) !== -1 });
      return {
        id: t.id,
        input: input,
        node: el('label', { class: 'checkbox' }, input, el('span', { text: t.name }))
      };
    });

    var body = el('div', { class: 'form' });
    if (!boxes.length) {
      body.appendChild(el('div', { class: 'muted', text: '还没有标签。先到「系统设置 → 标签」里建几个。' }));
    } else {
      body.appendChild(el('div', { class: 'checklist' }, boxes.map(function (b) { return b.node; })));
      body.appendChild(el('div', { class: 'field-hint', text: '标签不改变排期，只用来筛选和分组。' }));
    }

    App.modal({
      title: '标签 · ' + account.name,
      body: body,
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '保存',
          class: 'btn-primary',
          disabled: !boxes.length,
          onClick: async function (m) {
            m.setBusy(true);
            try {
              await App.api('PATCH', '/api/accounts/' + account.id + '/tags', {
                tag_ids: boxes.filter(function (b) { return b.input.checked; }).map(function (b) { return b.id; })
              });
              m.close();
              App.toast('标签已保存');
              await load();
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '保存失败', 'error');
            }
          }
        }
      ]
    });
  }

  // ------------------------------------------------------------ 批量规则

  function activeAccounts() {
    return data.accounts.filter(function (a) { return a.status !== 'archived'; });
  }

  function accountChecklist() {
    var box = el('div', { class: 'checklist' });
    var items = activeAccounts().map(function (a) {
      var input = el('input', { type: 'checkbox' });
      box.appendChild(el('label', { class: 'checkbox' }, input, el('span', { text: a.name })));
      return { id: a.id, input: input };
    });
    return { node: box, items: items };
  }

  function selectedIds(items) {
    return items.filter(function (i) { return i.input.checked; }).map(function (i) { return i.id; });
  }

  function effectiveDateInput() {
    return el('input', { type: 'date', class: 'input', min: App.state.today || '', value: App.addDays(App.state.today, 1) });
  }

  /** 预览 → 确认 → 应用：批量类操作都走这一套，先看清楚再落库。 */
  async function previewThenApply(title, previewPath, applyPath, payload) {
    var preview;
    try {
      preview = await App.api('POST', previewPath, payload);
    } catch (err) {
      App.toast(err.message || '预览失败', 'error');
      return;
    }

    var body = el('div', { class: 'form' });
    body.appendChild(el('div', { class: 'muted', text: '生效日期：' + (preview.effective_date || '今天') }));
    if (preview.source) {
      body.appendChild(el('div', { class: 'muted', text: '来源：' + preview.source.account_name + '（' + (preview.source.summary || '') + '）' }));
    }
    var items = preview.items || [];
    items.forEach(function (item) {
      var errors = item.errors || [];
      var bad = item.ok === false || errors.length > 0;
      body.appendChild(el('div', { class: 'preview-box' },
        el('div', { class: 'row-title' },
          el('strong', { text: item.account_name || ('账号 #' + item.account_id) }),
          bad ? el('span', { class: 'badge badge-danger', text: '排不出来' }) : null,
          !bad && item.changed === false ? el('span', { class: 'badge badge-muted', text: '没变化' }) : null
        ),
        item.current_summary ? el('div', { class: 'muted', text: '现在：' + item.current_summary }) : null,
        item.new_summary ? el('div', { text: '改后：' + item.new_summary }) : null,
        errors.map(function (e) { return el('div', { class: 'form-error', text: e.message || String(e) }); })
      ));
    });

    var okCount = items.filter(function (i) { return i.ok !== false && !(i.errors || []).length; }).length;
    App.modal({
      title: title,
      wide: true,
      body: body,
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: okCount ? '确认应用到 ' + okCount + ' 个账号' : '没有可应用的账号',
          class: 'btn-primary',
          disabled: !okCount,
          onClick: async function (m) {
            m.setBusy(true);
            try {
              var res = await App.api('POST', applyPath, payload);
              m.close();
              var applied = (res.applied || []).length;
              var failed = (res.failed || []).length;
              App.toast('已应用到 ' + applied + ' 个账号' + (failed ? '，' + failed + ' 个失败' : ''), failed ? 'warn' : undefined, { duration: 8000 });
              await load();
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '应用失败', 'error');
            }
          }
        }
      ]
    });
  }

  function openCopyRules() {
    var actives = activeAccounts();
    if (actives.length < 2) {
      App.toast('至少要有两个在用账号才能复制规则', 'error');
      return;
    }
    var source = el('select', { class: 'input' });
    actives.forEach(function (a) {
      source.appendChild(el('option', { value: String(a.id), text: a.name }));
    });
    var targets = accountChecklist();
    var effective = effectiveDateInput();

    App.modal({
      title: '把一个账号的规则复制给别的账号',
      body: el('div', { class: 'form' },
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '从哪个账号复制' }), source),
        el('div', { class: 'field' }, el('span', { class: 'field-label', text: '复制给谁' }), targets.node),
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '生效日期' }), effective,
          el('span', { class: 'field-hint', text: '默认从明天生效，之前的排期不动；目标账号已勾过的时间格不会被改。' }))
      ),
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '预览',
          class: 'btn-primary',
          onClick: function (m) {
            var ids = selectedIds(targets.items);
            if (!ids.length) {
              App.toast('请至少选一个目标账号', 'error');
              return;
            }
            m.close();
            previewThenApply('确认复制规则', '/api/rules/copy/preview', '/api/rules/copy/apply', {
              source_account_id: Number(source.value),
              target_ids: ids,
              effective_date: effective.value || null
            });
          }
        }
      ]
    });
  }

  function openBatchRules() {
    if (!activeAccounts().length) {
      App.toast('还没有在用账号', 'error');
      return;
    }
    var targets = accountChecklist();
    var count = el('input', { type: 'number', class: 'input', min: '1', max: '100', placeholder: '不改' });
    var start = el('input', { type: 'time', class: 'input' });
    var end = el('input', { type: 'time', class: 'input' });
    var staggerSel = el('select', { class: 'input' },
      el('option', { value: '', text: '不改' }),
      el('option', { value: '1', text: '参与错峰' }),
      el('option', { value: '0', text: '不参与错峰' })
    );
    var staggerOffset = el('input', { type: 'number', class: 'input', min: '1', placeholder: '不改' });
    var clearWeekdays = el('input', { type: 'checkbox' });
    var effective = effectiveDateInput();

    App.modal({
      title: '批量改规则',
      wide: true,
      body: el('div', { class: 'form' },
        el('div', { class: 'field' }, el('span', { class: 'field-label', text: '改哪些账号' }), targets.node),
        el('div', { class: 'field-row' },
          el('label', { class: 'field' }, el('span', { class: 'field-label', text: '每日条数' }), count),
          el('label', { class: 'field' }, el('span', { class: 'field-label', text: '开始时间' }), start),
          el('label', { class: 'field' }, el('span', { class: 'field-label', text: '结束时间' }), end)
        ),
        el('div', { class: 'field-row' },
          el('label', { class: 'field' }, el('span', { class: 'field-label', text: '错峰' }), staggerSel),
          el('label', { class: 'field' }, el('span', { class: 'field-label', text: '错峰偏移（分钟）' }), staggerOffset)
        ),
        el('label', { class: 'checkbox' }, clearWeekdays, el('span', { text: '清掉「按星期差异化」的设置' })),
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '生效日期' }), effective,
          el('span', { class: 'field-hint', text: '留空的项不改；改完会按新规则重排生效日之后的未勾时间格。' }))
      ),
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '预览',
          class: 'btn-primary',
          onClick: function (m) {
            var ids = selectedIds(targets.items);
            if (!ids.length) {
              App.toast('请至少选一个账号', 'error');
              return;
            }
            var changes = {};
            if (count.value !== '') changes.count = Number(count.value);
            if (start.value) changes.start = start.value;
            if (end.value) changes.end = end.value;
            if (staggerSel.value !== '') changes.stagger_enabled = staggerSel.value === '1';
            if (staggerOffset.value !== '') changes.stagger_offset = Number(staggerOffset.value);
            if (clearWeekdays.checked) changes.weekdays = null;
            if (!Object.keys(changes).length) {
              App.toast('请至少填一项要改的内容', 'error');
              return;
            }
            m.close();
            previewThenApply('确认批量改规则', '/api/rules/batch/preview', '/api/rules/batch/apply', {
              account_ids: ids,
              changes: changes,
              effective_date: effective.value || null
            });
          }
        }
      ]
    });
  }

  App.views.accounts = {
    load: load,
    render: render,
    openAccountModal: openAccountModal,
    openPlatformModal: openPlatformModal,
    openTagModal: openTagModal,
    openCopyRules: openCopyRules,
    openBatchRules: openBatchRules
  };
})();
