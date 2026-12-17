<?php
/*
 * Copyright (c) 2025-2026 Yunyun (Wang Yaoze)
 * Licensed under the Apache License, Version 2.0.
 * See the LICENSE file in this repository for the full text.
 * Source: https://github.com/NomenID/plugin-device-login
 * Project: https://nomenid.org/w/plugin-device-login
 */

/**
 * @var string $csrf
 * @var string $username
 * @var array<string,string> $strings
 * @var string $sitename
 * @var int $poll
 */
$jsonFlags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<div class="auth-container">
<div class="device-login-confirm"
     data-device-login-confirm
     data-csrf="<?= htmlspecialchars($csrf) ?>"
     data-username="<?= htmlspecialchars($username) ?>"
     data-poll="<?= max(1, (int)($poll ?? 1)) ?>">
    <script type="application/json" id="device-login-confirm-strings"><?= json_encode($strings, $jsonFlags) ?></script>

    <h1 class="device-login-confirm__title"><?= t('Confirm sign-in') ?></h1>
    <p class="device-login-confirm__lead"><?= t('A computer is asking to sign in to your account. Check the code on the computer screen.') ?></p>
    <p class="device-login-confirm__account"><?= t('Signed in as @{:username}', ['username' => $username]) ?></p>

    <div class="device-login-confirm__list" data-device-login-list aria-live="polite"></div>

    <div class="device-login-confirm__empty" data-device-login-empty>
        <p class="device-login-confirm__empty-title"><?= t('No requests waiting.') ?></p>
        <p class="device-login-confirm__empty-hint"><?= t('Keep this page open. A new request will appear here.') ?></p>
    </div>

    <p class="device-login-confirm__status" data-device-login-status role="status" hidden></p>

    <noscript>
        <p class="device-login-confirm__error"><?= t('Turn on JavaScript to continue.') ?></p>
    </noscript>
</div>
</div>
