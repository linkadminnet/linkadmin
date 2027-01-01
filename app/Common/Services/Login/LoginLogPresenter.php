<?php

namespace App\Common\Services\Login;

use App\Common\Models\LoginLog;

/** 登录日志 → 展示数组的**唯一映射口**（同一批 `sys_login_log` 行历史上被映射成过三种形状，必须收口到一处）。 */
final class LoginLogPresenter
{
    /** 日志集合 → 展示数组。
     * @param  iterable<LoginLog>  $logs
     * @return array<int, array<string, mixed>>
     */
    public static function rows(iterable $logs): array
    {
        $out = [];

        foreach ($logs as $log) {
            $ok = (bool) $log->status;

            $out[] = [
                'time' => $log->created_at ? $log->created_at->format('Y-m-d H:i') : '—',
                'location' => '—',
                'device' => self::describeAgent((string) $log->user_agent),
                'ip' => self::maskIp((string) $log->ip),
                'status' => $ok ? 'success' : 'failed',
                'ok' => $ok,   // 旧别名（历史视图读它）
                'reason' => $log->reason,
                // 登录方式（password / sms / oauth / link）
                'channel' => self::channelLabel((string) ($log->channel ?? '')),
            ];
        }

        return $out;
    }

    /** 登录方式 → 展示文案（认不出就原样透出）。 */
    public static function channelLabel(string $channel): string
    {
        return match ($channel) {
            'password' => __('common.administrator.password'),
            'sms' => __('common.auth.sms_code'),
            'email' => __('common.auth.email_code'),
            'oauth' => __('common.auth.third_party'),
            'link' => __('common.auth.linked_account'),
            default => $channel !== '' ? $channel : '—',
        };
    }

    /**
     * User-Agent → 「浏览器 · 操作系统」，识别不出给 Unknown。
     * ⚠️ 顺序有讲究：Edge / Opera 的 UA 里都含 Chrome，必须先判它们。
     */
    public static function describeAgent(string $ua): string
    {
        $ua = trim($ua);
        if ($ua === '') {
            return __('common.auth.unknown_device');
        }

        $browser = null;
        foreach ([
            'Edge' => '/Edg(?:e|A|iOS)?\//i',
            'Opera' => '/OPR\/|Opera/i',
            'WeChat' => '/MicroMessenger/i',
            'Chrome' => '/Chrome\/|CriOS\//i',
            'Safari' => '/Safari\//i',
            'Firefox' => '/Firefox\/|FxiOS\//i',
            'curl' => '/^curl\//i',
        ] as $name => $re) {
            if (preg_match($re, $ua)) {
                $browser = $name;
                break;
            }
        }
        $browser ??= __('common.auth.browser');

        $os = null;
        foreach ([
            'Windows' => '/Windows/i',
            'Android' => '/Android/i',
            'iPhone' => '/iPhone|iPad|iPod/i',
            'macOS' => '/Mac OS X|Macintosh/i',
            'Linux' => '/Linux|X11/i',
        ] as $name => $re) {
            if (preg_match($re, $ua)) {
                $os = $name;
                break;
            }
        }
        $os ??= __('common.auth.unknown_os');

        return $browser.' · '.$os;
    }

    /**
     * IP 打码：内网 / 回环原样，外网末两段打码（`45.32.*.*`）。
     * ⚠️ 没有 IP 归属地库 → 只展示打码后的 IP，**不做**「国家/城市」推断。
     */
    public static function maskIp(string $ip): string
    {
        if ($ip === '') {
            return '—';
        }

        if (str_contains($ip, ':')) {                 // IPv6：保留前 3 组
            $parts = array_slice(explode(':', $ip), 0, 3);

            return implode(':', $parts).':*';
        }

        $parts = explode('.', $ip);
        if (count($parts) !== 4) {
            return $ip;
        }

        if (str_starts_with($ip, '127.') || str_starts_with($ip, '10.') || str_starts_with($ip, '192.168.')) {
            return $ip;                                // 内网不需打码
        }

        return $parts[0].'.'.$parts[1].'.*.*';
    }
}
