/* 排期本 · 排期日历（周视图） */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;
  App.views = App.views || {};

  var page = null;
  var els = null;

  function buildShell() {
    page = document.getElementById('page-week');
    App.clear(page);
    els = {
      head: el('div', { class: 'week-head' }),
      wrap: el('div', { class: 'week-wrap' }),
      legend: el('div', { class: 'week-legend' })
    };
    page.append(els.head, els.wrap, els.legend);
  }

  function mondayOf(date) {
    return App.addDays(date, -(App.weekdayOf(date) - 1));
  }

  var loadSeq = 0;

  /** 排期没生成出来必须让用户看见：否则表格里只有一个「—」，看不出是规则出了问题。 */
  function reportEnsureFailures(failed) {
    if (!failed || !failed.length) return;
    var parts = failed.slice(0, 3).map(function (f) {
      var reason = f.errors && f.errors[0] ? f.errors[0].message : '生成失败';
      return (f.account_name || '账号') + '：' + reason;
    });
    var more = failed.length > 3 ? ' 等 ' + failed.length + ' 个账号' : '';
    App.toast('有排期没生成出来：' + parts.join('；') + more, 'error', { duration: 9000 });
  }

  async function load(start, options) {
    if (!page) buildShell();
    options = options || {};
    var base = start || App.state.weekStart || App.state.date || App.state.today;
    var monday = mondayOf(base);
    var sunday = App.addDays(monday, 6);
    var seq = ++loadSeq;
    // 后台自动刷新只读不写：每 15 秒调一次 ensure，等于没人动也一直在写库
    if (!options.skipEnsure) App.setSync('busy');
    try {
      if (!options.skipEnsure) {
        var ensured = await App.api('POST', '/api/plans/ensure', { from: monday, to: sunday });
        if (seq !== loadSeq) return;
        reportEnsureFailures(ensured && ensured.failed);
      }
      var weekUrl = '/api/week?start=' + encodeURIComponent(monday);
      if (App.state.filters.tag) weekUrl += '&tag_id=' + encodeURIComponent(App.state.filters.tag);
      var week = await App.api('GET', weekUrl);
      if (seq !== loadSeq) return; // 忽略过期响应，避免快速翻页时旧数据盖住新数据
      App.state.week = week;
      App.state.weekStart = week.start;
      App.state.today = week.today;
      render();
    } catch (err) {
      if (seq !== loadSeq) return;
      if (err.status !== 401) App.toast(err.message || '加载失败', 'error');
    } finally {
      if (seq === loadSeq) App.setSync(App.state.online ? 'idle' : 'off');
    }
  }

  function setTagFilter(tagId) {
    App.state.filters.tag = Number(tagId) || 0;
    App.saveLocalFilters();
    load(App.state.weekStart, { skipEnsure: true });
  }

  function render() {
    if (!page) buildShell();
    var week = App.state.week;
    if (!week) return;

    App.clear(els.head);
    els.head.append(
      el('button', { type: 'button', class: 'btn btn-sm', text: '‹ 上周', onClick: function () { load(App.addDays(week.start, -7)); } }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '本周', onClick: function () { load(week.today); } }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '下周 ›', onClick: function () { load(App.addDays(week.start, 7)); } }),
      el('div', { class: 'week-title', text: App.formatDateCN(week.start) + ' 至 ' + App.formatDateCN(week.end) })
    );

    // 标签筛选：和排期页共用同一个筛选条件
    var tags = week.tags || [];
    if (tags.length) {
      var chips = el('div', { class: 'chips' },
        el('button', {
          type: 'button',
          class: 'chip' + (!App.state.filters.tag ? ' is-active' : ''),
          text: '全部标签',
          onClick: function () { setTagFilter(0); }
        })
      );
      tags.forEach(function (t) {
        chips.appendChild(el('button', {
          type: 'button',
          class: 'chip' + (String(App.state.filters.tag) === String(t.id) ? ' is-active' : ''),
          text: t.name,
          onClick: function () { setTagFilter(t.id); }
        }));
      });
      els.head.appendChild(chips);
    }

    App.clear(els.wrap);
    var table = el('table', { class: 'week-table' });
    var thead = el('thead');
    var headRow = el('tr', null, el('th', { class: 'col-account', text: '账号' }));
    week.days.forEach(function (day) {
      headRow.appendChild(el('th', { class: 'week-day' + (day.is_today ? ' is-today' : '') },
        el('div', { text: '周' + day.weekday_short }),
        el('div', { class: 'week-day-num', text: String(day.day) })
      ));
    });
    thead.appendChild(headRow);
    table.appendChild(thead);

    var tbody = el('tbody');
    var groups = {};
    var order = [];
    week.accounts.forEach(function (account) {
      var key = account.platform_id;
      if (!groups[key]) {
        groups[key] = { name: account.platform_name, accounts: [] };
        order.push(key);
      }
      groups[key].accounts.push(account);
    });

    order.forEach(function (key) {
      var group = groups[key];
      tbody.appendChild(el('tr', null,
        el('td', { class: 'col-account' }, el('strong', { text: group.name }))
      ));
      // 平台分组行：占满整行
      var groupRow = tbody.lastChild;
      var groupCell = groupRow.firstChild;
      groupCell.colSpan = 8;
      groupCell.style.background = 'var(--bg-sunken)';

      group.accounts.forEach(function (account) {
        var tr = el('tr', null,
          el('td', { class: 'col-account' },
            el('div', { text: account.name }),
            account.status === 'paused' ? el('span', { class: 'badge badge-muted', text: '已暂停' }) : null,
            account.status === 'archived' ? el('span', { class: 'badge badge-muted', text: '已归档' }) : null
          )
        );
        account.days.forEach(function (cell, index) {
          tr.appendChild(el('td', null, renderCell(cell, account, week.days[index])));
        });
        tbody.appendChild(tr);
      });
    });

    table.appendChild(tbody);
    els.wrap.appendChild(table);

    App.clear(els.legend);
    els.legend.append(
      el('span', { text: '3/3 全部完成' }),
      el('span', { text: '1/3 部分完成' }),
      el('span', { text: '0/3 未开始' }),
      el('span', { text: '休 当日不排' }),
      el('span', { text: '— 没有安排（不算漏发）' }),
      el('span', { text: '红底 逾期，可补勾' })
    );
  }

  function renderCell(cell, account, day) {
    var cls = 'week-cell';
    var ratio;
    var tag = '';
    var stale = !!cell.rule_stale;
    if (stale) cls += ' is-stale';

    if (cell.rest) {
      cls += ' is-rest';
      ratio = '休';
      tag = '休息';
    } else if (!cell.has_plan) {
      cls += ' is-none';
      ratio = '—';
    } else {
      ratio = cell.done + '/' + cell.total;
      if (cell.done === cell.total) cls += ' is-full';
      else if (cell.done === 0) cls += ' is-empty';
      else cls += ' is-partial';
      if (cell.overdue) {
        cls += ' is-overdue';
        tag = '逾期';
      } else if (day.is_today && cell.done < cell.total) {
        tag = '待处理';
      }
    }

    var title = account.name + ' · ' + App.formatDateCN(cell.date);
    if (stale) {
      // 今日排期页有「按旧规则生成」的提示，日历页也得有，否则两个页面说法不一致
      title += '\n按旧规则生成：' + (cell.rule_summary || '旧规则');
      title += '\n当前规则：' + (cell.rule_current_summary || '—');
      title += '\n已经勾选或手动改过的日子不会自动重排；可以在账号管理里点「重排未来」。';
    }

    return el('button', {
      type: 'button',
      class: cls,
      title: title,
      onClick: function () { App.goDay(cell.date, account.account_id); }
    },
      el('span', { class: 'ratio', text: ratio }),
      tag ? el('span', { class: 'tag', text: tag }) : null,
      stale ? el('span', { class: 'stale-flag', text: '旧规则' }) : null
    );
  }

  App.views.week = { load: load, render: render };
})();
