/* 排期本 · 发布助手：把这一格要发的内容摆好，复制好，再去平台后台粘贴 */
(function () {
  'use strict';

  var App = window.PQB;
  var el = App.el;

  function copyButton(label, getText) {
    return el('button', {
      type: 'button',
      class: 'btn btn-sm',
      text: label,
      onClick: function () {
        var text = getText();
        if (!text) {
          App.toast('这里还没有内容可复制', 'error');
          return;
        }
        App.copyText(text).then(function () {
          App.toast('已复制' + label.replace('复制', ''));
        }).catch(function () {
          App.toast('复制失败，请手动选中复制', 'error');
        });
      }
    });
  }

  function block(label, value, copyLabel) {
    var text = value === null || value === undefined ? '' : String(value);
    return el('div', { class: 'pub-block' },
      el('div', { class: 'pub-block-head' },
        el('span', { class: 'field-label', text: label }),
        copyLabel ? copyButton(copyLabel, function () { return text; }) : null
      ),
      text
        ? el('div', { class: 'pub-text', text: text })
        : el('div', { class: 'muted', text: '（没填）' })
    );
  }

  async function open(slotId) {
    var res;
    try {
      res = await App.api('POST', '/api/slots/' + slotId + '/publish', {});
    } catch (err) {
      App.toast(err.message || '打开发布助手失败', 'error');
      return;
    }
    var p = res.publish || {};

    var body = el('div', { class: 'form pub-panel' },
      el('div', { class: 'pub-meta' },
        el('span', { class: 'badge badge-muted', text: p.platform_name || '未设平台' }),
        el('span', { text: p.date + ' ' + p.time }),
        p.checked ? el('span', { class: 'badge badge-today', text: '已勾' }) : el('span', { class: 'badge badge-muted', text: '还没勾' })
      )
    );

    if (p.has_content) {
      body.appendChild(block('标题', p.title, '复制标题'));
      body.appendChild(block('正文', p.body, '复制正文'));
      if (p.cover_url) {
        body.appendChild(el('div', { class: 'pub-block' },
          el('div', { class: 'pub-block-head' },
            el('span', { class: 'field-label', text: '封面图' }),
            copyButton('复制封面链接', function () { return p.cover_url; })
          ),
          el('img', { class: 'content-cover-img', src: p.cover_url, alt: '封面预览', loading: 'lazy' })
        ));
      }
      if (p.note) body.appendChild(block('备注', p.note, null));
    } else {
      body.appendChild(el('div', { class: 'notice notice-warn' },
        el('span', { text: '这个时间格还没配内容。' }),
        el('button', {
          type: 'button',
          class: 'btn btn-sm',
          text: '去写内容',
          onClick: function () {
            modal.close();
            if (App.publish.onWriteContent) App.publish.onWriteContent(p);
          }
        })
      ));
    }

    if (p.backend_url) {
      body.appendChild(el('div', { class: 'pub-block' },
        el('div', { class: 'pub-block-head' }, el('span', { class: 'field-label', text: '平台后台' })),
        el('div', { class: 'field-row' },
          el('input', { type: 'text', class: 'input', value: p.backend_url, readonly: true }),
          el('button', {
            type: 'button',
            class: 'btn btn-primary btn-sm',
            text: '去后台',
            onClick: function () {
              window.open(p.backend_url, '_blank', 'noopener');
            }
          })
        ),
        el('div', { class: 'field-hint', text: '系统不会替你登录、也不会替你发布；打开后台后自己粘贴内容。' })
      ));
    } else {
      body.appendChild(el('div', { class: 'muted', text: '这个平台还没配后台地址，可以在账号管理里给平台填上。' }));
    }

    body.appendChild(el('div', { class: 'muted pub-foot', text:
      p.opened_count ? '已经打开过 ' + p.opened_count + ' 次' + (p.opened_at ? '，第一次在 ' + String(p.opened_at).slice(0, 16) : '') : '' }));

    var modal = App.modal({
      title: '发布助手 · ' + (p.account_name || '') + ' ' + (p.time || ''),
      wide: true,
      body: body,
      buttons: [
        { label: '关闭', onClick: function (m) { m.close(); } },
        {
          label: '复制标题和正文',
          class: 'btn-primary',
          onClick: function () {
            var text = [p.title || '', p.body || ''].filter(Boolean).join('\n\n');
            if (!text) {
              App.toast('这里还没有内容可复制', 'error');
              return;
            }
            App.copyText(text).then(function () { App.toast('已复制标题和正文'); })
              .catch(function () { App.toast('复制失败，请手动选中复制', 'error'); });
          }
        }
      ]
    });
    return modal;
  }

  /** 行菜单入口：一个账号有多个时间格时，先让用户挑一个。 */
  function openForRow(acc, day) {
    var slots = (acc && acc.slots) || [];
    if (!slots.length) {
      App.toast('这一行没有时间格', 'error');
      return;
    }
    if (slots.length === 1) {
      open(slots[0].id);
      return;
    }
    var list = el('div', { class: 'pick-list' });
    slots.forEach(function (slot) {
      var title = slot.content && slot.content.title ? slot.content.title : (slot.content && slot.content.summary) || '';
      list.appendChild(el('button', {
        type: 'button',
        class: 'pick-item',
        onClick: function () {
          modal.close();
          open(slot.id);
        }
      },
        el('span', { class: 'pick-time', text: slot.time }),
        el('span', { class: 'pick-title', text: title || '（没配内容）' }),
        slot.checked ? el('span', { class: 'badge badge-today', text: '已勾' }) : null,
        slot.publish && slot.publish.opened_count ? el('span', { class: 'badge badge-muted', text: '已跳转 ' + slot.publish.opened_count }) : null
      ));
    });
    var modal = App.modal({
      title: '选一个时间格 · ' + (acc.name || ''),
      body: list,
      buttons: [{ label: '取消', onClick: function (m) { m.close(); } }]
    });
  }

  // day.js 加载得比这里早，会先把 onWriteContent 挂上；这里只补自己的两个方法，别覆盖
  App.publish = App.publish || {};
  App.publish.open = open;
  App.publish.openForRow = openForRow;
})();
