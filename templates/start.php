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
 * @var string $redirectTo
 * @var array<string,string> $strings
 * @var string $logo
 * @var string $sitename
 * @var string $mode
 */
$jsonFlags = JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
$twoFactor = ($mode ?? 'login') === '2fa';
$backUrl = $twoFactor
    ? '/2fa/verify'
    : \Nomen\Src\Url::to('/login', $redirectTo !== '/dashboard' ? ['redirect_to' => $redirectTo] : []);
?>
<div class="device-login-start">
    <div class="device-login-start__card">
        <?php if ($logo !== ''): ?>
            <img class="device-login-start__logo" src="<?= htmlspecialchars($logo) ?>" alt="" width="44" height="44">
        <?php endif; ?>
        <h1 class="device-login-start__title"><?= $twoFactor ? t('Confirm sign-in') : t('Sign in on your phone') ?></h1>
        <?php if (!$twoFactor): ?>
            <p class="device-login-start__lead"><?= t('Enter your username or email, then confirm the request on a phone signed in to the same account.') ?></p>
        <?php endif; ?>

        <div class="device-login-entry"
             data-device-login-start
             data-csrf="<?= htmlspecialchars($csrf) ?>"
             data-redirect="<?= htmlspecialchars($redirectTo) ?>"
             data-mode="<?= $twoFactor ? '2fa' : 'login' ?>"
             data-strings="<?= htmlspecialchars((string)json_encode($strings, $jsonFlags), ENT_QUOTES, 'UTF-8') ?>"></div>

        <p class="device-login-start__alt">
            <a href="<?= htmlspecialchars($backUrl) ?>"><?= $twoFactor ? t('Back') : t('Use another sign-in method') ?></a>
        </p>

        <noscript>
            <p class="device-login-start__noscript"><?= t('Turn on JavaScript to continue.') ?></p>
        </noscript>
    </div>
</div>
