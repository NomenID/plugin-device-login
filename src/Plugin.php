<?php
/*
 * Copyright (c) 2025-2026 Yunyun (Wang Yaoze)
 * Licensed under the Apache License, Version 2.0.
 * See the LICENSE file in this repository for the full text.
 * Source: https://github.com/NomenID/plugin-device-login
 * Project: https://nomenid.org/w/plugin-device-login
 */

namespace Nomen\Plugin\DeviceLogin;

use Nomen\Src\GeoIP;
use Nomen\Src\Hooks;
use Nomen\Src\Nav;
use Nomen\Src\PluginSettings;
use Nomen\Src\Plugins;
use Nomen\Src\Session;
use Nomen\Src\Url;

final class Plugin
{
    public const SLUG = 'device-login';
    public const SCOPE = 'device-login';
    public const START_PATH = '/device-login/start';
    public const CONFIRM_PATH = '/device-login/confirm';

    public static function boot(): void
    {
        Nav::add('device-login-confirm', [
            'label' => 'Confirm sign-in',
            'href' => self::CONFIRM_PATH,
            'icon' => self::SLUG,
            'order' => 16,
            'group' => 'user',
            'visible' => static fn(?int $uid): bool => $uid !== null && $uid > 0,
        ]);

        Plugins::route('GET', self::START_PATH, [Controller::class, 'startPage']);
        Plugins::route('GET', self::CONFIRM_PATH, [Controller::class, 'confirmPage']);
        Plugins::route('POST', '/device-login/create', [Controller::class, 'create']);
        Plugins::route('POST', '/device-login/status', [Controller::class, 'status']);
        Plugins::route('POST', '/device-login/approve', [Controller::class, 'approve']);
        Plugins::route('POST', '/device-login/deny', [Controller::class, 'deny']);

        if (session_status() === PHP_SESSION_ACTIVE && (int)Session::get('user_id') > 0) {
            Hooks::add('layout.head', [self::class, 'layoutHead']);
            Plugins::script(self::SLUG, 'mobile-status.js');
        }
    }

    public static function layoutHead(string $html, string $layout = 'default'): string
    {
        if ((int)Session::get('user_id') <= 0) {
            return $html;
        }

        $label = htmlspecialchars(t('Confirm sign-in'), ENT_QUOTES, 'UTF-8');
        $hint = htmlspecialchars(t('A computer is asking to sign in to your account. Check the code on the computer screen.'), ENT_QUOTES, 'UTF-8');

        return $html
            . '<meta name="nomen-device-login" content="' . self::mobilePollAfter() . '"'
            . ' data-label="' . $label . '" data-hint="' . $hint . '">';
    }

    /** boot() 在 CLI 里也会跑，那时还没有 t()，所以导航文案在渲染期再翻译。 */
    public static function navItems(array $items, ?int $userId): array
    {
        foreach ($items as $index => $item) {
            if (!is_array($item) || (string)($item['href'] ?? '') !== self::CONFIRM_PATH) {
                continue;
            }
            $items[$index]['label'] = t('Confirm sign-in');
        }

        return $items;
    }

    /** 登录页「更多登录方式」里的入口。 */
    public static function loginMethod(array $methods): array
    {
        $methods[] = [
            'id' => self::SLUG,
            'label' => t('Sign in on your phone'),
            'url' => Url::to(self::START_PATH),
        ];

        return $methods;
    }

    /** 确认页要读待确认列表，单独一个 scope 把关；老 token 不会因为这个插件后装就自动能看。 */
    public static function oauthScopes(array $scopes): array
    {
        $scopes[self::SCOPE] = [
            'description' => t('See sign-in requests waiting for confirmation'),
            'risk' => 'medium',
        ];

        return $scopes;
    }

    /** mobile.status 钩子：只给当前账号自己的待确认请求。 */
    public static function mobileStatus(array $sections, array $context): array
    {
        $userId = (int)($context['user_id'] ?? 0);
        if ($userId <= 0) {
            return $sections;
        }

        $via = (string)($context['via'] ?? 'token');
        $scopes = is_array($context['scopes'] ?? null) ? $context['scopes'] : [];
        if ($via !== 'session' && !in_array(self::SCOPE, $scopes, true)) {
            return $sections;
        }

        $rows = Store::pendingForUser($userId, 1);
        if ($rows === []) {
            return $sections;
        }

        $now = time();
        $pending = [];
        foreach ($rows as $row) {
            $expires = strtotime((string)$row['expires_at'] . ' UTC') ?: 0;
            if ($expires <= $now) {
                continue;
            }
            $pending[] = [
                'id' => (string)$row['id'],
                'browser' => (string)$row['device'],
                'ip' => (string)$row['ip'],
                'location' => GeoIP::available() ? (string)$row['location'] : '',
                'expires_in' => max(0, $expires - $now),
            ];
        }
        if ($pending === []) {
            return $sections;
        }

        $sections[self::SLUG] = [
            'poll_after' => self::mobilePollAfter(),
            'pending' => $pending,
        ];

        return $sections;
    }

    /** 手机端确认页的轮询间隔（秒）；跟电脑端的 poll_interval 设置共用，手机端最少 1 秒。 */
    public static function mobilePollAfter(): int
    {
        return max(1, (int)ceil(self::pollInterval() / 1000));
    }

    public static function ttl(): int
    {
        $ttl = (int)PluginSettings::get(self::SLUG, 'ttl', 90);

        return max(60, min(120, $ttl));
    }

    public const POLL_DEFAULT_MS = 1000;
    public const POLL_MIN_MS = 250;
    public const POLL_MAX_MS = 10000;

    public static function pollInterval(): int
    {
        $poll = (int)PluginSettings::get(self::SLUG, 'poll_interval', self::POLL_DEFAULT_MS);
        if ($poll < self::POLL_MIN_MS) {
            return self::POLL_DEFAULT_MS;
        }

        return min(self::POLL_MAX_MS, $poll);
    }

    /** @return array<string,string> */
    public static function startStrings(): array
    {
        return [
            'identifierLabel' => t('Username or email'),
            'identifierPlaceholder' => t('Username or email'),
            'submit' => t('Continue'),
            'missingIdentifier' => t('Enter a username or email address'),
            'notFound' => t('No accounts found.'),
            'rate' => t('Too many attempts. Try again later.'),
            'waiting' => t('Waiting for confirmation…'),
            'codeLabel' => t('Code on the computer'),
            'phoneHint' => t('On your phone, open Sign-in confirmation in the app or on this site.'),
            'expiresIn' => t('Expires in {:n}s'),
            'expired' => t('This request expired. Try again.'),
            'refresh' => t('Try again'),
            'confirmed' => t('Confirmed. Signing you in…'),
            'denied' => t('Sign-in was cancelled.'),
            'createError' => t("Couldn't create the request. Try again."),
            'statusError' => t("Couldn't check for requests. Check your connection."),
        ];
    }

    /** @return array<string,string> */
    public static function confirmStrings(): array
    {
        return [
            'empty' => t('No requests waiting.'),
            'emptyHint' => t('Keep this page open. A new request will appear here.'),
            'codeLabel' => t('Code on the computer'),
            'enterCode' => t('Enter the code'),
            'ipAddress' => t('IP address'),
            'approve' => t('Approve'),
            'deny' => t('Cancel'),
            'approved' => t('Approved. Check the computer.'),
            'denied' => t('Sign-in request cancelled.'),
            'approveError' => t("Couldn't confirm the sign-in. Try again."),
            'denyError' => t("Couldn't cancel the sign-in. Try again."),
            'statusError' => t("Couldn't check for requests. Check your connection."),
            'expiresIn' => t('Expires in {:n}s'),
            'expired' => t('Expired'),
            'signedInAs' => t('Signed in as @{:username}'),
            'unknownDevice' => t('Unknown device'),
        ];
    }
}
