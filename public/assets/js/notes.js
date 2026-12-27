/* 排期本 · 我的便签（专业便签：标题 / 正文 / 待办清单 / 颜色 / 置顶 / 搜索） */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;
  App.views = App.views || {};

  var page = null;
  var els = null;
  var items = [];      // 全部便签，含尚未保存的草稿
  var visible = [];    // 当前搜索条件下能看到的便签
  var editing = null;  // 当前正在编辑的便签
  var editorEls = null;
  var query = '';
  var draftSeq = 0;
  var selected = {};   // 多选：被勾中的便签 id（还没保存的草稿不能选）
  var MAX_BATCH = 200; // 一次批量操作最多选多少条，和后端 IdList::MAX 保持一致

  var COLORS = [
    { value: '', label: '白色' },
    { value: 'yellow', label: '黄色' },
    { value: 'green', label: '绿色' },
    { value: 'blue', label: '蓝色' },
    { value: 'pink', label: '粉色' },
    { value: 'purple', label: '紫色' }
  ];

  // ------------------------------------------------------------ 基础

  function buildShell() {
    page = document.getElementById('page-notes');
    App.clear(page);

    els = {
      head: el('div', { class: 'section-head' },
        el('h2', { text: '我的便签' }),
        el('div', { class: 'spacer' }),
        el('span', { class: 'muted', text: '点开卡片即可编辑，输入后自动保存' })
      ),
      toolbar: el('div', { class: 'notes-toolbar' }),
      batch: el('div', { class: 'sel-bar', hidden: true }),
      list: el('div'),
      editor: el('div', { hidden: true })
    };

    els.search = el('input', {
      type: 'search',
      class: 'search',
      placeholder: '搜索标题、正文或待办',
      'aria-label': '搜索便签',
      onInput: function () {
        query = els.search.value.trim();
        renderList();
      }
    });
    els.count = el('span', { class: 'notes-count' });
    els.selectAll = el('input', {
      type: 'checkbox',
      'aria-label': '全选当前能看到的便签',
      onChange: function () { toggleAll(els.selectAll.checked); }
    });
    els.pickCount = el('span', { class: 'sel-count' });
    els.toolbar.append(
      els.search,
      els.count,
      el('span', { class: 'spacer' }),
      el('label', { class: 'sel-all' }, els.selectAll, el('span', { text: '全选' }), els.pickCount),
      el('button', { type: 'button', class: 'btn btn-primary btn-sm', text: '新建便签', onClick: addNote })
    );

    page.append(els.head, els.toolbar, els.batch, els.list, els.editor);
  }

  function formatTime(value) {
    if (!value) return '';
    var parts = String(value).split(' ');
    if (parts.length < 2) return value;
    var date = parts[0].split('-');
    var time = parts[1].slice(0, 5);
    return date[1] + '-' + date[2] + ' ' + time;
  }

  function fromApi(note) {
    return {
      id: note.id,
      title: note.title || '',
      body: note.body || '',
      color: note.color || '',
      items: Array.isArray(note.items)
        ? note.items.map(function (todo) { return { text: todo.text || '', done: !!todo.done }; })
        : [],
      pinned: !!note.pinned,
      version: note.version,
      updated_at: note.updated_at,
      dirty: false,
      saving: false,
      error: false
    };
  }

  function hasContent(item) {
    if ((item.title || '').trim()) return true;
    if ((item.body || '').trim()) return true;
    return (item.items || []).some(function (todo) { return (todo.text || '').trim(); });
  }

  function colorClass(item) {
    return item.color ? ' note-color-' + item.color : '';
  }

  // ------------------------------------------------------------ 加载

  async function load(options) {
    if (!page) buildShell();
    options = options || {};
    // 编辑中或有未保存改动时不打断输入
    if (editing) return;
    if (options.soft && items.some(function (item) { return item.saving || item.dirty; })) return;

    App.setSync('busy');
    try {
      var res = await App.api('GET', '/api/notes');
      var notes = (res.notes || []).map(fromApi);
      var drafts = items.filter(function (item) { return !item.id; });
      items = drafts.concat(notes);
      render();
    } catch (err) {
      if (err.status !== 401) App.toast(err.message || '加载失败', 'error');
    } finally {
      App.setSync(App.state.online ? 'idle' : 'off');
    }
  }

  // ------------------------------------------------------------ 列表

  function sortItems() {
    items.sort(function (a, b) {
      var aDraft = !a.id;
      var bDraft = !b.id;
      if (aDraft !== bDraft) return aDraft ? -1 : 1; // 草稿排最前
      if (!!a.pinned !== !!b.pinned) return a.pinned ? -1 : 1;
      return String(b.updated_at || '').localeCompare(String(a.updated_at || ''));
    });
  }

  function matches(item) {
    if (!query) return true;
    var q = query.toLowerCase();
    if ((item.title || '').toLowerCase().indexOf(q) !== -1) return true;
    if ((item.body || '').toLowerCase().indexOf(q) !== -1) return true;
    return (item.items || []).some(function (todo) {
      return (todo.text || '').toLowerCase().indexOf(q) !== -1;
    });
  }

  function firstLine(text) {
    var lines = String(text || '').split('\n');
    return lines[0] ? lines[0].trim() : '';
  }

  function restLines(text) {
    var lines = String(text || '').split('\n');
    lines.shift();
    return lines.join('\n').trim();
  }

  function render() {
    if (!page) buildShell();
    renderList();
  }

  function renderList() {
    if (!page) buildShell();
    pruneSelection();
    renderCards();
    renderBatch();
  }

  function renderCards() {
    App.clear(els.list);
    sortItems();

    visible = items.filter(matches);
    if (els.count) {
      els.count.textContent = query
        ? '匹配 ' + visible.length + ' / 共 ' + items.length + ' 条'
        : items.length + ' 条便签';
    }

    if (!items.length) {
      els.list.appendChild(el('div', { class: 'card empty' },
        el('h3', { text: '还没有便签' }),
        el('p', { text: '选题、素材、待办都可以随手记在这里，和排期统计互不相干。' }),
        el('button', { type: 'button', class: 'btn btn-primary', text: '写第一条', onClick: addNote })
      ));
      return;
    }

    if (!visible.length) {
      els.list.appendChild(el('div', { class: 'card empty' },
        el('h3', { text: '没有匹配的便签' }),
        el('p', { text: '换个关键词试试，或者清空搜索框。' }),
        el('button', {
          type: 'button',
          class: 'btn',
          text: '清空搜索',
          onClick: function () {
            query = '';
            els.search.value = '';
            renderList();
          }
        })
      ));
      return;
    }

    var grid = el('div', { class: 'notes-grid' });
    visible.forEach(function (item) {
      grid.appendChild(buildCard(item));
    });
    els.list.appendChild(grid);
  }

  function buildCard(item) {
    var title = (item.title || '').trim() || firstLine(item.body) || (item.items[0] ? item.items[0].text : '');
    var bodyText = item.title ? item.body : restLines(item.body);
    var doneCount = item.items.filter(function (todo) { return todo.done; }).length;

    var root = el('div', {
      class: 'card note-card' + colorClass(item)
        + (item.pinned ? ' is-pinned' : '')
        + (selected[item.id] ? ' is-selected' : ''),
      onClick: function () { openEditor(item); }
    },
      item.id
        ? el('label', {
          class: 'sel-check',
          title: '选择这条',
          onClick: function (e) { e.stopPropagation(); } // 勾选不要顺带打开编辑页
        },
          el('input', { type: 'checkbox', checked: !!selected[item.id], 'aria-label': '选择这条便签' })
        )
        : null,
      el('div', { class: 'note-card-title', text: title || '（空白便签）' }),
      bodyText ? el('div', { class: 'note-card-body', text: bodyText }) : null,
      item.items.length
        ? el('div', { class: 'note-card-todo', text: '待办 ' + doneCount + '/' + item.items.length + ' 项' })
        : null,
      el('div', { class: 'note-card-foot' },
        item.pinned ? el('span', { class: 'note-pin', text: '已置顶' }) : null,
        el('span', { class: 'spacer' }),
        el('span', { text: item.id ? formatTime(item.updated_at) : '未保存' }),
        el('button', {
          type: 'button',
          class: 'btn btn-ghost btn-sm',
          text: item.pinned ? '取消置顶' : '置顶',
          onClick: function (e) {
            e.stopPropagation();
            togglePin(item);
          }
        })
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

  // ------------------------------------------------------------ 多选与批量操作

  function selectedIds() {
    return Object.keys(selected).map(Number).filter(function (id) { return selected[id] === true; });
  }

  /** 只留还存在的 id：删掉、重新加载之后不会留下勾不上的「幽灵」选项。 */
  function pruneSelection() {
    var alive = {};
    items.forEach(function (item) { if (item.id) alive[item.id] = true; });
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

  /** 全选 / 取消全选只管当前能看到的便签：勾上就把它们都选上，取消只把它们取消，别处选的不动（草稿不能选）。 */
  function toggleAll(on) {
    var skipped = false;
    visible.forEach(function (item) {
      if (!item.id) return; // 还没保存的草稿不能选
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
    var savedVisible = visible.filter(function (item) { return !!item.id; }).length;
    var pickedVisible = visible.filter(function (item) { return selected[item.id]; }).length;

    if (els.selectAll) {
      els.selectAll.checked = savedVisible > 0 && pickedVisible === savedVisible;
      els.selectAll.disabled = !savedVisible;
    }
    if (els.pickCount) {
      els.pickCount.textContent = ids.length ? '已选 ' + ids.length + ' 条' : '';
    }

    App.clear(els.batch);
    els.batch.hidden = ids.length === 0;
    if (!ids.length) return;

    els.batch.append(
      el('span', { class: 'sel-count', text: '已选 ' + ids.length + ' 条' }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '置顶', onClick: function () { runBatch('pin'); } }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '取消置顶', onClick: function () { runBatch('unpin'); } }),
      el('button', { type: 'button', class: 'btn btn-sm', text: '复制内容', onClick: copySelected }),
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
      var ok = await App.confirm('确定删除选中的 ' + ids.length + ' 条便签吗？删除后无法恢复。', {
        title: '批量删除便签',
        danger: true,
        confirmText: '删除'
      });
      if (!ok) return;
    }

    try {
      var res = await App.api('POST', '/api/notes/batch', { ids: ids, action: action });
      App.toast((res && res.message) || '操作完成');
      clearSelection();
      await load();
    } catch (err) {
      App.toast(err.message || '批量操作失败', 'error');
    }
  }

  /** 一条便签的纯文本：标题、正文、待办清单。 */
  function noteText(item) {
    var parts = [];
    if ((item.title || '').trim()) parts.push(item.title.trim());
    if ((item.body || '').trim()) parts.push(item.body.trim());
    (item.items || []).forEach(function (todo) {
      if ((todo.text || '').trim()) parts.push((todo.done ? '[x] ' : '[ ] ') + todo.text.trim());
    });
    return parts.join('\n');
  }

  function copySelected() {
    var texts = items
      .filter(function (item) { return selected[item.id]; })
      .map(noteText)
      .filter(function (text) { return text !== ''; });

    if (!texts.length) {
      App.toast('选中的便签都是空的', 'warn');
      return;
    }
    App.copyText(texts.join('\n\n')).then(function () {
      App.toast('已复制 ' + texts.length + ' 条便签');
    }, function () {
      App.toast('复制失败：浏览器不让写剪贴板，请手动选中复制', 'error');
    });
  }

  // ------------------------------------------------------------ 编辑页

  function setStatus(item, text, isError) {
    if (!editorEls || editing !== item) return;
    editorEls.status.textContent = text;
    editorEls.status.classList.toggle('is-error', !!isError);
  }

  function openEditor(item) {
    if (!page) buildShell();
    editing = item;
    App.clear(els.editor);
    els.list.hidden = true;
    els.toolbar.hidden = true;
    els.batch.hidden = true;
    els.editor.hidden = false;

    var status = el('div', { class: 'note-status', text: item.id ? '已保存 · ' + formatTime(item.updated_at) : '新便签，输入内容后自动保存' });
    var titleInput = el('input', {
      class: 'note-title-input',
      placeholder: '标题',
      value: item.title || '',
      'aria-label': '便签标题'
    });
    var bodyInput = el('textarea', {
      class: 'note-body-input',
      placeholder: '写点什么…',
      'aria-label': '便签内容'
    });
    bodyInput.value = item.body || '';

    var checklistBox = el('div', { class: 'checklist' });
    var addInput = el('input', { type: 'text', placeholder: '添加待办，回车确认', 'aria-label': '新待办' });
    var swatches = el('div', { class: 'swatches' });
    var pinBtn = el('button', { type: 'button', class: 'btn btn-sm', text: item.pinned ? '取消置顶' : '置顶', onClick: function () { togglePin(item); } });

    var card = el('div', { class: 'card note-editor-card' + colorClass(item) },
      titleInput,
      bodyInput,
      checklistBox,
      el('div', { class: 'check-add' },
        addInput,
        el('button', { type: 'button', class: 'btn btn-sm', text: '添加', onClick: addTodo })
      ),
      el('div', { class: 'note-tools' },
        el('span', { class: 'field-hint', text: '颜色' }),
        swatches,
        el('span', { class: 'spacer' }),
        el('span', { class: 'field-hint', text: '输入后自动保存' })
      )
    );

    els.editor.append(
      el('div', { class: 'note-editor' },
        el('div', { class: 'note-editor-bar' },
          el('button', { type: 'button', class: 'btn btn-sm', text: '‹ 返回', onClick: closeEditor }),
          status,
          el('span', { class: 'spacer' }),
          pinBtn,
          el('button', { type: 'button', class: 'btn btn-danger btn-sm', text: '删除', onClick: removeCurrent })
        ),
        card
      )
    );

    editorEls = { status: status, title: titleInput, body: bodyInput, card: card, pin: pinBtn };

    function applyColor() {
      COLORS.forEach(function (color) {
        if (color.value) card.classList.remove('note-color-' + color.value);
      });
      if (item.color) card.classList.add('note-color-' + item.color);
    }

    function renderSwatches() {
      App.clear(swatches);
      COLORS.forEach(function (color) {
        swatches.appendChild(el('button', {
          type: 'button',
          class: 'swatch' + (item.color === color.value ? ' is-active' : ''),
          dataset: { color: color.value },
          title: color.label,
          'aria-label': color.label,
          onClick: function () {
            item.color = color.value;
            applyColor();
            renderSwatches();
            markDirty();
          }
        }));
      });
    }

    function renderChecklist() {
      App.clear(checklistBox);
      item.items.forEach(function (todo, index) {
        var box = el('input', { type: 'checkbox', checked: todo.done, 'aria-label': '完成' });
        var text = el('input', { type: 'text', value: todo.text, 'aria-label': '待办内容' });
        var row = el('div', { class: 'check-item' + (todo.done ? ' is-done' : '') },
          box,
          text,
          el('button', {
            type: 'button',
            class: 'btn btn-ghost btn-sm',
            text: '×',
            'aria-label': '删除待办',
            onClick: function () {
              item.items.splice(index, 1);
              renderChecklist();
              markDirty();
            }
          })
        );
        box.addEventListener('change', function () {
          todo.done = box.checked;
          row.classList.toggle('is-done', todo.done);
          markDirty();
        });
        text.addEventListener('input', function () {
          todo.text = text.value;
          markDirty();
        });
        checklistBox.appendChild(row);
      });
    }

    function addTodo() {
      var text = addInput.value.trim();
      if (!text) return;
      item.items.push({ text: text, done: false });
      addInput.value = '';
      renderChecklist();
      markDirty();
      addInput.focus();
    }

    function markDirty() {
      item.dirty = true;
      item.error = false;
      setStatus(item, '正在保存…');
      scheduleSave();
    }

    var scheduleSave = App.debounce(function () { persist(item); }, 900);

    titleInput.addEventListener('input', function () {
      item.title = titleInput.value;
      markDirty();
    });
    bodyInput.addEventListener('input', function () {
      item.body = bodyInput.value;
      markDirty();
    });
    addInput.addEventListener('keydown', function (e) {
      if (e.key === 'Enter') {
        e.preventDefault();
        addTodo();
      }
    });
    titleInput.addEventListener('blur', function () { if (item.dirty && !item.saving) persist(item); });
    bodyInput.addEventListener('blur', function () { if (item.dirty && !item.saving) persist(item); });

    item.markDirty = markDirty;
    item.flush = function () { if (item.dirty && !item.saving) persist(item); };

    renderSwatches();
    renderChecklist();
    updatePinButton();

    setTimeout(function () { titleInput.focus(); }, 30);
  }

  function updatePinButton() {
    if (!editorEls || !editing) return;
    editorEls.pin.textContent = editing.pinned ? '取消置顶' : '置顶';
  }

  async function closeEditor() {
    var item = editing;
    if (item) {
      // 正在保存就等它落库，别把编辑页关在半路上
      var waited = 0;
      while (item.saving && waited < 4000) {
        await new Promise(function (resolve) { setTimeout(resolve, 150); });
        waited += 150;
      }
      if (item.dirty) await persist(item);
      // 没存上就别关：关了之后刚写的字就找不回来了
      if (item.error && item.dirty) {
        App.toast('这条便签还没保存成功，内容留在编辑页里了', 'error', { duration: 6000 });
        return false;
      }
      if (!item.id && !hasContent(item)) {
        items = items.filter(function (i) { return i !== item; });
      }
    }
    editing = null;
    editorEls = null;
    App.clear(els.editor);
    els.editor.hidden = true;
    els.list.hidden = false;
    els.toolbar.hidden = false;
    render();
    return true;
  }

  // ------------------------------------------------------------ 保存

  async function persist(item) {
    if (item.saving) {
      item.pendingSave = true;
      return;
    }
    if (!item.id && !hasContent(item)) {
      item.dirty = false;
      setStatus(item, '空白便签不会保存');
      return;
    }

    item.saving = true;
    setStatus(item, '正在保存…');
    try {
      var payload = {
        title: item.title,
        body: item.body,
        color: item.color,
        items: item.items
      };
      var saved;
      if (!item.id) {
        saved = await App.api('POST', '/api/notes', payload);
        item.id = saved.id;
      } else {
        payload.version = item.version;
        saved = await App.api('PATCH', '/api/notes/' + item.id, payload);
      }
      item.version = saved.version;
      item.updated_at = saved.updated_at;
      item.pinned = !!saved.pinned;
      item.dirty = false;
      item.error = false;
      setStatus(item, '已保存 · ' + formatTime(saved.updated_at));
    } catch (err) {
      item.error = true;
      if (err.status === 409) {
        setStatus(item, '这条便签在别处改过，已保留你的输入；刷新后再保存', true);
        if (err.details && err.details.version) item.version = err.details.version;
      } else {
        setStatus(item, (err.message || '保存失败') + '，下次输入时自动重试', true);
      }
    } finally {
      item.saving = false;
      if (item.pendingSave) {
        item.pendingSave = false;
        persist(item);
      } else if (item.dirty && !item.error) {
        persist(item);
      }
    }
  }

  async function togglePin(item) {
    if (item.saving) return;
    if (!item.id) {
      if (!hasContent(item)) {
        App.toast('先写点内容再置顶', 'warn');
        return;
      }
      await persist(item);
      if (!item.id) return;
    }
    try {
      var saved = await App.api('PATCH', '/api/notes/' + item.id, { pinned: !item.pinned, version: item.version });
      item.pinned = !!saved.pinned;
      item.version = saved.version;
      item.updated_at = saved.updated_at;
      updatePinButton();
      if (!editing) render();
    } catch (err) {
      App.toast(err.message || '操作失败', 'error');
      if (err.status === 409) load();
    }
  }

  async function removeCurrent() {
    var item = editing;
    if (!item) return;
    var ok = await App.confirm('确定删除这条便签吗？删除后无法恢复。', {
      title: '删除便签',
      confirmText: '删除',
      danger: true
    });
    if (!ok) return;

    if (item.id) {
      try {
        await App.api('DELETE', '/api/notes/' + item.id);
      } catch (err) {
        App.toast(err.message || '删除失败', 'error');
        return;
      }
      App.toast('已删除');
    }
    items = items.filter(function (i) { return i !== item; });
    editing = null;
    editorEls = null;
    App.clear(els.editor);
    els.editor.hidden = true;
    els.list.hidden = false;
    els.toolbar.hidden = false;
    render();
  }

  function addNote() {
    var item = {
      id: null,
      title: '',
      body: '',
      color: '',
      items: [],
      pinned: false,
      version: null,
      updated_at: null,
      dirty: false,
      saving: false,
      error: false,
      key: 'draft-' + (++draftSeq)
    };
    items.unshift(item);
    openEditor(item);
  }

  App.views.notes = { load: load, render: render };
})();
