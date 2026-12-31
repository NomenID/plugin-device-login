/*
 * Copyright (c) 2025-2026 Yunyun (Wang Yaoze)
 * Licensed under the Apache License, Version 2.0.
 */

(function () {
  'use strict';

  var root = document.querySelector('[data-device-login-confirm]');
  if (!root) return;

  var strings = {};
  try {
    var node = document.getElementById('device-login-confirm-strings');
    strings = node ? JSON.parse(node.textContent || '{}') : {};
  } catch (error) {
    strings = {};
  }

  function tr(key, fallback) {
    return strings[key] || fallback;
  }

  var list = root.querySelector('[data-device-login-list]');
  var empty = root.querySelector('[data-device-login-empty]');
  var status = root.querySelector('[data-device-login-status]');
  var csrf = root.getAttribute('data-csrf') || '';
  var pollTimer = null;
  var tickTimer = null;
  var basePoll = Math.max(1, parseInt(root.getAttribute('data-poll'), 10) || 15);
  var busy = false;
  var cards = {};

  function setStatus(text) {
    if (!status) return;
    status.textContent = text || '';
    status.hidden = !text;
  }

  function expiresText(seconds) {
    return tr('expiresIn', 'Expires in {:n}s').replace('{:n}', String(Math.max(0, seconds)));
  }

  function schedule(seconds) {
    if (pollTimer) {
      clearTimeout(pollTimer);
      pollTimer = null;
    }
    if (document.hidden) return;
    pollTimer = window.setTimeout(poll, Math.max(1, seconds) * 1000);
  }

  function stopTimers() {
    if (pollTimer) {
      clearTimeout(pollTimer);
      pollTimer = null;
    }
    if (tickTimer) {
      clearInterval(tickTimer);
      tickTimer = null;
    }
  }

  function updateTicks() {
    var now = Date.now();
    Object.keys(cards).forEach(function (id) {
      var item = cards[id];
      var seconds = Math.max(0, Math.ceil((item.expiresAt - now) / 1000));
      if (item.expiresEl) {
        item.expiresEl.textContent = seconds > 0 ? expiresText(seconds) : tr('expired', 'Expired');
      }
    });
  }

  function buildCard(id, item) {
    var card = document.createElement('div');
    card.className = 'device-login-request';
    card.setAttribute('data-device-login-id', id);
    var matching = item.matching === 'choices' && Array.isArray(item.choices) ? 'choices' : 'typing';

    if (String(item.purpose || 'login') === '2fa') {
      var purpose = document.createElement('p');
      purpose.className = 'device-login-request__purpose';
      purpose.textContent = tr('twoStep', 'Two-step verification');
      card.appendChild(purpose);
    }

    var codeBox = document.createElement('div');
    codeBox.className = 'device-login-request__code';
    var codeLabel = document.createElement('div');
    codeLabel.className = 'device-login-request__code-label';
    codeLabel.textContent = tr('codeLabel', 'Code on the computer');
    var codeInput = null;

    if (matching === 'choices') {
      var choices = document.createElement('div');
      choices.className = 'device-login-request__choices';
      item.choices.forEach(function (choice) {
        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'device-login-request__choice';
        button.textContent = String(choice);
        button.setAttribute('data-device-login-action', 'approve');
        button.setAttribute('data-device-login-choice', String(choice));
        choices.appendChild(button);
      });
      codeLabel.appendChild(choices);
    } else {
      codeInput = document.createElement('input');
      codeInput.className = 'device-login-request__code-input';
      codeInput.type = 'text';
      codeInput.inputMode = 'numeric';
      codeInput.maxLength = 3;
      codeInput.pattern = '[0-9]*';
      codeInput.autocomplete = 'off';
      codeInput.placeholder = '000';
      codeInput.setAttribute('data-device-login-code', '');
      codeInput.setAttribute('aria-label', tr('codeLabel', 'Code on the computer'));
      codeLabel.appendChild(codeInput);
    }
    codeBox.appendChild(codeLabel);

    var meta = document.createElement('div');
    meta.className = 'device-login-request__meta';
    var device = document.createElement('p');
    device.className = 'device-login-request__device';
    device.textContent = String(item.browser || tr('unknownDevice', 'Unknown device'));
    var sub = document.createElement('p');
    sub.className = 'device-login-request__sub';
    var location = String(item.location || '');
    var ip = String(item.ip || '');
    if (location !== '') sub.appendChild(document.createTextNode(location + ' · '));
    if (ip !== '') sub.appendChild(document.createTextNode(tr('ipAddress', 'IP address') + ' ' + ip + ' · '));
    var expiresEl = document.createElement('span');
    expiresEl.setAttribute('data-device-login-expires', '');
    sub.appendChild(expiresEl);
    meta.appendChild(device);
    meta.appendChild(sub);

    var actions = document.createElement('div');
    actions.className = 'device-login-request__actions';
    var deny = document.createElement('button');
    deny.type = 'button';
    deny.className = 'device-login-confirm__deny';
    deny.setAttribute('data-device-login-action', 'deny');
    deny.textContent = tr('deny', 'Cancel');

    if (matching === 'typing') {
      var approve = document.createElement('button');
      approve.type = 'button';
      approve.className = 'device-login-confirm__approve';
      approve.setAttribute('data-device-login-action', 'approve');
      approve.textContent = tr('approve', 'Approve');
      actions.appendChild(approve);
    }
    actions.appendChild(deny);

    card.appendChild(codeBox);
    card.appendChild(meta);
    card.appendChild(actions);

    return { card: card, expiresEl: expiresEl, codeInput: codeInput, matching: matching };
  }

  function render(pending) {
    var seen = {};
    pending.forEach(function (item) {
      var id = String(item.id || '');
      if (id === '') return;
      seen[id] = true;
      var entry = cards[id];
      if (!entry) {
        entry = buildCard(id, item);
        cards[id] = entry;
        list.appendChild(entry.card);
      } else {
        var device = entry.card.querySelector('.device-login-request__device');
        if (device) device.textContent = String(item.browser || tr('unknownDevice', 'Unknown device'));
      }
      entry.expiresAt = Date.now() + Math.max(0, parseInt(item.expires_in, 10) || 0) * 1000;
    });

    Object.keys(cards).forEach(function (id) {
      if (seen[id]) return;
      if (cards[id].card.parentNode) cards[id].card.parentNode.removeChild(cards[id].card);
      delete cards[id];
    });

    var hasPending = Object.keys(cards).length > 0;
    list.hidden = !hasPending;
    empty.hidden = hasPending;
    updateTicks();
    if (!tickTimer) tickTimer = window.setInterval(updateTicks, 1000);
  }

  async function poll() {
    if (document.hidden) return;

    try {
      var response = await fetch('/api/mobile/status', {
        credentials: 'same-origin',
        headers: {
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest'
        }
      });

      if (response.status === 401) {
        window.location.href = '/login?redirect_to=' + encodeURIComponent(window.location.pathname);
        return;
      }

      var data = await response.json().catch(function () {
        return {};
      });
      if (!response.ok || data.ok === false) {
        setStatus(tr('statusError', "Couldn't check for requests. Check your connection."));
        schedule(Math.max(5, basePoll));
        return;
      }

      var section = data.sections ? data.sections['device-login'] : null;
      var pending = section && Array.isArray(section.pending) ? section.pending : [];
      render(pending);
      var next = Math.min(basePoll, Math.max(1, parseInt(data.poll_after, 10) || basePoll));
      if (section && section.poll_after) {
        next = Math.min(next, Math.max(1, parseInt(section.poll_after, 10) || next));
      }
      schedule(next);
    } catch (error) {
      setStatus(tr('statusError', "Couldn't check for requests. Check your connection."));
      schedule(Math.max(5, basePoll));
    }
  }

  async function decide(action, id, code) {
    if (busy) return;
    busy = true;
    var buttons = list.querySelectorAll('button');
    buttons.forEach(function (button) {
      button.disabled = true;
    });
    setStatus('');

    try {
      var body = new URLSearchParams();
      body.set('_csrf', csrf);
      body.set('id', id);
      if (action === 'approve') body.set('code', String(code || ''));
      var response = await fetch(action === 'approve' ? '/device-login/approve' : '/device-login/deny', {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Content-Type': 'application/x-www-form-urlencoded',
          'X-Requested-With': 'XMLHttpRequest',
          'Accept': 'application/json'
        },
        body: body.toString()
      });
      var data = await response.json().catch(function () {
        return {};
      });
      if (!response.ok || !data.ok) {
        setStatus(data.message || tr(
          action === 'approve' ? 'approveError' : 'denyError',
          action === 'approve'
            ? "Couldn't approve the sign-in. Try again."
            : "Couldn't cancel the sign-in. Try again."
        ));
      } else {
        setStatus(tr(action === 'approve' ? 'approved' : 'denied',
          action === 'approve' ? 'Approved. Check the computer.' : 'Sign-in request cancelled.'));
      }
    } catch (error) {
      setStatus(tr(
        action === 'approve' ? 'approveError' : 'denyError',
        "Couldn't approve the sign-in. Try again."
      ));
    } finally {
      busy = false;
      var current = list.querySelectorAll('button');
      current.forEach(function (button) {
        button.disabled = false;
      });
      setTimeout(poll, 300);
    }
  }

  list.addEventListener('click', function (event) {
    var target = event.target;
    if (!target || typeof target.closest !== 'function') return;
    var button = target.closest('[data-device-login-action]');
    if (!button) return;
    var card = button.closest('[data-device-login-id]');
    if (!card) return;
    var action = button.getAttribute('data-device-login-action');
    var codeInput = card.querySelector('[data-device-login-code]');
    var choice = button.getAttribute('data-device-login-choice');
    var code = choice !== null ? choice : (codeInput ? codeInput.value.trim() : '');
    if (action === 'approve' && code === '') {
      setStatus(tr('enterCode', 'Enter the code'));
      if (codeInput) codeInput.focus();
      return;
    }
    void decide(action, card.getAttribute('data-device-login-id'), code);
  });

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      stopTimers();
    } else {
      poll();
    }
  });

  render([]);
  poll();
})();
