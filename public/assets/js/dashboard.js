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
    trendMode: 'data',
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

  function tile(label, value, note, tone) {
    return el('div', { class: 'dash-tile' + (tone ? ' is-' + tone : '') },
      el('div', { class: 'dash-tile-label', text: label }),
      el('div', { class: 'dash-tile-value', text: value }),
      note ? el('div', { class: 'dash-tile-note', text: note }) : null
    );
  }

  /** 数值好坏的配色：>=90 好，>=60 一般，其余要留意。 */
  function toneOf(value) {
    var n = num(value);
    if (n === null) return '';
    if (n >= 90) return 'good';
    if (n >= 60) return 'warn';
    return 'bad';
  }

  function meterCell(value) {
    var n = num(value);
    var width = n === null ? 0 : Math.max(0, Math.min(100, n));
    var tone = toneOf(value);
    return el('div', { class: 'dash-meter-cell' },
      el('div', { class: 'dash-meter' + (tone ? ' is-' + tone : '') },
        el('div', { class: 'dash-meter-bar', style: 'width:' + width + '%' })
      ),
      el('span', { class: 'dash-meter-text', text: pct(value) })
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
    var missed = Number(sm.missed || 0);
    var tiles = el('div', { class: 'dash-tiles' },
      tile('计划条数', String(sm.total || 0), (sm.planned_days || 0) + ' 天有排期'),
      tile('已发', String(sm.done || 0), '完成率 ' + pct(sm.rate), toneOf(sm.rate)),
      tile('漏发', String(missed), '到点没勾的', missed > 0 ? 'bad' : 'good'),
      tile('准时率', pct(sm.on_time_rate), '按实际发布时间算', toneOf(sm.on_time_rate)),
      tile('平均迟到', sm.avg_delay_minutes === null || sm.avg_delay_minutes === undefined ? '—' : sm.avg_delay_minutes + ' 分钟', '只算迟到的'),
      tile('休息日', String(sm.rest_days || 0), '不计入完成率'),
      sm.holiday_days ? tile('法定节假日', String(sm.holiday_days), '不计入漏发与完成率') : null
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

  function num(value) {
    if (value === null || value === undefined || value === '') return null;
    var n = Number(String(value).replace('%', ''));
    return isNaN(n) ? null : n;
  }

  function pctText(value) {
    var n = num(value);
    if (n === null) return '—';
    return (Math.round(n * 10) / 10) + '%';
  }

  /** 纵轴范围：数据都挤在高分区时放大区间，别让折线贴着顶看不出起伏。 */
  function yDomain(values) {
    var lo = 100;
    var hi = 0;
    var any = false;
    values.forEach(function (v) {
      if (v === null) return;
      any = true;
      if (v < lo) lo = v;
      if (v > hi) hi = v;
    });
    if (!any) return { min: 0, max: 100, ticks: [0, 50, 100] };

    var min = 0;
    if (lo >= 30) {
      min = Math.max(0, Math.min(90, Math.floor((lo - 10) / 10) * 10));
    }
    var max = 100;
    if (hi <= 70) {
      max = Math.min(100, Math.ceil((hi + 10) / 10) * 10);
    }
    if (max - min < 20) {
      max = Math.min(100, min + 20);
      min = Math.max(0, max - 20);
    }
    var mid = Math.round((min + max) / 2);
    return { min: min, max: max, ticks: [min, mid, max] };
  }

  /** 一条折线：遇到没有数据的点就断开。 */
  function pathFor(list, xOf, yOf, key) {
    var d = '';
    var open = false;
    list.forEach(function (p, i) {
      var v = num(p[key]);
      if (v === null) {
        open = false;
        return;
      }
      d += (open ? 'L' : 'M') + xOf(i).toFixed(1) + ' ' + yOf(v).toFixed(1) + ' ';
      open = true;
    });
    return d.trim();
  }

  /** 断开的两个点之间补一段虚线：没排期的日子不再让折线「掉下去」。 */
  function gapPathFor(list, xOf, yOf, key) {
    var d = '';
    var prevIndex = -1;
    var prevValue = null;
    list.forEach(function (p, i) {
      var v = num(p[key]);
      if (v === null) return;
      if (prevIndex >= 0 && prevIndex !== i - 1) {
        d += 'M' + xOf(prevIndex).toFixed(1) + ' ' + yOf(prevValue).toFixed(1)
          + ' L' + xOf(i).toFixed(1) + ' ' + yOf(v).toFixed(1) + ' ';
      }
      prevIndex = i;
      prevValue = v;
    });
    return d.trim();
  }

  /** 每天的计划条数与已发条数：折线看不出的「量」在这里看。 */
  function volumeChart(list) {
    var W = 960;
    var H = 132;
    var padL = 44;
    var padR = 18;
    var padT = 16;
    var padB = 26;
    var n = list.length || 1;
    var max = 0;
    list.forEach(function (p) {
      max = Math.max(max, Number(p.total || 0));
    });
    if (max <= 0) max = 1;

    function xOf(i) {
      return padL + (n <= 1 ? 0 : (W - padL - padR) * i / (n - 1));
    }
    function yOf(v) {
      return padT + (H - padT - padB) * (1 - v / max);
    }

    var root = svg('svg', {
      viewBox: '0 0 ' + W + ' ' + H,
      class: 'dash-chart is-volume',
      role: 'img',
      'aria-label': '每天的计划条数与已发条数'
    });

    [0, max].forEach(function (v) {
      root.appendChild(svg('line', { x1: padL, x2: W - padR, y1: yOf(v), y2: yOf(v), class: 'dash-grid' }));
      var label = svg('text', { x: padL - 6, y: yOf(v) + 4, class: 'dash-axis', 'text-anchor': 'end' });
      label.textContent = String(v);
      root.appendChild(label);
    });

    var slot = (W - padL - padR) / Math.max(1, n);
    var barW = Math.max(3, Math.min(18, slot * 0.55));
    var showLabels = n <= 14;

    list.forEach(function (p, i) {
      var total = Number(p.total || 0);
      if (total <= 0) return;
      var done = Number(p.done || 0);
      var cx = xOf(i) - barW / 2;
      var planned = svg('rect', {
        x: cx.toFixed(1),
        y: yOf(total).toFixed(1),
        width: barW.toFixed(1),
        height: Math.max(1, yOf(0) - yOf(total)).toFixed(1),
        rx: 2,
        class: 'dash-bar is-planned'
      });
      var title = svg('title');
      title.textContent = p.date + '：计划 ' + total + ' 条，已发 ' + done + ' 条';
      planned.appendChild(title);
      root.appendChild(planned);

      if (done > 0) {
        root.appendChild(svg('rect', {
          x: cx.toFixed(1),
          y: yOf(done).toFixed(1),
          width: barW.toFixed(1),
          height: Math.max(1, yOf(0) - yOf(done)).toFixed(1),
          rx: 2,
          class: 'dash-bar is-done'
        }));
      }

      if (showLabels) {
        var t = svg('text', { x: xOf(i), y: yOf(total) - 5, class: 'dash-axis is-count', 'text-anchor': 'middle' });
        t.textContent = String(total);
        root.appendChild(t);
      }
    });

    var step = n <= 12 ? 1 : Math.ceil(n / 8);
    list.forEach(function (p, i) {
      if (i % step !== 0 && i !== n - 1) return;
      var t = svg('text', {
        x: xOf(i),
        y: H - 8,
        class: 'dash-axis',
        'text-anchor': i === 0 ? 'start' : (i === n - 1 ? 'end' : 'middle')
      });
      t.textContent = String(p.date).slice(5);
      root.appendChild(t);
    });

    return root;
  }

  function trendChart(points, mode) {
    var W = 960;
    var H = 268;
    var padL = 44;
    var padR = 18;
    var padT = 22;
    var padB = 34;

    // 「只看有排期的日子」：把空白日子直接拿掉，折线铺满整张图；
    // 「看全部日期」：保留空白，用虚线把断开的地方接起来，并标出休息日与节假日。
    var list = mode === 'all'
      ? points.slice()
      : points.filter(function (p) { return p.has_data && !p.holiday; });
    var n = list.length || 1;

    var values = [];
    list.forEach(function (p) {
      values.push(num(p.rate));
      values.push(num(p.on_time_rate));
    });
    var domain = yDomain(values);

    function xOf(i) {
      return padL + (n <= 1 ? 0 : (W - padL - padR) * i / (n - 1));
    }
    function yOf(v) {
      var span = domain.max - domain.min || 1;
      var clamped = Math.max(domain.min, Math.min(domain.max, v));
      return padT + (H - padT - padB) * (1 - (clamped - domain.min) / span);
    }

    var root = svg('svg', {
      viewBox: '0 0 ' + W + ' ' + H,
      class: 'dash-chart',
      role: 'img',
      'aria-label': '完成率与准时率趋势'
    });

    // 休息日 / 法定节假日的底色：只在「看全部日期」时画
    if (mode === 'all') {
      var bandW = Math.max(2, (W - padL - padR) / Math.max(1, n));
      list.forEach(function (p, i) {
        if (!p.holiday && !p.rest) return;
        root.appendChild(svg('rect', {
          x: (xOf(i) - bandW / 2).toFixed(1),
          y: padT,
          width: bandW.toFixed(1),
          height: H - padT - padB,
          class: 'dash-band' + (p.holiday ? ' is-holiday' : ' is-rest')
        }));
      });
    }

    domain.ticks.forEach(function (v) {
      root.appendChild(svg('line', { x1: padL, x2: W - padR, y1: yOf(v), y2: yOf(v), class: 'dash-grid' }));
      var label = svg('text', { x: padL - 6, y: yOf(v) + 4, class: 'dash-axis', 'text-anchor': 'end' });
      label.textContent = v + '%';
      root.appendChild(label);
    });

    var rateGap = mode === 'all' ? gapPathFor(list, xOf, yOf, 'rate') : '';
    if (rateGap) root.appendChild(svg('path', { d: rateGap, class: 'dash-line is-gap' }));

    var ratePath = pathFor(list, xOf, yOf, 'rate');
    var onTimePath = pathFor(list, xOf, yOf, 'on_time_rate');
    if (ratePath) root.appendChild(svg('path', { d: ratePath, class: 'dash-line is-rate' }));
    if (onTimePath) root.appendChild(svg('path', { d: onTimePath, class: 'dash-line is-ontime' }));

    var showLabels = n <= 14;

    list.forEach(function (p, i) {
      var rate = num(p.rate);
      var onTime = num(p.on_time_rate);
      var x = xOf(i);

      if (rate !== null) {
        var dot = svg('circle', { cx: x.toFixed(1), cy: yOf(rate).toFixed(1), r: 3.4, class: 'dash-dot is-rate' });
        var title = svg('title');
        title.textContent = p.date + '：计划 ' + p.total + ' 条，已发 ' + p.done + ' 条，完成率 ' + pctText(p.rate) +
          (onTime === null ? '' : '，准时率 ' + pctText(p.on_time_rate));
        dot.appendChild(title);
        root.appendChild(dot);
        if (showLabels) {
          var up = svg('text', { x: x.toFixed(1), y: (yOf(rate) - 9).toFixed(1), class: 'dash-label is-rate', 'text-anchor': 'middle' });
          up.textContent = pctText(p.rate);
          root.appendChild(up);
        }
      }

      if (onTime !== null) {
        // 空心点画在实心点上面：两条线数值一样时也看得见
        var dot2 = svg('circle', { cx: x.toFixed(1), cy: yOf(onTime).toFixed(1), r: 3.4, class: 'dash-dot is-ontime' });
        var title2 = svg('title');
        title2.textContent = p.date + '：准时率 ' + pctText(p.on_time_rate) + '（按实际发布时间算）';
        dot2.appendChild(title2);
        root.appendChild(dot2);
        if (showLabels) {
          var down = svg('text', { x: x.toFixed(1), y: (yOf(onTime) + 17).toFixed(1), class: 'dash-label is-ontime', 'text-anchor': 'middle' });
          down.textContent = pctText(p.on_time_rate);
          root.appendChild(down);
        }
      }
    });

    var step = n <= 12 ? 1 : Math.ceil(n / 8);
    list.forEach(function (p, i) {
      if (i % step !== 0 && i !== n - 1) return;
      var t = svg('text', {
        x: xOf(i).toFixed(1),
        y: H - 10,
        class: 'dash-axis',
        'text-anchor': i === 0 ? 'start' : (i === n - 1 ? 'end' : 'middle')
      });
      t.textContent = String(p.date).slice(5);
      root.appendChild(t);
      if (p.holiday) {
        var mark = svg('text', { x: xOf(i).toFixed(1), y: H - 1, class: 'dash-axis is-holiday', 'text-anchor': 'middle' });
        mark.textContent = p.holiday_name ? String(p.holiday_name).slice(0, 4) : '节假日';
        root.appendChild(mark);
      }
    });

    return root;
  }

  /** 趋势图上方的一排小统计：最高、最低、平均，一眼看出这段时间的成色。 */
  function trendChips(points) {
    var rates = [];
    var onTimes = [];
    var days = 0;
    points.forEach(function (p) {
      if (p.holiday) return;
      var r = num(p.rate);
      if (r !== null) {
        rates.push(r);
        days++;
      }
      var o = num(p.on_time_rate);
      if (o !== null) onTimes.push(o);
    });
    if (!rates.length) return null;

    function avg(list) {
      if (!list.length) return null;
      var sum = list.reduce(function (a, b) { return a + b; }, 0);
      return sum / list.length;
    }

    var chips = [
      { label: '有排期', value: days + ' 天' },
      { label: '平均完成率', value: pctText(avg(rates)) },
      { label: '最高 / 最低', value: pctText(Math.max.apply(null, rates)) + ' / ' + pctText(Math.min.apply(null, rates)) },
      { label: '平均准时率', value: onTimes.length ? pctText(avg(onTimes)) : '—' }
    ];
    var box = el('div', { class: 'dash-chips' });
    chips.forEach(function (chip) {
      box.appendChild(el('div', { class: 'dash-chip' },
        el('span', { class: 'dash-chip-label', text: chip.label }),
        el('span', { class: 'dash-chip-value', text: chip.value })
      ));
    });
    return box;
  }

  function trendCard() {
    var points = state.data.trend || [];
    var hasAny = points.some(function (p) { return p.has_data; });
    var mode = state.trendMode === 'all' ? 'all' : 'data';
    var list = mode === 'all'
      ? points
      : points.filter(function (p) { return p.has_data && !p.holiday; });

    var legend = el('div', { class: 'dash-legend' },
      el('span', { class: 'dash-legend-item' }, el('span', { class: 'swatch is-rate' }), '完成率'),
      el('span', { class: 'dash-legend-item' }, el('span', { class: 'swatch is-ontime' }), '准时率'),
      mode === 'all'
        ? el('span', { class: 'dash-legend-item' }, el('span', { class: 'swatch is-gap' }), '中间没排期')
        : null,
      mode === 'all'
        ? el('span', { class: 'dash-legend-item' }, el('span', { class: 'swatch is-band-holiday' }), '法定节假日')
        : null
    );

    var toggle = el('div', { class: 'dash-seg' },
      el('button', {
        type: 'button',
        class: 'dash-seg-btn' + (mode === 'data' ? ' is-active' : ''),
        text: '只看有排期的日子',
        onClick: function () { state.trendMode = 'data'; renderBody(); }
      }),
      el('button', {
        type: 'button',
        class: 'dash-seg-btn' + (mode === 'all' ? ' is-active' : ''),
        text: '看全部日期',
        onClick: function () { state.trendMode = 'all'; renderBody(); }
      })
    );

    var body = el('div', { class: 'dash-trend' },
      el('div', { class: 'dash-trend-tools' }, legend, toggle),
      trendChips(points),
      hasAny
        ? el('div', { class: 'dash-chart-wrap' },
            trendChart(points, mode),
            el('div', { class: 'dash-chart-caption', text: '每天的计划条数与已发条数' }),
            volumeChart(list)
          )
        : el('div', { class: 'muted', text: '这个时间段还没有排期数据。' })
    );
    return card('趋势', el('span', { class: 'muted', text: mode === 'all' ? '虚线是中间没排期的日子' : '空白日子已收起，点右侧可以看全部日期' }), body);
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
          el('td', { class: 'is-num' + (Number(r.missed) > 0 ? ' is-missed' : ''), text: String(r.missed) }),
          el('td', { class: 'is-num is-meter' }, meterCell(r.rate)),
          el('td', { class: 'is-num is-meter' }, meterCell(r.on_time_rate)),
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
