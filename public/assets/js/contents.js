/* 排期本 · 内容库：可复用的标题 + 正文 + 封面 */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;
  App.views = App.views || {};

  var page = null;
  var els = null;
  var items = [];
  var accounts = [];
  var loading = false;
  var filters = { q: '', accountId: 'all' };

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
          load();
        }, 300)
      }),
      account: el('select', {
        class: 'input',
        'aria-label': '按账号筛选',
        onChange: function () {
          filters.accountId = els.account.value;
          load();
        }
      }),
      list: el('div', { class: 'content-list' })
    };

    page.appendChild(el('div', { class: 'section-head' },
      el('h2', { text: '内容库' }),
      el('span', { class: 'spacer' }),
      el('button', {
        type: 'button',
        class: 'btn btn-primary btn-sm',
        text: '新建内容',
        onClick: function () { openEditor(null); }
      }),
      el('button', {
        type: 'button',
        class: 'btn btn-sm',
        text: loading ? '加载中…' : '刷新',
        disabled: loading,
        onClick: load
      })
    ));
    page.appendChild(el('div', { class: 'field-hint', text: '内容库是给时间格挂内容用的：写一次，多个账号多个时间格都能选。挂到时间格上是复制一份，改内容库不会动已经挂好的内容。' }));
    page.appendChild(el('div', { class: 'toolbar' }, els.search, els.account));
    page.appendChild(els.list);
  }

  async function load() {
    if (!page) buildShell();
    loading = true;
    renderList();
    try {
      if (!accounts.length) {
        var acc = await App.api('GET', '/api/accounts');
        accounts = acc.accounts || [];
        renderAccountOptions();
      }
      var qs = [];
      if (filters.q.trim()) qs.push('q=' + encodeURIComponent(filters.q.trim()));
      if (filters.accountId && filters.accountId !== 'all') {
        qs.push('account_id=' + encodeURIComponent(filters.accountId));
      }
      var res = await App.api('GET', '/api/contents' + (qs.length ? '?' + qs.join('&') : ''));
      items = res.contents || [];
    } catch (err) {
      App.toast(err.message || '内容库加载失败', 'error');
      items = [];
    } finally {
      loading = false;
      renderList();
    }
  }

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

    if (loading) {
      els.list.appendChild(el('div', { class: 'empty' }, el('p', { text: '加载中…' })));
      return;
    }
    if (!items.length) {
      els.list.appendChild(el('div', { class: 'empty' },
        el('h3', { text: filters.q || filters.accountId !== 'all' ? '没有符合条件的内容' : '内容库还是空的' }),
        el('p', { text: filters.q || filters.accountId !== 'all' ? '换个关键词或账号再试试。' : '把常发的选题、标题存进来，排期时直接挂到时间格上。' }),
        el('button', {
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
    return el('section', { class: 'card content-card' },
      el('div', { class: 'content-card-head' },
        el('div', { class: 'content-card-title', text: item.title || '（无标题）' }),
        el('span', { class: 'spacer' }),
        el('span', { class: 'badge badge-muted', text: item.account_name ? item.account_name : '通用' }),
        item.tags ? el('span', { class: 'muted', text: item.tags }) : null
      ),
      preview ? el('p', { class: 'content-card-body', text: preview }) : null,
      el('div', { class: 'content-card-foot' },
        el('span', { class: 'muted', text: '最后修改：' + (item.updated_at || '—') }),
        el('span', { class: 'spacer' }),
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
    );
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
                // 新建的条目得让人看见：筛选条件清掉，否则可能搜不到刚建的那条
                filters.q = '';
                filters.accountId = 'all';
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
    var ok = await App.confirm('删除「' + (item.title || '无标题') + '」？已经挂到时间格上的内容是复制的一份，不会受影响。', {
      title: '删除内容库条目',
      danger: true,
      confirmText: '删除'
    });
    if (!ok) return;
    try {
      await App.api('DELETE', '/api/contents/' + item.id);
      App.toast('已删除');
      load();
    } catch (err) {
      App.toast(err.message || '删除失败', 'error');
    }
  }

  App.views.contents = {
    load: load,
    render: function () { renderList(); }
  };
})();
