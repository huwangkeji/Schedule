/* 排期本 · 记忆管理：AI 记的 + 我补的 */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;
  App.views = App.views || {};

  var page = null;
  var memories = [];
  var busy = {};        // accountId -> 'analyze' | 'save'
  var timers = {};      // accountId -> 自动保存定时器
  var status = {};      // accountId -> { text, error }
  var statusNodes = {};
  var textareas = {};
  var footNodes = {};
  var bulkBusy = false;
  var loading = false;

  /** AI 分析要管理员权限；成员只看得到记忆、可以写备注。 */
  function isMember() {
    return !!(App.state.user && App.state.user.role === 'member');
  }

  function buildShell() {
    page = document.getElementById('page-memory');
    App.clear(page);
  }

  async function load() {
    if (!page) buildShell();
    // 先把输入框里还没保存的备注存掉，不然重新加载会把刚写的字盖回去
    await flushAll();
    loading = true;
    render();
    try {
      var res = await App.api('GET', '/api/memories');
      memories = res.memories || [];
    } catch (err) {
      App.toast(err.message || '加载失败', 'error');
    } finally {
      loading = false;
      render();
    }
  }

  // ------------------------------------------------------------ 渲染

  function render() {
    if (!page) buildShell();
    captureDrafts();
    statusNodes = {};
    textareas = {};
    footNodes = {};
    App.clear(page);

    page.appendChild(el('div', { class: 'section-head' },
      el('h2', { text: '记忆管理' }),
      el('span', { class: 'spacer' }),
      isMember() ? null : el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: bulkBusy ? '补记忆中…' : '一键补齐记忆',
        disabled: bulkBusy || !memories.length,
        onClick: bulkAnalyze
      }),
      el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: loading ? '加载中…' : '刷新',
        disabled: loading,
        onClick: load
      })
    ));
    page.appendChild(el('div', { class: 'field-hint', text: '打开今日排期时，系统会自动给还没分析过的账号补记忆。AI 记的和你补的分开存，AI 生成提醒时会一起参考。' }));

    if (!memories.length) {
      page.appendChild(el('div', { class: 'empty' },
        el('h3', { text: loading ? '加载中…' : '还没有账号' }),
        el('p', { text: '先去「账号管理」添加账号，AI 才有东西可记。' })
      ));
      return;
    }

    // 默认只摆启用中的账号，暂停和归档的收进折叠里
    var active = [];
    var others = [];
    memories.forEach(function (memory) {
      (memory.status === 'active' ? active : others).push(memory);
    });

    var list = el('div', { class: 'memory-list' });
    active.forEach(function (memory) {
      list.appendChild(memoryCard(memory));
    });
    page.appendChild(list);

    if (others.length) {
      var more = el('div', { class: 'memory-list' });
      others.forEach(function (memory) {
        more.appendChild(memoryCard(memory));
      });
      page.appendChild(el('details', { class: 'memory-archived' },
        el('summary', { text: '已暂停 / 已归档的账号（' + others.length + '）' }),
        more
      ));
    }
  }

  function memoryCard(memory) {
    var id = memory.account_id;
    var card = el('section', { class: 'card memory-card' });

    card.appendChild(el('div', { class: 'memory-head' },
      el('div', { class: 'memory-title' },
        el('span', { class: 'memory-name', text: memory.account_name }),
        el('span', { class: 'badge badge-muted', text: memory.platform_name || '未分平台' }),
        memory.status === 'active' ? null : el('span', { class: 'badge badge-warn', text: statusLabel(memory.status) })
      ),
      el('span', { class: 'spacer' }),
      isMember() ? null : el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: busy[id] === 'analyze' ? '分析中…' : '让 AI 重新分析',
        disabled: !!busy[id],
        onClick: function () { analyze(id); }
      })
    ));

    card.appendChild(metricsRow(memory.metrics || {}));

    var ai = el('div', { class: 'memory-ai' },
      el('div', { class: 'memory-label' },
        el('span', { text: 'AI 记的' }),
        memory.summary_stale
          ? el('span', {
              class: 'badge badge-warn',
              text: '数据变了，摘要可能过时',
              title: '这份摘要是分析那一刻写的，上面的实时数字已经变了。点右上角「让 AI 重新分析」刷新。'
            })
          : null
      )
    );
    if (memory.ai_summary) {
      ai.appendChild(el('p', { class: 'memory-summary', text: memory.ai_summary }));
      ai.appendChild(highlights(memory.highlights));
    } else {
      ai.appendChild(el('div', { class: 'muted', text: '还没分析过。点右上角「让 AI 重新分析」，或者等系统自动补。' }));
    }
    card.appendChild(ai);

    var textarea = el('textarea', {
      class: 'memory-notes',
      maxlength: 5000,
      placeholder: '写点 AI 不知道的：这个号主要发什么、什么时间不能发、要注意什么…'
    });
    textarea.value = memory.manual_notes || '';
    textarea.addEventListener('input', function () { scheduleSave(memory, textarea); });
    textareas[id] = textarea;

    var statusNode = el('div', {
      class: 'memory-status' + (status[id] && status[id].error ? ' is-error' : ''),
      text: status[id] ? status[id].text : ''
    });
    statusNodes[id] = statusNode;

    card.appendChild(el('div', { class: 'memory-manual' },
      el('div', { class: 'memory-label', text: '我补充的（改完自动保存）' }),
      textarea,
      statusNode
    ));

    var foot = el('span', { class: 'muted', text: memory.version ? '记忆版本 v' + memory.version : '' });
    footNodes[id] = foot;
    card.appendChild(el('div', { class: 'memory-foot' },
      el('span', { text: memory.last_analyzed_at ? '上次分析：' + memory.last_analyzed_at : '还没分析过' }),
      el('span', { class: 'spacer' }),
      foot
    ));

    return card;
  }

  function metricsRow(m) {
    var missed = (m.missed_hours || []).map(function (item) { return item.hour + ' 点'; }).join('、');
    var lateHours = (m.worst_delay_hours || []).map(function (item) { return item.hour + ' 点'; }).join('、');
    var hasDelay = m.on_time_rate !== null && m.on_time_rate !== undefined;
    var items = [
      { label: '近 14 天完成率', value: m.rate === null || m.rate === undefined ? '—' : m.rate + '%' },
      { label: '近 7 天', value: m.rate_7d === null || m.rate_7d === undefined ? '—' : m.rate_7d + '%' },
      { label: '排期天数', value: (m.planned_days || 0) + ' 天' },
      { label: '连续没做完', value: (m.streak_missed || 0) + ' 天' },
      { label: '最常漏发', value: missed || '—' },
      { label: '准时率', value: hasDelay ? m.on_time_rate + '%' : '—' },
      {
        label: '平均迟到',
        value: m.avg_delay_minutes === null || m.avg_delay_minutes === undefined ? '—' : m.avg_delay_minutes + ' 分钟'
      },
      { label: '最常迟到', value: lateHours || '—' }
    ];
    var wrap = el('div', { class: 'memory-metrics-wrap' });
    var row = el('div', { class: 'memory-metrics' });
    items.forEach(function (item) {
      row.appendChild(el('div', { class: 'memory-metric' },
        el('span', { class: 'memory-metric-label', text: item.label }),
        el('b', { class: 'memory-metric-value', text: item.value })
      ));
    });
    wrap.appendChild(row);

    var buckets = (m.delay_buckets || []).filter(function (b) { return b.count > 0; });
    if (buckets.length) {
      wrap.appendChild(el('div', {
        class: 'memory-metric-note',
        text: '近 ' + (m.window_days || 14) + ' 天实际发布：' +
          buckets.map(function (b) { return b.label + ' ' + b.count + ' 次'; }).join(' · ') +
          '。提前勾选和跨天补勾不算准时也不算迟到，不进准时率。'
      }));
    } else {
      wrap.appendChild(el('div', {
        class: 'memory-metric-note',
        text: '还没有带实际发布时间的数据：勾选时系统会记下时间，先发后补勾的可以在行菜单里「修正实际时间」。'
      }));
    }
    return wrap;
  }

  function highlights(h) {
    h = h || {};
    var groups = [
      { key: 'wins', title: '做得好', cls: 'is-good' },
      { key: 'risks', title: '问题', cls: 'is-bad' },
      { key: 'suggestions', title: '建议', cls: 'is-tip' }
    ];
    var wrap = el('div', { class: 'memory-highlights' });
    groups.forEach(function (group) {
      var items = h[group.key] || [];
      if (!items.length) return;
      var box = el('div', { class: 'memory-highlight ' + group.cls }, el('h4', { text: group.title }));
      var ul = el('ul');
      items.forEach(function (text) { ul.appendChild(el('li', { text: text })); });
      box.appendChild(ul);
      wrap.appendChild(box);
    });
    return wrap;
  }

  function statusLabel(value) {
    if (value === 'paused') return '已暂停';
    if (value === 'archived') return '已归档';
    return value || '';
  }

  // ------------------------------------------------------------ 备注自动保存

  function setStatus(id, text, isError) {
    status[id] = { text: text, error: !!isError };
    var node = statusNodes[id];
    if (node) {
      node.textContent = text;
      node.classList.toggle('is-error', !!isError);
    }
  }

  function scheduleSave(memory, textarea) {
    var id = memory.account_id;
    setStatus(id, '还没保存…', false);
    if (timers[id]) clearTimeout(timers[id]);
    timers[id] = setTimeout(function () {
      timers[id] = null;
      // 输入框可能已经被重绘过，优先用当前输入框的值，没有就用内存里的草稿
      var live = textareas[id];
      saveNotes(memory, live ? live.value : (memory.manual_notes || ''));
    }, 900);
  }

  /** 页面重绘前把输入框里还没保存的字记回内存，否则一 render 就被旧值盖掉了。 */
  function captureDrafts() {
    Object.keys(textareas).forEach(function (key) {
      var id = Number(key);
      var textarea = textareas[key];
      var memory = findMemory(id);
      if (!memory || !textarea) return;
      var value = textarea.value;
      if (value !== (memory.manual_notes || '')) {
        memory.manual_notes = value;
        memory._dirty = true;
      }
    });
  }

  /** 把还没保存的备注立刻存掉（重新分析、刷新、切页面前调用）。 */
  function flush(accountId) {
    if (!timers[accountId]) return Promise.resolve();
    clearTimeout(timers[accountId]);
    timers[accountId] = null;
    var memory = findMemory(accountId);
    if (!memory) return Promise.resolve();
    var textarea = textareas[accountId];
    var value = textarea ? textarea.value : (memory.manual_notes || '');
    return saveNotes(memory, value);
  }

  function flushAll() {
    var ids = Object.keys(timers).filter(function (key) { return !!timers[key]; });
    if (!ids.length) return Promise.resolve();
    return Promise.all(ids.map(function (key) { return flush(Number(key)); }));
  }

  async function saveNotes(memory, value) {
    var id = memory.account_id;
    busy[id] = 'save';
    setStatus(id, '保存中…', false);
    try {
      var res = await App.api('PATCH', '/api/memories/' + id, {
        manual_notes: value,
        version: memory.version
      });
      memory.version = res.memory.version;
      memory.manual_notes = res.memory.manual_notes;
      memory.updated_at = res.memory.updated_at;
      busy[id] = null;
      setStatus(id, '已保存', false);
      if (footNodes[id]) {
        footNodes[id].textContent = memory.version ? '记忆版本 v' + memory.version : '';
      }
    } catch (err) {
      busy[id] = null;
      if (err.status === 409) {
        setStatus(id, '这条记忆在别处改过了，正在重新加载…', true);
        load();
        return;
      }
      setStatus(id, '保存失败：' + (err.message || '未知错误'), true);
    }
  }

  function findMemory(accountId) {
    for (var i = 0; i < memories.length; i++) {
      if (memories[i].account_id === accountId) return memories[i];
    }
    return null;
  }

  function replaceMemory(memory) {
    if (!memory) return;
    for (var i = 0; i < memories.length; i++) {
      if (memories[i].account_id === memory.account_id) {
        memories[i] = memory;
        return;
      }
    }
    memories.push(memory);
  }

  // ------------------------------------------------------------ AI 分析

  async function analyze(accountId) {
    await flush(accountId);
    busy[accountId] = 'analyze';
    render();
    try {
      var res = await App.api('POST', '/api/memories/' + accountId + '/analyze');
      replaceMemory(res.memory);
      App.toast('AI 已重新分析这个账号');
    } catch (err) {
      App.toast(err.message || '分析失败', 'error');
    } finally {
      busy[accountId] = null;
      render();
    }
  }

  async function bulkAnalyze() {
    await flushAll();
    bulkBusy = true;
    render();
    try {
      var res = await App.api('POST', '/api/memories/auto-analyze', { limit: 5 });
      var count = (res.analyzed || []).length;
      App.toast(count ? '已补齐 ' + count + ' 个账号的记忆' : '所有账号的记忆都是新的，不用补');
      await load();
    } catch (err) {
      App.toast(err.message || '补记忆失败', 'error');
    } finally {
      bulkBusy = false;
      render();
    }
  }

  App.views.memory = {
    load: load,
    render: render
  };
})();
