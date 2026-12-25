/* 排期本 · 数据看板（趋势 / 账号对比 / 时段热力图 / 目标 / 报表导出） */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;
  App.views = App.views || {};

  var SVG_NS = 'http://www.w3.org/2000/svg';
  var page = null;
  var state = {
    days: 30,
    accountId: 0,
    tagId: 0,
    data: null,
    accounts: null,
    tags: null,
    reportFrom: null,
    reportTo: null,
    reportAccountId: 0,
    reportPreview: null,
    loading: false
  };

  var WINDOWS = [
    { value: 7, label: '近 7 天' },
    { value: 14, label: '近 14 天' },
    { value: 30, label: '近 30 天' },
    { value: 60, label: '近 60 天' }
  ];

  // ------------------------------------------------------------ 骨架

  function buildShell() {
    page = document.getElementById('page-dashboard');
    App.clear(page);
    page.appendChild(el('div', { class: 'section-head' },
      el('h2', { text: '数据看板' }),
      el('div', { class: 'field-row' },
        el('button', {
          type: 'button',
          class: 'btn btn-sm',
          text: '刷新',
          onClick: function () { load({ force: true }); }
        })
      )
    ));
    page.appendChild(el('div', { class: 'dash-filters', id: 'dash-filters' }));
    page.appendChild(el('div', { id: 'dash-body' }));
  }

  function card(title, extra, children) {
    return el('section', { class: 'card dash-card' },
      el('div', { class: 'dash-card-head' },
        el('h3', { text: title }),
        extra || null
      ),
      children
    );
  }

  function tile(label, value, note) {
    return el('div', { class: 'dash-tile' },
      el('div', { class: 'dash-tile-label', text: label }),
      el('div', { class: 'dash-tile-value', text: value }),
      note ? el('div', { class: 'dash-tile-note', text: note }) : null
    );
  }

  function pct(value) {
    if (value === null || value === undefined || value === '') return '—';
    return String(value).replace('%', '') + '%';
  }

  // ------------------------------------------------------------ 加载

  async function load(options) {
    options = options || {};
    if (!page) buildShell();
    if (state.loading) return;
    state.loading = true;
    App.setSync('busy');
    try {
      if (!state.accounts || !state.tags || options.force) {
        var pair = await Promise.all([
          App.api('GET', '/api/accounts').catch(function () { return { accounts: [] }; }),
          App.api('GET', '/api/tags').catch(function () { return { tags: [] }; })
        ]);
        state.accounts = pair[0].accounts || [];
        state.tags = pair[1].tags || [];
      }
      var query = '/api/dashboard?days=' + state.days;
      if (state.accountId) query += '&account_id=' + state.accountId;
      if (state.tagId) query += '&tag_id=' + state.tagId;
      state.data = await App.api('GET', query);
      renderFilters();
      renderBody();
      App.setSync('idle');
    } catch (err) {
      App.setSync('off');
      var body = document.getElementById('dash-body');
      if (body) {
        App.clear(body);
        body.appendChild(el('div', { class: 'notice notice-error', text: err.message || '看板加载失败' }));
      }
    } finally {
      state.loading = false;
    }
  }

  // ------------------------------------------------------------ 筛选栏

  function renderFilters() {
    var box = document.getElementById('dash-filters');
    if (!box) return;
    App.clear(box);

    var win = el('select', { class: 'input input-sm' });
    WINDOWS.forEach(function (w) {
      win.appendChild(el('option', { value: String(w.value), text: w.label, selected: state.days === w.value }));
    });
    win.addEventListener('change', function () {
      state.days = Number(win.value) || 30;
      load();
    });

    var acc = el('select', { class: 'input input-sm' });
    acc.appendChild(el('option', { value: '0', text: '全部账号', selected: !state.accountId }));
    (state.accounts || []).forEach(function (a) {
      if (a.status === 'archived') return;
      acc.appendChild(el('option', { value: String(a.id), text: a.name, selected: state.accountId === a.id }));
    });
    acc.addEventListener('change', function () {
      state.accountId = Number(acc.value) || 0;
      load();
    });

    box.appendChild(el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '时间范围' }), win));
    box.appendChild(el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '账号' }), acc));

    if ((state.tags || []).length) {
      var tag = el('select', { class: 'input input-sm' });
      tag.appendChild(el('option', { value: '0', text: '全部标签', selected: !state.tagId }));
      state.tags.forEach(function (t) {
        tag.appendChild(el('option', { value: String(t.id), text: t.name, selected: state.tagId === t.id }));
      });
      tag.addEventListener('change', function () {
        state.tagId = Number(tag.value) || 0;
        load();
      });
      box.appendChild(el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '标签' }), tag));
    }

    var d = state.data;
    if (d && d.window) {
      box.appendChild(el('span', {
        class: 'muted dash-filter-note',
        text: d.window.from + ' 至 ' + d.window.to + '，共 ' + (d.filter ? d.filter.account_count : 0) + ' 个账号'
      }));
    }
  }

  // ------------------------------------------------------------ 主体

  function renderBody() {
    var body = document.getElementById('dash-body');
    if (!body || !state.data) return;
    App.clear(body);

    body.appendChild(alertStrip());
    body.appendChild(summaryCard());
    body.appendChild(trendCard());
    body.appendChild(accountsCard());
    body.appendChild(heatmapCard());
    body.appendChild(goalsCard());
    body.appendChild(reportCard());
  }

  function alertStrip() {
    var alerts = (App.alerts && App.alerts.cache) || [];
    var unread = alerts.filter(function (a) { return !a.read_at; });
    if (!unread.length) return el('div');
    var first = unread[0];
    return el('div', { class: 'notice notice-warn dash-alert-strip' },
      el('div', { class: 'dash-alert-main' },
        el('strong', { text: '有 ' + unread.length + ' 条提醒：' }),
        el('span', { text: first.title })
      ),
      el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: '去看看',
        onClick: function () {
          App.switchTab('settings', true);
          setTimeout(function () {
            if (App.alerts && App.alerts.focus) App.alerts.focus();
          }, 300);
        }
      })
    );
  }

  function summaryCard() {
    var sm = state.data.summary || {};
    var tiles = el('div', { class: 'dash-tiles' },
      tile('计划条数', String(sm.total || 0), (sm.planned_days || 0) + ' 天有排期'),
      tile('已发', String(sm.done || 0), '完成率 ' + pct(sm.rate)),
      tile('漏发', String(sm.missed || 0), '到点没勾的'),
      tile('准时率', pct(sm.on_time_rate), '按实际发布时间算'),
      tile('平均迟到', sm.avg_delay_minutes === null || sm.avg_delay_minutes === undefined ? '—' : sm.avg_delay_minutes + ' 分钟', '只算迟到的'),
      tile('休息日', String(sm.rest_days || 0), '不计入完成率')
    );
    return card('总览', null, tiles);
  }

  // ------------------------------------------------------------ 趋势折线

  function svg(tag, attrs, children) {
    var node = document.createElementNS(SVG_NS, tag);
    Object.keys(attrs || {}).forEach(function (key) {
      if (attrs[key] === null || attrs[key] === undefined) return;
      node.setAttribute(key, String(attrs[key]));
    });
    (children || []).forEach(function (child) {
      if (child) node.appendChild(child);
    });
    return node;
  }

  function seriesPath(points, xOf, yOf, key) {
    var d = '';
    var open = false;
    points.forEach(function (p, i) {
      var v = p[key];
      if (v === null || v === undefined) {
        open = false;
        return;
      }
      d += (open ? 'L' : 'M') + xOf(i).toFixed(1) + ' ' + yOf(Number(v)).toFixed(1) + ' ';
      open = true;
    });
    return d.trim();
  }

  function trendChart(points) {
    var W = 960;
    var H = 230;
    var padL = 36;
    var padR = 14;
    var padT = 14;
    var padB = 26;
    var n = points.length || 1;

    function xOf(i) {
      return padL + (n <= 1 ? 0 : (W - padL - padR) * i / (n - 1));
    }
    function yOf(v) {
      var clamped = Math.max(0, Math.min(100, v));
      return padT + (H - padT - padB) * (1 - clamped / 100);
    }

    var root = svg('svg', {
      viewBox: '0 0 ' + W + ' ' + H,
      class: 'dash-chart',
      role: 'img',
      'aria-label': '完成率与准时率趋势'
    });

    [0, 50, 100].forEach(function (v) {
      root.appendChild(svg('line', { x1: padL, x2: W - padR, y1: yOf(v), y2: yOf(v), class: 'dash-grid' }));
      var label = svg('text', { x: padL - 6, y: yOf(v) + 4, class: 'dash-axis', 'text-anchor': 'end' });
      label.textContent = v + '%';
      root.appendChild(label);
    });

    var ratePath = seriesPath(points, xOf, yOf, 'rate');
    var onTimePath = seriesPath(points, xOf, yOf, 'on_time_rate');
    if (ratePath) root.appendChild(svg('path', { d: ratePath, class: 'dash-line is-rate' }));
    if (onTimePath) root.appendChild(svg('path', { d: onTimePath, class: 'dash-line is-ontime' }));

    points.forEach(function (p, i) {
      if (p.rate !== null && p.rate !== undefined) {
        var dot = svg('circle', { cx: xOf(i), cy: yOf(Number(p.rate)), r: 2.6, class: 'dash-dot is-rate' });
        var title = svg('title');
        title.textContent = p.date + '：计划 ' + p.total + ' 条，已发 ' + p.done + ' 条，完成率 ' + pct(p.rate) +
          (p.on_time_rate === null || p.on_time_rate === undefined ? '' : '，准时率 ' + pct(p.on_time_rate));
        dot.appendChild(title);
        root.appendChild(dot);
      }
    });

    [0, Math.floor((n - 1) / 2), n - 1].forEach(function (i) {
      if (i < 0 || i >= n) return;
      var t = svg('text', { x: xOf(i), y: H - 8, class: 'dash-axis', 'text-anchor': i === 0 ? 'start' : (i === n - 1 ? 'end' : 'middle') });
      t.textContent = points[i].date.slice(5);
      root.appendChild(t);
    });

    return root;
  }

  function trendCard() {
    var points = state.data.trend || [];
    var hasAny = points.some(function (p) { return p.has_data; });
    var legend = el('div', { class: 'dash-legend' },
      el('span', { class: 'dash-legend-item' }, el('span', { class: 'swatch is-rate' }), '完成率'),
      el('span', { class: 'dash-legend-item' }, el('span', { class: 'swatch is-ontime' }), '准时率')
    );
    var body = el('div', { class: 'dash-trend' },
      legend,
      hasAny ? trendChart(points) : el('div', { class: 'muted', text: '这个时间段还没有排期数据。' })
    );
    return card('趋势', el('span', { class: 'muted', text: '没排期的日子会断开' }), body);
  }

  // ------------------------------------------------------------ 账号对比

  function accountsCard() {
    var rows = state.data.accounts || [];
    if (!rows.length) {
      return card('账号对比', null, el('div', { class: 'muted', text: '没有可对比的账号。' }));
    }
    var table = el('table', { class: 'dash-table' },
      el('thead', null, el('tr', null,
        el('th', { text: '账号' }),
        el('th', { text: '平台' }),
        el('th', { class: 'is-num', text: '计划' }),
        el('th', { class: 'is-num', text: '已发' }),
        el('th', { class: 'is-num', text: '漏发' }),
        el('th', { class: 'is-num', text: '完成率' }),
        el('th', { class: 'is-num', text: '准时率' }),
        el('th', { class: 'is-num', text: '连续漏发' })
      )),
      el('tbody', null, rows.map(function (r) {
        return el('tr', { class: r.streak_missed >= 3 ? 'is-warn' : '' },
          el('td', null, el('strong', { text: r.name }),
            r.status === 'paused' ? el('span', { class: 'badge badge-muted', text: '已暂停' }) : null),
          el('td', { text: r.platform_name || '—' }),
          el('td', { class: 'is-num', text: String(r.total) }),
          el('td', { class: 'is-num', text: String(r.done) }),
          el('td', { class: 'is-num', text: String(r.missed) }),
          el('td', { class: 'is-num', text: pct(r.rate) }),
          el('td', { class: 'is-num', text: pct(r.on_time_rate) }),
          el('td', { class: 'is-num', text: r.streak_missed ? r.streak_missed + ' 天' : '—' })
        );
      }))
    );
    return card('账号对比', el('span', { class: 'muted', text: '与记忆管理同口径' }), table);
  }

  // ------------------------------------------------------------ 时段热力图

  function heatClass(h) {
    if (!h.planned) return 'is-empty';
    if (!h.missed) return 'is-ok';
    var rate = Number(h.miss_rate || 0);
    if (rate >= 30) return 'is-danger';
    return 'is-warn';
  }

  function heatmapCard() {
    var hours = state.data.heatmap || [];
    var grid = el('div', { class: 'dash-heat' });
    hours.forEach(function (h) {
      var detail = h.label + '：计划 ' + h.planned + '，到点 ' + h.due + '，已勾 ' + h.checked +
        '，漏发 ' + h.missed + (h.late ? '，迟到 ' + h.late : '');
      grid.appendChild(el('div', {
        class: 'dash-heat-cell ' + heatClass(h),
        title: detail
      },
        el('span', { class: 'dash-heat-hour', text: h.label }),
        el('span', {
          class: 'dash-heat-rate',
          text: h.planned ? (h.missed ? '漏 ' + h.missed : '稳') : '—'
        })
      ));
    });
    var legend = el('div', { class: 'dash-legend' },
      el('span', { class: 'dash-legend-item' }, el('span', { class: 'swatch is-heat-ok' }), '没漏发'),
      el('span', { class: 'dash-legend-item' }, el('span', { class: 'swatch is-heat-warn' }), '有漏发'),
      el('span', { class: 'dash-legend-item' }, el('span', { class: 'swatch is-heat-danger' }), '漏发率 ≥ 30%'),
      el('span', { class: 'muted', text: '鼠标停在格子上看明细' })
    );
    return card('时段热力图', el('span', { class: 'muted', text: '哪个钟点最容易漏' }), el('div', null, grid, legend));
  }

  // ------------------------------------------------------------ 目标

  function goalState(g) {
    var p = g.progress || {};
    if (p.over) return { label: '超额完成', cls: 'badge badge-today' };
    if (p.on_track) return { label: '进度正常', cls: 'badge badge-muted' };
    return { label: '落后于计划', cls: 'badge badge-danger' };
  }

  function goalItem(g) {
    var p = g.progress || {};
    var st = goalState(g);
    var percent = g.target_count > 0 ? Math.min(100, Math.round((p.done || 0) * 100 / g.target_count)) : 0;
    var bar = el('div', { class: 'progress' }, el('div', { class: 'progress-bar', style: 'width:' + percent + '%' }));
    return el('div', { class: 'dash-goal' },
      el('div', { class: 'dash-goal-head' },
        el('div', null,
          el('strong', { text: (g.scope_label || '') + ' · ' + (g.account_name || '全部账号') }),
          el('span', { class: 'muted', text: ' ' + g.period_start + ' 至 ' + g.period_end })
        ),
        el('span', { class: st.cls, text: st.label })
      ),
      bar,
      el('div', { class: 'dash-goal-meta' },
        el('span', { text: '已发 ' + (p.done || 0) + ' / 目标 ' + g.target_count + ' 条' }),
        el('span', { text: '周期内计划 ' + (p.planned || 0) + ' 条，还差 ' + (p.remaining || 0) + ' 条' }),
        el('span', { text: '还剩 ' + (p.days_left || 0) + ' 天，按进度应到 ' + (p.expected || 0) + ' 条' })
      ),
      g.note ? el('div', { class: 'muted', text: '备注：' + g.note }) : null,
      el('div', { class: 'field-row' },
        el('button', { type: 'button', class: 'btn btn-sm', text: '修改', onClick: function () { openGoalModal(g); } }),
        el('button', { type: 'button', class: 'btn btn-ghost btn-sm', text: '删除', onClick: function () { removeGoal(g); } })
      )
    );
  }

  function goalsCard() {
    var goals = state.data.goals || {};
    var list = (goals.week || []).concat(goals.month || []);
    var body = el('div', { class: 'dash-goals' });
    if (!list.length) {
      body.appendChild(el('div', { class: 'muted', text: '还没有目标。定个「本周发够多少条」，系统会按天帮你算进度。' }));
    }
    list.forEach(function (g) { body.appendChild(goalItem(g)); });
    body.appendChild(el('div', { class: 'field-row' },
      el('button', { type: 'button', class: 'btn btn-primary btn-sm', text: '设置目标', onClick: function () { openGoalModal(null); } })
    ));
    return card('目标', null, body);
  }

  function openGoalModal(goal) {
    var isEdit = !!goal;
    var f = {};
    f.scope = el('select', { class: 'input' },
      el('option', { value: 'week', text: '本周', selected: isEdit && goal.scope === 'week' }),
      el('option', { value: 'month', text: '本月', selected: !isEdit || goal.scope === 'month' })
    );
    f.account = el('select', { class: 'input' });
    f.account.appendChild(el('option', { value: '0', text: '全部账号', selected: !isEdit || !goal.account_id }));
    (state.accounts || []).forEach(function (a) {
      if (a.status === 'archived') return;
      f.account.appendChild(el('option', {
        value: String(a.id),
        text: a.name,
        selected: isEdit && goal.account_id === a.id
      }));
    });
    f.count = el('input', { type: 'number', class: 'input', min: '1', max: '100000', value: String(isEdit ? goal.target_count : 30) });
    f.note = el('input', { type: 'text', class: 'input', maxlength: 255, value: isEdit && goal.note ? goal.note : '', placeholder: '可留空' });
    f.start = el('input', { type: 'date', class: 'input', value: isEdit ? goal.period_start : '' });

    var body = el('div', { class: 'form' },
      el('div', { class: 'field-row' },
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '周期' }), f.scope),
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '账号' }), f.account)
      ),
      el('label', { class: 'field' }, el('span', { class: 'field-label', text: '目标条数' }), f.count),
      el('label', { class: 'field' }, el('span', { class: 'field-label', text: '备注' }), f.note),
      el('label', { class: 'field' },
        el('span', { class: 'field-label', text: '周期起点（可留空）' }),
        f.start,
        el('span', { class: 'field-hint', text: '留空就按当前周 / 月自动算；填了以后每次都按这个起点算。' })
      )
    );

    App.modal({
      title: isEdit ? '修改目标' : '设置目标',
      body: body,
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '保存',
          class: 'btn-primary',
          onClick: async function (m) {
            var count = Number(f.count.value);
            if (!count || count < 1) {
              App.toast('目标条数要是不小于 1 的整数', 'error');
              return;
            }
            m.setBusy(true);
            try {
              await App.api('POST', '/api/goals', {
                scope: f.scope.value,
                account_id: Number(f.account.value) || 0,
                target_count: count,
                note: f.note.value.trim(),
                period_start: f.start.value || null
              });
              m.close();
              App.toast('目标已保存');
              load();
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '保存失败', 'error');
            }
          }
        }
      ]
    });
  }

  async function removeGoal(goal) {
    var ok = await App.confirm('确定删除「' + (goal.scope_label || '') + ' · ' + (goal.account_name || '全部账号') + '」这个目标吗？', {
      confirmText: '删除',
      danger: true
    });
    if (!ok) return;
    try {
      await App.api('DELETE', '/api/goals/' + goal.id);
      App.toast('目标已删除');
      load();
    } catch (err) {
      App.toast(err.message || '删除失败', 'error');
    }
  }

  // ------------------------------------------------------------ 报表导出

  function defaultRange() {
    var to = App.state.today;
    return { from: App.addDays(to, -6), to: to };
  }

  function reportQuery(format) {
    var range = defaultRange();
    var from = state.reportFrom || range.from;
    var to = state.reportTo || range.to;
    var q = '/api/reports/' + (format ? 'export' : 'preview') + '?from=' + from + '&to=' + to;
    if (format) q += '&format=' + format;
    if (state.reportAccountId) q += '&account_ids=' + state.reportAccountId;
    return q;
  }

  async function previewReport() {
    try {
      state.reportPreview = await App.api('GET', reportQuery(null));
      renderBody();
    } catch (err) {
      App.toast(err.message || '预览失败', 'error');
    }
  }

  async function downloadReport(format) {
    var url = reportQuery(format);
    try {
      var res = await fetch(url, { credentials: 'same-origin' });
      if (!res.ok) {
        var data = null;
        try { data = await res.json(); } catch (err) { data = null; }
        throw new Error((data && data.error && data.error.message) || '导出失败');
      }
      var blob = await res.blob();
      var name = 'paiqiben-report.' + (format === 'csv' ? 'csv' : 'xlsx');
      var disp = res.headers.get('Content-Disposition') || '';
      var match = disp.match(/filename="?([^";]+)"?/);
      if (match) name = match[1];
      var link = el('a', { href: URL.createObjectURL(blob), download: name });
      document.body.appendChild(link);
      link.click();
      link.remove();
      setTimeout(function () { URL.revokeObjectURL(link.href); }, 3000);
      App.toast('报表已导出：' + name);
    } catch (err) {
      App.toast(err.message || '导出失败', 'error');
    }
  }

  function reportCard() {
    var range = defaultRange();
    var from = el('input', { type: 'date', class: 'input input-sm', value: state.reportFrom || range.from });
    var to = el('input', { type: 'date', class: 'input input-sm', value: state.reportTo || range.to });
    var acc = el('select', { class: 'input input-sm' });
    acc.appendChild(el('option', { value: '0', text: '全部账号', selected: !state.reportAccountId }));
    (state.accounts || []).forEach(function (a) {
      acc.appendChild(el('option', { value: String(a.id), text: a.name, selected: state.reportAccountId === a.id }));
    });

    from.addEventListener('change', function () { state.reportFrom = from.value; state.reportPreview = null; });
    to.addEventListener('change', function () { state.reportTo = to.value; state.reportPreview = null; });
    acc.addEventListener('change', function () { state.reportAccountId = Number(acc.value) || 0; state.reportPreview = null; });

    var body = el('div', { class: 'form' },
      el('div', { class: 'field-row' },
        el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '开始' }), from),
        el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '结束' }), to),
        el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '账号' }), acc)
      ),
      el('div', { class: 'field-row' },
        el('button', { type: 'button', class: 'btn btn-sm', text: '预览', onClick: previewReport }),
        el('button', { type: 'button', class: 'btn btn-primary btn-sm', text: '导出 Excel', onClick: function () { downloadReport('xlsx'); } }),
        el('button', { type: 'button', class: 'btn btn-sm', text: '导出 CSV', onClick: function () { downloadReport('csv'); } })
      ),
      el('div', { class: 'field-hint', text: '导出内容：概览、账号明细、漏发明细、AI 周报四张表；最多查 366 天。' })
    );

    var pv = state.reportPreview;
    if (pv && pv.meta) {
      var meta = pv.meta;
      body.appendChild(el('div', { class: 'preview-box' },
        el('div', { text: meta.from + ' 至 ' + meta.to + '：计划 ' + meta.total + ' 条，已发 ' + meta.done +
          ' 条，完成率 ' + meta.rate + '，准时率 ' + meta.on_time_rate + '，漏发 ' + meta.missed + ' 条' }),
        el('div', { class: 'muted', text: '包含：' + (pv.sheets || []).map(function (s) { return s.name; }).join('、') })
      ));
      (pv.sheets || []).slice(0, 1).forEach(function (sheet) {
        var table = el('table', { class: 'dash-table is-compact' },
          el('tbody', null, (sheet.rows || []).slice(0, 8).map(function (row) {
            return el('tr', null, row.map(function (cell) { return el('td', { text: String(cell === null ? '' : cell) }); }));
          }))
        );
        body.appendChild(table);
      });
    }

    return card('报表导出', null, body);
  }

  // ------------------------------------------------------------ 对外

  App.views.dashboard = {
    load: load,
    reset: function () {
      state.data = null;
      state.accounts = null;
      state.tags = null;
      state.reportPreview = null;
      state.accountId = 0;
      state.tagId = 0;
    },
    render: function () {
      if (state.data) {
        renderFilters();
        renderBody();
      }
    }
  };
})();
