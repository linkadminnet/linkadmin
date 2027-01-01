<?php

namespace App;

use Illuminate\Foundation\Application as BaseApplication;

/**
 * 应用基类 —— 只做一件事：**把 `storage/app/**` 指向「附件数据根」**（env `STORAGE_APP_PATH`）；其余（`storage/framework` · `storage/logs` · `storage/app.key` …）→ **各部署独立**（跟 Laravel 原生语义一致）。
 * ⚠️ 改一处 `storagePath()` 就够 —— 附件落盘位置在框架 / 引擎 / 插件 / 第三方插件里到处都是 `storage_path('app/…')`，逐个改会漏（漏一个 = 别的部署读不到）；`app.key` / `appends` 这类**同前缀但不是子目录**的不重定向（只认 `app` 与 `app/…`）。
 */
class Application extends BaseApplication
{
    /**
     * @param  string  $path  相对 storage 根的路径
     */
    public function storagePath($path = ''): string
    {
        $path = (string) $path;

        if ($path === 'app' || str_starts_with($path, 'app/')) {
            $sub = substr($path, 3);   // '' 或 '/public' 这类子路径

            // ⚠️ 白名单式的「不重定向」—— 见 {@see ignoredAppDirs()}
            if (! $this->isIgnoredAppPath($sub)) {
                $shared = $this->sharedStorageRoot();

                if ($shared !== '') {
                    return $sub === '' ? $shared : $shared.'/'.ltrim($sub, '/');
                }
            }
        }

        return parent::storagePath($path);
    }

    /**
     * 这个子路径是否**不重定向**（留在项目自己的 `storage/app` 下）。
     * ⚠️ 判据 = 清单里的目录名与路径**首段（或前若干段）逐字相同** → `addons-staging` 命中 `addons-staging/…` 与 `addons-staging/cache/…`；→ `bc/a` 命中 `bc/a/…`（但**不**命中 `bc/b/…`）。
     */
    private function isIgnoredAppPath(string $sub): bool
    {
        $sub = ltrim($sub, '/');
        if ($sub === '') {
            return false;   // 数据根本身永远共享
        }

        foreach ($this->ignoredAppDirs() as $dir) {
            if ($sub === $dir || str_starts_with($sub, $dir.'/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * 「不重定向」的目录清单（env `STORAGE_APP_IGNORE_DIRS`，逗号分隔）。
     * ⚠️ **默认空 = 全部共享** —— 大多数场景不需要它。典型用法：把**临时工作区**留在项目里（各部署各写各的，不互相踩）：`STORAGE_APP_IGNORE_DIRS=addons-staging,market-sync`。
     *
     * @return array<int,string>
     */
    private function ignoredAppDirs(): array
    {
        $raw = trim((string) env('STORAGE_APP_IGNORE_DIRS', ''));
        if ($raw === '') {
            return [];
        }

        $out = [];
        foreach (explode(',', $raw) as $item) {
            $item = trim(str_replace('\\', '/', $item), '/');

            // ⚠️ 拒绝 `..`（路径穿越）与空项
            if ($item === '' || str_contains($item, '..')) {
                continue;
            }

            $out[] = $item;
        }

        return $out;
    }

    /** 附件数据根的绝对路径 —— 空串 = 没配（沿用项目内的 `storage/app`）。 */
    private function sharedStorageRoot(): string
    {
        // ⚠️ 整个 storage 已经被挪走（Laravel 原生的 `LARAVEL_STORAGE_PATH`）→ 不用再重定向
        if (isset($_ENV['LARAVEL_STORAGE_PATH']) || isset($_SERVER['LARAVEL_STORAGE_PATH'])) {
            return '';
        }

        $root = trim((string) env('STORAGE_APP_PATH', ''));
        if ($root === '') {
            return '';
        }

        // 相对路径按项目根解析
        if (! preg_match('#^(/|[A-Za-z]:[\\\\/])#', $root)) {
            $root = $this->basePath($root);
        }

        return rtrim($root, '/');
    }
}
