/* 排期本 · 内容库：可复用的标题 + 正文 + 封面，附带「已发标记」与 AI 分析 */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;
  App.views = App.views || {};

  var PER_PAGE_OPTIONS = [15, 30, 60];
  var POLL_MS = 4000;
  var SHARE_SCALE = 2;
  var SHARE_FONT = '"PingFang SC","Microsoft YaHei","Noto Sans CJK SC","Helvetica Neue",Arial,sans-serif';
  var MAX_BATCH = 200; // 一次批量操作最多选多少条，和后端 IdList::MAX 保持一致

  var page = null;
  var els = null;
  var items = [];
  var accounts = [];
  var loading = false;
  var filters = { q: '', accountId: 'all' };
  var pager = { page: 1, perPage: 15, total: 0, totalPages: 1 };
  var queue = { ready: true, queued: 0, running: 0 };
  var queueLoaded = false;
  var lastSignature = '';
  var pollTimer = null;
  var pumping = false;
  var selected = {}; // 多选：当前页被勾中的 id；换页或换筛选条件会清空

  // ------------------------------------------------------------ 骨架

  function buildShell() {
    page = document.getElementById('page-contents');
    App.clear(page);

    els = {
      search: el('input', {
        type: 'search',
        class: 'search',
        placeholder: '搜索标题、正文、标签',
        'aria-label': '搜索内容库',
        onInput: App.debounce(function () {
          filters.q = els.search.value;
          pager.page = 1;
          clearSelection();
          load();
        }, 300)
      }),
      account: el('select', {
        class: 'input',
        'aria-label': '按账号筛选',
        onChange: function () {
          filters.accountId = els.account.value;
          pager.page = 1;
          clearSelection();
          load();
        }
      }),
      queue: el('div', { class: 'queue-hint' }),
      batch: el('div', { class: 'sel-bar', hidden: true }),
      list: el('div', { class: 'content-list' }),
      pager: el('div', { class: 'pager' })
    };

    els.selectAll = el('input', {
      type: 'checkbox',
      'aria-label': '全选本页',
      onChange: function () { toggleAll(els.selectAll.checked); }
    });
    els.pickCount = el('span', { class: 'sel-count' });

    page.appendChild(el('div', { class: 'section-head' },
      el('h2', { text: '内容库' }),
      el('span', { class: 'spacer' }),
      el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: '导入',
        onClick: function () { openImportModal(); }
      }),
      el('button', {
        type: 'button',
        class: 'btn btn-primary btn-sm',
        text: '新建内容',
        onClick: function () { openEditor(null); }
      }),
      el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: '刷新',
        onClick: function () { load(); }
      })
    ));
    page.appendChild(el('div', { class: 'field-hint', text: '内容库是给时间格挂内容用的：写一次，多个账号多个时间格都能选。挂到时间格上是复制一份，改内容库不会动已经挂好的内容。' }));
    page.appendChild(el('div', { class: 'toolbar' },
      els.search,
      els.account,
      el('span', { class: 'spacer' }),
      el('label', { class: 'sel-all' }, els.selectAll, el('span', { text: '全选本页' }), els.pickCount)
    ));
    page.appendChild(els.queue);
    page.appendChild(els.batch);
    page.appendChild(els.list);
    page.appendChild(els.pager);
  }

  // ------------------------------------------------------------ 加载

  async function load(opts) {
    opts = opts || {};
    if (!page) buildShell();
    if (!opts.quiet) {
      loading = true;
      renderList();
    }

    var changed = true;
    try {
      if (!accounts.length) {
        var acc = await App.api('GET', '/api/accounts');
        accounts = acc.accounts || [];
        renderAccountOptions();
      }
      var qs = ['page=' + pager.page, 'per_page=' + pager.perPage];
      if (filters.q.trim()) qs.push('q=' + encodeURIComponent(filters.q.trim()));
      if (filters.accountId && filters.accountId !== 'all') {
        qs.push('account_id=' + encodeURIComponent(filters.accountId));
      }
      var res = await App.api('GET', '/api/contents?' + qs.join('&'));
      items = res.contents || [];
      pager.total = typeof res.total === 'number' ? res.total : items.length;
      pager.totalPages = res.total_pages || 1;
      pager.page = res.page || pager.page;

      var sig = signatureOf(items);
      changed = sig !== lastSignature;
      lastSignature = sig;

      if (!queueLoaded) {
        queueLoaded = true;
        await refreshQueue();
      }
    } catch (err) {
      if (!opts.quiet) App.toast(err.message || '内容库加载失败', 'error');
      items = [];
      lastSignature = '';
      changed = true;
    }

    loading = false;
    if (changed || !opts.quiet) {
      renderList();
    }
    renderPager();
    renderQueue();
    if (pendingCount() > 0) ensurePolling();
  }

  function signatureOf(list) {
    return (list || []).map(function (item) {
      return [
        item.id, item.analysis_status, item.analysis_score, item.analysis_heat,
        item.published ? 1 : 0, item.updated_at, item.title, item.body, item.tags, item.account_id
      ].join(',');
    }).join('|');
  }

  function pendingCount() {
    return (queue.queued || 0) + (queue.running || 0);
  }

  async function refreshQueue() {
    try {
      var res = await App.api('GET', '/api/contents/analysis/queue');
      if (res && res.queue) queue = res.queue;
    } catch (err) {
      // 拿不到就按当前列表推断，不打扰用户
    }
  }

  // ------------------------------------------------------------ 后台排队轮询

  function ensurePolling() {
    if (pollTimer) return;
    pollTimer = setInterval(pollTick, POLL_MS);
  }

  function stopPolling() {
    if (!pollTimer) return;
    clearInterval(pollTimer);
    pollTimer = null;
  }

  async function pollTick() {
    if (!page || pumping || document.hidden) return;
    if (!pendingCount()) {
      stopPolling();
      return;
    }
    pumping = true;
    try {
      // 先把任务发出去，再刷一次列表：这样卡片上能马上看到「分析中」
      var running = App.api('POST', '/api/contents/analysis/pump', { limit: 1 });
      await load({ quiet: true });
      var res = await running;
      if (res && res.queue) queue = res.queue;
    } catch (err) {
      // 页面关着或者网络抖了一下：安静跳过，下一轮再试
    } finally {
      pumping = false;
    }
    await load({ quiet: true });
    if (!pendingCount()) stopPolling();
  }

  // ------------------------------------------------------------ 渲染

  function renderAccountOptions() {
    if (!els) return;
    App.clear(els.account);
    els.account.appendChild(el('option', { value: 'all', text: '全部账号' }));
    els.account.appendChild(el('option', { value: 'general', text: '只看通用' }));
    accounts.forEach(function (account) {
      if (account.status === 'archived') return;
      els.account.appendChild(el('option', { value: String(account.id), text: account.name }));
    });
    els.account.value = filters.accountId;
  }

  function renderList() {
    if (!page || !els) return;
    App.clear(els.list);
    pruneSelection();
    renderCards();
    renderBatch();
  }

  function renderCards() {
    if (loading) {
      els.list.appendChild(el('div', { class: 'empty' }, el('p', { text: '加载中…' })));
      return;
    }
    if (!items.length) {
      var filtered = filters.q || filters.accountId !== 'all';
      els.list.appendChild(el('div', { class: 'empty' },
        el('h3', { text: filtered ? '没有符合条件的内容' : '内容库还是空的' }),
        el('p', { text: filtered ? '换个关键词或账号再试试。' : '把常发的选题、标题存进来，排期时直接挂到时间格上。' }),
        filtered ? null : el('button', {
          type: 'button',
          class: 'btn btn-primary',
          text: '新建第一条',
          onClick: function () { openEditor(null); }
        })
      ));
      return;
    }

    items.forEach(function (item) {
      els.list.appendChild(card(item));
    });
  }

  function card(item) {
    var body = String(item.body || '').replace(/\s+/g, ' ').trim();
    var preview = body.length > 120 ? body.slice(0, 120) + '…' : body;
    var status = item.analysis_status || 'none';

    var root = el('section', { class: 'card content-card' + (selected[item.id] ? ' is-selected' : '') },
      el('div', { class: 'content-card-head' },
        el('label', { class: 'sel-check', title: '选择这条' },
          el('input', {
            type: 'checkbox',
            checked: !!selected[item.id],
            'aria-label': '选择这条内容'
          })
        ),
        el('div', { class: 'content-card-title', text: item.title || '（无标题）' }),
        el('span', { class: 'spacer' }),
        item.published
          ? el('span', { class: 'badge badge-ok', title: '已发于 ' + (item.published_at || ''), text: '已发' })
          : null,
        el('span', { class: 'badge badge-muted', text: item.account_name ? item.account_name : '通用' }),
        item.tags ? el('span', { class: 'muted', text: item.tags }) : null
      ),
      preview ? el('p', { class: 'content-card-body', text: preview }) : null,
      analysisStrip(item),
      el('div', { class: 'content-card-foot' },
        el('span', { class: 'muted', text: '最后修改：' + (item.updated_at || '—') }),
        el('div', { class: 'content-card-actions' },
          copyButton('复制标题', item.title, '标题已复制', !item.title),
          copyButton('复制正文', item.body, '正文已复制', !item.body),
          el('button', {
            type: 'button',
            class: 'btn btn-sm',
            text: item.published ? '取消已发' : '标记已发',
            onClick: function () { togglePublished(item); }
          }),
          analysisButton(item),
          el('button', {
            type: 'button',
            class: 'btn btn-sm',
            text: '查看分析',
            disabled: status === 'none',
            title: status === 'none' ? '还没有分析结果，先点「分析」' : '',
            onClick: function () { openAnalysis(item); }
          }),
          el('button', {
            type: 'button',
            class: 'btn btn-sm',
            text: '编辑',
            onClick: function () { openEditor(item); }
          }),
          el('button', {
            type: 'button',
            class: 'btn btn-ghost btn-sm',
            text: '删除',
            onClick: function () { remove(item); }
          })
        )
      )
    );

    var box = root.querySelector('.sel-check input');
    if (box) {
      box.addEventListener('change', function () {
        setPicked(item.id, box.checked);
        root.classList.toggle('is-selected', !!selected[item.id]);
      });
    }
    return root;
  }

  function analysisButton(item) {
    var status = item.analysis_status || 'none';
    var busy = status === 'queued' || status === 'running';
    var label = busy
      ? (status === 'queued' ? '排队中…' : '分析中…')
      : (status === 'done' ? '重新分析' : '分析');
    return el('button', {
      type: 'button',
      class: 'btn btn-sm' + (status === 'none' ? ' btn-primary' : ''),
      text: label,
      disabled: busy,
      onClick: function () { requestAnalysis(item); }
    });
  }

  function analysisStrip(item) {
    var status = item.analysis_status || 'none';
    if (status === 'none') return null;

    if (status === 'done') {
      return el('div', { class: 'analysis-strip' },
        el('span', { class: 'analysis-chip', text: '质量 ' + item.analysis_score + ' 分' }),
        el('span', { class: 'analysis-chip analysis-chip-hot', text: '火爆度 ' + item.analysis_heat + ' 分' }),
        item.analysis_finished_at ? el('span', { class: 'muted', text: '分析于 ' + item.analysis_finished_at }) : null
      );
    }
    if (status === 'failed') {
      return el('div', { class: 'analysis-strip' },
        el('span', { class: 'analysis-chip analysis-chip-bad', text: '分析失败' }),
        el('span', { class: 'muted', text: item.analysis_error || '模型没有返回结果' })
      );
    }
    return el('div', { class: 'analysis-strip' },
      el('span', { class: 'analysis-chip analysis-chip-wait', text: status === 'queued' ? '排队中' : '分析中' }),
      el('span', { class: 'muted', text: '后台一次处理一条，结果出来后会显示在这里。' })
    );
  }

  function copyButton(label, text, okMessage, disabled) {
    return el('button', {
      type: 'button',
      class: 'btn btn-sm',
      text: label,
      disabled: !!disabled,
      title: disabled ? '这条内容没有' + (label === '复制标题' ? '标题' : '正文') : '',
      onClick: function () {
        App.copyText(text || '').then(function () {
          App.toast(okMessage);
        }, function () {
          App.toast('复制失败：浏览器不让写剪贴板，请手动选中复制', 'error');
        });
      }
    });
  }

  function renderQueue() {
    if (!els || !els.queue) return;
    App.clear(els.queue);

    if (queue.ready === false) {
      els.queue.appendChild(el('div', {
        class: 'notice notice-warn',
        text: '内容库还缺「AI 分析」字段：请在 phpMyAdmin 里执行 database/migrations/014_content_analysis.sql，分析和已发标记才能用。'
      }));
      return;
    }
    var pending = pendingCount();
    if (!pending) return;

    els.queue.appendChild(el('div', { class: 'queue-bar' },
      el('span', { class: 'queue-dot' }),
      el('span', {
        text: '后台分析中：排队 ' + (queue.queued || 0) + ' 条'
          + (queue.running ? '，正在分析 ' + queue.running + ' 条' : '') + '。'
      }),
      el('span', { class: 'muted', text: '一次处理一条，可以关掉页面，服务器会继续跑。' })
    ));
  }

  // ------------------------------------------------------------ 多选与批量操作

  function selectedIds() {
    return Object.keys(selected).map(Number).filter(function (id) { return selected[id] === true; });
  }

  /** 只留当前页还存在的 id：翻页、删除、重新加载之后不会留下勾不上的「幽灵」选项。 */
  function pruneSelection() {
    var alive = {};
    items.forEach(function (item) { alive[item.id] = true; });
    Object.keys(selected).forEach(function (id) {
      if (!alive[id]) delete selected[id];
    });
  }

  function clearSelection() {
    selected = {};
  }

  function setPicked(id, on) {
    if (on) {
      if (!selected[id] && selectedIds().length >= MAX_BATCH) {
        App.toast('一次最多选 ' + MAX_BATCH + ' 条', 'warn');
        renderList(); // 把刚勾上的那个恢复回去
        return;
      }
      selected[id] = true;
    } else {
      delete selected[id];
    }
    renderBatch();
  }

  /** 全选 / 取消全选只管当前这一页：勾上就把本页都选上，取消只把本页取消。 */
  function toggleAll(on) {
    var skipped = false;
    items.forEach(function (item) {
      if (on) {
        if (selected[item.id]) return;
        if (selectedIds().length >= MAX_BATCH) { skipped = true; return; }
        selected[item.id] = true;
      } else {
        delete selected[item.id];
      }
    });
    if (skipped) App.toast('一次最多选 ' + MAX_BATCH + ' 条', 'warn');
    renderList();
  }

  function renderBatch() {
    if (!els || !els.batch) return;
    var ids = selectedIds();

    if (els.selectAll) {
      els.selectAll.checked = items.length > 0 && ids.length === items.length;
      els.selectAll.disabled = loading || !items.length;
    }
    if (els.pickCount) {
      els.pickCount.textContent = ids.length ? '已选 ' + ids.length + ' 条' : '';
    }

    App.clear(els.batch);
    els.batch.hidden = ids.length === 0;
    if (!ids.length) return;

    els.batch.append(
      el('span', { class: 'sel-count', text: '已选 ' + ids.length + ' 条' }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '标记已发', onClick: function () { runBatch('publish'); } }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '取消已发', onClick: function () { runBatch('unpublish'); } }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '批量分析', onClick: function () { runBatch('analyze'); } }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '复制标题', onClick: function () { copySelected('title'); } }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '复制正文', onClick: function () { copySelected('body'); } }),
      el('button', { type: 'button', class: 'btn btn-sm btn-danger', text: '删除', onClick: function () { runBatch('delete'); } }),
      el('span', { class: 'spacer' }),
      el('button', {
        type: 'button',
        class: 'btn btn-ghost btn-sm',
        text: '取消选择',
        onClick: function () { clearSelection(); renderList(); }
      })
    );
  }

  async function runBatch(action) {
    var ids = selectedIds();
    if (!ids.length) return;

    if (action === 'delete') {
      var ok = await App.confirm(
        '确定删除选中的 ' + ids.length + ' 条内容吗？已经挂到时间格上的内容是复制的一份，不会受影响。分析结果也会跟着一起删掉。',
        { title: '批量删除内容库条目', danger: true, confirmText: '删除' }
      );
      if (!ok) return;
    }

    try {
      var res = await App.api('POST', '/api/contents/batch', { ids: ids, action: action });
      if (res && res.queue) queue = res.queue;
      App.toast((res && res.message) || '操作完成');
      clearSelection();
      await load();
      if (action === 'analyze') ensurePolling();
    } catch (err) {
      App.toast(err.message || '批量操作失败', 'error');
    }
  }

  /** 把选中的标题或正文一次复制走：标题一行一条，正文之间空一行。 */
  function copySelected(kind) {
    var picked = items.filter(function (item) { return selected[item.id]; });
    var texts = picked
      .map(function (item) { return String((kind === 'title' ? item.title : item.body) || '').trim(); })
      .filter(function (text) { return text !== ''; });

    if (!texts.length) {
      App.toast(kind === 'title' ? '选中的内容都没有标题' : '选中的内容都没有正文', 'warn');
      return;
    }
    App.copyText(texts.join(kind === 'title' ? '\n' : '\n\n')).then(function () {
      App.toast('已复制 ' + texts.length + ' 条' + (kind === 'title' ? '标题' : '正文'));
    }, function () {
      App.toast('复制失败：浏览器不让写剪贴板，请手动选中复制', 'error');
    });
  }

  function renderPager() {
    if (!els || !els.pager) return;
    App.clear(els.pager);
    if (!pager.total) return;

    var pages = Math.max(1, pager.totalPages || 1);
    var nav = el('div', { class: 'pager-nav' });
    nav.appendChild(pageButton('上一页', pager.page > 1, function () { gotoPage(pager.page - 1); }));
    pageNumbers().forEach(function (n) {
      if (n === '…') {
        nav.appendChild(el('span', { class: 'muted', text: '…' }));
        return;
      }
      nav.appendChild(el('button', {
        type: 'button',
        class: 'btn btn-sm' + (n === pager.page ? ' btn-primary' : ''),
        text: String(n),
        onClick: function () { gotoPage(n); }
      }));
    });
    nav.appendChild(pageButton('下一页', pager.page < pages, function () { gotoPage(pager.page + 1); }));

    var size = el('select', {
      class: 'input input-sm',
      'aria-label': '每页条数',
      onChange: function () {
        pager.perPage = Number(size.value) || 15;
        pager.page = 1;
        clearSelection();
        load();
      }
    });
    PER_PAGE_OPTIONS.forEach(function (n) {
      size.appendChild(el('option', { value: String(n), text: '每页 ' + n + ' 条' }));
    });
    size.value = String(pager.perPage);

    els.pager.appendChild(el('div', { class: 'pager-inner' },
      el('span', { class: 'muted', text: '共 ' + pager.total + ' 条 · 第 ' + pager.page + ' / ' + pages + ' 页' }),
      nav,
      size
    ));
  }

  function pageButton(label, enabled, onClick) {
    return el('button', {
      type: 'button',
      class: 'btn btn-sm',
      text: label,
      disabled: !enabled,
      onClick: onClick
    });
  }

  function pageNumbers() {
    var pages = Math.max(1, pager.totalPages || 1);
    var cur = pager.page;
    if (pages <= 7) {
      var all = [];
      for (var i = 1; i <= pages; i++) all.push(i);
      return all;
    }
    var out = [1];
    var start = Math.max(2, cur - 2);
    var end = Math.min(pages - 1, cur + 2);
    if (start > 2) out.push('…');
    for (var n = start; n <= end; n++) out.push(n);
    if (end < pages - 1) out.push('…');
    out.push(pages);
    return out;
  }

  function gotoPage(n) {
    var pages = Math.max(1, pager.totalPages || 1);
    n = Math.max(1, Math.min(pages, n));
    if (n === pager.page) return;
    pager.page = n;
    clearSelection();
    load();
    if (page && page.scrollIntoView) {
      page.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }
  }

  // ------------------------------------------------------------ 动作

  async function togglePublished(item) {
    try {
      var res = await App.api('POST', '/api/contents/' + item.id + '/published', { published: !item.published });
      var updated = res.content;
      if (updated) {
        items = items.map(function (it) { return it.id === item.id ? updated : it; });
        lastSignature = signatureOf(items);
        renderList();
      }
      App.toast(updated && updated.published ? '已标记为已发' : '已取消已发标记');
    } catch (err) {
      App.toast(err.message || '操作失败', 'error');
    }
  }

  async function requestAnalysis(item) {
    try {
      var res = await App.api('POST', '/api/contents/' + item.id + '/analysis', {});
      if (res && res.queue) queue = res.queue;
      App.toast('已排进后台队列' + (queue.queued ? '：前面还有 ' + queue.queued + ' 条' : ''));
      await load({ quiet: true });
      ensurePolling();
    } catch (err) {
      App.toast(err.message || '排队失败', 'error');
    }
  }

  function openEditor(item) {
    var title = el('input', { type: 'text', class: 'input', maxlength: 200, value: item ? (item.title || '') : '', placeholder: '标题（最多 200 字）' });
    var body = el('textarea', { class: 'input', rows: 6, maxlength: 2000, placeholder: '正文或链接（最多 2000 字）' });
    body.value = item ? (item.body || '') : '';
    var cover = el('input', { type: 'url', class: 'input', maxlength: 500, value: item ? (item.cover_url || '') : '', placeholder: 'https://…' });
    var tags = el('input', { type: 'text', class: 'input', maxlength: 255, value: item ? (item.tags || '') : '', placeholder: '标签，用逗号隔开' });
    var account = el('select', { class: 'input', 'aria-label': '所属账号' });
    account.appendChild(el('option', { value: '', text: '通用（所有账号都能选）' }));
    accounts.forEach(function (acc) {
      if (acc.status === 'archived' && (!item || String(item.account_id) !== String(acc.id))) return;
      account.appendChild(el('option', { value: String(acc.id), text: acc.name }));
    });
    account.value = item && item.account_id ? String(item.account_id) : '';

    var modal = App.modal({
      title: item ? '编辑内容' : '新建内容',
      body: el('div', { class: 'form' },
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '标题' }), title),
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '正文或链接' }), body),
        el('label', { class: 'field' },
          el('span', { class: 'field-label', text: '封面图（可选）' }),
          cover,
          el('span', { class: 'field-hint', text: '只收 https:// 开头的图片链接，不上传文件。' })
        ),
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '标签' }), tags),
        el('label', { class: 'field' }, el('span', { class: 'field-label', text: '所属账号' }), account)
      ),
      buttons: [
        { label: '取消', onClick: function (m) { m.close(); } },
        {
          label: '保存',
          class: 'btn-primary',
          onClick: async function (m) {
            var payload = {
              title: title.value,
              body: body.value,
              cover_url: cover.value,
              tags: tags.value,
              account_id: account.value === '' ? null : Number(account.value)
            };
            m.setBusy(true);
            try {
              if (item) {
                await App.api('PATCH', '/api/contents/' + item.id, payload);
              } else {
                await App.api('POST', '/api/contents', payload);
              }
              m.close();
              App.toast(item ? '已保存' : '已新建');
              if (!item) {
                // 新建的条目得让人看见：筛选条件清掉、回到第一页，否则可能看不到刚建的那条
                filters.q = '';
                filters.accountId = 'all';
                pager.page = 1;
                clearSelection();
                if (els) {
                  els.search.value = '';
                  els.account.value = 'all';
                }
              }
              load();
            } catch (err) {
              m.setBusy(false);
              App.toast(err.message || '保存失败', 'error');
            }
          }
        }
      ]
    });
    return modal;
  }

  async function remove(item) {
    var ok = await App.confirm('删除「' + (item.title || '无标题') + '」？已经挂到时间格上的内容是复制的一份，不会受影响。分析结果也会跟着一起删掉。', {
      title: '删除内容库条目',
      danger: true,
      confirmText: '删除'
    });
    if (!ok) return;
    try {
      await App.api('DELETE', '/api/contents/' + item.id);
      delete selected[item.id];
      App.toast('已删除');
      load();
    } catch (err) {
      App.toast(err.message || '删除失败', 'error');
    }
  }

  // ------------------------------------------------------------ 查看分析

  async function openAnalysis(item) {
    var box = el('div', { class: 'analysis-view' }, el('div', { class: 'muted', text: '加载中…' }));
    var shareBox = el('div', { class: 'share-box' });
    var state = { data: null, timer: null, closed: false };

    App.modal({
      title: '内容分析',
      wide: true,
      body: el('div', { class: 'analysis-modal' }, box, shareBox),
      onClose: function () {
        state.closed = true;
        if (state.timer) {
          clearInterval(state.timer);
          state.timer = null;
        }
      },
      buttons: [
        { label: '关闭', onClick: function (m) { m.close(); } },
        {
          label: '重新分析',
          onClick: async function (m) {
            m.setBusy(true);
            try {
              var res = await App.api('POST', '/api/contents/' + item.id + '/analysis', {});
              if (res && res.queue) queue = res.queue;
              App.toast('已排进后台队列');
              ensurePolling();
              await refresh();
            } catch (err) {
              App.toast(err.message || '排队失败', 'error');
            } finally {
              m.setBusy(false);
            }
          }
        },
        {
          label: '生成图片',
          class: 'btn-primary',
          onClick: function () { makeShare(item, state.data, shareBox); }
        }
      ]
    });

    async function refresh() {
      try {
        var res = await App.api('GET', '/api/contents/' + item.id + '/analysis');
        state.data = res.analysis;
        renderAnalysis(box, state.data);
        if (state.closed) return;

        var status = state.data.analysis_status;
        if (status === 'queued' || status === 'running') {
          if (!state.timer) {
            state.timer = setInterval(function () {
              refresh();
              load({ quiet: true });
            }, 5000);
          }
        } else if (state.timer) {
          clearInterval(state.timer);
          state.timer = null;
        }
      } catch (err) {
        App.clear(box);
        box.appendChild(el('div', { class: 'notice notice-error', text: err.message || '分析结果加载失败' }));
      }
    }

    await refresh();
  }

  function renderAnalysis(box, data) {
    App.clear(box);
    var status = data.analysis_status || 'none';

    box.appendChild(el('div', { class: 'analysis-title', text: data.title || '（无标题）' }));

    if (status === 'none') {
      box.appendChild(el('div', { class: 'notice', text: '这条内容还没有分析。点右下角「重新分析」把它排进后台队列。' }));
      return;
    }
    if (status === 'queued' || status === 'running') {
      box.appendChild(el('div', { class: 'notice notice-warn' },
        el('div', { text: status === 'queued' ? '排队中：前面还有内容在分析。' : '分析中：模型正在读这条内容。' }),
        el('div', { class: 'muted', text: '结果出来会自动显示在这里；也可以关掉窗口，稍后回来看。' })
      ));
      return;
    }
    if (status === 'failed') {
      box.appendChild(el('div', { class: 'notice notice-error', text: '分析失败：' + (data.analysis_error || '模型没有返回结果') }));
      box.appendChild(el('div', { class: 'muted', text: '可以点「重新分析」再试一次。' }));
      return;
    }

    var a = data.analysis || {};
    box.appendChild(el('div', { class: 'analysis-scores' },
      scoreBox('内容质量', a.score, 'score', ''),
      scoreBox('火爆潜力', a.heat, 'heat', a.heat_level || '')
    ));
    if (a.verdict) {
      box.appendChild(el('div', { class: 'analysis-verdict', text: '「' + a.verdict + '」' }));
    }
    box.appendChild(analysisSection('写得好的地方', a.strengths, 'good'));
    box.appendChild(analysisSection('存在的问题', a.issues, 'bad'));
    box.appendChild(analysisSection('改进意见', a.suggestions, 'tip'));
    box.appendChild(analysisSection('标题思路', a.title_ideas, 'tip'));
    if (a.audience) {
      box.appendChild(el('div', { class: 'analysis-meta' },
        el('span', { class: 'muted', text: '适合谁看：' }),
        el('span', { text: a.audience })
      ));
    }
    if (a.platform_tip) {
      box.appendChild(el('div', { class: 'analysis-meta' },
        el('span', { class: 'muted', text: '发布建议：' }),
        el('span', { text: a.platform_tip })
      ));
    }
    box.appendChild(el('div', {
      class: 'muted analysis-foot',
      text: '模型：' + (data.analysis_model || '—') + ' · 分析于 ' + (data.analysis_finished_at || '—')
    }));
  }

  function scoreBox(label, value, kind, level) {
    var v = typeof value === 'number' ? Math.max(0, Math.min(100, value)) : 0;
    return el('div', { class: 'analysis-score analysis-score-' + kind },
      el('div', { class: 'analysis-score-label', text: label + (level ? '（' + level + '）' : '') }),
      el('div', { class: 'analysis-score-value' },
        el('span', { class: 'analysis-score-num', text: String(v) }),
        el('span', { class: 'muted', text: ' / 100' })
      ),
      el('div', { class: 'meter' }, el('div', { class: 'meter-fill', style: 'width:' + v + '%' }))
    );
  }

  function analysisSection(title, list, kind) {
    if (!list || !list.length) return null;
    return el('div', { class: 'analysis-section' },
      el('div', { class: 'analysis-section-title analysis-section-' + kind, text: title }),
      el('ul', { class: 'analysis-list' }, list.map(function (text) { return el('li', { text: text }); }))
    );
  }

  // ------------------------------------------------------------ 生成图片分享

  function makeShare(item, data, shareBox) {
    if (!data || data.analysis_status !== 'done' || !data.analysis) {
      App.toast('分析完成后才能生成图片', 'error');
      return;
    }
    try {
      var canvas = drawShareCanvas(data);
      canvas.toBlob(function (blob) {
        if (!blob) {
          App.toast('生成图片失败', 'error');
          return;
        }
        var url = URL.createObjectURL(blob);
        App.clear(shareBox);
        shareBox.appendChild(el('div', { class: 'field-hint', text: '图片已生成：长按或右键保存，也可以用下面的按钮。' }));
        shareBox.appendChild(el('img', { class: 'share-img', src: url, alt: '内容分析分享图' }));
        shareBox.appendChild(el('div', { class: 'field-row' },
          el('button', {
            type: 'button',
            class: 'btn btn-sm',
            text: '下载图片',
            onClick: function () { downloadUrl(url, safeFileName(data.title || item.title)); }
          }),
          copyImageButton(blob)
        ));
        if (shareBox.scrollIntoView) {
          shareBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
      }, 'image/png');
    } catch (err) {
      App.toast('生成图片失败：' + (err && err.message ? err.message : err), 'error');
    }
  }

  function copyImageButton(blob) {
    if (!window.ClipboardItem || !navigator.clipboard || !navigator.clipboard.write) return null;
    return el('button', {
      type: 'button',
      class: 'btn btn-sm',
      text: '复制图片',
      onClick: function () {
        navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]).then(function () {
          App.toast('图片已复制，可以直接粘贴到聊天窗口');
        }, function () {
          App.toast('复制图片失败，请改用下载', 'error');
        });
      }
    });
  }

  function safeFileName(title) {
    var name = String(title || '').replace(/[\\/:*?"<>|\r\n]+/g, '-').trim();
    if (name === '') name = '内容分析';
    return name.slice(0, 40) + '.png';
  }

  function downloadUrl(url, name) {
    var link = el('a', { href: url, download: name });
    document.body.appendChild(link);
    link.click();
    link.remove();
  }

  function clamp100(value) {
    var n = Number(value);
    if (!isFinite(n)) return 0;
    return Math.max(0, Math.min(100, Math.round(n)));
  }

  function tokensOf(text) {
    var out = [];
    var re = /[\u0000-\u007f]+|\s+|[^\u0000-\u007f\s]/g;
    var match;
    while ((match = re.exec(text)) !== null) {
      out.push(match[0]);
    }
    return out;
  }

  function wrapText(ctx, text, size, weight, maxWidth) {
    ctx.font = weight + ' ' + size + 'px ' + SHARE_FONT;
    var out = [];
    String(text === null || text === undefined ? '' : text).split(/\r?\n/).forEach(function (para) {
      if (para === '') {
        out.push('');
        return;
      }
      var line = '';
      tokensOf(para).forEach(function (token) {
        var next = line + token;
        if (line !== '' && ctx.measureText(next).width > maxWidth) {
          out.push(line.replace(/\s+$/, ''));
          line = token.replace(/^\s+/, '');
        } else {
          line = next;
        }
      });
      out.push(line);
    });
    return out.length ? out : [''];
  }

  function roundRect(ctx, x, y, w, h, r) {
    var rr = Math.min(r, w / 2, h / 2);
    ctx.beginPath();
    ctx.moveTo(x + rr, y);
    ctx.arcTo(x + w, y, x + w, y + h, rr);
    ctx.arcTo(x + w, y + h, x, y + h, rr);
    ctx.arcTo(x, y + h, x, y, rr);
    ctx.arcTo(x, y, x + w, y, rr);
    ctx.closePath();
  }

  function drawShareCanvas(data) {
    var a = data.analysis || {};
    var W = 720;
    var pad = 36;
    var inner = W - pad * 2;
    var probe = document.createElement('canvas').getContext('2d');
    var blocks = [];

    function add(text, opts) {
      opts = opts || {};
      var size = opts.size || 22;
      var lines = wrapText(probe, text, size, opts.weight || 400, opts.width || inner);
      blocks.push({
        lines: lines,
        size: size,
        weight: opts.weight || 400,
        color: opts.color || '#1f2933',
        lh: opts.lh || Math.round(size * 1.6),
        top: opts.top || 0,
        indent: opts.indent || 0,
        bullet: !!opts.bullet
      });
    }

    function addSection(title, list, color) {
      if (!list || !list.length) return;
      add(title, { size: 20, weight: 700, color: color, top: 20 });
      list.slice(0, 4).forEach(function (text) {
        add(text, { size: 20, top: 4, bullet: true, indent: 22, width: inner - 22 });
      });
    }

    add('内容分析', { size: 18, weight: 600, color: '#8a94a6' });
    add(data.title || '（无标题）', { size: 30, weight: 700, lh: 42, top: 6 });
    blocks.push({
      kind: 'scores',
      score: clamp100(a.score),
      heat: clamp100(a.heat),
      level: a.heat_level || '',
      top: 20,
      h: 96
    });
    if (a.verdict) add('「' + a.verdict + '」', { size: 22, color: '#33414f', lh: 34, top: 16 });
    addSection('写得好的地方', a.strengths, '#2f9e63');
    addSection('存在的问题', a.issues, '#d9822b');
    addSection('改进意见', a.suggestions, '#2f6fed');
    addSection('标题思路', a.title_ideas, '#2f6fed');
    if (a.audience) add('适合谁看：' + a.audience, { size: 20, color: '#52606d', top: 12 });
    if (a.platform_tip) add('发布建议：' + a.platform_tip, { size: 20, color: '#52606d', top: 6 });
    add(
      '排期本 · 内容库 AI 分析' + (data.analysis_model ? '　模型 ' + data.analysis_model : '')
        + (data.analysis_finished_at ? '　' + data.analysis_finished_at : ''),
      { size: 16, color: '#9aa5b4', top: 26 }
    );

    var y = pad;
    blocks.forEach(function (block) {
      y += block.top || 0;
      if (block.kind === 'scores') {
        y += block.h;
        return;
      }
      block.h = block.lines.length * block.lh;
      y += block.h;
    });
    var H = Math.ceil(y + pad);

    var canvas = document.createElement('canvas');
    canvas.width = W * SHARE_SCALE;
    canvas.height = H * SHARE_SCALE;
    var ctx = canvas.getContext('2d');
    ctx.scale(SHARE_SCALE, SHARE_SCALE);
    ctx.fillStyle = '#ffffff';
    ctx.fillRect(0, 0, W, H);
    ctx.fillStyle = '#2f6fed';
    ctx.fillRect(0, 0, W, 6);

    var cy = pad;
    blocks.forEach(function (block) {
      cy += block.top || 0;
      if (block.kind === 'scores') {
        drawScores(ctx, pad, cy, inner, block);
        cy += block.h;
        return;
      }
      ctx.textBaseline = 'top';
      ctx.fillStyle = block.color;
      if (block.bullet) {
        ctx.beginPath();
        ctx.arc(pad + 8, cy + block.lh / 2, 4, 0, Math.PI * 2);
        ctx.fill();
      }
      ctx.font = block.weight + ' ' + block.size + 'px ' + SHARE_FONT;
      block.lines.forEach(function (line, i) {
        ctx.fillText(line, pad + block.indent, cy + i * block.lh + Math.round((block.lh - block.size) / 2));
      });
      cy += block.h;
    });

    return canvas;
  }

  function drawScores(ctx, x, y, width, block) {
    var gap = 24;
    var colWidth = (width - gap) / 2;
    var cols = [
      { label: '内容质量', value: block.score, color: '#2f6fed' },
      { label: '火爆潜力' + (block.level ? '（' + block.level + '）' : ''), value: block.heat, color: '#e8590c' }
    ];
    cols.forEach(function (col, i) {
      var cx = x + i * (colWidth + gap);
      ctx.textBaseline = 'top';
      ctx.fillStyle = '#52606d';
      ctx.font = '600 18px ' + SHARE_FONT;
      ctx.fillText(col.label, cx, y);

      ctx.fillStyle = '#1f2933';
      ctx.font = '700 40px ' + SHARE_FONT;
      ctx.fillText(String(col.value), cx, y + 26);
      var numWidth = ctx.measureText(String(col.value)).width;

      ctx.fillStyle = '#9aa5b4';
      ctx.font = '400 18px ' + SHARE_FONT;
      ctx.fillText('/ 100', cx + numWidth + 6, y + 46);

      ctx.fillStyle = '#e8ecf1';
      roundRect(ctx, cx, y + 78, colWidth, 10, 5);
      ctx.fill();
      ctx.fillStyle = col.color;
      roundRect(ctx, cx, y + 78, Math.max(10, colWidth * col.value / 100), 10, 5);
      ctx.fill();
    });
  }

  // ------------------------------------------------------------ 批量导入

  var MAX_IMPORT_BYTES = 8 * 1024 * 1024;

  function extOf(name) {
    var parts = String(name || '').toLowerCase().split('.');
    var ext = parts.length > 1 ? parts[parts.length - 1] : '';
    if (ext === 'markdown') return 'md';
    if (ext === 'excel') return 'xlsx';
    return ext;
  }

  function readAsBase64(file) {
    return new Promise(function (resolve, reject) {
      var reader = new FileReader();
      reader.onerror = function () { reject(new Error('读取文件失败')); };
      reader.onload = function () {
        var text = String(reader.result || '');
        var comma = text.indexOf(',');
        resolve(comma >= 0 ? text.slice(comma + 1) : text);
      };
      reader.readAsDataURL(file);
    });
  }

  async function downloadTemplate(format) {
    try {
      var res = await fetch('/api/contents/import/template?format=' + encodeURIComponent(format), { credentials: 'same-origin' });
      if (!res.ok) {
        var data = null;
        try { data = await res.json(); } catch (err) { data = null; }
        throw new Error((data && data.error && data.error.message) || '模板下载失败');
      }
      var blob = await res.blob();
      var name = 'paiqiben-template.' + format;
      var disp = res.headers.get('Content-Disposition') || '';
      var match = disp.match(/filename\*=UTF-8''([^;]+)/i) || disp.match(/filename="?([^";]+)"?/i);
      if (match) {
        try { name = decodeURIComponent(match[1]); } catch (err) { name = match[1]; }
      }
      var link = el('a', { href: URL.createObjectURL(blob), download: name });
      document.body.appendChild(link);
      link.click();
      link.remove();
      setTimeout(function () { URL.revokeObjectURL(link.href); }, 3000);
      App.toast('模板已下载：' + name);
    } catch (err) {
      App.toast(err.message || '模板下载失败', 'error');
    }
  }

  function showImportResult(box, res) {
    App.clear(box);
    box.appendChild(el('div', { class: 'notice notice-ok', text: '导入完成：' + (res.message || '') }));
    var errors = res.errors || [];
    if (!errors.length) return;
    box.appendChild(el('div', { class: 'muted', text: '没导进去的条目：' }));
    errors.slice(0, 20).forEach(function (item) {
      box.appendChild(el('div', {
        class: 'import-error',
        text: '第 ' + item.row + ' 条' + (item.title ? '「' + item.title + '」' : '') + '：' + item.message
      }));
    });
    if (errors.length > 20 || res.errors_truncated) {
      box.appendChild(el('div', { class: 'muted', text: '失败条目较多，这里只列出前面一部分。' }));
    }
  }

  function openImportModal() {
    var fileInput = el('input', { type: 'file', accept: '.xlsx,.md,.markdown,.json,.csv', hidden: true });
    var status = el('div', { class: 'muted', text: '还没有选文件。' });
    var resultBox = el('div', { class: 'import-result' });
    var picked = null;

    fileInput.addEventListener('change', function () {
      var file = fileInput.files && fileInput.files[0];
      fileInput.value = '';
      if (!file) return;
      if (file.size > MAX_IMPORT_BYTES) {
        App.toast('文件太大：一次最多 8 MB', 'error');
        return;
      }
      picked = file;
      status.textContent = '已选择：' + file.name + '（' + Math.max(1, Math.round(file.size / 1024)) + ' KB）';
    });

    var body = el('div', { class: 'form' },
      el('div', { class: 'field-hint', text:
        '一条内容 = 标题 + 正文 + 封面图（可选）+ 标签（可选）+ 账号（留空就是通用）。'
        + '同一账号下标题和正文都相同的会跳过，不会重复导入；单条出错不影响其它条。' }),
      el('div', { class: 'field-row' },
        el('button', { type: 'button', class: 'btn btn-sm', text: '下载 Excel 模板', onClick: function () { downloadTemplate('xlsx'); } }),
        el('button', { type: 'button', class: 'btn btn-sm', text: '下载 Markdown 模板', onClick: function () { downloadTemplate('md'); } }),
        el('button', { type: 'button', class: 'btn btn-sm', text: '下载 JSON 模板', onClick: function () { downloadTemplate('json'); } }),
        el('button', { type: 'button', class: 'btn btn-sm', text: '下载 CSV 模板', onClick: function () { downloadTemplate('csv'); } })
      ),
      el('div', { class: 'field-row' },
        el('button', { type: 'button', class: 'btn btn-primary btn-sm', text: '选择文件…', onClick: function () { fileInput.click(); } }),
        status
      ),
      fileInput,
      resultBox
    );

    App.modal({
      title: '批量导入内容',
      body: body,
      buttons: [
        { label: '关闭', onClick: function (m) { m.close(); } },
        {
          label: '开始导入',
          class: 'btn-primary',
          onClick: async function (m) {
            if (!picked) {
              App.toast('先选一个文件', 'error');
              return;
            }
            m.setBusy(true);
            try {
              var base64 = await readAsBase64(picked);
              var res = await App.api('POST', '/api/contents/import', {
                format: extOf(picked.name),
                filename: picked.name,
                content_base64: base64
              });
              showImportResult(resultBox, res);
              App.toast(res.message || '导入完成');
              filters.q = '';
              filters.accountId = 'all';
              pager.page = 1;
              clearSelection();
              if (els) {
                els.search.value = '';
                els.account.value = 'all';
              }
              load();
            } catch (err) {
              App.toast(err.message || '导入失败', 'error');
            } finally {
              m.setBusy(false);
            }
          }
        }
      ]
    });
  }

  // ------------------------------------------------------------ 对外

  App.views.contents = {
    load: load,
    render: function () { renderList(); }
  };
})();
