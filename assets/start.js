/*
 * Copyright (c) 2025-2026 Yunyun (Wang Yaoze)
 * Licensed under the Apache License, Version 2.0.
 */

(function () {
  'use strict';

  var mounted = new WeakSet();
  var scanQueued = false;

  function make(tag, className, text) {
    var node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined) node.textContent = text;
    return node;
  }

  function mount(container) {
    if (mounted.has(container)) return;
    if (!container.isConnected) return;
    mounted.add(container);

    var strings = {};
    try {
      strings = JSON.parse(container.dataset.strings || '{}');
    } catch (error) {
      strings = {};
    }

    function tr(key, fallback) {
      return strings[key] || fallback;
    }

    var csrf = container.getAttribute('data-csrf') || '';
    var redirectTo = container.getAttribute('data-redirect') || '/dashboard';
    var mode = container.getAttribute('data-mode') || 'login';

    var token = '';
    var code = '';
    var pollMs = 1000;
    var expiresAt = 0;
    var pollTimer = null;
    var tickTimer = null;

    var form = make('form', 'device-login-form');
    form.setAttribute('novalidate', '');
    var label = make('label', 'device-login-field');
    var labelText = make('span', 'device-login-field__label', tr('identifierLabel', 'Username or email'));
    var input = make('input', 'device-login-field__input');
    input.type = 'text';
    input.name = 'identifier';
    input.autocomplete = 'username';
    input.autocapitalize = 'none';
    input.spellcheck = false;
    input.placeholder = tr('identifierPlaceholder', 'Your username or email');
    label.appendChild(labelText);
    label.appendChild(input);
    var submit = make('button', 'device-login-primary', tr('submit', 'Continue'));
    submit.type = 'submit';
    var error = make('p', 'device-login-error');
    error.setAttribute('role', 'alert');
    error.hidden = true;
    form.appendChild(label);
    form.appendChild(submit);
    form.appendChild(error);

    var codePanel = make('div', 'device-login-code');
    codePanel.hidden = true;
    var codeLabel = make('span', 'device-login-code__label', tr('codeLabel', 'Code on this computer'));
    var codeValue = make('strong', 'device-login-code__value', '');
    var codeHint = make('p', 'device-login-code__hint', tr('phoneHint', 'On your phone, open Sign-in confirmation in the app or on this site.'));
    codePanel.appendChild(codeLabel);
    codePanel.appendChild(codeValue);
    codePanel.appendChild(codeHint);

    var status = make('p', 'device-login-status');
    status.setAttribute('role', 'status');
    status.setAttribute('aria-live', 'polite');
    var statusText = make('span', '', tr('waiting', 'Waiting for confirmation…'));
    var countdown = make('span', 'device-login-countdown', '');
    status.appendChild(statusText);
    status.appendChild(countdown);
    status.hidden = true;

    var refresh = make('button', 'device-login-refresh', tr('refresh', 'Try again'));
    refresh.type = 'button';
    refresh.hidden = true;

    container.appendChild(form);
    container.appendChild(codePanel);
    container.appendChild(status);
    container.appendChild(refresh);

    function showError(text) {
      error.textContent = text;
      error.hidden = !text;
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

    function setBusy(busy) {
      submit.disabled = busy;
      input.disabled = busy;
    }

    function showForm() {
      stopTimers();
      token = '';
      code = '';
      codePanel.hidden = true;
      status.hidden = true;
      refresh.hidden = true;
      showError('');
      form.hidden = false;
      setBusy(false);
      input.focus();
    }

    function updateCountdown() {
      if (!code || !expiresAt) return;
      var seconds = Math.max(0, Math.ceil((expiresAt - Date.now()) / 1000));
      countdown.textContent = ' · ' + tr('expiresIn', 'Expires in {:n}s').replace('{:n}', String(seconds));
      if (seconds <= 0 && pollTimer === null) {
        statusText.textContent = tr('expired', 'This request expired.');
        countdown.textContent = '';
        refresh.hidden = false;
        stopTimers();
      }
    }

    function schedule(delay) {
      if (pollTimer) {
        clearTimeout(pollTimer);
        pollTimer = null;
      }
      if (!token || document.hidden) return;
      pollTimer = window.setTimeout(poll, Math.max(500, delay));
    }

    async function create(identifier, secondFactor) {
      stopTimers();
      token = '';
      code = '';
      showError('');
      setBusy(true);

      try {
        var body = new URLSearchParams();
        body.set('_csrf', csrf);
        body.set('mode', secondFactor ? '2fa' : 'login');
        if (!secondFactor) body.set('identifier', identifier);
        body.set('redirect_to', redirectTo);
        var response = await fetch('/device-login/create', {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'X-Requested-With': 'XMLHttpRequest'
          },
          body: body.toString()
        });
        var data = await response.json().catch(function () {
          return {};
        });
        if (!response.ok || !data.ok) {
          showError(data.message || tr('createError', "Couldn't create the request. Try again."));
          setBusy(false);
          if (secondFactor) refresh.hidden = false;
          return;
        }
        token = String(data.token || '');
        code = String(data.code || '');
        pollMs = Math.max(250, parseInt(data.poll, 10) || 1000);
        expiresAt = Date.now() + Math.max(1, parseInt(data.expires_in, 10) || 90) * 1000;
        form.hidden = true;
        codeValue.textContent = code;
        codePanel.hidden = false;
        status.hidden = false;
        statusText.textContent = tr('waiting', 'Waiting for confirmation…');
        refresh.hidden = true;
        setBusy(false);
        updateCountdown();
        tickTimer = window.setInterval(updateCountdown, 1000);
        schedule(pollMs);
      } catch (requestError) {
        showError(tr('createError', "Couldn't create the request. Try again."));
        setBusy(false);
        if (secondFactor) refresh.hidden = false;
      }
    }

    async function poll() {
      if (!token || document.hidden) return;
      if (Date.now() > expiresAt + 2000) {
        statusText.textContent = tr('expired', 'This request expired.');
        countdown.textContent = '';
        refresh.hidden = false;
        stopTimers();
        return;
      }

      try {
        var body = new URLSearchParams();
        body.set('token', token);
        var response = await fetch('/device-login/status', {
          method: 'POST',
          credentials: 'same-origin',
          headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
            'X-Requested-With': 'XMLHttpRequest'
          },
          body: body.toString()
        });
        var data = await response.json().catch(function () {
          return {};
        });

        if (response.status === 429 || data.state === 'rate') {
          var retry = Number(data.retry_after);
          schedule(Number.isFinite(retry) && retry > 0 ? retry * 1000 : 1000);
          return;
        }

        if (data.success) {
          statusText.textContent = tr('confirmed', 'Confirmed. Signing you in…');
          countdown.textContent = '';
          refresh.hidden = true;
          stopTimers();
          window.setTimeout(function () {
            window.location.href = data.redirect || redirectTo;
          }, 700);
          return;
        }

        if (data.state === '2fa') {
          stopTimers();
          window.location.href = data.redirect || '/2fa/verify';
          return;
        }

        if (data.state === 'denied') {
          stopTimers();
          token = '';
          codePanel.hidden = true;
          statusText.textContent = tr('denied', 'Sign-in was cancelled.');
          countdown.textContent = '';
          refresh.hidden = false;
          return;
        }

        if (data.state === 'expired' || data.state === 'invalid' || data.state === 'consumed') {
          stopTimers();
          token = '';
          codePanel.hidden = true;
          statusText.textContent = tr('expired', 'This request expired.');
          countdown.textContent = '';
          refresh.hidden = false;
          return;
        }

        if (data.state === 'pending') {
          schedule(pollMs);
          return;
        }

        schedule(pollMs);
      } catch (requestError) {
        statusText.textContent = tr('statusError', "Couldn't check the request. Check your connection.");
        countdown.textContent = '';
        schedule(Math.max(3000, pollMs * 2));
      }
    }

    form.addEventListener('submit', function (event) {
      event.preventDefault();
      var identifier = input.value.trim();
      if (!identifier) {
        showError(tr('missingIdentifier', 'Enter your username or email.'));
        input.focus();
        return;
      }
      void create(identifier);
    });

    refresh.addEventListener('click', function () {
      if (mode === '2fa') {
        void create('', true);
      } else {
        showForm();
      }
    });

    document.addEventListener('visibilitychange', function () {
      if (!token) return;
      if (document.hidden) {
        if (pollTimer) {
          clearTimeout(pollTimer);
          pollTimer = null;
        }
      } else {
        poll();
      }
    });

    if (mode === '2fa') {
      form.hidden = true;
      void create('', true);
    }
  }

  function scan() {
    scanQueued = false;
    document.querySelectorAll('[data-device-login-start]').forEach(mount);
  }

  function queueScan() {
    if (scanQueued) return;
    scanQueued = true;
    window.requestAnimationFrame(scan);
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', queueScan);
  } else {
    queueScan();
  }
})();
