/* 排期本 · AI 提醒卡片、周报复盘、排期建议一键应用 */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;

  var FIELD_LABELS = { count: '每天条数', start: '开始时间', end: '结束时间' };

  var state = {
    date: null,
    data: null,
    loading: false,
    error: null,
    fetchedAt: 0,
    panel: 'reminders',
    collapsed: false,
    applied: {},
    savedTopics: {},
    applying: null,
    slot: null,
    autoAnalyzed: false
  };

  try {
    state.collapsed = window.localStorage.getItem('pqb.ai.collapsed') === '1';
  } catch (err) {
    // 忽略本地存储异常
  }

  // ------------------------------------------------------------ 小工具

  function fmtTime(beijing) {
    if (!beijing) return '';
    var parts = String(beijing).split(' ');
    return parts.length > 1 ? parts[1].slice(0, 5) : String(beijing);
  }

  function remainingSeconds() {
    var d = state.data;
    if (!d) return 0;
    var base = Number(d.refresh_in_seconds || 0);
    var elapsed = Math.floor((Date.now() - state.fetchedAt) / 1000);
    return Math.max(0, base - elapsed);
  }

  function refreshHint() {
    var left = remainingSeconds();
    if (left <= 0) return '马上自动刷新';
    var h = Math.floor(left / 3600);
    var m = Math.floor((left % 3600) / 60);
    if (h > 0) return h + ' 小时' + (m > 0 ? m + ' 分' : '') + '后自动刷新';
    if (m > 0) return m + ' 分钟后自动刷新';
    return '不到 1 分钟后自动刷新';
  }

  /** 把「多久之前生成的」说成人话。 */
  function ageText(d) {
    var sec = Number(d && d.age_seconds);
    if (!isFinite(sec) || sec < 0) return '';
    if (sec < 60) return '刚刚';
    var min = Math.floor(sec / 60);
    if (min < 60) return min + ' 分钟前';
    var hour = Math.floor(min / 60);
    if (hour < 24) return hour + ' 小时前';
    return Math.floor(hour / 24) + ' 天前';
  }

  /** 模型偶尔会给出没法执行的建议（比如把条数写成 0）。这种按钮直接灰掉并说明原因。 */
  function adviceBlockReason(advice) {
    if (!advice || !advice.account_id) return '这条建议没指明账号';
    var v = advice.suggested;
    if (advice.field === 'count') {
      var n = Number(v);
      if (!isFinite(n) || Math.floor(n) !== n || n < 1) return '这条建议的条数不可用';
      if (n > 100) return '条数超过上限 100';
      return '';
    }
    if (advice.field === 'start' || advice.field === 'end') {
      if (!/^\d{1,2}:\d{2}$/.test(String(v || ''))) return '这条建议的时间格式不对';
      return '';
    }
    return '系统不认识这类建议';
  }

  function mondayOf(dateStr) {
    return App.addDays(dateStr, -(App.weekdayOf(dateStr) - 1));
  }

  function panelCounts(payload) {
    return {
      reminders: (payload.reminders || []).length,
      advices: (payload.advices || []).length,
      topics: (payload.topics || []).length
    };
  }

  function pickPanel(payload) {
    var counts = panelCounts(payload);
    if (counts[state.panel] > 0) return;
    var order = ['reminders', 'advices', 'topics'];
    for (var i = 0; i < order.length; i++) {
      if (counts[order[i]] > 0) {
        state.panel = order[i];
        return;
      }
    }
  }

  // ------------------------------------------------------------ 拉取

  async function ensure(date, options) {
    options = options || {};
    if (!date || state.loading) return;

    if (state.date !== date) {
      state.date = date;
      state.data = null;
      state.error = null;
      state.applied = {};
      state.savedTopics = {};
    }

    var d = state.data;
    if (d && !options.force) {
      // 没配通道、还没有账号：这两种状态不自动重试
      if (d.status === 'unconfigured' || d.status === 'empty') return;
      // 缓存没到期：服务端也是 3 小时才重新生成
      if (remainingSeconds() > 0) return;
    }

    state.loading = true;
    render();
    try {
      var path = '/api/ai/reminder?date=' + encodeURIComponent(date) + (options.force ? '&force=1' : '');
      state.data = await App.api('GET', path);
      state.error = null;
      state.fetchedAt = Date.now();
      if (state.data && state.data.payload) pickPanel(state.data.payload);
      // 刚生成过提醒，顺手给还没分析过的账号补记忆（后台跑，不等它）
      if (state.data && state.data.status === 'ok' && state.data.cached === false) autoAnalyze();
    } catch (err) {
      state.error = err.message || 'AI 提醒加载失败';
    } finally {
      state.loading = false;
      render();
    }
  }

  function autoAnalyze() {
    if (state.autoAnalyzed) return;
    // 补记忆要管理员权限（接口层也会拦），成员就别发这个请求了，省得控制台报错
    if (App.state.user && App.state.user.role === 'member') return;
    state.autoAnalyzed = true;
    App.api('POST', '/api/memories/auto-analyze', { limit: 2 }).catch(function () {
      // 补记忆失败不影响提醒展示
    });
  }

  // ------------------------------------------------------------ 渲染

  function render() {
    var slot = state.slot;
    if (!slot) return;
    App.clear(slot);

    if (state.error && !state.data) {
      slot.appendChild(errorCard(state.error));
      return;
    }
    var d = state.data;
    if (!d) {
      slot.appendChild(loadingCard());
      return;
    }
    if (d.status === 'unconfigured') {
      slot.appendChild(unconfiguredCard(d));
      return;
    }
    if (d.status === 'empty') {
      slot.appendChild(emptyCard(d));
      return;
    }
    slot.appendChild(mainCard(d));
  }

  function head(d) {
    var meta = [];
    if (d.generated_at) {
      var age = ageText(d);
      meta.push(fmtTime(d.generated_at) + ' 生成' + (age ? '（' + age + '）' : ''));
    }
    if (d.status === 'error') {
      meta.push('生成失败');
    } else if (d.status === 'ok' || d.status === 'raw') {
      meta.push(refreshHint());
    }
    return el('div', { class: 'ai-head' },
      el('span', { class: 'ai-badge', text: 'AI 提醒' }),
      el('span', { class: 'ai-meta', text: meta.join(' · ') }),
      el('span', { class: 'spacer' }),
      el('button', {
        type: 'button',
        class: 'btn btn-ghost btn-sm',
        text: '周报复盘',
        onClick: function () { openWeekly(); }
      }),
      el('button', {
        type: 'button',
        class: 'btn btn-ghost btn-sm',
        text: state.loading ? '生成中…' : '刷新',
        disabled: state.loading,
        onClick: function () { ensure(state.date, { force: true }); }
      }),
      el('button', {
        type: 'button',
        class: 'btn btn-ghost btn-sm',
        text: state.collapsed ? '展开' : '收起',
        onClick: function () {
          state.collapsed = !state.collapsed;
          try {
            window.localStorage.setItem('pqb.ai.collapsed', state.collapsed ? '1' : '0');
          } catch (err) {
            // 忽略
          }
          render();
        }
      })
    );
  }

  function loadingCard() {
    return el('section', { class: 'card ai-card is-loading' },
      el('div', { class: 'ai-head' },
        el('span', { class: 'ai-badge', text: 'AI 提醒' }),
        el('span', { class: 'ai-meta', text: state.loading ? '正在生成今天的提醒…' : ' ' })
      )
    );
  }

  function errorCard(message) {
    return el('section', { class: 'card ai-card is-error' },
      el('div', { class: 'ai-head' },
        el('span', { class: 'ai-badge', text: 'AI 提醒' }),
        el('span', { class: 'ai-meta', text: '没拿到提醒' })
      ),
      el('div', { class: 'ai-body' },
        el('div', { class: 'notice notice-error' },
          el('span', { text: message }),
          el('button', {
            type: 'button',
            class: 'btn btn-sm',
            text: '重试',
            onClick: function () { ensure(state.date, { force: true }); }
          })
        )
      )
    );
  }

  function unconfiguredCard(d) {
    return el('section', { class: 'card ai-card' },
      el('div', { class: 'ai-head' },
        el('span', { class: 'ai-badge', text: 'AI 提醒' }),
        el('span', { class: 'ai-meta', text: '还没接大模型' })
      ),
      el('div', { class: 'ai-body' },
        el('div', { class: 'ai-empty' },
          el('p', { text: d.message || '还没有可用的模型通道' }),
          el('button', {
            type: 'button',
            class: 'btn btn-primary btn-sm',
            text: '去设置里添加通道',
            onClick: function () { if (App.switchTab) App.switchTab('settings'); }
          })
        )
      )
    );
  }

  function emptyCard(d) {
    return el('section', { class: 'card ai-card' },
      el('div', { class: 'ai-head' },
        el('span', { class: 'ai-badge', text: 'AI 提醒' }),
        el('span', { class: 'ai-meta', text: '暂无内容' })
      ),
      el('div', { class: 'ai-body' }, el('div', { class: 'ai-empty' }, el('p', { text: d.message || '今天没有可提醒的内容' })))
    );
  }

  function mainCard(d) {
    var p = d.payload || {};
    var card = el('section', { class: 'card ai-card' + (d.status === 'error' ? ' is-error' : '') });
    card.appendChild(head(d));
    if (state.collapsed) return card;

    var body = el('div', { class: 'ai-body' });
    if (d.stale) {
      body.appendChild(el('div', { class: 'notice notice-warn' },
        el('span', { text: '排期在生成之后改过（' + (ageText(d) || '刚才') + '），下面这些可能对不上了。' }),
        el('button', {
          type: 'button',
          class: 'btn btn-sm',
          text: state.loading ? '生成中…' : '按现在的数据重新生成',
          disabled: state.loading,
          onClick: function () { ensure(state.date, { force: true }); }
        })
      ));
    }
    if (d.status === 'error') {
      body.appendChild(el('div', { class: 'notice notice-error' },
        el('span', { text: '这次没生成成功：' + (d.error_message || '未知错误') }),
        el('button', {
          type: 'button',
          class: 'btn btn-sm',
          text: '重试',
          disabled: state.loading,
          onClick: function () { ensure(state.date, { force: true }); }
        })
      ));
      if (d.payload) {
        body.appendChild(el('div', { class: 'ai-stale', text: '下面是上一次生成的内容，可以先照着做。' }));
      }
    }

    if (d.status === 'raw') {
      body.appendChild(el('div', { class: 'notice notice-warn' },
        el('span', { text: '这次模型没按格式回答，内容解析不出来。' + (d.error_message ? '（' + d.error_message + '）' : '') }),
        el('button', {
          type: 'button',
          class: 'btn btn-sm',
          text: state.loading ? '生成中…' : '重试',
          disabled: state.loading,
          onClick: function () { ensure(state.date, { force: true }); }
        })
      ));
      body.appendChild(el('details', { class: 'ai-raw-wrap' },
        el('summary', { text: '看看模型原话' }),
        el('div', { class: 'ai-raw' }, el('pre', { text: d.raw_text || '' }))
      ));
      card.appendChild(body);
      return card;
    }

    if (p.headline) body.appendChild(el('h3', { class: 'ai-headline', text: p.headline }));
    if (p.focus) {
      body.appendChild(el('div', { class: 'ai-focus' },
        el('span', { class: 'ai-focus-label', text: '今天先做' }),
        el('span', { text: p.focus })
      ));
    }
    body.appendChild(panelTabs(p));
    body.appendChild(panelBody(p));
    card.appendChild(body);
    return card;
  }

  function panelTabs(payload) {
    var counts = panelCounts(payload);
    var tabs = el('div', { class: 'ai-tabs' });
    [['reminders', '提醒'], ['advices', '排期建议'], ['topics', '选题灵感']].forEach(function (item) {
      var key = item[0];
      tabs.appendChild(el('button', {
        type: 'button',
        class: 'chip' + (state.panel === key ? ' is-active' : ''),
        text: item[1] + (counts[key] ? ' ' + counts[key] : ''),
        onClick: function () {
          state.panel = key;
          render();
        }
      }));
    });
    return tabs;
  }

  function accountChip(item) {
    if (!item.account_name) return null;
    if (!item.account_id) return el('span', { class: 'ai-acc', text: item.account_name });
    return el('button', {
      type: 'button',
      class: 'ai-acc is-link',
      text: item.account_name,
      title: '定位到这个账号',
      onClick: function () {
        if (App.views.day && App.views.day.focusAccount) App.views.day.focusAccount(item.account_id);
      }
    });
  }

  function panelBody(payload) {
    var wrap = el('div', { class: 'ai-panel' });

    if (state.panel === 'reminders') {
      var list = payload.reminders || [];
      if (!list.length) {
        wrap.appendChild(el('div', { class: 'muted', text: '今天没有特别要提醒的事。' }));
        return wrap;
      }
      list.forEach(function (item) {
        wrap.appendChild(el('div', { class: 'ai-item is-' + (item.level || 'normal') },
          el('span', { class: 'ai-dot' }),
          el('div', { class: 'ai-item-main' },
            accountChip(item),
            el('span', { class: 'ai-text', text: item.text })
          )
        ));
      });
      return wrap;
    }

    if (state.panel === 'advices') {
      var advices = payload.advices || [];
      if (!advices.length) {
        wrap.appendChild(el('div', { class: 'muted', text: '今天没有排期建议，规则先保持不动。' }));
        return wrap;
      }
      advices.forEach(function (advice) {
        var key = [state.date, advice.account_id, advice.field, advice.suggested].join('|');
        var applied = !!state.applied[key];
        var blocked = adviceBlockReason(advice);
        var change = (FIELD_LABELS[advice.field] || advice.field) + '：' +
          (advice.current ? advice.current + ' → ' : '') + advice.suggested;
        wrap.appendChild(el('div', { class: 'ai-advice' },
          el('div', { class: 'ai-advice-main' },
            el('div', { class: 'ai-advice-title' }, accountChip(advice), el('span', { class: 'ai-change', text: change })),
            el('div', { class: 'ai-advice-reason', text: advice.reason })
          ),
          el('button', {
            type: 'button',
            class: 'btn btn-sm' + (applied || blocked ? '' : ' btn-primary'),
            text: applied ? '已应用' : (blocked ? '不能应用' : (state.applying === key ? '应用中…' : '一键应用')),
            title: blocked || '',
            disabled: applied || state.applying === key || !!blocked,
            onClick: function () { applyAdvice(advice, key); }
          })
        ));
        if (blocked) {
          wrap.appendChild(el('div', { class: 'field-hint', text: blocked + '，先手动去账号管理里改。' }));
        }
      });
      wrap.appendChild(el('div', { class: 'field-hint', text: '应用后从明天开始生效，今天的排期不受影响。' }));
      return wrap;
    }

    var topics = payload.topics || [];
    if (!topics.length) {
      wrap.appendChild(el('div', { class: 'muted', text: '今天没有给选题灵感。' }));
      return wrap;
    }
    topics.forEach(function (topic, index) {
      var key = state.date + '|' + index;
      var saved = !!state.savedTopics[key];
      wrap.appendChild(el('div', { class: 'ai-topic' },
        el('div', { class: 'ai-topic-main' },
          el('div', { class: 'ai-topic-title', text: topic.title }),
          topic.angle ? el('div', { class: 'ai-topic-angle', text: '角度：' + topic.angle }) : null,
          topic.why ? el('div', { class: 'ai-topic-why', text: topic.why }) : null
        ),
        el('button', {
          type: 'button',
          class: 'btn btn-sm',
          text: saved ? '已存便签' : '存到便签',
          disabled: saved,
          onClick: function () { saveTopic(topic, key); }
        })
      ));
    });
    return wrap;
  }

  // ------------------------------------------------------------ 动作

  async function applyAdvice(advice, key) {
    state.applying = key;
    render();
    try {
      var res = await App.api('POST', '/api/ai/advices/apply', {
        account_id: advice.account_id,
        field: advice.field,
        value: advice.suggested
      });
      state.applied[key] = true;
      var applied = res.applied || {};
      var when = applied.effective_date || '';
      var rebuilt = applied.rebuilt_dates || [];
      var kept = applied.kept_days || 0;
      var msg = '已应用：' + (advice.account_name || '账号') + ' 的' +
        (FIELD_LABELS[advice.field] || advice.field) + '改成 ' + advice.suggested +
        (when ? '，' + App.formatDateCN(when) + '起生效' : '');
      if (rebuilt.length) {
        msg += '，已重排 ' + rebuilt.length + ' 天';
        if (kept) msg += '（另有 ' + kept + ' 天是手动排的，没动）';
      } else if (kept) {
        msg += '；已有的 ' + kept + ' 天排期没动，想改可以点「重算时间」';
      }
      App.toast(msg);
      if (App.views.day && App.views.day.load) App.views.day.load({ skipEnsure: true });
    } catch (err) {
      App.toast(err.message || '应用失败', 'error');
    } finally {
      state.applying = null;
      render();
    }
  }

  async function saveTopic(topic, key) {
    try {
      await App.api('POST', '/api/notes', {
        title: topic.title,
        body: (topic.angle ? '角度：' + topic.angle + '\n' : '') + (topic.why || ''),
        color: 'yellow',
        items: []
      });
      state.savedTopics[key] = true;
      App.toast('已存到便签');
      if (App.views.notes && App.views.notes.load) App.views.notes.load({ soft: true });
    } catch (err) {
      App.toast(err.message || '保存失败', 'error');
    }
    render();
  }

  // ------------------------------------------------------------ 周报复盘

  function openWeekly(start) {
    var body = el('div', { class: 'form' });
    App.modal({
      title: '周报复盘',
      wide: true,
      body: body,
      buttons: [{ label: '关闭', onClick: function (m) { m.close(); } }]
    });
    loadWeek(start || mondayOf(App.state.today || state.date), body);
  }

  async function loadWeek(start, body, force) {
    App.clear(body);
    body.appendChild(el('div', { class: 'muted', text: '正在生成周报…' }));
    var res;
    try {
      res = await App.api('GET', '/api/ai/weekly?start=' + encodeURIComponent(start) + (force ? '&force=1' : ''));
    } catch (err) {
      App.clear(body);
      body.appendChild(el('div', { class: 'notice notice-error' },
        el('span', { text: err.message || '周报生成失败' }),
        el('button', { type: 'button', class: 'btn btn-sm', text: '重试', onClick: function () { loadWeek(start, body); } })
      ));
      return;
    }

    App.clear(body);
    var thisWeek = mondayOf(App.state.today || start);
    var end = App.addDays(start, 6);
    body.appendChild(el('div', { class: 'ai-week-bar' },
      el('span', { class: 'ai-week-title', text: App.formatDateCN(start) + ' – ' + App.formatDateCN(end) }),
      el('span', { class: 'spacer' }),
      el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: '上一周',
        onClick: function () { loadWeek(App.addDays(start, -7), body); }
      }),
      el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: '本周',
        disabled: start === thisWeek,
        onClick: function () { loadWeek(thisWeek, body); }
      }),
      el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: '刷新',
        onClick: function () { loadWeek(start, body, true); }
      })
    ));

    if (res.status === 'unconfigured') {
      body.appendChild(el('div', { class: 'ai-empty' },
        el('p', { text: res.message || '还没有可用的模型通道' }),
        el('button', {
          type: 'button',
          class: 'btn btn-primary btn-sm',
          text: '去设置里添加通道',
          onClick: function () {
            if (App.switchTab) App.switchTab('settings');
          }
        })
      ));
      return;
    }
    if (res.status === 'empty') {
      body.appendChild(el('div', { class: 'muted', text: res.message || '这一周还没有排期记录' }));
      return;
    }
    if (res.status === 'error') {
      body.appendChild(el('div', { class: 'notice notice-error', text: '生成失败：' + (res.error_message || '未知错误') }));
      if (!res.payload) return;
      body.appendChild(el('div', { class: 'ai-stale', text: '下面是上一次生成的内容。' }));
    }
    if (res.status === 'raw') {
      body.appendChild(el('div', { class: 'notice notice-warn' },
        el('span', { text: '这次模型没按格式回答，内容解析不出来。' + (res.error_message ? '（' + res.error_message + '）' : '') }),
        el('button', { type: 'button', class: 'btn btn-sm', text: '重试', onClick: function () { loadWeek(start, body, true); } })
      ));
      body.appendChild(el('details', { class: 'ai-raw-wrap' },
        el('summary', { text: '看看模型原话' }),
        el('div', { class: 'ai-raw' }, el('pre', { text: res.raw_text || '' }))
      ));
      return;
    }
    if (res.stale) {
      body.appendChild(el('div', { class: 'notice notice-warn' },
        el('span', { text: '排期在生成之后改过（' + (ageText(res) || '刚才') + '），这份周报可能对不上了。' }),
        el('button', { type: 'button', class: 'btn btn-sm', text: '重新生成', onClick: function () { loadWeek(start, body, true); } })
      ));
    }

    var p = res.payload || {};
    if (p.headline) body.appendChild(el('h3', { class: 'ai-headline', text: p.headline }));
    if (p.summary) body.appendChild(el('p', { class: 'ai-week-summary', text: p.summary }));

    if ((p.accounts || []).length) {
      body.appendChild(el('h4', { class: 'ai-week-h', text: '各账号情况' }));
      (p.accounts || []).forEach(function (item) {
        body.appendChild(el('div', { class: 'ai-week-item' },
          accountChip(item),
          el('span', { class: 'ai-text', text: item.text })
        ));
      });
    }
    if ((p.laggards || []).length) {
      body.appendChild(el('h4', { class: 'ai-week-h', text: '掉队的' }));
      (p.laggards || []).forEach(function (item) {
        body.appendChild(el('div', { class: 'ai-week-item is-bad' },
          accountChip(item),
          el('span', { class: 'ai-text', text: item.issue })
        ));
      });
    }
    if ((p.next_week || []).length) {
      body.appendChild(el('h4', { class: 'ai-week-h', text: '下周建议' }));
      var ul = el('ul', { class: 'ai-week-list' });
      (p.next_week || []).forEach(function (text) {
        ul.appendChild(el('li', { text: text }));
      });
      body.appendChild(ul);
    }
    if (res.generated_at) {
      body.appendChild(el('div', { class: 'field-hint', text: '生成时间：' + res.generated_at + (ageText(res) ? '（' + ageText(res) + '）' : '') }));
    }
  }

  // ------------------------------------------------------------ 对外

  App.ai = {
    state: state,
    attach: function (slot) {
      state.slot = slot;
      render();
    },
    ensure: ensure,
    render: render,
    openWeekly: openWeekly,
    refreshHint: refreshHint,
    invalidate: function () {
      state.date = null;
      state.data = null;
      state.error = null;
      state.applied = {};
      state.savedTopics = {};
    },
    reset: function () {
      state.date = null;
      state.data = null;
      state.error = null;
      state.loading = false;
      state.applied = {};
      state.savedTopics = {};
      state.autoAnalyzed = false;
      if (state.slot) App.clear(state.slot);
    }
  };
})();
