/* 排期本 · 时间规则表单（账号规则、规则模板、特殊日历共用） */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;

  var MODE_LABELS = { even: '均分', fixed: '固定间隔', random: '随机间隔', manual: '指定时间' };
  var WEEKDAYS = [
    { value: 1, label: '周一' },
    { value: 2, label: '周二' },
    { value: 3, label: '周三' },
    { value: 4, label: '周四' },
    { value: 5, label: '周五' },
    { value: 6, label: '周六' },
    { value: 7, label: '周日' }
  ];

  function minuteToTime(minute) {
    if (minute === null || minute === undefined || minute === '') return '';
    var n = Number(minute);
    if (isNaN(n)) return '';
    return App.pad2(Math.floor(n / 60)) + ':' + App.pad2(n % 60);
  }

  function field(label, control, hint) {
    return el('label', { class: 'field' },
      el('span', { class: 'field-label', text: label }),
      control,
      hint ? el('span', { class: 'field-hint', text: hint }) : null
    );
  }

  /**
   * 生成一份规则表单。
   * @param {object} cfg 已入库的规则配置（可为空对象）
   * @returns {{node: HTMLElement, read: function(): object, setMode: function(string): void}}
   */
  function build(cfg) {
    cfg = cfg || {};
    var f = {};

    f.mode = el('select', { class: 'input' });
    Object.keys(MODE_LABELS).forEach(function (mode) {
      f.mode.appendChild(el('option', { value: mode, text: MODE_LABELS[mode], selected: (cfg.mode || 'even') === mode }));
    });

    f.count = el('input', { type: 'number', class: 'input', min: '1', max: '100', value: String(cfg.count || 3) });
    f.start = el('input', { type: 'time', class: 'input', value: minuteToTime(cfg.start !== undefined && cfg.start !== null ? cfg.start : 480) });
    f.end = el('input', { type: 'time', class: 'input', value: minuteToTime(cfg.end !== undefined && cfg.end !== null ? cfg.end : 1260) });
    f.interval = el('input', { type: 'number', class: 'input', min: '1', value: String(cfg.interval || 120) });
    f.randMin = el('input', { type: 'number', class: 'input', min: '1', value: String(cfg.rand_min || 90) });
    f.randMax = el('input', { type: 'number', class: 'input', min: '1', value: String(cfg.rand_max || 240) });

    f.timesBox = el('div', { class: 'time-list' });
    var initialTimes = (cfg.times || []).map(minuteToTime);
    if (!initialTimes.length) initialTimes = ['08:00'];
    initialTimes.forEach(function (t) { addTimeRow(t); });

    function addTimeRow(value) {
      var input = el('input', { type: 'time', class: 'input', value: value || '08:00' });
      var row = el('div', { class: 'time-item' },
        input,
        el('button', { type: 'button', class: 'btn btn-ghost btn-sm', text: '移除', onClick: function () { row.remove(); } })
      );
      f.timesBox.appendChild(row);
    }

    f.stagger = el('input', { type: 'checkbox', checked: !!cfg.stagger_enabled });
    f.staggerOffset = el('input', { type: 'number', class: 'input', min: '1', value: String(cfg.stagger_offset || 10) });
    f.latest = el('input', {
      type: 'time',
      class: 'input',
      value: cfg.latest !== undefined && cfg.latest !== null && Number(cfg.latest) < 1439 ? minuteToTime(cfg.latest) : ''
    });

    var countField = field('每日条数', f.count);
    var startField = field('开始时间', f.start);
    var endField = field('结束时间', f.end);
    var intervalField = field('间隔（分钟）', f.interval);
    var randMinField = field('最小间隔（分钟）', f.randMin);
    var randMaxField = field('最大间隔（分钟）', f.randMax);
    var rangeRow = el('div', { class: 'field-row' }, startField, endField);
    var randomRow = el('div', { class: 'field-row' }, randMinField, randMaxField);
    var manualField = el('div', { class: 'field' },
      el('span', { class: 'field-label', text: '发布时间' }),
      f.timesBox,
      el('button', { type: 'button', class: 'btn btn-sm', text: '添加一个时间', onClick: function () { addTimeRow(''); } }),
      el('span', { class: 'field-hint', text: '按填写的时刻直接发布，不做均分' })
    );

    var modeFields = {
      even: [countField, rangeRow],
      fixed: [countField, startField, intervalField],
      random: [countField, rangeRow, randomRow],
      manual: [manualField]
    };

    var modeWrap = el('div', { class: 'form' });
    function syncMode() {
      App.clear(modeWrap);
      (modeFields[f.mode.value] || []).forEach(function (node) { modeWrap.appendChild(node); });
      syncWeekdaySets();
    }
    f.mode.addEventListener('change', syncMode);

    var staggerRow = el('div', { class: 'field-row' },
      el('div', { class: 'field' },
        el('label', { class: 'checkbox' }, f.stagger, el('span', { text: '参与账号错峰' })),
        el('span', { class: 'field-hint', text: '勾选的账号按顺序依次错开：第 1 个不平移，第 2 个整体后移 1 个偏移量，依此类推' })
      ),
      field('错峰偏移（分钟）', f.staggerOffset)
    );

    // ---------------------------------------------------------- 按星期差异化

    var setsBox = el('div', { class: 'rule-sets' });
    var sets = [];

    function usedDays() {
      var used = {};
      sets.forEach(function (set) {
        set.days.forEach(function (d) { used[d] = true; });
      });
      return used;
    }

    function syncWeekdaySets() {
      sets.forEach(function (set) { set.sync(); });
    }

    function addSet(initial) {
      initial = initial || {};
      var set = {
        days: (initial.days || []).map(Number),
        kind: initial.times && initial.times.length ? 'times' : 'count',
        count: initial.count !== undefined && initial.count !== null ? String(initial.count) : '',
        times: (initial.times || []).map(minuteToTime),
        start: initial.start !== undefined && initial.start !== null ? minuteToTime(initial.start) : '',
        end: initial.end !== undefined && initial.end !== null ? minuteToTime(initial.end) : ''
      };

      var dayButtons = WEEKDAYS.map(function (w) {
        var btn = el('button', {
          type: 'button',
          class: 'chip' + (set.days.indexOf(w.value) !== -1 ? ' is-active' : ''),
          text: w.label,
          onClick: function () {
            var idx = set.days.indexOf(w.value);
            if (idx === -1) {
              if (usedDays()[w.value]) {
                App.toast(w.label + ' 已经被另一套规则用了', 'error');
                return;
              }
              set.days.push(w.value);
              set.days.sort(function (a, b) { return a - b; });
            } else {
              set.days.splice(idx, 1);
            }
            btn.classList.toggle('is-active', set.days.indexOf(w.value) !== -1);
          }
        });
        return btn;
      });

      var countInput = el('input', { type: 'number', class: 'input', min: '1', max: '100', value: set.count || '2', placeholder: '条数' });
      var timesBox = el('div', { class: 'time-list' });
      (set.times.length ? set.times : ['08:00']).forEach(function (t) { addSetTime(t); });
      function addSetTime(value) {
        var input = el('input', { type: 'time', class: 'input', value: value || '08:00' });
        var row = el('div', { class: 'time-item' },
          input,
          el('button', { type: 'button', class: 'btn btn-ghost btn-sm', text: '移除', onClick: function () { row.remove(); } })
        );
        timesBox.appendChild(row);
      }
      var startInput = el('input', { type: 'time', class: 'input', value: set.start });
      var endInput = el('input', { type: 'time', class: 'input', value: set.end });

      var kindSel = el('select', { class: 'input input-sm' },
        el('option', { value: 'count', text: '改条数', selected: set.kind === 'count' }),
        el('option', { value: 'times', text: '指定时间', selected: set.kind === 'times' })
      );

      var countWrap = el('div', { class: 'field-row' },
        field('这一天的条数', countInput),
        field('开始（可留空）', startInput),
        field('结束（可留空）', endInput)
      );
      var timesWrap = el('div', { class: 'field' },
        el('span', { class: 'field-label', text: '这一天的时间' }),
        timesBox,
        el('button', { type: 'button', class: 'btn btn-sm', text: '添加一个时间', onClick: function () { addSetTime(''); } })
      );

      var body = el('div', { class: 'rule-set-body' });
      set.sync = function () {
        var manualBase = f.mode.value === 'manual';
        if (manualBase && kindSel.value !== 'times') {
          kindSel.value = 'times';
        }
        countInput.disabled = manualBase;
        App.clear(body);
        body.appendChild(kindSel.value === 'times' ? timesWrap : countWrap);
      };
      kindSel.addEventListener('change', set.sync);

      var head = el('div', { class: 'rule-set-head' },
        el('span', { class: 'field-label', text: '星期' }),
        el('div', { class: 'chips' }, dayButtons),
        el('button', {
          type: 'button',
          class: 'btn btn-ghost btn-sm',
          text: '删掉这套',
          onClick: function () {
            var idx = sets.indexOf(set);
            if (idx !== -1) sets.splice(idx, 1);
            node.remove();
          }
        })
      );

      var node = el('div', { class: 'rule-set' }, head, body);
      set.read = function () {
        var days = set.days.slice();
        if (!days.length) return null;
        if (kindSel.value === 'times') {
          var times = [];
          App.$$('input[type="time"]', timesBox).forEach(function (input) {
            if (input.value) times.push(input.value);
          });
          return { days: days, times: times };
        }
        var out = { days: days };
        if (countInput.value !== '') out.count = Number(countInput.value);
        if (startInput.value) out.start = startInput.value;
        if (endInput.value) out.end = endInput.value;
        return out;
      };

      sets.push(set);
      setsBox.appendChild(node);
      set.sync();
    }

    (cfg.weekdays || []).forEach(function (initial) { addSet(initial); });

    var weekdayWrap = el('div', { class: 'field' },
      el('span', { class: 'field-label', text: '按星期差异化（可选）' }),
      setsBox,
      el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: '添加一套',
        onClick: function () {
          if (sets.length >= 7) {
            App.toast('最多 7 套', 'error');
            return;
          }
          addSet(null);
        }
      }),
      el('span', { class: 'field-hint', text: '比如「周一至周五 3 条、周末 1 条」。没被覆盖的星期按上面的基础规则执行。' })
    );

    // ---------------------------------------------------------- 组装

    syncMode();

    var node = el('div', { class: 'form' },
      field('时间方式', f.mode),
      modeWrap,
      staggerRow,
      field('最晚允许时间', f.latest, '可留空；填写后所有时间不得晚于这个时刻'),
      weekdayWrap
    );

    function read() {
      var mode = f.mode.value;
      var config = {
        mode: mode,
        stagger_enabled: f.stagger.checked
      };
      if (f.stagger.checked) config.stagger_offset = Number(f.staggerOffset.value || 0);
      if (f.latest.value) config.latest = f.latest.value;

      if (mode === 'manual') {
        var times = [];
        App.$$('input[type="time"]', f.timesBox).forEach(function (input) {
          if (input.value) times.push(input.value);
        });
        config.times = times;
      } else {
        config.count = Number(f.count.value);
        config.start = f.start.value;
        if (mode === 'fixed') {
          config.interval = Number(f.interval.value);
        } else {
          config.end = f.end.value;
        }
        if (mode === 'random') {
          config.rand_min = Number(f.randMin.value);
          config.rand_max = Number(f.randMax.value);
        }
      }

      var weekdays = [];
      sets.forEach(function (set) {
        var value = set.read();
        if (value) weekdays.push(value);
      });
      config.weekdays = weekdays;

      return config;
    }

    return {
      node: node,
      read: read,
      isStagger: function () { return f.stagger.checked; },
      setMode: function (mode) {
        f.mode.value = mode;
        syncMode();
      }
    };
  }

  App.ruleForm = {
    build: build,
    MODE_LABELS: MODE_LABELS,
    minuteToTime: minuteToTime
  };
})();
