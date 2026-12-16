<?php
/*
 * Copyright (c) 2025-2026 Yunyun (Wang Yaoze)
 * Licensed under the Apache License, Version 2.0.
 * See the LICENSE file in this repository for the full text.
 * Source: https://github.com/NomenID/plugin-device-login
 * Project: https://nomenid.org/w/plugin-device-login
 */

namespace Nomen\Plugin\DeviceLogin;

use Nomen\Src\Hooks;

final class Device
{
    public static function describe(string $userAgent): string
    {
        $ua = trim($userAgent);
        if ($ua === '') {
            return t('Unknown device');
        }

        $isApp = stripos($ua, 'XCCApp/') !== false;

        $browser = '';
        if ($isApp) {
            $browser = 'XMUER Community';
        } elseif (stripos($ua, 'MicroMessenger') !== false) {
            $browser = 'WeChat';
        } elseif (stripos($ua, 'EdgA/') !== false || stripos($ua, 'Edg/') !== false) {
            $browser = 'Edge';
        } elseif (stripos($ua, 'SamsungBrowser') !== false) {
            $browser = 'Samsung Internet';
        } elseif (stripos($ua, 'OPR/') !== false || stripos($ua, 'Opera') !== false) {
            $browser = 'Opera';
        } elseif (stripos($ua, 'FxiOS') !== false || stripos($ua, 'Firefox') !== false) {
            $browser = 'Firefox';
        } elseif (stripos($ua, 'CriOS') !== false || stripos($ua, 'Chrome') !== false) {
            $browser = 'Chrome';
        } elseif (stripos($ua, 'Safari') !== false) {
            $browser = 'Safari';
        }

        $os = '';
        if (stripos($ua, 'Windows NT') !== false) {
            $os = 'Windows';
        } elseif (stripos($ua, 'Android') !== false) {
            $os = 'Android';
        } elseif (stripos($ua, 'iPhone') !== false) {
            $os = 'iPhone';
        } elseif (stripos($ua, 'iPad') !== false) {
            $os = 'iPad';
        } elseif (stripos($ua, 'Mac OS X') !== false) {
            $os = 'macOS';
        } elseif (stripos($ua, 'Linux') !== false) {
            $os = 'Linux';
        }

        $label = trim($browser . ($browser !== '' && $os !== '' ? ' · ' : '') . $os);
        if ($label === '') {
            $label = t('Unknown device');
        }

        $label = mb_substr($label, 0, 80, 'UTF-8');

        return (string)Hooks::filter('devicelogin.device.label', $label, $ua);
    }
}
