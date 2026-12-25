/* 排期本 · 系统设置里的 AI 区：模型管理 + Token 消耗 */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;

  var TYPES = [
    { value: 'openai', label: 'OpenAI' },
    { value: 'anthropic', label: 'Anthropic' },
    { value: 'custom', label: '自定义' }
  ];
  var PROTOCOLS = [
    { value: 'openai', label: 'OpenAI（v1/chat/completions）' },
    { value: 'anthropic', label: 'Anthropic Messages（v1/messages）' },
    { value: 'chat_completions', label: 'Chat Completions（不补 /v1）' },
    { value: 'responses', label: 'Responses（v1/responses）' }
  ];
  var EFFORTS = [
    { value: 'low', label: '低' },
    { value: 'medium', label: '中' },
    { value: 'high', label: '高' }
  ];

  var root = null;
  var channels = [];
  var usage = null;
  var loading = false;
  var loadError = null;

  // ------------------------------------------------------------ 加载

  function build() {
    root = el('div', { class: 'ai-settings' });
    refresh();
    return root;
  }

  async function refresh() {
    if (!root) return;
    loading = true;
    render();
    try {
      var results = await Promise.all([
        App.api('GET', '/api/ai/channels'),
        App.api('GET', '/api/ai/usage')
      ]);
      channels = results[0].channels || [];
      usage = results[1];
      loadError = null;
    } catch (err) {
      loadError = err.message || '加载失败';
    } finally {
      loading = false;
      render();
    }
  }

  function render() {
    if (!root) return;
    App.clear(root);
    root.appendChild(el('div', { class: 'section-head' },
      el('h2', { text: 'AI 设置' }),
      el('span', { class: 'spacer' }),
      el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: loading ? '加载中…' : '刷新',
        disabled: loading,
        onClick: refresh
      })
    ));
    if (loadError) {
      root.appendChild(el('div', { class: 'notice notice-error', text: loadError }));
    }
    root.appendChild(modelsCard());
    root.appendChild(usageCard());
  }

  // ------------------------------------------------------------ 模型管理

  function modelsCard() {
    var card = el('section', { class: 'card settings-card ai-models' },
      el('div', { class: 'card-head' },
        el('h3', { text: '模型管理' }),
        el('span', { class: 'spacer' }),
        el('button', {
          type: 'button',
          class: 'btn btn-primary btn-sm',
          text: '新增通道',
          onClick: function () { openChannelModal(null); }
        })
      ),
      el('div', { class: 'field-hint', text: '可以同时配多个通道，带星标的那条优先用来生成提醒、复盘和账号记忆。API Key 只存在服务器上，页面只显示掩码。' })
    );

    if (!channels.length) {
      card.appendChild(el('div', { class: 'empty' },
        el('h3', { text: '还没有模型通道' }),
        el('p', { text: '把大模型的接口地址和 Key 填进来，系统就能生成每日提醒、周报复盘和账号记忆。' }),
        el('button', {
          type: 'button',
          class: 'btn btn-primary btn-sm',
          text: '新增通道',
          onClick: function () { openChannelModal(null); }
        })
      ));
      return card;
    }

    var list = el('div', { class: 'model-list' });
    channels.forEach(function (channel) {
      list.appendChild(modelRow(channel));
    });
    card.appendChild(list);
    return card;
  }

  function modelRow(channel) {
    var sub = [labelOf(TYPES, channel.type), labelOf(PROTOCOLS, channel.protocol), channel.model]
      .filter(Boolean).join(' · ');
    var detail = [
      '温度 ' + channel.temperature,
      'Top P ' + channel.top_p,
      channel.thinking ? '深度思考 ' + labelOf(EFFORTS, channel.thinking_effort) : null,
      channel.max_tokens ? 'Max ' + channel.max_tokens : null
    ].filter(Boolean).join(' · ');

    var test;
    if (channel.last_test_at) {
      test = el('div', {
        class: 'model-test ' + (channel.last_test_ok ? 'is-ok' : 'is-bad'),
        text: (channel.last_test_ok ? '连通正常' : '连不上') + ' · ' + String(channel.last_test_at).slice(5, 16) +
          (channel.last_test_ok ? '' : ' · ' + (channel.last_test_message || ''))
      });
    } else {
      test = el('div', { class: 'model-test', text: '还没测过连通性' });
    }

    return el('div', {
      class: 'model-row' + (channel.is_default ? ' is-default' : '') + (channel.enabled ? '' : ' is-off')
    },
      el('button', {
        type: 'button',
        class: 'model-star' + (channel.is_default ? ' is-on' : ''),
        title: channel.is_default ? '默认通道' : '设为默认通道',
        text: channel.is_default ? '★' : '☆',
        onClick: function () { setDefault(channel); }
      }),
      el('div', { class: 'model-main' },
        el('div', { class: 'model-name' },
          el('span', { text: channel.name }),
          channel.is_default ? el('span', { class: 'badge badge-today', text: '默认' }) : null,
          channel.enabled ? null : el('span', { class: 'badge badge-muted', text: '已停用' })
        ),
        el('div', { class: 'model-sub', text: sub }),
        el('div', { class: 'model-sub', text: detail }),
        test
      ),
      el('div', { class: 'model-actions' },
        el('button', { type: 'button', class: 'btn btn-sm', text: '测试', onClick: function () { quickTest(channel); } }),
        el('button', { type: 'button', class: 'btn btn-sm', text: '编辑', onClick: function () { openChannelModal(channel); } }),
        el('button', { type: 'button', class: 'btn btn-danger btn-sm', text: '删除', onClick: function () { removeChannel(channel); } })
      )
    );
  }

  async function quickTest(channel) {
    var node = App.toast('正在测试「' + channel.name + '」…', null, { duration: 60000 });
    try {
      var res = await App.api('POST', '/api/ai/channels/test', { channel_id: channel.id });
      node.remove();
      if (res.ok) {
        App.toast('「' + channel.name + '」连通正常' + (res.duration_ms ? '（' + res.duration_ms + ' 毫秒）' : ''));
      } else {
        App.toast('「' + channel.name + '」连不上：' + (res.message || '未知错误'), 'error');
      }
      await refresh();
    } catch (err) {
      node.remove();
      App.toast(err.message || '测试失败', 'error');
    }
  }

  async function setDefault(channel) {
    if (channel.is_default) return;
    try {
      await App.api('POST', '/api/ai/channels/' + channel.id + '/default');
      App.toast('已把「' + channel.name + '」设为默认通道');
      await refresh();
      if (App.ai) App.ai.invalidate();
    } catch (err) {
      App.toast(err.message || '设置失败', 'error');
    }
  }

  async function removeChannel(channel) {
    var ok = await App.confirm('确定删除通道「' + channel.name + '」吗？以前用它生成的内容还在，但以后不会再调用它。', {
      danger: true,
      confirmText: '删除'
    });
    if (!ok) return;
    try {
      await App.api('DELETE', '/api/ai/channels/' + channel.id);
      App.toast('通道已删除');
      await refresh();
      if (App.ai) App.ai.invalidate();
    } catch (err) {
      App.toast(err.message || '删除失败', 'error');
    }
  }

  // ------------------------------------------------------------ 通道弹层

  function openChannelModal(channel) {
    var isNew = !channel;
    var f = {};
    f.name = el('input', { type: 'text', value: isNew ? '' : channel.name, placeholder: '例如：中国电信' });
    f.type = select(TYPES, isNew ? 'openai' : channel.type);
    f.protocol = select(PROTOCOLS, isNew ? 'openai' : channel.protocol);
    f.base_url = el('input', {
      type: 'text',
      value: isNew ? '' : channel.base_url,
      placeholder: 'https://api.xxx.com/v1'
    });
    f.api_key = el('input', {
      type: 'password',
      value: '',
      placeholder: isNew ? 'sk-…' : '留空表示保留原来的 Key（' + (channel.api_key_masked || '未设置') + '）'
    });
    f.model = el('input', { type: 'text', value: isNew ? '' : channel.model, placeholder: '模型名称，例如 xing4.1-preview' });
    f.max_tokens = el('input', { type: 'number', min: '0', step: '1', value: isNew ? 4096 : channel.max_tokens });
    f.max_output_tokens = el('input', { type: 'number', min: '0', step: '1', value: isNew ? 0 : channel.max_output_tokens });
    f.context_window = el('input', { type: 'number', min: '0', step: '1', value: isNew ? 0 : channel.context_window });
    f.temperature = el('input', { type: 'number', min: '0', max: '2', step: '0.1', value: isNew ? 0.7 : channel.temperature });
    f.top_p = el('input', { type: 'number', min: '0', max: '1', step: '0.01', value: isNew ? 1 : channel.top_p });
    f.thinking = switchInput(isNew ? false : channel.thinking);
    f.thinking_effort = select(EFFORTS, isNew ? 'medium' : channel.thinking_effort);
    f.enabled = switchInput(isNew ? true : channel.enabled);

    var modelBox = el('div', { class: 'model-picker' });
    var resultBox = el('div', { class: 'model-result' });

    var body = el('div', { class: 'form' },
      field('通道名称', f.name),
      el('div', { class: 'field-row' }, field('类型', f.type), field('调用协议', f.protocol)),
      field('API 地址（Base URL）', f.base_url, '填到 /v1 就行；也可以把完整的接口地址直接粘进来。'),
      field('API Key', f.api_key, isNew ? '只存在服务器上，保存后页面只显示掩码。' : '留空表示保留原来的 Key。'),
      field('模型', f.model),
      el('div', { class: 'field-row' },
        el('button', {
          type: 'button',
          class: 'btn btn-sm',
          text: '获取模型列表',
          onClick: function () { fetchModels(f, isNew ? null : channel, modelBox); }
        }),
        el('button', {
          type: 'button',
          class: 'btn btn-sm',
          text: '测试连通性',
          onClick: function () { testDraft(f, isNew ? null : channel, resultBox, modelBox); }
        })
      ),
      modelBox,
      resultBox,
      el('div', { class: 'field-row' },
        field('Max Tokens', f.max_tokens),
        field('Max Output Tokens', f.max_output_tokens),
        field('上下文窗口', f.context_window)
      ),
      el('div', { class: 'field-row' },
        field('温度', f.temperature, '0 到 2，越大越发散'),
        field('Top P', f.top_p, '0 到 1，一般保持 1')
      ),
      el('div', { class: 'field-row' },
        switchField('深度思考', f.thinking, '开启后会带上思考强度参数'),
        field('思考强度', f.thinking_effort)
      ),
      switchField('启用这个通道', f.enabled, '停用后不会被用来生成内容')
    );

    var modal = App.modal({
      title: isNew ? '新增模型通道' : '编辑模型通道',
      wide: true,
      body: body,
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        { label: '保存', class: 'btn-primary', onClick: function (m) { save(m); } }
      ]
    });

    async function save(m) {
      var payload = collect(f);
      if (!payload.name) {
        App.toast('请填写通道名称', 'error');
        return;
      }
      if (!payload.base_url) {
        App.toast('请填写 API 地址', 'error');
        return;
      }
      if (!payload.model) {
        App.toast('请填写模型名称', 'error');
        return;
      }
      m.setBusy(true);
      try {
        if (isNew) {
          await App.api('POST', '/api/ai/channels', payload);
        } else {
          await App.api('PATCH', '/api/ai/channels/' + channel.id, payload);
        }
        m.close();
        App.toast(isNew ? '通道已添加' : '通道已保存');
        await refresh();
        if (App.ai) App.ai.invalidate();
      } catch (err) {
        m.setBusy(false);
        App.toast(err.message || '保存失败', 'error');
      }
    }
  }

  /** 把模型列表渲染成可点的 chip，点一下就填进「模型」输入框。 */
  function renderModelChips(f, box, models) {
    App.clear(box);
    if (!models.length) {
      box.appendChild(el('div', { class: 'muted', text: '接口没返回模型列表，手动填一个。' }));
      return;
    }
    var wrap = el('div', { class: 'model-chips' });
    models.forEach(function (id) {
      wrap.appendChild(el('button', {
        type: 'button',
        class: 'chip',
        text: id,
        onClick: function () { f.model.value = id; }
      }));
    });
    box.appendChild(el('div', { class: 'field-hint', text: '点一下就填进「模型」：' }));
    box.appendChild(wrap);
  }

  async function fetchModels(f, channel, box) {
    App.clear(box);
    box.appendChild(el('div', { class: 'muted', text: '正在获取模型列表…' }));
    try {
      var body = collect(f);
      if (channel) body.channel_id = channel.id;
      var res = await App.api('POST', '/api/ai/channels/models', body);
      renderModelChips(f, box, res.models || []);
    } catch (err) {
      App.clear(box);
      box.appendChild(el('div', { class: 'notice notice-error', text: err.message || '获取失败' }));
    }
  }

  async function testDraft(f, channel, box, modelBox) {
    App.clear(box);
    box.appendChild(el('div', { class: 'muted', text: '正在测试连通性…' }));
    try {
      var body = collect(f);
      if (channel) body.channel_id = channel.id;
      var res = await App.api('POST', '/api/ai/channels/test', body);
      App.clear(box);
      if (res.mode === 'models') {
        // 没填模型名称：后端改用模型列表接口验了地址和 Key
        var list = res.models || [];
        if (modelBox && list.length) renderModelChips(f, modelBox, list);
        box.appendChild(el('div', {
          class: 'notice ' + (res.ok ? 'notice-ok' : 'notice-error'),
          text: res.ok
            ? '地址和 Key 通了，拿到 ' + list.length + ' 个模型。先在上面点一个模型，再点一次「测试连通性」。'
            : (res.message || '连不上')
        }));
        return;
      }
      if (res.ok) {
        box.appendChild(el('div', {
          class: 'notice notice-ok',
          text: '连通正常' + (res.duration_ms ? '（' + res.duration_ms + ' 毫秒）' : '') +
            (res.sample ? '，模型回了：' + res.sample : '')
        }));
      } else {
        box.appendChild(el('div', { class: 'notice notice-error', text: '连不上：' + (res.message || '未知错误') }));
      }
      if (channel) refresh();
    } catch (err) {
      App.clear(box);
      box.appendChild(el('div', { class: 'notice notice-error', text: err.message || '测试失败' }));
    }
  }

  // ------------------------------------------------------------ Token 消耗

  function usageCard() {
    var card = el('section', { class: 'card settings-card ai-usage' }, el('h3', { text: 'Token 消耗' }));
    if (!usage) {
      card.appendChild(el('div', { class: 'muted', text: loading ? '加载中…' : '还没有数据' }));
      return card;
    }

    card.appendChild(el('div', { class: 'usage-tiles' },
      tile('今日', usage.today),
      tile('近 7 天', usage.week),
      tile('累计', usage.total)
    ));
    card.appendChild(bars(usage.days || []));

    var groups = el('div', { class: 'usage-groups' },
      rowList('按场景', usage.by_scene || [], 'label'),
      rowList('按通道', usage.by_channel || [], 'channel_name')
    );
    card.appendChild(groups);
    card.appendChild(recentTable(usage.recent || []));
    return card;
  }

  function tile(label, summary) {
    summary = summary || {};
    return el('div', { class: 'usage-tile' },
      el('div', { class: 'usage-tile-label', text: label }),
      el('div', { class: 'usage-tile-value', text: fmtNum(summary.total || 0) }),
      el('div', {
        class: 'usage-tile-sub',
        text: (summary.calls || 0) + ' 次调用' + (summary.failed ? '，' + summary.failed + ' 次失败' : '')
      })
    );
  }

  function bars(days) {
    var max = days.reduce(function (m, d) { return Math.max(m, d.total || 0); }, 0) || 1;
    var wrap = el('div', { class: 'usage-bars' });
    days.forEach(function (day) {
      var value = day.total || 0;
      var height = Math.round((value / max) * 100);
      wrap.appendChild(el('div', {
        class: 'usage-bar',
        title: day.date + '：' + fmtNum(value) + ' Token，' + (day.calls || 0) + ' 次调用'
      },
        el('div', { class: 'usage-bar-track' },
          el('div', { class: 'usage-bar-fill', style: 'height:' + (value ? Math.max(height, 4) : 0) + '%' })
        ),
        el('div', { class: 'usage-bar-label', text: String(day.date).slice(5) })
      ));
    });
    return el('div', { class: 'usage-bars-wrap' },
      el('div', { class: 'field-hint', text: '最近 14 天（按北京时间）' }),
      wrap
    );
  }

  function rowList(title, rows, nameKey) {
    var wrap = el('div', { class: 'usage-group' }, el('h4', { text: title }));
    if (!rows.length) {
      wrap.appendChild(el('div', { class: 'muted', text: '暂无' }));
      return wrap;
    }
    rows.forEach(function (row) {
      wrap.appendChild(el('div', { class: 'kv' },
        el('span', { text: row[nameKey] || '—' }),
        el('span', { text: (row.calls || 0) + ' 次 · ' + fmtNum(row.total || 0) + ' Token' })
      ));
    });
    return wrap;
  }

  function recentTable(rows) {
    var wrap = el('div', { class: 'usage-recent' }, el('h4', { text: '最近调用' }));
    if (!rows.length) {
      wrap.appendChild(el('div', { class: 'muted', text: '暂无' }));
      return wrap;
    }
    var table = el('div', { class: 'usage-table' });
    rows.slice(0, 12).forEach(function (row) {
      var item = el('div', { class: 'usage-row' + (row.ok ? '' : ' is-bad') },
        el('span', { class: 'usage-cell time', text: String(row.created_at || '').slice(5, 16) }),
        el('span', { class: 'usage-cell scene', text: row.scene_label || row.scene }),
        el('span', { class: 'usage-cell chan', text: (row.channel_name || '—') + (row.model ? ' / ' + row.model : '') }),
        el('span', { class: 'usage-cell tokens', text: fmtNum(row.total_tokens || 0) }),
        el('span', { class: 'usage-cell ms', text: row.duration_ms ? row.duration_ms + ' 毫秒' : '' }),
        el('span', { class: 'usage-cell state', text: row.ok ? '成功' : '失败' })
      );
      if (!row.ok && row.error_message) {
        item.appendChild(el('div', { class: 'usage-error', text: row.error_message }));
      }
      table.appendChild(item);
    });
    wrap.appendChild(table);
    return wrap;
  }

  // ------------------------------------------------------------ 表单工具

  function field(label, input, hint) {
    return el('label', { class: 'field' },
      el('span', { class: 'field-label', text: label }),
      input,
      hint ? el('span', { class: 'field-hint', text: hint }) : null
    );
  }

  function select(options, value) {
    var node = el('select');
    options.forEach(function (option) {
      node.appendChild(el('option', { value: option.value, text: option.label }));
    });
    node.value = value;
    return node;
  }

  function switchInput(checked) {
    return el('input', { type: 'checkbox', class: 'switch-input', checked: !!checked });
  }

  function switchField(label, input, hint) {
    var text = el('span', { class: 'switch-text', text: input.checked ? '已开启' : '已关闭' });
    input.addEventListener('change', function () {
      text.textContent = input.checked ? '已开启' : '已关闭';
    });
    return el('label', { class: 'field' },
      el('span', { class: 'field-label', text: label }),
      el('span', { class: 'switch' }, input, el('span', { class: 'switch-slider' }), text),
      hint ? el('span', { class: 'field-hint', text: hint }) : null
    );
  }

  function collect(f) {
    return {
      name: f.name.value.trim(),
      type: f.type.value,
      protocol: f.protocol.value,
      base_url: f.base_url.value.trim(),
      api_key: f.api_key.value.trim(),
      model: f.model.value.trim(),
      max_tokens: toInt(f.max_tokens.value, 4096),
      max_output_tokens: toInt(f.max_output_tokens.value, 0),
      context_window: toInt(f.context_window.value, 0),
      temperature: toFloat(f.temperature.value, 0.7),
      top_p: toFloat(f.top_p.value, 1),
      thinking: f.thinking.checked,
      thinking_effort: f.thinking_effort.value,
      enabled: f.enabled.checked
    };
  }

  function toInt(value, fallback) {
    var n = parseInt(value, 10);
    return isNaN(n) ? fallback : n;
  }

  function toFloat(value, fallback) {
    var n = parseFloat(value);
    return isNaN(n) ? fallback : n;
  }

  function labelOf(options, value) {
    for (var i = 0; i < options.length; i++) {
      if (options[i].value === value) return options[i].label;
    }
    return value || '';
  }

  function fmtNum(n) {
    return Number(n || 0).toLocaleString('zh-CN');
  }

  App.aiSettings = { build: build, refresh: refresh };
})();
