/**
 * Buhoc Invoice Report for Accountants · tabs, explanation with Claude and copy of the email.
 *
 * @author    Buhoc <https://www.buhoc.com>
 * @copyright Buhoc
 * @license   MIT
 */
(function () {
  'use strict';

  function ready(fn) {
    if (document.readyState !== 'loading') {
      fn();
    } else {
      document.addEventListener('DOMContentLoaded', fn);
    }
  }

  ready(function () {
    var root = document.querySelector('.buhoc-admin.bir');
    if (!root) {
      return;
    }

    // Tabs. The active one travels with the filters so that the page opens on it again.
    var tabs = root.querySelectorAll('.bir-tabs [data-tab]');
    var field = root.querySelector('.bir-tab-field');
    function show(name) {
      var found = false;
      root.querySelectorAll('.bir-pane').forEach(function (pane) {
        var active = pane.getAttribute('data-pane') === name;
        pane.classList.toggle('is-active', active);
        found = found || active;
      });
      if (!found && name !== 'summary') {
        return show('summary');
      }
      tabs.forEach(function (tab) {
        var active = tab.getAttribute('data-tab') === name;
        tab.classList.toggle('is-active', active);
        tab.setAttribute('aria-selected', active ? 'true' : 'false');
      });
      if (field) {
        field.value = name;
      }
      root.setAttribute('data-tab', name);
    }
    root.querySelectorAll('.bir-tabs [data-tab], .bir-go[data-tab]').forEach(function (button) {
      button.addEventListener('click', function () {
        show(button.getAttribute('data-tab'));
      });
    });
    // Without a report (wrong period) only the AI and downloads panes exist.
    show(root.querySelector('.bir-tabs') ? (root.getAttribute('data-tab') || 'summary') : 'none');
    if (!root.querySelector('.bir-tabs')) {
      root.querySelectorAll('.bir-pane').forEach(function (pane) {
        pane.classList.add('is-active');
      });
    }

    // AI settings: only the key and the model of the chosen provider.
    var provider = root.querySelector('.bir-provider');
    if (provider) {
      var showProvider = function () {
        root.querySelectorAll('.bir-provider-box').forEach(function (box) {
          box.hidden = box.getAttribute('data-provider') !== provider.value;
        });
      };
      provider.addEventListener('change', showProvider);
      showProvider();
    }

    // Explanation with Claude or ChatGPT.
    var button = root.querySelector('.bir-explain');
    var box = root.querySelector('.bir-ai-result');
    if (button && box) {
      button.addEventListener('click', function () {
        var form = document.getElementById('bir-filters');
        var data = new FormData(form);
        data.delete('export');
        var label = button.innerHTML;
        button.classList.add('is-working');
        button.textContent = button.getAttribute('data-working');
        box.hidden = true;
        fetch(button.getAttribute('data-url'), { method: 'POST', body: data, credentials: 'same-origin' })
          .then(function (response) { return response.json(); })
          .then(function (json) { render(json); })
          .catch(function () { render({ ok: false, error: 'Error' }); })
          .then(function () {
            button.classList.remove('is-working');
            button.innerHTML = label;
          });
      });
    }

    function render(json) {
      var error = box.querySelector('.bir-ai-error');
      var ok = box.querySelector('.bir-ai-ok');
      box.hidden = false;
      error.hidden = !!json.ok;
      ok.hidden = !json.ok;
      if (!json.ok) {
        error.textContent = json.error || 'Error';
        return;
      }
      var result = json.result || {};
      box.querySelector('.bir-ai-summary').textContent = result.summary || '';
      var list = box.querySelector('.bir-ai-issues');
      list.innerHTML = '';
      (result.issues || []).forEach(function (issue) {
        var li = document.createElement('li');
        var title = document.createElement('strong');
        title.textContent = issue.title;
        var prio = document.createElement('span');
        prio.className = 'bir-prio bir-prio-' + issue.priority;
        prio.textContent = list.getAttribute('data-' + issue.priority) || issue.priority;
        var what = document.createElement('p');
        what.textContent = issue.explanation;
        var fix = document.createElement('p');
        fix.textContent = issue.how_to_fix;
        fix.className = 'bir-help';
        li.appendChild(title);
        li.appendChild(prio);
        li.appendChild(what);
        li.appendChild(fix);
        list.appendChild(li);
      });
      box.querySelector('.bir-ai-subject').value = result.email_subject || '';
      box.querySelector('.bir-ai-email').value = result.email_body || '';
    }

    var copy = root.querySelector('.bir-copy');
    if (copy) {
      copy.addEventListener('click', function () {
        var text = root.querySelector('.bir-ai-subject').value + '\n\n' + root.querySelector('.bir-ai-email').value;
        var done = function () {
          var label = copy.innerHTML;
          copy.textContent = copy.getAttribute('data-done');
          setTimeout(function () { copy.innerHTML = label; }, 1500);
        };
        if (navigator.clipboard) {
          navigator.clipboard.writeText(text).then(done);
        } else {
          var area = root.querySelector('.bir-ai-email');
          area.select();
          document.execCommand('copy');
          done();
        }
      });
    }
  });
})();
