/* 排期本 · 日期算法（系统设置卡片：法定节假日 + 四个开关） */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;

  var root = null;
  var headBox = null;
  var listBox = null;

  var state = {
    ready: true,
    message: '',
    settings: null,
    holidays: [],
    years: [],
    year: 0,
    currentYear: 0,
    loading: false,
    fetching: false,
    saving: null,
    note: ''
  };

  var SWITCHES = [
    {
      key: 'ai_fetch',
      label: 'AI 自动获取法定节假日',
      desc: '打开后可以用 AI 通道获取法定节假日，并直接写进特殊日历（全部账号、节假日停更）；当年还没有节假日时会自动补一次。'
    },
    {
      key: 'skip_notify',
      label: '节假日不推送提醒',
      desc: '法定节假日当天，到点提醒和逾期提醒一条都不推。'
    },
    {
      key: 'skip_plan_update',
      label: '节假日不强制更新排期',
      desc: '自动生成排期时，法定节假日按休息日处理；已经排好的日子和手工排的排期都不动。'
    },
    {
      key: 'skip_missed',
      label: '节假日不计入漏发',
      desc: '法定节假日的排期不算漏发，也不拉低完成率和准时率。'
    }
  ];

  var AUTO_KEY = 'pqb.holiday.autofetch';

  // ------------------------------------------------------------ 加载

  async function refresh() {
    if (!root) return;
    state.loading = true;
    try {
      var query = state.year ? '?year=' + state.year : '';
      var res = await App.api('GET', '/api/holidays' + query);
      state.ready = res.ready !== false;
      state.message = res.message || '';
      if (state.ready) {
        state.settings = res.settings || {};
        state.holidays = res.holidays || [];
        state.years = res.years || [];
        state.currentYear = res.current_year || state.currentYear;
        if (!state.year) state.year = state.currentYear;
      }
    } catch (err) {
      state.ready = false;
      state.message = err.message || '日期算法读取失败';
      state.holidays = [];
    } finally {
      state.loading = false;
      paint();
      maybeAutoFetch();
    }
  }

  /** 当年还没有节假日、开关打开、24 小时内没试过：自动找 AI 要一次。 */
  function maybeAutoFetch() {
    if (!state.ready || !state.settings || !state.settings.ai_fetch) return;
    if (state.fetching || state.loading) return;
    if (!state.currentYear) return;
    var hasThisYear = (state.holidays || []).some(function (h) {
      return String(h.date).slice(0, 4) === String(state.currentYear);
    });
    if (hasThisYear) return;

    var last = state.settings.last_fetch_at ? Date.parse(String(state.settings.last_fetch_at).replace(' ', 'T')) : 0;
    if (last && Date.now() - last < 24 * 3600 * 1000) return;

    try {
      if (window.sessionStorage.getItem(AUTO_KEY) === String(state.currentYear)) return;
      window.sessionStorage.setItem(AUTO_KEY, String(state.currentYear));
    } catch (err) {
      /* 隐私模式下没有 sessionStorage：本次会话只自动试一次 */
    }
    fetchFromAi(state.currentYear, true);
  }

  // ------------------------------------------------------------ 操作

  async function saveSwitch(key, value, input) {
    state.saving = key;
    try {
      var res = await App.api('PATCH', '/api/holidays/settings', { [key]: value });
      state.settings = res.settings || state.settings;
      App.toast('已保存：' + labelOf(key) + '（' + (value ? '开' : '关') + '）');
    } catch (err) {
      if (input) input.checked = !value;
      App.toast(err.message || '保存失败', 'error');
    } finally {
      state.saving = null;
      paint();
    }
  }

  function labelOf(key) {
    for (var i = 0; i < SWITCHES.length; i++) {
      if (SWITCHES[i].key === key) return SWITCHES[i].label;
    }
    return key;
  }

  async function fetchFromAi(year, silent) {
    if (state.fetching) return;
    state.fetching = true;
    state.note = '正在让 AI 整理 ' + year + ' 年的法定节假日…';
    paint();
    try {
      var res = await App.api('POST', '/api/holidays/ai', { year: year });
      state.note = res.message || ('AI 获取到 ' + (res.fetched || 0) + ' 天');
      if (!silent) {
        App.toast('已获取 ' + year + ' 年节假日：' + (res.fetched || 0) + ' 天', undefined, { duration: 6000 });
      } else {
        App.toast('已自动获取 ' + year + ' 年法定节假日', undefined, { duration: 6000 });
      }
      state.year = year;
    } catch (err) {
      state.note = err.message || 'AI 获取失败';
      if (!silent) App.toast(state.note, 'error');
    } finally {
      state.fetching = false;
      await refresh();
    }
  }

  async function addManual(date, name) {
    try {
      var res = await App.api('POST', '/api/holidays', { date: date, name: name });
      var written = res.calendar && res.calendar.written ? res.calendar.written.length : 0;
      App.toast(written ? '已添加，并写进特殊日历' : '已添加（这一天已有特殊日历安排，没有覆盖）');
      state.year = Number(String(date).slice(0, 4)) || state.year;
      await refresh();
    } catch (err) {
      App.toast(err.message || '添加失败', 'error');
    }
  }

  async function remove(item) {
    var ok = await App.confirm('删除「' + item.date + ' ' + item.name + '」？' + (item.in_calendar ? '特殊日历里对应的节假日停更也会一起去掉。' : ''), {
      title: '删除节假日',
      danger: true,
      confirmText: '删除'
    });
    if (!ok) return;
    try {
      await App.api('DELETE', '/api/holidays/' + item.id);
      App.toast('已删除');
      await refresh();
    } catch (err) {
      App.toast(err.message || '删除失败', 'error');
    }
  }

  // ------------------------------------------------------------ 渲染

  function paint() {
    if (!root) return;
    App.clear(headBox);
    App.clear(listBox);

    if (!state.ready) {
      headBox.appendChild(el('div', { class: 'notice notice-warn', text: state.message || '日期算法还没准备好' }));
      return;
    }

    var settings = state.settings || {};

    headBox.appendChild(el('div', { class: 'muted', text:
      '法定节假日以「节假日库」为准：AI 获取或手工添加。开关只影响节假日当天的行为，平常日子一切照旧。' }));

    SWITCHES.forEach(function (item) {
      var input = el('input', {
        type: 'checkbox',
        checked: !!settings[item.key],
        disabled: state.saving === item.key,
        onChange: function () { saveSwitch(item.key, input.checked, input); }
      });
      headBox.appendChild(el('label', { class: 'checkbox holiday-switch' },
        input,
        el('span', null,
          el('strong', { text: item.label }),
          el('span', { class: 'field-hint', text: item.desc })
        )
      ));
    });

    // ---- AI 获取 ----
    var yearSelect = el('select', { class: 'input input-sm', 'aria-label': '年份' });
    var years = (state.years || []).slice();
    if (state.currentYear && years.indexOf(state.currentYear) === -1) years.push(state.currentYear);
    if (state.currentYear + 1 && years.indexOf(state.currentYear + 1) === -1) years.push(state.currentYear + 1);
    years.sort(function (a, b) { return a - b; });
    years.forEach(function (y) {
      yearSelect.appendChild(el('option', { value: String(y), text: y + ' 年', selected: y === state.year }));
    });
    yearSelect.addEventListener('change', function () {
      state.year = Number(yearSelect.value) || state.currentYear;
      refresh();
    });

    headBox.appendChild(el('div', { class: 'field-row' },
      el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '年份' }), yearSelect),
      el('button', {
        type: 'button',
        class: 'btn btn-primary btn-sm',
        text: state.fetching ? '获取中…' : '用 AI 获取节假日',
        disabled: state.fetching || !settings.ai_fetch,
        onClick: function () { fetchFromAi(state.year || state.currentYear, false); }
      })
    ));

    if (!settings.ai_fetch) {
      headBox.appendChild(el('div', { class: 'field-hint', text: '「AI 自动获取法定节假日」是关的：打开后才能一键获取。' }));
    }
    if (state.note) {
      headBox.appendChild(el('div', { class: 'muted', text: state.note }));
    }
    if (settings.last_fetch_at || settings.last_fetch_message) {
      headBox.appendChild(el('div', { class: 'muted', text:
        '上次获取：' + (settings.last_fetch_year ? settings.last_fetch_year + ' 年，' : '') +
        (settings.last_fetch_at || '—') + (settings.last_fetch_message ? '（' + settings.last_fetch_message + '）' : '') }));
    }

    // ---- 手工添加 ----
    var dateInput = el('input', { type: 'date', class: 'input input-sm', 'aria-label': '日期' });
    var nameInput = el('input', { type: 'text', class: 'input input-sm', maxlength: 64, placeholder: '节日名，如 元旦', 'aria-label': '节日名' });
    headBox.appendChild(el('div', { class: 'field-row' },
      el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '手工添加' }), dateInput),
      el('label', { class: 'field field-inline' }, el('span', { class: 'field-label', text: '节日名' }), nameInput),
      el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: '添加',
        onClick: function () {
          if (!dateInput.value) {
            App.toast('先选一个日期', 'error');
            return;
          }
          addManual(dateInput.value, nameInput.value.trim());
        }
      })
    ));

    // ---- 列表 ----
    if (state.loading) {
      listBox.appendChild(el('div', { class: 'muted', text: '加载中…' }));
      return;
    }
    if (!state.holidays.length) {
      listBox.appendChild(el('div', { class: 'muted', text: (state.year || '') + ' 年还没有节假日。可以用 AI 获取，或者手工添加。' }));
      return;
    }

    var table = el('table', { class: 'dash-table is-compact holiday-table' },
      el('thead', null, el('tr', null,
        el('th', { text: '日期' }),
        el('th', { text: '星期' }),
        el('th', { text: '节日' }),
        el('th', { text: '来源' }),
        el('th', { text: '特殊日历' }),
        el('th', { text: '操作' })
      )),
      el('tbody', null, state.holidays.map(function (item) {
        return el('tr', null,
          el('td', { text: item.date }),
          el('td', { text: item.weekday || '' }),
          el('td', null, el('strong', { text: item.name })),
          el('td', { text: item.source_label || item.source }),
          el('td', null, item.in_calendar
            ? el('span', { class: 'badge badge-today', text: '已停更' })
            : el('span', { class: 'muted', text: '未写入' })),
          el('td', null, el('button', {
            type: 'button',
            class: 'btn btn-ghost btn-sm',
            text: '删除',
            onClick: function () { remove(item); }
          }))
        );
      }))
    );
    listBox.appendChild(table);
    listBox.appendChild(el('div', { class: 'field-hint', text: '「未写入」说明这一天已经有别的特殊日历安排（比如大促加更），系统不会覆盖你的安排。' }));
  }

  // ------------------------------------------------------------ 对外

  App.holidaySettings = {
    build: function () {
      root = el('section', { class: 'card settings-card', id: 'holiday-card' }, el('h3', { text: '日期算法' }));
      headBox = el('div', { class: 'form' });
      listBox = el('div', { class: 'holiday-list' });
      root.appendChild(headBox);
      root.appendChild(listBox);
      return root;
    },
    refresh: refresh
  };
})();
