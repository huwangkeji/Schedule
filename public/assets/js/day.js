/* 排期本 · 今日排期 */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;
  App.views = App.views || {};

  var page = null;
  var els = null;

  function buildShell() {
    page = document.getElementById('page-day');
    App.clear(page);

    els = {
      ai: el('div', { class: 'ai-slot' }),
      datebar: el('div', { class: 'datebar' }),
      stats: el('div'),
      undo: el('div'),
      toolbar: el('div', { class: 'toolbar' }),
      banner: el('div'),
      list: el('div')
    };

    els.search = el('input', {
      type: 'search',
      class: 'search',
      placeholder: '搜索账号',
      'aria-label': '搜索账号',
      onInput: function () {
        App.state.filters.q = els.search.value;
        App.saveLocalFilters();
        renderList();
      }
    });

    els.onlyPending = el('button', {
      type: 'button',
      class: 'chip',
      text: '只看未完成',
      onClick: function () {
        App.state.filters.onlyPending = !App.state.filters.onlyPending;
        App.saveLocalFilters();
        renderList();
      }
    });

    els.locate = el('button', {
      type: 'button',
      class: 'btn btn-sm',
      text: '定位首个未完成',
      onClick: locateFirstPending
    });

    els.chips = el('div', { class: 'chips' });

    els.recompute = el('button', {
      type: 'button',
      class: 'btn btn-sm',
      text: '重算时间',
      onClick: function () {
        var ids = pendingAccountIds();
        if (!ids.length) {
          App.toast('没有需要重算的账号');
          return;
        }
        openPreview('recompute', ids, App.state.day.date);
      }
    });

    els.batch = el('button', {
      type: 'button',
      class: 'btn btn-sm',
      text: '批量排期',
      onClick: function () { openBatchDialog(); }
    });

    els.toolbar.append(els.search, els.onlyPending, els.locate, els.chips, el('span', { class: 'spacer' }), els.batch, els.recompute);
    page.append(els.ai, els.datebar, els.stats, els.undo, els.toolbar, els.banner, els.list);
    if (App.ai) App.ai.attach(els.ai);
  }

  // ------------------------------------------------------------ 加载

  async function load(options) {
    options = options || {};
    if (!page) buildShell();
    var date = App.state.date;
    var seq = ++App.state.requestSeq;
    App.setSync('busy');
    try {
      if (!options.skipEnsure) {
        var ensured = await App.api('POST', '/api/plans/ensure', { from: date, to: date });
        reportEnsureFailures(ensured && ensured.failed);
      }
      var dayUrl = '/api/day?date=' + encodeURIComponent(date);
      if (App.state.filters.tag) dayUrl += '&tag_id=' + encodeURIComponent(App.state.filters.tag);
      var day = await App.api('GET', dayUrl);
      if (seq !== App.state.requestSeq) return; // 忽略过期响应
      App.state.today = day.today;
      applyLocalRows(day);
      App.state.day = day;
      syncLastOp(day);
      render();
      // 提醒卡片始终跟着"今天"，不管现在看的是哪一天
      if (App.ai) App.ai.ensure(day.today);
    } catch (err) {
      if (err.status !== 401) {
        App.toast(err.message || '加载失败', 'error');
      }
    } finally {
      App.setSync(App.state.online ? 'idle' : 'off');
    }
  }

  /** 排期没生成出来必须让用户看见：否则页面上只有一句「— 没有安排」，看不出是规则出了问题。 */
  function reportEnsureFailures(failed) {
    if (!failed || !failed.length) return;
    var parts = failed.slice(0, 3).map(function (f) {
      var reason = f.errors && f.errors[0] ? f.errors[0].message : '生成失败';
      return (f.account_name || '账号') + '：' + reason;
    });
    var more = failed.length > 3 ? ' 等 ' + failed.length + ' 个账号' : '';
    App.toast('有排期没生成出来：' + parts.join('；') + more, 'error', { duration: 9000 });
  }

  /** 保存期间或本地版本更新时，保留本地行，避免旧响应覆盖新值。 */
  function applyLocalRows(day) {
    var current = App.state.day;
    if (!current || current.date !== day.date) {
      App.state.rowOverrides = {};
      return;
    }
    var byId = {};
    current.groups.forEach(function (g) {
      g.accounts.forEach(function (a) { byId[a.account_id] = a; });
    });
    day.groups.forEach(function (g) {
      g.accounts.forEach(function (acc) {
        var key = App.rowKey(acc.account_id, day.date);
        var local = byId[acc.account_id];
        var override = App.state.rowOverrides[key];
        if (!local) return;
        if (App.state.savingRows[key]) {
          Object.assign(acc, local);
        } else if (override && override > acc.version) {
          Object.assign(acc, local);
        } else {
          delete App.state.rowOverrides[key];
        }
      });
    });
  }

  function recordOverride(acc, date) {
    App.state.rowOverrides[App.rowKey(acc.account_id, date)] = acc.version;
  }

  function syncLastOp(day) {
    var local = App.state.lastOp;
    if (local && local.date !== day.date) {
      local = null;
      App.state.lastOp = null;
    }
    var server = day.last_operation;
    if (server && server.undoable) {
      if (!local || server.id >= local.id) {
        // 服务端只记操作类型，分不清勾选和取消勾选；同一操作沿用本地记下的动作名。
        var sameOp = local && local.id === server.id && local.label;
        App.state.lastOp = {
          id: server.id,
          date: day.date,
          label: sameOp ? local.label : (server.type === 'row_complete' ? '整行完成' : '勾选')
        };
      }
      return;
    }
    // 服务端没有可撤销的操作（例如已被撤销），清掉本地记录
    App.state.lastOp = null;
  }

  // ------------------------------------------------------------ 渲染

  function render() {
    var day = App.state.day;
    if (!page) buildShell();
    if (!day) {
      App.clear(els.list);
      els.list.appendChild(el('div', { class: 'empty' }, el('p', { text: '加载中…' })));
      return;
    }
    renderDateBar(day);
    renderStats(day);
    renderUndoBar(day);
    renderToolbar(day);
    renderBanner(day);
    renderList();
  }

  function renderDateBar(day) {
    App.clear(els.datebar);
    var badges = [];
    if (day.is_today) badges.push(el('span', { class: 'badge badge-today', text: '今天' }));
    else if (day.is_past) badges.push(el('span', { class: 'badge badge-muted', text: '已过去' }));
    else badges.push(el('span', { class: 'badge badge-muted', text: '未来' }));

    var s = day.stats;
    if (s.has_plan && day.is_past && s.done < s.total) {
      badges.push(el('span', { class: 'badge badge-danger', text: '逾期 ' + (s.total - s.done) + ' 格' }));
    }
    if (s.has_plan && day.is_today && s.done < s.total) {
      badges.push(el('span', { class: 'badge badge-warn', text: '待处理 ' + (s.total - s.done) + ' 格' }));
    }

    var dateInput = el('input', {
      type: 'date',
      value: day.date,
      'aria-label': '选择日期',
      onChange: function () {
        if (dateInput.value) setDate(dateInput.value);
      }
    });

    els.datebar.appendChild(el('div', { class: 'datebar-main' },
      el('div', { class: 'datebar-title' },
        App.formatDateCN(day.date),
        el('span', { class: 'weekday', text: day.weekday_label })
      ),
      el('div', { class: 'datebar-badges' }, badges),
      el('div', { class: 'datebar-nav' },
        el('button', { type: 'button', class: 'btn btn-sm', text: '‹ 前一天', onClick: function () { setDate(App.addDays(day.date, -1)); } }),
        el('button', { type: 'button', class: 'btn btn-sm', text: '今天', disabled: day.is_today, onClick: function () { setDate(day.today); } }),
        el('button', { type: 'button', class: 'btn btn-sm', text: '后一天 ›', onClick: function () { setDate(App.addDays(day.date, 1)); } }),
        dateInput
      )
    ));
  }

  function stat(label, value, unit) {
    return el('div', { class: 'stat' },
      el('div', { class: 'stat-label', text: label }),
      el('div', { class: 'stat-value' }, String(value), unit ? el('small', { text: unit }) : null)
    );
  }

  function renderStats(day) {
    App.clear(els.stats);
    var s = day.stats;
    var grid = el('div', { class: 'stats' },
      stat('有排期账号', s.accounts, '个'),
      stat('时间格', s.total, '格'),
      stat('已完成', s.done, '格'),
      stat('完成率', s.has_plan ? s.rate + '%' : '暂无排期', ''),
      stat('已全部完成', s.accounts_done, '个账号'),
      stat('待处理', s.accounts_pending, '个账号')
    );
    els.stats.appendChild(grid);
    if (s.has_plan) {
      var bar = el('div', { class: 'progress-bar' });
      bar.style.width = Math.round((s.done / s.total) * 100) + '%';
      els.stats.appendChild(el('div', { class: 'progress' }, bar));
    }
  }

  function renderUndoBar(day) {
    App.clear(els.undo);
    var op = App.state.lastOp;
    if (!op || op.date !== day.date) return;
    els.undo.appendChild(el('div', { class: 'undo-bar' },
      el('span', { text: '已保存：' + (op.label || '上一步') }),
      el('span', { class: 'spacer' }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '撤销', onClick: undoLast })
    ));
  }

  function renderToolbar(day) {
    if (els.search.value !== (App.state.filters.q || '')) {
      els.search.value = App.state.filters.q || '';
    }
    els.onlyPending.classList.toggle('is-active', !!App.state.filters.onlyPending);
    els.recompute.hidden = !day.is_today;
    els.recompute.disabled = pendingAccountIds().length === 0;

    App.clear(els.chips);
    var all = el('button', {
      type: 'button',
      class: 'chip' + (String(App.state.filters.platform) === 'all' ? ' is-active' : ''),
      text: '全部平台',
      onClick: function () { setPlatformFilter('all'); }
    });
    els.chips.appendChild(all);
    day.groups.forEach(function (g) {
      els.chips.appendChild(el('button', {
        type: 'button',
        class: 'chip' + (String(App.state.filters.platform) === String(g.platform_id) ? ' is-active' : ''),
        text: g.platform_name,
        onClick: function () { setPlatformFilter(g.platform_id); }
      }));
    });

    var tags = day.tags || [];
    if (tags.length) {
      els.chips.appendChild(el('span', { class: 'chips-gap' }));
      els.chips.appendChild(el('button', {
        type: 'button',
        class: 'chip' + (!App.state.filters.tag ? ' is-active' : ''),
        text: '全部标签',
        onClick: function () { setTagFilter(0); }
      }));
      tags.forEach(function (t) {
        els.chips.appendChild(el('button', {
          type: 'button',
          class: 'chip' + (String(App.state.filters.tag) === String(t.id) ? ' is-active' : ''),
          text: t.name,
          onClick: function () { setTagFilter(t.id); }
        }));
      });
    }
  }

  function setTagFilter(tagId) {
    App.state.filters.tag = Number(tagId) || 0;
    App.saveLocalFilters();
    load({ skipEnsure: true });
  }

  function renderBanner(day) {
    App.clear(els.banner);
    var s = day.stats;
    if (s.has_plan && s.done === s.total) {
      els.banner.appendChild(el('div', { class: 'done-banner' },
        el('span', { text: '当天排期已完成' }),
        el('span', { class: 'spacer' }),
        el('button', {
          type: 'button',
          class: 'btn btn-sm btn-primary',
          text: '切换至下一天',
          onClick: function () { setDate(App.addDays(day.date, 1)); }
        })
      ));
    }
  }

  function visibleGroups(day) {
    var q = (App.state.filters.q || '').trim().toLowerCase();
    var onlyPending = !!App.state.filters.onlyPending;
    var platform = App.state.filters.platform;
    var groups = [];
    day.groups.forEach(function (g) {
      if (platform !== 'all' && String(g.platform_id) !== String(platform)) return;
      var accounts = g.accounts.filter(function (a) {
        if (q && a.name.toLowerCase().indexOf(q) === -1) return false;
        if (onlyPending && (!a.has_plan || a.row_done)) return false;
        return true;
      });
      if (accounts.length) {
        groups.push({ platform_id: g.platform_id, platform_name: g.platform_name, accounts: accounts });
      }
    });
    return groups;
  }

  function renderList() {
    var day = App.state.day;
    if (!day) return;
    App.clear(els.list);

    if (day.empty_workspace) {
      els.list.appendChild(el('div', { class: 'empty' },
        el('h3', { text: '还没有账号' }),
        el('p', { text: '添加第一个账号，就能开始排期打勾。' }),
        el('button', {
          type: 'button',
          class: 'btn btn-primary',
          text: '添加第一个账号',
          onClick: function () { App.views.accounts.openAccountModal(null); }
        })
      ));
      return;
    }

    var groups = visibleGroups(day);
    if (!groups.length) {
      var filtered = App.state.filters.q || App.state.filters.onlyPending || App.state.filters.platform !== 'all';
      els.list.appendChild(el('div', { class: 'empty' },
        el('h3', { text: filtered ? '没有符合条件的账号' : '当天暂无排期' }),
        el('p', { text: filtered ? '筛选只影响列表，顶部仍是当天全量统计。' : '可以在账号管理中调整规则，或切换到其他日期。' }),
        filtered ? el('button', {
          type: 'button',
          class: 'btn',
          text: '清除筛选',
          onClick: function () {
            App.state.filters = { q: '', onlyPending: false, platform: 'all' };
            App.saveLocalFilters();
            render();
          }
        }) : null
      ));
      return;
    }

    groups.forEach(function (group) {
      var rows = el('div', { class: 'rows' });
      group.accounts.forEach(function (acc) {
        rows.appendChild(renderRow(acc, day));
      });
      els.list.appendChild(el('div', { class: 'group' },
        el('div', { class: 'group-header' },
          el('span', { text: group.platform_name }),
          el('span', { class: 'count', text: group.accounts.length + ' 个账号' })
        ),
        rows
      ));
    });
  }

  function renderRow(acc, day) {
    var key = App.rowKey(acc.account_id, day.date);
    var saving = !!App.state.savingRows[key];
    var cls = 'row';
    if (acc.row_done) cls += ' is-done';
    if (acc.overdue) cls += ' is-overdue';

    var meta = [];
    if (acc.status === 'paused') meta.push(el('span', { class: 'badge badge-muted', text: '已暂停' }));
    if (acc.status === 'archived') meta.push(el('span', { class: 'badge badge-muted', text: '已归档' }));
    if (acc.overdue) meta.push(el('span', { class: 'badge badge-danger', text: '逾期' }));
    if (acc.rest) meta.push(el('span', { class: 'badge badge-muted', text: '休息日' }));
    if (acc.rule_stale) {
      meta.push(el('span', {
        class: 'badge badge-warn',
        text: '按旧规则生成',
        title: '这份排期是按旧规则排的：' + (acc.rule_summary || '旧规则') +
          '。\n当前规则：' + (acc.rule_current_summary || '—') +
          '。\n已经勾选或手动改过的日子不会自动重排；想按新规则重来，可以先取消勾选，或在账号管理里改规则。'
      }));
    }
    if (acc.memo) meta.push(el('span', { class: 'muted', text: acc.memo }));

    var cells = el('div', { class: 'row-cells' });
    if (acc.rest) {
      cells.appendChild(el('span', { class: 'muted', text: '当日不排' }));
    } else if (!acc.slots.length) {
      cells.appendChild(el('span', { class: 'muted', text: '— 没有安排' }));
    } else {
      acc.slots.forEach(function (slot) {
        cells.appendChild(renderCellWrap(slot, acc, day, saving));
      });
    }

    var remaining = acc.total - acc.done;
    var rowBtn;
    if (!acc.has_plan) {
      rowBtn = el('button', { type: 'button', class: 'btn btn-sm row-btn', disabled: true, text: '无排期' });
    } else if (acc.row_done) {
      rowBtn = el('button', { type: 'button', class: 'btn btn-sm row-btn is-done', disabled: true, text: '已完成' });
    } else {
      rowBtn = el('button', {
        type: 'button',
        class: 'btn btn-sm row-btn',
        disabled: saving,
        onClick: function () { completeRow(acc, day); }
      },
        el('span', { class: 'account-label', text: acc.name + '：' }),
        '完成余下 ' + remaining + ' 条'
      );
    }

    var menu = el('div', { class: 'menu', hidden: true },
      menuItem('自定义时间…', !day.is_past, function () { openBatchDialog({ accountIds: [acc.account_id], date: day.date }); }),
      menuItem('修正实际时间…', acc.slots.length > 0, function () { openFixTime(acc, day); }),
      menuItem('编辑内容…', acc.slots.length > 0, function () { openContentDialog(acc, day, null); }),
      menuItem('发布助手…', acc.slots.length > 0, function () {
        if (App.publish) App.publish.openForRow(acc, day);
      }),
      menuItem('复制昨日', acc.can_copy_yesterday && !day.is_past, function () { openPreview('copy_yesterday', [acc.account_id], day.date); }),
      menuItem('重算时间', day.is_today && remaining > 0, function () { openPreview('recompute', [acc.account_id], day.date); }),
      acc.rest
        ? menuItem('撤销休息', !day.is_past, function () { openPreview('unrest', [acc.account_id], day.date); })
        : menuItem('当日不排', acc.can_rest && !day.is_past, function () { openPreview('rest', [acc.account_id], day.date); })
    );

    var menuBtn = el('button', {
      type: 'button',
      class: 'btn btn-ghost btn-sm',
      text: '⋯',
      'aria-label': '更多操作',
      onClick: function (e) {
        e.stopPropagation();
        var wasHidden = menu.hidden;
        closeAllMenus();
        if (!wasHidden) return;
        menu.hidden = false;
        // 靠近底部时向上展开，避免被视口或底部页签栏裁掉
        menu.classList.remove('is-up');
        var rect = menu.getBoundingClientRect();
        var limit = window.innerHeight - (window.innerWidth <= 820 ? 76 : 16);
        if (rect.bottom > limit) menu.classList.add('is-up');
      }
    });

    return el('div', { class: cls, dataset: { accountId: acc.account_id } },
      el('div', { class: 'row-account' },
        el('div', { class: 'row-name', text: acc.name }),
        meta.length ? el('div', { class: 'row-meta' }, meta) : null
      ),
      cells,
      el('div', { class: 'row-side' },
        el('div', { class: 'row-progress', text: acc.has_plan ? acc.done + '/' + acc.total : '—' }),
        rowBtn,
        el('div', { class: 'menu-wrap' }, menuBtn, menu)
      )
    );
  }

  function menuItem(label, enabled, onClick) {
    return el('button', {
      type: 'button',
      text: label,
      disabled: !enabled,
      onClick: function () {
        closeAllMenus();
        onClick();
      }
    });
  }

  function closeAllMenus() {
    App.$$('#page-day .menu').forEach(function (m) { m.hidden = true; });
  }

  var DELAY_CLASS = {
    early: 'is-early',
    on_time: 'is-ontime',
    slightly_late: 'is-slightly-late',
    late: 'is-late',
    cross_day: 'is-crossday'
  };

  /** 时间格 + 内容摘要。内容另起一个按钮：点它改内容，点格子才是勾选。 */
  function renderCellWrap(slot, acc, day, saving) {
    var cell = renderCell(slot, acc, day, saving);
    var content = slot.content;
    if (!content || !content.summary) return cell;
    var btn = el('button', {
      type: 'button',
      class: 'cell-content',
      text: content.summary,
      title: '内容：' + (content.title || '') + (content.body ? '\n' + content.body : '') + '\n点一下修改',
      'aria-label': acc.name + ' ' + slot.time + ' 的内容：' + content.summary + '，点击修改',
      onClick: function () { openContentDialog(acc, day, slot); }
    });
    return el('div', { class: 'cell-wrap' }, cell, btn);
  }

  function renderCell(slot, acc, day, saving) {
    var unconfirmed = App.state.unconfirmed[slot.id];
    var cls = 'cell';
    if (slot.checked) cls += ' is-checked';
    else if (slot.past) cls += ' is-past';
    if (!slot.checked && acc.overdue) cls += ' is-overdue';
    if (!slot.checked && slot.next) cls += ' is-next';
    if (slot._saving) cls += ' is-saving';
    if (unconfirmed) cls += ' is-unconfirmed';

    // 勾了不等于按时发了：把偏差直接标在格子上
    var delayLevel = slot.checked && slot.delay_level ? slot.delay_level : null;
    var delayLabel = delayLevel ? (slot.delay_label || '') : '';
    if (delayLevel && DELAY_CLASS[delayLevel]) cls += ' ' + DELAY_CLASS[delayLevel];

    var tag = null;
    if (unconfirmed) tag = '尚未确认保存';
    else if (slot._saving) tag = '保存中';
    else if (!slot.checked && acc.overdue) tag = '逾期';
    else if (!slot.checked && slot.past) tag = '已过点';

    return el('button', {
      type: 'button',
      class: cls,
      dataset: { slotId: slot.id },
      // 读屏软件要能听出「几点、完没完成」，而不是念一遍那个对勾符号
      role: 'checkbox',
      'aria-checked': slot.checked ? 'true' : 'false',
      'aria-label': acc.name + ' ' + slot.time + ' ' +
        (slot.checked ? '已完成' + (delayLabel ? '，' + delayLabel : '') : (tag || '未完成')),
      title: slot.checked && slot.checked_at
        ? '勾选于 ' + slot.checked_at + (delayLabel ? '（' + delayLabel + '）' : '')
        : '点击勾选',
      onClick: function () { onCellClick(slot, acc, day, saving); }
    },
      el('span', { class: 'cell-mark', text: '✓', 'aria-hidden': 'true' }),
      el('span', { class: 'cell-time', text: slot.time, 'aria-hidden': 'true' }),
      delayLabel ? el('span', { class: 'cell-delay', text: delayLabel, 'aria-hidden': 'true' }) : null,
      tag ? el('span', { class: 'cell-tag', text: tag, 'aria-hidden': 'true' }) : null
    );
  }

  // ------------------------------------------------------------ 交互

  function setDate(date) {
    if (!date) return;
    App.state.date = date;
    App.state.lastOp = null;
    App.state.unconfirmed = {};
    load();
  }

  function setPlatformFilter(platform) {
    App.state.filters.platform = platform;
    App.saveLocalFilters();
    renderToolbar(App.state.day);
    renderList();
  }

  function pendingAccountIds() {
    var day = App.state.day;
    if (!day) return [];
    var ids = [];
    day.groups.forEach(function (g) {
      g.accounts.forEach(function (a) {
        if (a.has_plan && !a.row_done) ids.push(a.account_id);
      });
    });
    return ids;
  }

  function locateFirstPending() {
    var day = App.state.day;
    if (!day) return;
    var target = null;
    visibleGroups(day).forEach(function (g) {
      g.accounts.forEach(function (a) {
        if (!target && a.has_plan && !a.row_done) target = a;
      });
    });
    if (!target) {
      App.toast('没有未完成的账号');
      return;
    }
    focusAccount(target.account_id);
  }

  function focusAccount(accountId) {
    var node = document.querySelector('#page-day .row[data-account-id="' + accountId + '"]');
    if (!node) return;
    node.scrollIntoView({ behavior: 'smooth', block: 'center' });
    node.classList.add('is-highlight');
    setTimeout(function () { node.classList.remove('is-highlight'); }, 2200);
  }

  function recomputeNext(acc) {
    var found = false;
    acc.slots.forEach(function (slot) {
      slot.next = false;
      if (!slot.checked && !found) {
        slot.next = true;
        found = true;
      }
    });
  }

  function recomputeStats(day) {
    var total = 0;
    var done = 0;
    var accounts = 0;
    var accountsDone = 0;
    var accountsPending = 0;
    day.groups.forEach(function (g) {
      g.accounts.forEach(function (a) {
        if (!a.has_plan) return;
        accounts++;
        total += a.total;
        done += a.done;
        if (a.row_done) accountsDone++;
        else accountsPending++;
      });
    });
    day.stats.accounts = accounts;
    day.stats.total = total;
    day.stats.done = done;
    day.stats.accounts_done = accountsDone;
    day.stats.accounts_pending = accountsPending;
    day.stats.has_plan = total > 0;
    day.stats.rate = total > 0 ? String(Math.round((done * 1000) / total) / 10) : null;
  }

  function onCellClick(slot, acc, day, saving) {
    var key = App.rowKey(acc.account_id, day.date);
    if (App.state.savingRows[key] || slot._saving) return;
    if (App.state.unconfirmed[slot.id]) {
      retryUnconfirmed(slot.id);
      return;
    }
    toggleSlot(slot, acc, day);
  }

  async function toggleSlot(slot, acc, day, payload, label) {
    var key = App.rowKey(acc.account_id, day.date);
    if (App.state.savingRows[key]) return;
    if (!payload) {
      payload = {
        checked: !slot.checked,
        version: acc.version,
        request_id: App.requestId('slot')
      };
    }

    App.state.savingRows[key] = true;
    slot._saving = true;
    renderList();

    try {
      var res = await App.api('PATCH', '/api/slots/' + slot.id, payload);
      slot.checked = !!res.checked;
      slot.checked_at = res.checked_at || null;
      slot.delay_minutes = res.delay_minutes === undefined ? null : res.delay_minutes;
      slot.delay_level = res.delay_level || null;
      slot.delay_label = res.delay_label || null;
      acc.done = res.done;
      acc.total = res.total;
      acc.version = res.version;
      acc.row_done = acc.total > 0 && acc.done === acc.total;
      acc.has_plan = acc.total > 0;
      recomputeNext(acc);
      recordOverride(acc, day.date);
      recomputeStats(day);
      delete App.state.unconfirmed[slot.id];
      if (res.operation_id) {
        App.state.lastOp = { id: res.operation_id, date: day.date, label: label || (payload.checked ? '勾选' : '取消勾选') };
      }
    } catch (err) {
      await handleSaveError(err, acc, day, function () { toggleSlot(slot, acc, day, payload); }, function () {
        App.state.unconfirmed[slot.id] = { slotId: slot.id, accountId: acc.account_id, date: day.date, payload: payload };
      });
    } finally {
      delete App.state.savingRows[key];
      slot._saving = false;
      render();
    }
  }

  function retryUnconfirmed(slotId) {
    var item = App.state.unconfirmed[slotId];
    if (!item) return;
    delete App.state.unconfirmed[slotId];
    var day = App.state.day;
    if (!day || day.date !== item.date) {
      load({ skipEnsure: true });
      return;
    }
    var acc = findAccount(day, item.accountId);
    var slot = null;
    if (acc) {
      acc.slots.forEach(function (s) { if (s.id === slotId) slot = s; });
    }
    if (!acc || !slot) {
      load({ skipEnsure: true });
      return;
    }
    toggleSlot(slot, acc, day, item.payload);
  }

  function findAccount(day, accountId) {
    var found = null;
    day.groups.forEach(function (g) {
      g.accounts.forEach(function (a) {
        if (a.account_id === accountId) found = a;
      });
    });
    return found;
  }

  async function completeRow(acc, day, requestId) {
    var key = App.rowKey(acc.account_id, day.date);
    if (App.state.savingRows[key] || !acc.plan_id) return;
    var payload = { version: acc.version, request_id: requestId || App.requestId('complete') };

    App.state.savingRows[key] = true;
    acc.slots.forEach(function (s) { if (!s.checked) s._saving = true; });
    renderList();

    try {
      var res = await App.api('POST', '/api/plans/' + acc.plan_id + '/complete', payload);
      acc.slots.forEach(function (s) {
        if (!s.checked) {
          s.checked = true;
          s.checked_at = res.checked_at || null;
        }
      });
      acc.done = res.done;
      acc.total = res.total;
      acc.version = res.version;
      acc.row_done = acc.total > 0 && acc.done === acc.total;
      recomputeNext(acc);
      recordOverride(acc, day.date);
      recomputeStats(day);
      if (res.operation_id) {
        App.state.lastOp = { id: res.operation_id, date: day.date, label: '整行完成' };
      }
      // 偏差由服务端按实际勾选时间算，整行完成后重新取一次
      await load({ skipEnsure: true });
    } catch (err) {
      await handleSaveError(err, acc, day, function () { completeRow(acc, day, payload.request_id); });
    } finally {
      delete App.state.savingRows[key];
      acc.slots.forEach(function (s) { s._saving = false; });
      render();
    }
  }

  async function handleSaveError(err, acc, day, retry, onNetwork) {
    if (err.status === 0) {
      if (onNetwork) onNetwork();
      App.toast('尚未确认保存，可稍后重试', 'warn', {
        duration: 12000,
        action: { label: '重试', onClick: retry }
      });
      return;
    }
    if (err.status === 409) {
      App.toast('该行已被其他设备改动，已刷新最新状态', 'warn');
      delete App.state.rowOverrides[App.rowKey(acc.account_id, day.date)];
      await load({ skipEnsure: true });
      return;
    }
    App.toast(err.message || '保存失败', 'error');
  }

  async function undoLast() {
    var op = App.state.lastOp;
    if (!op) return;
    try {
      await App.api('POST', '/api/operations/' + op.id + '/undo', { request_id: App.requestId('undo') });
      App.state.lastOp = null;
      App.state.rowOverrides = {};
      App.toast('已撤销上一步');
      await load({ skipEnsure: true });
    } catch (err) {
      App.toast(err.message || '撤销失败', 'error');
      await load({ skipEnsure: true });
    }
  }

  // ------------------------------------------------------------ 修正实际发布时间

  function nowLocalValue() {
    var d = new Date();
    return d.getFullYear() + '-' + App.pad2(d.getMonth() + 1) + '-' + App.pad2(d.getDate()) +
      'T' + App.pad2(d.getHours()) + ':' + App.pad2(d.getMinutes());
  }

  /** 'YYYY-MM-DD HH:mm:ss' → datetime-local 用的 'YYYY-MM-DDTHH:mm' */
  function toLocalValue(beijing) {
    if (!beijing) return '';
    return String(beijing).slice(0, 16).replace(' ', 'T');
  }

  /** 先发了、回头才补勾的：把实际发布时间填上，准时率才不会全靠「勾的时间」骗人。 */
  function openFixTime(acc, day) {
    if (!acc.slots.length) {
      App.toast('这一行没有时间格', 'warn');
      return;
    }
    var selected = acc.slots.filter(function (s) { return s.checked; })[0] || acc.slots[0];

    var select = el('select', {
      class: 'input',
      'aria-label': '选择时间格',
      onChange: function () {
        selected = acc.slots.filter(function (s) { return String(s.id) === select.value; })[0] || selected;
        syncInput();
      }
    });
    acc.slots.forEach(function (s) {
      select.appendChild(el('option', {
        value: String(s.id),
        text: s.time + (s.checked ? '（' + (s.delay_label || '已勾选') + '）' : '（未勾选）')
      }));
    });
    select.value = String(selected.id);

    var input = el('input', {
      type: 'datetime-local',
      step: 60,
      class: 'input',
      'aria-label': '实际发布时间'
    });
    var hint = el('div', { class: 'field-hint' });

    function syncInput() {
      if (selected.checked && selected.checked_at) {
        input.value = toLocalValue(selected.checked_at);
        hint.textContent = '当前实际时间：' + selected.checked_at +
          (selected.delay_label ? '（' + selected.delay_label + '）' : '');
      } else {
        input.value = day.date + 'T' + selected.time;
        hint.textContent = '这个时间格还没勾选，保存时会按你填的时间补勾上。';
      }
    }
    syncInput();

    var modal = App.modal({
      title: '修正实际发布时间 · ' + acc.name,
      body: el('div', { class: 'form' },
        el('label', { class: 'field' },
          el('span', { class: 'field-label', text: '时间格' }),
          select
        ),
        el('label', { class: 'field' },
          el('span', { class: 'field-label', text: '实际发布时间' }),
          input
        ),
        hint,
        el('div', { class: 'pick-head' },
          el('span', { class: 'spacer' }),
          el('button', {
            type: 'button',
            class: 'btn btn-ghost btn-sm',
            text: '填现在',
            onClick: function () { input.value = nowLocalValue(); }
          })
        ),
        el('div', { class: 'field-hint', text: '先发了、回头才补勾的，填当时的实际时间；不能填未来的时间。准时率按这个时间算。' })
      ),
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '保存',
          class: 'btn-primary',
          onClick: function (m) {
            var value = (input.value || '').trim();
            if (!value) {
              App.toast('先填实际发布时间', 'warn');
              return;
            }
            m.close();
            toggleSlot(selected, acc, day, {
              checked: true,
              version: acc.version,
              request_id: App.requestId('fix'),
              checked_at: value.replace('T', ' ')
            }, '修正实际时间');
          }
        }
      ]
    });
    return modal;
  }

  // ------------------------------------------------------------ 内容槽

  var SOURCE_LABELS = { manual: '手工填写', library: '内容库', reuse: '复用上次' };

  function isHttpsUrl(url) {
    return /^https:\/\/[^\s]+$/i.test(String(url || '').trim());
  }

  /** 编辑时间格内容。slot 为空时先让用户挑一个时间格。 */
  function openContentDialog(acc, day, presetSlot) {
    if (!acc.slots.length) {
      App.toast('这一行没有时间格', 'warn');
      return;
    }
    var selected = presetSlot ||
      acc.slots.filter(function (s) { return !s.content; })[0] ||
      acc.slots[0];

    var select = null;
    if (!presetSlot) {
      select = el('select', {
        class: 'input',
        'aria-label': '选择时间格',
        onChange: function () {
          selected = acc.slots.filter(function (s) { return String(s.id) === select.value; })[0] || selected;
          syncFields();
        }
      });
      acc.slots.forEach(function (s) {
        select.appendChild(el('option', {
          value: String(s.id),
          text: s.time + (s.content && s.content.summary ? '（' + s.content.summary + '）' : '（没有内容）')
        }));
      });
      select.value = String(selected.id);
    }

    var title = el('input', { type: 'text', class: 'input', maxlength: 200, placeholder: '标题（最多 200 字）' });
    var body = el('textarea', { class: 'input', rows: 5, maxlength: 2000, placeholder: '正文或链接（最多 2000 字）' });
    var cover = el('input', { type: 'url', class: 'input', maxlength: 500, placeholder: 'https://…' });
    var note = el('input', { type: 'text', class: 'input', maxlength: 255, placeholder: '备注（最多 255 字）' });
    var preview = el('div', { class: 'content-cover-preview' });
    var sourceHint = el('div', { class: 'field-hint' });

    function syncCover() {
      App.clear(preview);
      var url = (cover.value || '').trim();
      if (!url) return;
      if (!isHttpsUrl(url)) {
        preview.appendChild(el('div', { class: 'field-hint', text: '封面图只支持 https:// 开头的链接，填对了这里会出预览。' }));
        return;
      }
      // 只有校验过 https 才把地址交给 src
      var img = el('img', { class: 'content-cover-img', alt: '封面预览', referrerpolicy: 'no-referrer', loading: 'lazy' });
      img.addEventListener('error', function () {
        App.clear(preview);
        preview.appendChild(el('div', { class: 'field-hint', text: '这张图打不开，链接可能失效了。' }));
      });
      img.src = url;
      preview.appendChild(img);
    }
    cover.addEventListener('input', syncCover);

    function syncFields() {
      var c = selected.content;
      title.value = c ? (c.title || '') : '';
      body.value = c ? (c.body || '') : '';
      cover.value = c ? (c.cover_url || '') : '';
      note.value = c ? (c.note || '') : '';
      sourceHint.textContent = c
        ? '当前来源：' + (SOURCE_LABELS[c.source] || c.source) + (c.updated_at ? '，最后修改 ' + c.updated_at : '')
        : '这个时间格还没有内容。';
      syncCover();
    }
    syncFields();

    async function patchContent(payload, okMessage) {
      try {
        var res = await App.api('PATCH', '/api/slots/' + selected.id + '/content', payload);
        selected.content = res.content || null;
        renderList();
        App.toast(okMessage);
        return true;
      } catch (err) {
        App.toast(err.message || '保存失败', 'error');
        return false;
      }
    }

    var modal = App.modal({
      title: '内容槽 · ' + acc.name + ' ' + selected.time,
      body: el('div', { class: 'form' },
        select ? el('label', { class: 'field' }, el('span', { class: 'field-label', text: '时间格' }), select) : null,
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '标题' }), title),
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '正文或链接' }), body),
        el('label', { class: 'field' },
          el('span', { class: 'field-label', text: '封面图（可选）' }),
          cover,
          el('span', { class: 'field-hint', text: '只收 https:// 开头的图片链接，不上传文件。' })
        ),
        preview,
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '备注' }), note),
        sourceHint,
        el('div', { class: 'field-row' },
          el('button', {
            type: 'button',
            class: 'btn btn-sm',
            text: '从内容库选…',
            onClick: function () { openLibraryPicker(acc, selected, function () { modal.close(); }); }
          }),
          el('button', {
            type: 'button',
            class: 'btn btn-sm',
            text: '复用上次同时间档',
            onClick: async function () {
              try {
                var res = await App.api('POST', '/api/slots/' + selected.id + '/content/reuse', {});
                selected.content = res.content || null;
                renderList();
                var from = res.reused_from ? res.reused_from.date + ' ' + res.reused_from.time : '上次';
                App.toast('已复用 ' + from + ' 的内容');
                modal.close();
              } catch (err) {
                App.toast(err.message || '没有可复用的内容', 'warn');
              }
            }
          })
        ),
        el('div', { class: 'field-hint', text: '内容填了不等于发完了：勾选还是照旧点时间格。标题和正文只当文字显示，不会执行里面的代码。' })
      ),
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '清空',
          onClick: async function (m) {
            m.setBusy(true);
            try {
              await App.api('DELETE', '/api/slots/' + selected.id + '/content');
              selected.content = null;
              renderList();
              App.toast('内容已清空');
              m.close();
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '清空失败', 'error');
            }
          }
        },
        {
          label: '保存',
          class: 'btn-primary',
          onClick: async function (m) {
            m.setBusy(true);
            var ok = await patchContent({
              title: title.value,
              body: body.value,
              cover_url: cover.value,
              note: note.value
            }, '内容已保存');
            if (ok) {
              m.close();
            } else {
              m.setBusy(false);
            }
          }
        }
      ]
    });
    return modal;
  }

  /** 从内容库挑一条挂到时间格上：内容是复制的一份，内容库条目不动。 */
  function openLibraryPicker(acc, slot, onDone) {
    var state = { q: '', accountId: String(acc.account_id) };
    var listBox = el('div', { class: 'lib-picker-list' });

    var search = el('input', {
      type: 'search',
      class: 'search',
      placeholder: '搜索标题、正文、标签',
      'aria-label': '搜索内容库',
      onInput: App.debounce(function () {
        state.q = search.value;
        refresh();
      }, 250)
    });

    var accountSelect = el('select', {
      class: 'input',
      'aria-label': '按账号筛选',
      onChange: function () {
        state.accountId = accountSelect.value;
        refresh();
      }
    });
    accountSelect.appendChild(el('option', { value: String(acc.account_id), text: '本账号 + 通用' }));
    accountSelect.appendChild(el('option', { value: 'all', text: '全部账号' }));
    accountSelect.appendChild(el('option', { value: 'general', text: '只看通用' }));
    accountSelect.value = state.accountId;

    async function refresh() {
      App.clear(listBox);
      listBox.appendChild(el('div', { class: 'muted', text: '加载中…' }));
      var qs = [];
      if (state.q.trim()) qs.push('q=' + encodeURIComponent(state.q.trim()));
      if (state.accountId === 'all') {
        qs.push('account_id=all');
      } else if (state.accountId === 'general') {
        qs.push('account_id=general');
      } else {
        qs.push('account_id=' + encodeURIComponent(state.accountId) + '&with_general=1');
      }
      try {
        var res = await App.api('GET', '/api/contents?' + qs.join('&'));
        App.clear(listBox);
        if (!res.contents.length) {
          listBox.appendChild(el('div', { class: 'empty' },
            el('p', { text: '内容库里还没有符合条件的条目。' }),
            el('p', { class: 'muted', text: '可以先去「内容库」页新建几条常用内容。' })
          ));
          return;
        }
        res.contents.forEach(function (item) {
          listBox.appendChild(el('button', {
            type: 'button',
            class: 'lib-item',
            onClick: function () { pick(item); }
          },
            el('div', { class: 'lib-item-title', text: item.title || '（无标题）' }),
            item.body ? el('div', { class: 'lib-item-body', text: item.body }) : null,
            el('div', { class: 'lib-item-meta' },
              el('span', { class: 'badge badge-muted', text: item.account_name || '通用' }),
              item.tags ? el('span', { class: 'muted', text: item.tags }) : null
            )
          ));
        });
      } catch (err) {
        App.clear(listBox);
        listBox.appendChild(el('div', { class: 'notice notice-error', text: err.message || '内容库加载失败' }));
      }
    }

    async function pick(item) {
      try {
        var res = await App.api('PATCH', '/api/slots/' + slot.id + '/content', { library_id: item.id });
        slot.content = res.content || null;
        renderList();
        App.toast('已从内容库挂上「' + (item.title || '无标题') + '」');
        modal.close();
        if (onDone) onDone();
      } catch (err) {
        App.toast(err.message || '挂内容失败', 'error');
      }
    }

    var modal = App.modal({
      title: '从内容库选内容',
      wide: true,
      body: el('div', { class: 'form' },
        el('div', { class: 'toolbar' }, search, accountSelect),
        el('div', { class: 'field-hint', text: '点一条就挂到 ' + acc.name + ' ' + slot.time + ' 上。内容是复制的一份，之后改内容库不会影响已经挂好的内容。' }),
        listBox
      ),
      buttons: [{ label: '关闭', onClick: function (m) { m.close(); } }]
    });
    refresh();
    return modal;
  }

  // ------------------------------------------------------------ 预览与保存

  var OPERATION_TITLES = {
    recompute: '从现在开始重算时间',
    copy_yesterday: '复制昨日时间',
    rest: '设为当日不排',
    unrest: '撤销休息并重新生成',
    apply: '应用到所选日期'
  };

  async function openPreview(operation, accountIds, date) {
    var preview;
    try {
      preview = await App.api('POST', '/api/plans/preview', {
        operation: operation,
        date: date,
        accounts: accountIds.map(function (id) { return { account_id: id }; })
      });
    } catch (err) {
      App.toast(err.message || '预览失败', 'error');
      return;
    }

    var body = el('div');
    var okItems = preview.items.filter(function (i) { return i.ok; });

    if (operation === 'recompute' && preview.items[0] && preview.items[0].recompute) {
      var rc = preview.items[0].recompute;
      body.appendChild(el('div', { class: 'notice' },
        '现在 ' + rc.now + '，重排区间 ' + rc.start + ' 至 ' + rc.end + '，剩余 ' + rc.remaining + ' 条；已勾格保持不变。'
      ));
    }
    if (operation === 'copy_yesterday' && preview.items[0] && preview.items[0].yesterday) {
      body.appendChild(el('div', { class: 'notice' },
        '来源：' + App.formatDateCN(preview.items[0].yesterday.date) + ' 的时间；目标日已有的已勾格不会被替换。'
      ));
    }

    preview.items.forEach(function (item) {
      body.appendChild(renderPreviewItem(item));
    });

    if (okItems.length !== preview.items.length) {
      body.appendChild(el('div', { class: 'notice notice-warn' },
        '有 ' + (preview.items.length - okItems.length) + ' 个账号无法处理，本次只会保存其余 ' + okItems.length + ' 个账号。'
      ));
    }

    var modal = App.modal({
      title: OPERATION_TITLES[operation] || '确认',
      wide: preview.items.length > 1,
      body: body,
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: okItems.length ? '确认保存（' + okItems.length + ' 个账号）' : '无法保存',
          class: 'btn-primary',
          disabled: okItems.length === 0,
          onClick: async function (m) {
            m.setBusy(true);
            try {
              await App.api('POST', '/api/plans/apply', {
                request_id: App.requestId('apply'),
                operation: preview.operation,
                date: preview.date,
                items: okItems.map(function (item) {
                  return {
                    account_id: item.account_id,
                    version: item.version,
                    minutes: item.proposed.minutes,
                    day_type: item.proposed.day_type
                  };
                })
              });
              m.close();
              App.state.rowOverrides = {};
              if (App.ai && App.ai.invalidate) App.ai.invalidate();
              App.toast('已保存');
              await load({ skipEnsure: true });
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '保存失败', 'error');
              if (err.status === 409) {
                m.close();
                await load({ skipEnsure: true });
              }
            }
          }
        }
      ]
    });
    return modal;
  }

  function renderPreviewItem(item) {
    var box = el('div', { class: 'preview-box' });
    box.appendChild(el('div', null,
      el('strong', { text: item.account_name || '账号' }),
      item.platform_name ? el('span', { class: 'muted', text: '　' + item.platform_name }) : null
    ));

    if (item.errors && item.errors.length) {
      item.errors.forEach(function (error) {
        box.appendChild(el('div', { class: 'notice notice-error' },
          error.message,
          error.suggestion ? el('div', { text: '建议：' + error.suggestion }) : null
        ));
      });
      return box;
    }

    if (item.proposed.day_type === 'rest') {
      box.appendChild(el('div', { class: 'muted', text: '将设为休息日，移除 ' + item.current.minutes.length + ' 个未勾时间格。' }));
      if (item.current.times.length) {
        box.appendChild(el('div', { class: 'preview-times' },
          item.current.times.map(function (t) { return el('span', { class: 'preview-time is-removed', text: t }); })
        ));
      }
      return box;
    }

    var added = (item.diff.added || []).map(minuteToTime);
    var removed = item.diff.removed || [];
    var times = el('div', { class: 'preview-times' });
    item.proposed.times.forEach(function (time) {
      var cls = 'preview-time';
      if (added.indexOf(time) !== -1) cls += ' is-added';
      times.appendChild(el('span', { class: cls, text: time }));
    });
    removed.forEach(function (minute) {
      var time = App.pad2(Math.floor(minute / 60)) + ':' + App.pad2(minute % 60);
      times.appendChild(el('span', { class: 'preview-time is-removed', text: time }));
    });
    box.appendChild(el('div', { class: 'muted', text: '保存后的时间（绿色为新增，划线为移除）' }));
    box.appendChild(times);
    if (item.diff.kept_checked && item.diff.kept_checked.length) {
      box.appendChild(el('div', { class: 'muted', text: '已勾格保持不变：' + item.diff.kept_checked.map(minuteToTime).join('、') }));
    }
    return box;
  }

  function minuteToTime(minute) {
    return App.pad2(Math.floor(minute / 60)) + ':' + App.pad2(minute % 60);
  }

  // ------------------------------------------------------------ 批量排期（自定义时间）

  /** 常用时间：06:00 起每 30 分钟一个，到 23:30。 */
  var QUICK_MINUTES = (function () {
    var list = [];
    for (var m = 6 * 60; m <= 23 * 60 + 30; m += 30) list.push(m);
    return list;
  })();

  function parseTime(value) {
    if (value === null || value === undefined) return null;
    var m = /^(\d{1,2}):(\d{2})$/.exec(String(value).trim());
    if (!m) return null;
    var h = Number(m[1]);
    var i = Number(m[2]);
    if (h > 23 || i > 59) return null;
    return h * 60 + i;
  }

  function daysInMonth(year, month) {
    return new Date(year, month, 0).getDate();
  }

  function firstWeekdayOfMonth(year, month) {
    var d = new Date(year, month - 1, 1).getDay();
    return d === 0 ? 7 : d;
  }

  function shortDate(dateStr) {
    return dateStr.slice(5) + ' ' + App.weekdayLabel(dateStr).replace('星期', '周');
  }

  /**
   * 批量排期：选账号 → 选日期（可视化日历）→ 选时间（常用网格 + 自定义添加）→ 预览 → 保存。
   * 每天一个保存请求；已勾格由服务端保留。
   */
  async function openBatchDialog(preselect) {
    preselect = preselect || {};

    var accounts;
    try {
      var res = await App.api('GET', '/api/accounts');
      accounts = (res.accounts || []).filter(function (a) { return a.status !== 'archived'; });
    } catch (err) {
      App.toast(err.message || '账号加载失败', 'error');
      return;
    }
    if (!accounts.length) {
      App.toast('还没有可用账号，先去账号管理添加一个', 'warn');
      return;
    }

    var today = App.state.today || App.state.date;
    if (!today) {
      App.toast('先打开今日排期，再来批量设置', 'warn');
      return;
    }
    var startDate = preselect.date || App.state.date || today;
    if (startDate < today) startDate = today;
    var state = {
      accountIds: (preselect.accountIds || []).slice(),
      dates: [startDate],
      minutes: [],
      month: startDate.slice(0, 7)
    };

    var accountBox = el('div', { class: 'pick-section' });
    var dateBox = el('div', { class: 'pick-section' });
    var timeBox = el('div', { class: 'pick-section' });
    var previewBox = el('div', { class: 'batch-preview', hidden: true });

    var modal = App.modal({
      title: '批量排期 · 自定义时间',
      wide: true,
      body: el('div', { class: 'batch-form' }, accountBox, dateBox, timeBox, previewBox),
      buttons: []
    });

    var busy = false;

    function setFooter(buttons) {
      var footer = modal.root.querySelector('.modal-footer');
      App.clear(footer);
      buttons.forEach(function (btn) {
        footer.appendChild(el('button', {
          type: 'button',
          class: 'btn ' + (btn.class || ''),
          text: btn.label,
          disabled: busy,
          onClick: function () {
            if (busy) return;
            btn.onClick();
          }
        }));
      });
    }

    function setBusy(flag) {
      busy = flag;
      App.$$('.modal-footer button', modal.root).forEach(function (b) { b.disabled = flag; });
    }

    // ---------------------------------------------------------- 账号

    function renderAccounts() {
      App.clear(accountBox);
      accountBox.appendChild(el('div', { class: 'pick-head' },
        el('h4', { text: '① 选择账号' }),
        el('span', { class: 'muted', text: '已选 ' + state.accountIds.length + ' 个' }),
        el('span', { class: 'spacer' }),
        el('button', {
          type: 'button',
          class: 'btn btn-ghost btn-sm',
          text: '全选',
          onClick: function () {
            state.accountIds = accounts.map(function (a) { return a.id; });
            renderAccounts();
          }
        }),
        el('button', {
          type: 'button',
          class: 'btn btn-ghost btn-sm',
          text: '清空',
          onClick: function () {
            state.accountIds = [];
            renderAccounts();
          }
        })
      ));

      var list = el('div', { class: 'pick-list' });
      var groups = [];
      var groupIndex = {};
      accounts.forEach(function (account) {
        var key = account.platform_name || '未分组';
        if (groupIndex[key] === undefined) {
          groupIndex[key] = groups.length;
          groups.push({ name: key, items: [] });
        }
        groups[groupIndex[key]].items.push(account);
      });

      groups.forEach(function (group) {
        list.appendChild(el('div', { class: 'pick-group', text: group.name }));
        group.items.forEach(function (account) {
          var on = state.accountIds.indexOf(account.id) !== -1;
          var input = el('input', {
            type: 'checkbox',
            checked: on,
            onChange: function () {
              var idx = state.accountIds.indexOf(account.id);
              if (input.checked && idx === -1) state.accountIds.push(account.id);
              if (!input.checked && idx !== -1) state.accountIds.splice(idx, 1);
              renderAccounts();
            }
          });
          list.appendChild(el('label', { class: 'pick-item' + (on ? ' is-on' : '') },
            input,
            el('span', { text: account.name + (account.status === 'paused' ? '（已暂停）' : '') })
          ));
        });
      });
      accountBox.appendChild(list);
    }

    // ---------------------------------------------------------- 日期

    function toggleDate(dateStr) {
      if (dateStr < today) {
        App.toast('过去的日期不能再排期，历史只能查看和补勾', 'warn');
        return;
      }
      var idx = state.dates.indexOf(dateStr);
      if (idx === -1) state.dates.push(dateStr);
      else state.dates.splice(idx, 1);
      renderDates();
    }

    function shiftMonth(delta) {
      var parts = state.month.split('-');
      var year = Number(parts[0]);
      var month = Number(parts[1]) + delta;
      if (month < 1) { month = 12; year -= 1; }
      if (month > 12) { month = 1; year += 1; }
      state.month = year + '-' + App.pad2(month);
      renderDates();
    }

    function quickDates(label, builder) {
      return el('button', {
        type: 'button',
        class: 'btn btn-ghost btn-sm',
        text: label,
        onClick: function () {
          // 快捷选项里也不夹带过去的日子：历史只能查看和补勾
          state.dates = builder().filter(function (d) { return d >= today; });
          renderDates();
        }
      });
    }

    function renderDates() {
      App.clear(dateBox);
      var dates = state.dates.slice().sort();

      dateBox.appendChild(el('div', { class: 'pick-head' },
        el('h4', { text: '② 选择日期' }),
        el('span', { class: 'muted', text: '已选 ' + dates.length + ' 天' }),
        el('span', { class: 'spacer' }),
        quickDates('今天', function () { return [today]; }),
        quickDates('明天', function () { return [App.addDays(today, 1)]; }),
        quickDates('未来7天', function () {
          var list = [];
          for (var i = 0; i < 7; i++) list.push(App.addDays(today, i));
          return list;
        }),
        quickDates('本周', function () {
          var monday = App.addDays(today, -(App.weekdayOf(today) - 1));
          var list = [];
          for (var i = 0; i < 7; i++) list.push(App.addDays(monday, i));
          return list;
        }),
        quickDates('清空', function () { return []; })
      ));

      var parts = state.month.split('-');
      var year = Number(parts[0]);
      var month = Number(parts[1]);
      var grid = el('div', { class: 'cal-grid' });
      ['一', '二', '三', '四', '五', '六', '日'].forEach(function (label) {
        grid.appendChild(el('div', { class: 'cal-dow', text: label }));
      });
      var blanks = firstWeekdayOfMonth(year, month) - 1;
      for (var b = 0; b < blanks; b++) grid.appendChild(el('div'));

      var dayNumbers = [];
      for (var d = 1; d <= daysInMonth(year, month); d++) dayNumbers.push(d);
      dayNumbers.forEach(function (day) {
        var dateStr = year + '-' + App.pad2(month) + '-' + App.pad2(day);
        var cls = 'cal-day';
        var isPast = dateStr < today;
        if (state.dates.indexOf(dateStr) !== -1) cls += ' is-on';
        if (dateStr === today) cls += ' is-today';
        if (isPast) cls += ' is-past';
        grid.appendChild(el('button', {
          type: 'button',
          class: cls,
          text: String(day),
          disabled: isPast,
          title: isPast ? '过去的日期不能再排期，历史只能查看和补勾' : '',
          dataset: { date: dateStr },
          onClick: function () { toggleDate(dateStr); }
        }));
      });

      dateBox.appendChild(el('div', { class: 'cal' },
        el('div', { class: 'cal-head' },
          el('button', { type: 'button', class: 'btn btn-ghost btn-sm', text: '‹', 'aria-label': '上个月', onClick: function () { shiftMonth(-1); } }),
          el('div', { class: 'cal-title', text: year + '年' + month + '月' }),
          el('button', { type: 'button', class: 'btn btn-ghost btn-sm', text: '›', 'aria-label': '下个月', onClick: function () { shiftMonth(1); } })
        ),
        grid
      ));

      if (dates.length) {
        var chips = el('div', { class: 'sel-chips' });
        dates.forEach(function (dateStr) {
          chips.appendChild(el('span', { class: 'sel-chip' },
            shortDate(dateStr),
            el('button', {
              type: 'button',
              text: '×',
              'aria-label': '移除 ' + dateStr,
              onClick: function () { toggleDate(dateStr); }
            })
          ));
        });
        dateBox.appendChild(chips);
      }
    }

    // ---------------------------------------------------------- 时间

    function renderTimes() {
      App.clear(timeBox);
      var sorted = state.minutes.slice().sort(function (a, b) { return a - b; });

      timeBox.appendChild(el('div', { class: 'pick-head' },
        el('h4', { text: '③ 选择时间' }),
        el('span', { class: 'muted', text: '已选 ' + sorted.length + ' 个' }),
        el('span', { class: 'spacer' }),
        el('button', {
          type: 'button',
          class: 'btn btn-ghost btn-sm',
          text: '清空',
          onClick: function () {
            state.minutes = [];
            renderTimes();
          }
        })
      ));

      var grid = el('div', { class: 'time-grid' });
      QUICK_MINUTES.forEach(function (minute) {
        var on = state.minutes.indexOf(minute) !== -1;
        grid.appendChild(el('button', {
          type: 'button',
          class: 'time-btn' + (on ? ' is-on' : ''),
          text: minuteToTime(minute),
          onClick: function () {
            var idx = state.minutes.indexOf(minute);
            if (idx === -1) state.minutes.push(minute);
            else state.minutes.splice(idx, 1);
            renderTimes();
          }
        }));
      });
      timeBox.appendChild(grid);

      var timeInput = el('input', { type: 'time', step: 60, 'aria-label': '自定义时间' });
      timeBox.appendChild(el('div', { class: 'time-add' },
        timeInput,
        el('button', {
          type: 'button',
          class: 'btn btn-sm',
          text: '添加时间',
          onClick: function () {
            var minute = parseTime(timeInput.value);
            if (minute === null) {
              App.toast('请先填一个时间，例如 07:15', 'warn');
              return;
            }
            if (state.minutes.indexOf(minute) !== -1) {
              App.toast(minuteToTime(minute) + ' 已经在列表里了', 'warn');
              return;
            }
            state.minutes.push(minute);
            renderTimes();
          }
        }),
        el('span', { class: 'field-hint', text: '常用时间点一下就行，也可以填任意时间再点「添加时间」' })
      ));

      if (sorted.length) {
        var chips = el('div', { class: 'sel-chips' });
        sorted.forEach(function (minute) {
          chips.appendChild(el('span', { class: 'sel-chip' },
            minuteToTime(minute),
            el('button', {
              type: 'button',
              text: '×',
              'aria-label': '移除 ' + minuteToTime(minute),
              onClick: function () {
                state.minutes.splice(state.minutes.indexOf(minute), 1);
                renderTimes();
              }
            })
          ));
        });
        timeBox.appendChild(chips);
      }
    }

    // ---------------------------------------------------------- 预览与保存

    async function runPreview() {
      if (!state.accountIds.length) {
        App.toast('请至少选择一个账号', 'warn');
        return null;
      }
      if (!state.dates.length) {
        App.toast('请至少选择一个日期', 'warn');
        return null;
      }
      if (!state.minutes.length) {
        App.toast('请至少选择一个时间', 'warn');
        return null;
      }

      var dates = state.dates.slice().sort();
      var minutes = state.minutes.slice().sort(function (a, b) { return a - b; });
      var results = [];
      for (var i = 0; i < dates.length; i++) {
        var date = dates[i];
        try {
          var res = await App.api('POST', '/api/plans/preview', {
            operation: 'custom',
            date: date,
            accounts: state.accountIds.map(function (id) {
              return { account_id: id, minutes: minutes };
            })
          });
          results.push({ date: date, ok: true, items: res.items || [] });
        } catch (err) {
          results.push({ date: date, ok: false, message: err.message || '预览失败' });
        }
      }
      return results;
    }

    function renderPreview(results) {
      App.clear(previewBox);
      var okCount = 0;
      var badCount = 0;

      results.forEach(function (result) {
        var box = el('div', { class: 'batch-date' });
        box.appendChild(el('div', { class: 'batch-date-head' },
          el('span', { text: App.formatDateCN(result.date) + ' ' + App.weekdayLabel(result.date) }),
          el('span', { class: 'spacer' })
        ));

        if (!result.ok) {
          badCount++;
          box.appendChild(el('div', { class: 'notice notice-error', text: result.message }));
          previewBox.appendChild(box);
          return;
        }

        result.items.forEach(function (item) {
          var row = el('div', { class: 'batch-acc' });
          row.appendChild(el('strong', { text: item.account_name || '账号' }));
          if (item.platform_name) row.appendChild(el('span', { class: 'muted', text: '　' + item.platform_name }));

          if (item.errors && item.errors.length) {
            badCount++;
            item.errors.forEach(function (error) {
              row.appendChild(el('div', { class: 'notice notice-error' },
                error.message,
                error.suggestion ? el('div', { text: '建议：' + error.suggestion }) : null
              ));
            });
          } else {
            okCount++;
            var added = (item.diff.added || []).map(minuteToTime);
            var times = el('div', { class: 'preview-times' });
            (item.proposed.times || []).forEach(function (time) {
              times.appendChild(el('span', {
                class: 'preview-time' + (added.indexOf(time) !== -1 ? ' is-added' : ''),
                text: time
              }));
            });
            (item.diff.removed || []).forEach(function (minute) {
              times.appendChild(el('span', { class: 'preview-time is-removed', text: minuteToTime(minute) }));
            });
            row.appendChild(times);
            if (item.diff.kept_checked && item.diff.kept_checked.length) {
              row.appendChild(el('div', { class: 'muted', text: '已勾格保持不变：' + item.diff.kept_checked.map(minuteToTime).join('、') }));
            }
          }
          box.appendChild(row);
        });
        previewBox.appendChild(box);
      });

      previewBox.appendChild(el('div', { class: 'notice ' + (badCount ? 'notice-warn' : 'notice-ok') },
        '共 ' + results.length + ' 天，可保存 ' + okCount + ' 项' + (badCount ? '，有 ' + badCount + ' 项无法保存（已跳过）' : '')
      ));

      return { okCount: okCount, badCount: badCount };
    }

    async function runSave(results) {
      var saved = 0;
      var failed = [];
      for (var i = 0; i < results.length; i++) {
        var result = results[i];
        if (!result.ok) continue;
        var items = result.items.filter(function (item) { return item.ok; });
        if (!items.length) continue;
        try {
          await App.api('POST', '/api/plans/apply', {
            request_id: App.requestId('batch'),
            operation: 'custom',
            date: result.date,
            items: items.map(function (item) {
              return {
                account_id: item.account_id,
                version: item.version,
                minutes: item.proposed.minutes,
                day_type: item.proposed.day_type
              };
            })
          });
          saved++;
        } catch (err) {
          failed.push(result.date + '：' + (err.message || '保存失败'));
        }
      }
      return { saved: saved, failed: failed };
    }

    function showConfig() {
      accountBox.hidden = false;
      dateBox.hidden = false;
      timeBox.hidden = false;
      previewBox.hidden = true;
      setFooter([
        { label: '取消', onClick: function () { modal.close(); } },
        { label: '预览', class: 'btn-primary', onClick: onPreview }
      ]);
    }

    function showPreview(results, counts) {
      accountBox.hidden = true;
      dateBox.hidden = true;
      timeBox.hidden = true;
      previewBox.hidden = false;
      setFooter([
        { label: '返回修改', onClick: showConfig },
        {
          label: counts.okCount ? '确认保存（' + counts.okCount + ' 项）' : '没有可保存的内容',
          class: 'btn-primary',
          onClick: function () { onSave(results); }
        }
      ]);
    }

    async function onPreview() {
      setBusy(true);
      var results = await runPreview();
      setBusy(false);
      if (!results) return;
      var counts = renderPreview(results);
      showPreview(results, counts);
      var body = modal.root.querySelector('.modal-body');
      if (body) body.scrollTop = 0;
    }

    async function onSave(results) {
      setBusy(true);
      var outcome = await runSave(results);
      setBusy(false);
      modal.close();
      App.state.rowOverrides = {};
      if (App.ai && App.ai.invalidate) App.ai.invalidate();
      if (outcome.failed.length) {
        App.toast('已保存 ' + outcome.saved + ' 天；失败：' + outcome.failed.join('；'), 'error', { duration: 9000 });
      } else {
        App.toast('已保存 ' + outcome.saved + ' 天的排期');
      }
      await load({ skipEnsure: true });
    }

    renderAccounts();
    renderDates();
    renderTimes();
    showConfig();
    return modal;
  }

  // ------------------------------------------------------------ 对外

  App.views.day = {
    load: load,
    render: render,
    setDate: setDate,
    focusAccount: focusAccount,
    openPreview: openPreview,
    openBatchDialog: openBatchDialog,
    openContentDialog: openContentDialog
  };

  // 发布助手里点「去写内容」：按账号和时间格找回那一行，直接开内容弹层
  // （publish.js 比这里晚加载，所以先自己把命名空间建好，别用 if 判断）
  App.publish = App.publish || {};
  App.publish.onWriteContent = function (p) {
    var day = App.state.day;
    if (!day || day.date !== p.date) {
      App.toast('请回到这一天的排期再试', 'error');
      return;
    }
    var row = null;
    (day.groups || []).forEach(function (g) {
      g.accounts.forEach(function (a) {
        if (a.account_id === p.account_id) row = a;
      });
    });
    if (!row) {
      App.toast('没找到这一行，刷新后再试', 'error');
      return;
    }
    var slot = (row.slots || []).filter(function (s) { return s.id === p.slot_id; })[0] || null;
    openContentDialog(row, day, slot);
  };

  document.addEventListener('click', function () { closeAllMenus(); });
})();
