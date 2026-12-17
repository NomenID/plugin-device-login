/*
 * Copyright (c) 2025-2026 Yunyun (Wang Yaoze)
 * Licensed under the Apache License, Version 2.0.
 */

(function () {
  'use strict';

  var meta = document.getElementById('nomen-device-login');
  if (!meta) return;
  if (location.pathname.indexOf('/device-login/confirm') === 0) return;

  var mobile = false;
  try {
    mobile = window.matchMedia && window.matchMedia('(hover: none) and (pointer: coarse)').matches;
  } catch (error) {
    mobile = false;
  }
  if (!mobile && !/Android|iPhone|iPad|iPod|Mobile/i.test(navigator.userAgent || '')) return;

  var storedPoll = parseInt(meta.getAttribute('content'), 10);
  var basePoll = Math.max(1, storedPoll || 1);
  var label = meta.getAttribute('data-label') || 'Confirm sign-in';
  var hint = meta.getAttribute('data-hint') || '';
  var timer = null;
  var stopped = false;
  var banner = null;

  function ensureBanner() {
    if (banner) return banner;
    banner = document.createElement('a');
    banner.className = 'device-login-notice';
    banner.href = '/device-login/confirm';
    banner.hidden = true;
    banner.setAttribute('role', 'status');
    if (hint) banner.title = hint;
    document.body.appendChild(banner);
    return banner;
  }

  function render(pending) {
    var notice = ensureBanner();
    if (!pending.length) {
      notice.hidden = true;
      return;
    }
    var item = pending[0] || {};
    notice.textContent = label + (item.code ? ' · ' + item.code : '');
    notice.hidden = false;
  }

  function clearTimer() {
    if (timer) {
      clearTimeout(timer);
      timer = null;
    }
  }

  function schedule(seconds) {
    clearTimer();
    if (stopped || document.hidden) return;
    timer = window.setTimeout(poll, Math.max(1, seconds) * 1000);
  }

  async function poll() {
    if (stopped || document.hidden) return;
    try {
      var response = await fetch('/api/mobile/status', {
        credentials: 'same-origin',
        headers: {
          'Accept': 'application/json',
          'X-Requested-With': 'XMLHttpRequest'
        }
      });
      if (response.status === 401 || response.status === 403) {
        stopped = true;
        clearTimer();
        return;
      }
      var data = await response.json().catch(function () {
        return {};
      });
      if (response.status === 429) {
        schedule(parseInt(data.poll_after, 10) || 5);
        return;
      }
      if (!response.ok || data.ok === false) {
        schedule(Math.max(5, basePoll));
        return;
      }
      var section = data.sections ? data.sections['device-login'] : null;
      var pending = section && Array.isArray(section.pending) ? section.pending : [];
      render(pending);
      schedule(basePoll);
    } catch (error) {
      schedule(Math.max(5, basePoll));
    }
  }

  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      clearTimer();
    } else {
      poll();
    }
  });

  poll();
})();
