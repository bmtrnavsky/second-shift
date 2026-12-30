/* Second Shift settings screen niceties. Every setting also saves without this file. */
(function () {
  var root = document.querySelector('.ss');
  if (!root) {
    return;
  }
  root.classList.add('js-on');

  var bar = document.getElementById('ss-savebar');
  var btn = document.getElementById('ss-save-btn');
  var err = document.getElementById('ss-savebar-err');
  var yoloWrap = document.getElementById('ss-savebar-yolo');
  var yoloBox = document.getElementById('ss-savebar-yolo-box');
  var current = null;

  function modeValue(form) {
    var picked = form.querySelector('input[name="bt_mcp_mode"]:checked');
    return picked ? picked.value : '';
  }

  function showBar(form) {
    current = form;
    bar.hidden = false;
    btn.name = form.dataset.submitName || '';
    btn.value = '1';
    var isMode = form.id === 'bt-mcp-mode-form';
    var switching = isMode && modeValue(form) === 'yolo' && form.dataset.savedMode !== 'yolo';
    yoloWrap.hidden = !switching;
    yoloWrap.style.display = switching ? '' : 'none';
    err.textContent = '';
  }

  root.querySelectorAll('form.ss-track').forEach(function (form) {
    form.dataset.savedMode = modeValue(form);
    form.addEventListener('change', function (e) {
      showBar(form);
      var sw = e.target && e.target.classList && e.target.classList.contains('ss-sw') ? e.target : form.querySelector('.ss-sw:focus');
      if (sw && sw.closest('.ss-switch-row')) {
        var row = sw.closest('.ss-switch-row');
        var state = row.querySelector('.ss-switch-state');
        if (state) {
          state.textContent = sw.checked ? 'On' : (row.dataset.offState || 'Asks');
          state.classList.toggle('is-on', sw.checked);
        }
      }
      if (form.id === 'bt-mcp-mode-form') {
        form.querySelectorAll('.ss-mode').forEach(function (label) {
          var input = label.querySelector('input[type="radio"]');
          var on = !!(input && input.checked);
          label.classList.toggle('is-on', on);
          var tag = label.querySelector('.ss-mode-tag');
          if (tag) {
            tag.textContent = on ? 'Selected' : (tag.dataset.tag || '');
          }
        });
      }
      var group = e.target && e.target.closest ? e.target.closest('.ss-seg-group') : null;
      if (group) {
        group.querySelectorAll('label').forEach(function (label) {
          var input = label.querySelector('input[type="radio"]');
          label.classList.toggle('is-on', !!(input && input.checked));
        });
        syncRiskyWarn(group.closest('.ss-policy-row'));
      }
    });
  });

  function syncRiskyWarn(row) {
    if (!row) {
      return;
    }
    var warn = row.querySelector('.ss-warn[data-risky="1"]');
    if (!warn) {
      return;
    }
    var runInput = row.querySelector('.ss-seg-group input[type="radio"][value="run"]');
    warn.hidden = !(runInput && runInput.checked);
  }

  root.querySelectorAll('.ss-policy-row').forEach(syncRiskyWarn);

  if (btn) {
    btn.addEventListener('click', function () {
      if (!current) {
        return;
      }
      if (current.dataset.submitName === 'bt_mcp_save_mode' && current.id === 'bt-mcp-mode-form') {
        var switching = modeValue(current) === 'yolo' && current.dataset.savedMode !== 'yolo';
        if (switching && !yoloBox.checked) {
          err.textContent = 'Tick the box first';
          return;
        }
        if (!switching) {
          yoloBox.checked = false;
        }
      }
      if (typeof current.requestSubmit === 'function') {
        var named = current.dataset.submitName;
        var hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = named;
        hidden.value = '1';
        current.appendChild(hidden);
        current.requestSubmit();
      } else {
        current.submit();
      }
    });
  }

  var lookForm = document.getElementById('bt-mcp-look-form');
  if (lookForm) {
    lookForm.addEventListener('click', function (e) {
      var input = e.target && e.target.closest ? e.target.closest('input[type="radio"]') : null;
      if (!input || !input.checked) {
        return;
      }
      var saveLook = lookForm.querySelector('[name="bt_mcp_save_look"]');
      if (saveLook && typeof lookForm.requestSubmit === 'function') {
        lookForm.requestSubmit(saveLook);
      } else {
        lookForm.submit();
      }
    });
  }
})();
