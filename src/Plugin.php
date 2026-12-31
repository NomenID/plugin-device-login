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
use Nomen\Src\SecurityPolicy;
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

    /** 两步验证可选因子：只有之前成功用过手机确认的账号才给，避免把没绑定手机的账号锁在外面。 */
    public static function secondFactors(array $factors, int $userId, ?string $firstFactor = null): array
    {
        if (!(bool)PluginSettings::get(self::SLUG, 'second_factor', true)) {
            return $factors;
        }
        if (in_array($firstFactor, ['qrlogin', 'device-login'], true) || self::isMobileRequest()) {
            return $factors;
        }
        try {
            if (!Store::hasApprovedForUser($userId)) {
                return $factors;
            }
        } catch (\Throwable $e) {
            error_log('[device-login] 读取手机确认历史失败: ' . $e->getMessage());

            return $factors;
        }

        $factors['device_approval'] = [
            'type' => 'device_approval',
            'label' => 'Confirm sign-in',
            'icon' => 'phone',
            'input_type' => '',
            'placeholder' => '',
            'redirect' => self::START_PATH . '?mode=2fa',
        ];

        return $factors;
    }

    /** 普通账号用 3 选 1，管理员和 every_login 站点手输 3 位。 */
    public static function matchingMode(array $user): string
    {
        $setting = (string)PluginSettings::get(self::SLUG, 'matching', 'auto');
        if (in_array($setting, ['choices', 'typing'], true)) {
            return $setting;
        }
        if (SecurityPolicy::mode() === 'every_login') {
            return 'typing';
        }

        $role = strtolower((string)($user['role'] ?? ''));

        return in_array($role, ['admin', 'administrator'], true) ? 'typing' : 'choices';
    }

    /**
     * 三个两位数候选，包含正确答案但不在接口里标出哪一个。用请求 id + 正确码派生，
     * 同一条请求每次返回同一组，只是顺序会打乱。
     *
     * @param array<string, mixed> $row
     * @return string[]
     */
    public static function choicesFor(array $row): array
    {
        $correct = str_pad(trim((string)$row['code']), 2, '0', STR_PAD_LEFT);
        $seed = hash('sha256', 'device-login-choice:' . (int)$row['id'] . ':' . $correct);
        $choices = [$correct];

        for ($i = 0; count($choices) < 3 && $i < 100; $i++) {
            $value = (int)(hexdec(substr(hash('sha256', $seed . ':' . $i), 0, 4)) % 100);
            $choice = str_pad((string)$value, 2, '0', STR_PAD_LEFT);
            if (!in_array($choice, $choices, true)) {
                $choices[] = $choice;
            }
        }

        shuffle($choices);

        return $choices;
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
            $matching = strlen(trim((string)$row['code'])) === 2 ? 'choices' : 'typing';
            $item = [
                'id' => (string)$row['id'],
                'browser' => (string)$row['device'],
                'ip' => (string)$row['ip'],
                'location' => GeoIP::available() ? (string)$row['location'] : '',
                'matching' => $matching,
                'purpose' => (string)($row['purpose'] ?? 'login'),
                'expires_in' => max(0, $expires - $now),
            ];
            if ($matching === 'choices') {
                $item['choices'] = self::choicesFor($row);
            }
            $pending[] = $item;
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

    private static function isMobileRequest(): bool
    {
        return (bool)preg_match('/Android|iPhone|iPad|iPod|Mobile/i', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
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
            'twoStep' => t('Two-step verification'),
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
