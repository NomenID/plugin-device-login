<?php
/*
 * Copyright (c) 2025-2026 Yunyun (Wang Yaoze)
 * Licensed under the Apache License, Version 2.0.
 * See the LICENSE file in this repository for the full text.
 * Source: https://github.com/NomenID/plugin-device-login
 * Project: https://nomenid.org/w/plugin-device-login
 */

namespace Nomen\Plugin\DeviceLogin;

use Nomen\Controllers\AuthController;
use Nomen\Controllers\TwoFactorController;
use Nomen\Src\ActivityLog;
use Nomen\Src\Brand;
use Nomen\Src\Csrf;
use Nomen\Src\Database;
use Nomen\Src\GeoIP;
use Nomen\Src\Hooks;
use Nomen\Src\OAuthTokens;
use Nomen\Src\RateLimiter;
use Nomen\Src\Response;
use Nomen\Src\Session;

final class Controller
{
    private const STATUS_RATE_PER_SECOND = 5;
    private const STATUS_RATE_PER_MINUTE = 200;

    public static function startPage(): void
    {
        $mode = (string)($_GET['mode'] ?? '') === '2fa' ? '2fa' : 'login';

        header('Cache-Control: no-store, private');

        if ($mode === '2fa') {
            $pending = Session::get('2fa_pending');
            if (!is_array($pending) || empty($pending['user_id'])) {
                Response::redirect('/2fa/verify');
            }
            $redirect = AuthController::safeRedirectPath((string)($pending['redirect_to'] ?? '/dashboard'));
        } else {
            if ((int)Session::get('user_id') > 0) {
                Response::redirect('/dashboard');
            }
            $redirect = AuthController::safeRedirectPath($_GET['redirect_to'] ?? '/dashboard');
        }

        Response::view('@device-login/start', [
            'title' => $mode === '2fa' ? t('Confirm sign-in') : t('Sign in on your phone'),
            'csrf' => Csrf::getToken(),
            'redirectTo' => $redirect,
            'mode' => $mode,
            'strings' => Plugin::startStrings(),
            'logo' => (string)Brand::get('logo'),
            'sitename' => (string)Brand::get('name'),
        ], 'default');
    }

    public static function confirmPage(): void
    {
        $userId = (int)Session::get('user_id');
        if ($userId <= 0) {
            Response::redirect('/login?redirect_to=' . rawurlencode(Plugin::CONFIRM_PATH));
        }

        header('Cache-Control: no-store, private');
        header('Referrer-Policy: same-origin');

        Response::view('@device-login/confirm', [
            'title' => t('Confirm sign-in'),
            'csrf' => Csrf::getToken(),
            'username' => (string)Session::get('username', ''),
            'strings' => Plugin::confirmStrings(),
            'poll' => Plugin::mobilePollAfter(),
            'sitename' => (string)Brand::get('name'),
        ], 'default');
    }

    public static function create(): void
    {
        if (!Csrf::validate($_POST['_csrf'] ?? null)) {
            self::jsonError(t('Invalid request, try again'), 403);
        }

        $ip = self::ip();
        if (Store::countRecentByIp($ip, 60) >= 10) {
            self::jsonError(t('Too many attempts. Try again later.'), 429, 'rate');
        }

        $mode = (string)($_POST['mode'] ?? 'login') === '2fa' ? '2fa' : 'login';
        $purpose = 'login';

        if ($mode === '2fa') {
            $pending = Session::get('2fa_pending');
            if (!is_array($pending) || empty($pending['user_id'])) {
                self::jsonError(t('Verification session expired — sign in again'), 401, '2fa');
            }

            $config = require dirname(__DIR__, 3) . '/config/app.php';
            $pendingTtl = (int)($config['two_factor_pending_ttl'] ?? 600);
            if (time() - (int)($pending['created_at'] ?? 0) > $pendingTtl) {
                Session::remove('2fa_pending');
                self::jsonError(t('Verification session expired — sign in again'), 401, '2fa');
            }

            $user = self::findUserById((int)$pending['user_id']);
            if ($user === null) {
                self::jsonError(t('This account has been disabled.'), 403, 'account');
            }
            $redirect = AuthController::safeRedirectPath((string)($pending['redirect_to'] ?? '/dashboard'));
            $purpose = '2fa';
        } else {
            $identifier = trim((string)($_POST['identifier'] ?? ''));
            if ($identifier === '') {
                self::jsonError(t('Enter a username or email address'), 400, 'identifier');
            }
            $user = self::findUser($identifier);
            if ($user === null) {
                self::jsonError(t('No accounts found.'), 404, 'identifier');
            }
            $redirect = AuthController::safeRedirectPath($_POST['redirect_to'] ?? '/dashboard');
        }

        $userId = (int)$user['id'];
        $token = Store::newToken();
        $matching = Plugin::matchingMode($user);
        $code = $matching === 'typing'
            ? str_pad((string)random_int(0, 999), 3, '0', STR_PAD_LEFT)
            : str_pad((string)random_int(0, 99), 2, '0', STR_PAD_LEFT);
        $ttl = Plugin::ttl();
        $uag = (string)($_SERVER['HTTP_USER_AGENT'] ?? '');
        $device = Device::describe($uag);

        Store::expirePendingForUser($userId);
        Store::create(
            Store::tokenHash($token),
            Store::sessionHash(),
            $userId,
            $code,
            $redirect,
            $ip,
            $device,
            GeoIP::available() ? mb_substr(GeoIP::getLocation($ip), 0, 120, 'UTF-8') : '',
            $ttl,
            $purpose
        );

        Hooks::run('devicelogin.created', [$userId, $redirect, $device]);

        header('Cache-Control: no-store, private');
        Response::json([
            'ok' => true,
            'token' => $token,
            'code' => $code,
            'matching' => $matching,
            'expires_in' => $ttl,
            'poll' => Plugin::pollInterval(),
        ]);
    }

    public static function status(): void
    {
        header('Cache-Control: no-store, private');

        $retry = self::statusRateLimit();
        if ($retry !== null) {
            header('Retry-After: ' . $retry);
            Response::json([
                'ok' => false,
                'state' => 'rate',
                'retry_after' => $retry,
            ], 429);
        }

        $token = (string)($_POST['token'] ?? '');
        if (!preg_match('/^[A-Za-z0-9_-]{40,64}$/', $token)) {
            Response::json(['ok' => false, 'state' => 'invalid'], 400);
        }

        $row = Store::findForSession($token, Store::sessionHash());
        if (!$row) {
            Response::json(['ok' => false, 'state' => 'invalid'], 404);
        }

        $now = time();
        $expires = strtotime((string)$row['expires_at'] . ' UTC') ?: 0;

        if ($row['state'] === 'pending' && $expires <= $now) {
            Store::expire((int)$row['id']);
            Response::json(['ok' => false, 'state' => 'expired']);
        }

        if ($row['state'] === 'approved') {
            if ($expires <= $now || !Store::consume($token, Store::sessionHash())) {
                Response::json(['ok' => false, 'state' => 'expired']);
            }

            if ((string)($row['purpose'] ?? 'login') === '2fa') {
                $pending = Session::get('2fa_pending');
                if (!is_array($pending) || (int)($pending['user_id'] ?? 0) !== (int)$row['user_id']) {
                    Response::json(['ok' => false, 'state' => 'expired']);
                }

                $config = require dirname(__DIR__, 3) . '/config/app.php';
                $pendingTtl = (int)($config['two_factor_pending_ttl'] ?? 600);
                if (time() - (int)($pending['created_at'] ?? 0) > $pendingTtl) {
                    Session::remove('2fa_pending');
                    Response::json(['ok' => false, 'state' => 'expired']);
                }

                (new TwoFactorController())->completeSecondFactorFromPlugin('device_approval');
                return;
            }

            $stmt = Database::getInstance()->prepare(
                'SELECT id, username, role, email_verified, two_factor_policy, two_factor_disabled, locale, skin
                   FROM users WHERE id = :id LIMIT 1'
            );
            $stmt->execute([':id' => (int)$row['user_id']]);
            $user = $stmt->fetch();
            if (!$user) {
                Response::json(['ok' => false, 'state' => 'expired']);
            }

            Hooks::run('devicelogin.login', [$user]);

            Session::regenerate();
            if (AuthController::beginSecondFactorIfNeeded(
                $user,
                'device-login',
                (string)$row['redirect_to'],
                false
            )) {
                Response::json([
                    'ok' => true,
                    'success' => false,
                    'state' => '2fa',
                    'redirect' => '/2fa/verify',
                ]);
                return;
            }

            AuthController::finishLogin(
                $user,
                (string)$row['redirect_to'],
                false,
                true,
                [],
                'device-login'
            );
        }

        Response::json([
            'ok' => true,
            'state' => (string)$row['state'],
            'expires_in' => max(0, $expires - $now),
        ]);
    }

    public static function approve(): void
    {
        header('Cache-Control: no-store, private');
        $actor = self::actor();
        $userId = $actor['user_id'];
        self::assertDecisionRate($userId);

        $input = self::input();
        $id = (int)($input['id'] ?? 0);
        $row = $id > 0 ? Store::findByUser($id, $userId) : null;
        if (!$row) {
            self::jsonError(t('This sign-in request no longer exists.'), 404, 'invalid');
        }

        $expires = strtotime((string)$row['expires_at'] . ' UTC') ?: 0;
        if ($row['state'] === 'pending' && $expires <= time()) {
            Store::expire((int)$row['id']);
            self::jsonError(t('This request expired. Try again.'), 410, 'expired');
        }
        if ($row['state'] !== 'pending') {
            self::jsonError(t('This sign-in request was already handled.'), 409, (string)$row['state']);
        }

        $code = trim((string)($input['code'] ?? ''));
        if ($code === '') {
            self::jsonError(t('Enter the code'), 422, 'code');
        }

        $storedCode = trim((string)$row['code']);
        $matching = strlen($storedCode) === 2 ? 'choices' : 'typing';
        $maxAttempts = $matching === 'choices' ? 1 : 3;
        $codeLimit = RateLimiter::check('device-login-code:' . (int)$row['id'], $maxAttempts, 300);
        if (empty($codeLimit['allowed'])) {
            Store::invalidate((int)$row['id']);
            self::jsonError(t('Too many attempts. Try again later.'), 429, 'rate');
        }
        if (!hash_equals($storedCode, $code)) {
            if ($matching === 'choices' || (int)($codeLimit['remaining']['left'] ?? 0) <= 0) {
                Store::invalidate((int)$row['id']);
            }
            self::jsonError(t('Wrong code, try again'), 422, 'code');
        }

        $allowed = (bool)Hooks::filter('devicelogin.approval.allowed', true, $row, $userId);
        if (!$allowed) {
            self::jsonError(t('This sign-in request cannot be approved.'), 403, 'denied');
        }

        if (!Store::approve((int)$row['id'], $userId)) {
            self::jsonError(t('This sign-in request was already handled.'), 409, 'used');
        }

        ActivityLog::record([
            'action' => 'auth.device.approved',
            'category' => ActivityLog::CAT_AUTH,
            'actor_type' => 'user',
            'actor_id' => $userId,
            'actor_username' => $actor['username'],
            'summary' => '确认了一次手机登录',
        ]);

        Hooks::run('devicelogin.approved', [$row, $userId]);

        Response::json(['ok' => true, 'state' => 'approved']);
    }

    public static function deny(): void
    {
        header('Cache-Control: no-store, private');
        $actor = self::actor();
        $userId = $actor['user_id'];
        self::assertDecisionRate($userId);

        $input = self::input();
        $id = (int)($input['id'] ?? 0);
        $row = $id > 0 ? Store::findByUser($id, $userId) : null;
        if (!$row) {
            self::jsonError(t('This sign-in request no longer exists.'), 404, 'invalid');
        }

        $expires = strtotime((string)$row['expires_at'] . ' UTC') ?: 0;
        if ($row['state'] === 'pending' && $expires <= time()) {
            Store::expire((int)$row['id']);
            self::jsonError(t('This request expired. Try again.'), 410, 'expired');
        }
        if ($row['state'] !== 'pending') {
            self::jsonError(t('This sign-in request was already handled.'), 409, (string)$row['state']);
        }

        if (!Store::deny((int)$row['id'], $userId)) {
            self::jsonError(t('This sign-in request was already handled.'), 409, 'used');
        }

        ActivityLog::record([
            'action' => 'auth.device.denied',
            'category' => ActivityLog::CAT_AUTH,
            'actor_type' => 'user',
            'actor_id' => $userId,
            'actor_username' => $actor['username'],
            'summary' => '取消了一次手机登录',
        ]);

        Hooks::run('devicelogin.denied', [$row, $userId]);

        Response::json(['ok' => true, 'state' => 'denied']);
    }

    public static function prune(): int
    {
        return Store::prune(3600);
    }

    /**
     * 确认 / 拒绝两种身份：已登录浏览器会话（带 CSRF）或 App 的 Bearer 令牌
     * （需要 device-login scope，不需要 CSRF）。
     *
     * @return array{user_id: int, username: string, via: string}
     */
    private static function actor(): array
    {
        $bearer = OAuthTokens::bearer();
        if ($bearer !== null) {
            $auth = OAuthTokens::authenticate($bearer);
            if ($auth === null) {
                self::jsonError(t('Access token invalid or expired'), 401, 'unauthorized');
            }
            if (!OAuthTokens::hasScope($auth['scopes'], Plugin::SCOPE)) {
                Response::json([
                    'ok' => false,
                    'state' => 'scope',
                    'error' => 'insufficient_scope',
                    'message' => t('The access token is missing a required permission'),
                    'missing_scope' => [Plugin::SCOPE],
                ], 403);
            }

            return [
                'user_id' => (int)$auth['user']['id'],
                'username' => (string)$auth['user']['username'],
                'via' => 'token',
            ];
        }

        $userId = (int)Session::get('user_id');
        if ($userId <= 0) {
            self::jsonError(t('Your session expired. Sign in again.'), 401, 'auth');
        }
        $input = self::input();
        if (!Csrf::validate($input['_csrf'] ?? null)) {
            self::jsonError(t('Invalid request, try again'), 403, 'invalid');
        }

        return [
            'user_id' => $userId,
            'username' => (string)Session::get('username', ''),
            'via' => 'session',
        ];
    }

    private static function assertDecisionRate(int $userId): void
    {
        $limit = RateLimiter::check('device-login-decision:' . $userId, 30, 60);
        if (empty($limit['allowed'])) {
            self::jsonError(t('Too many attempts. Try again later.'), 429, 'rate');
        }
    }

    /** @return array<string, mixed>|null */
    private static function findUser(string $identifier): ?array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT id, username, email, role FROM users
             WHERE status = 1 AND (LOWER(username) = LOWER(:username) OR LOWER(email) = LOWER(:email))
             ORDER BY id LIMIT 1'
        );
        $stmt->execute([
            ':username' => $identifier,
            ':email' => $identifier,
        ]);
        $user = $stmt->fetch();

        return $user ?: null;
    }

    /** @return array<string, mixed>|null */
    private static function findUserById(int $id): ?array
    {
        $stmt = Database::getInstance()->prepare(
            'SELECT id, username, email, role FROM users WHERE id = :id AND status = 1 LIMIT 1'
        );
        $stmt->execute([':id' => $id]);
        $user = $stmt->fetch();

        return $user ?: null;
    }

    /** @return array<string, mixed> */
    private static function input(): array
    {
        $input = $_POST;
        $type = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? ''));
        if (str_contains($type, 'application/json')) {
            $data = json_decode((string)file_get_contents('php://input'), true);
            if (is_array($data)) {
                $input = array_merge($input, $data);
            }
        }

        return $input;
    }

    private static function jsonError(string $message, int $status = 400, string $state = 'error'): void
    {
        header('Cache-Control: no-store, private');
        Response::json([
            'ok' => false,
            'state' => $state,
            'message' => $message,
        ], $status);
    }

    /** 状态查询按 IP 限流：每秒和每分钟两道滑动窗口。 */
    private static function statusRateLimit(): ?int
    {
        $key = 'device-login-status:' . self::ip();

        $perSecond = RateLimiter::check($key . ':second', self::STATUS_RATE_PER_SECOND, 1);
        if (empty($perSecond['allowed'])) {
            return max(1, (int)($perSecond['retry_after'] ?? 1));
        }

        $perMinute = RateLimiter::check($key . ':minute', self::STATUS_RATE_PER_MINUTE, 60);
        if (empty($perMinute['allowed'])) {
            return max(1, (int)($perMinute['retry_after'] ?? 60));
        }

        return null;
    }

    private static function ip(): string
    {
        $ip = trim((string)($_SERVER['REMOTE_ADDR'] ?? ''));

        return $ip !== '' ? mb_substr($ip, 0, 45, 'UTF-8') : '0.0.0.0';
    }
}
