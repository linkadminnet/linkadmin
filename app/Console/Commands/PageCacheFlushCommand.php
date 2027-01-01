<?php

namespace App\Console\Commands;

use App\Web\Support\PageCache\WebPageCacheHasher;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * 清理 web 端整页缓存（spatie/laravel-responsecache）—— 命令在框架而非 tool 插件：整页缓存本身是框架能力。
 * ⚠️ 与其它片段缓存共用同一个 store → 不带 `--url` 只能 clear() 整个 store（会造成一次缓存雪崩）；带 `--url` 只清这一条。
 */
class PageCacheFlushCommand extends Command
{
    protected $signature = 'system:pagecache-flush
                            {--url= : 只清这个路径（相对路径，如 /news）}
                            {--host= : 清哪个 origin 的条目（默认取 APP_URL 的 host；站点被多个域名/IP 访问时逐个清）}
                            {--all-locales : 连同非默认语言的条目一起清}';

    protected $description = '清理 web 端整页缓存';

    public function handle(): int
    {
        $store = Cache::store(config('responsecache.cache.store') ?: config('cache.default'));

        if (! $url = $this->option('url')) {
            $store->clear();

            $this->info('整页缓存已全部清空。');
            $this->line('  （共用同一 store，片段缓存也一并清掉了，下次请求自动重建）');

            return self::SUCCESS;
        }

        $cleared = $this->forgetUrl($store, (string) $url, (bool) $this->option('all-locales'), (string) ($this->option('host') ?: ''));

        $this->info("已清理 {$cleared} 个整页缓存条目：{$url}");

        return self::SUCCESS;
    }

    /**
     * 按路径清理 —— 用与线上完全一致的 hasher 重算 hash，否则打不中。
     * ⚠️ **origin 必须一起算进去**（cache key 含 scheme + host + port）：默认只清 APP_URL 那个 origin，其余 origin 用 `--host=` 逐个清。
     */
    protected function forgetUrl($store, string $url, bool $allLocales, string $host = ''): int
    {
        $url = '/'.ltrim($url, '/');
        $hasher = app(WebPageCacheHasher::class);

        $locales = $allLocales
            ? (array) config('app.available_locales', [config('app.locale')])
            : [config('app.locale')];

        $cleared = 0;

        foreach ($locales as $locale) {
            app()->setLocale((string) $locale);

            $request = Request::create($this->originUrl($url, $host), 'GET');

            if ($store->forget($hasher->getHashFor($request))) {
                $cleared++;
            }
        }

        app()->setLocale((string) config('app.locale'));

        return $cleared;
    }

    /** 拼出「用于重算 key 的完整 URL」—— scheme + host 必须与线上那次请求一致；默认取 `config('app.url')`，`--host=` 可指定别的 origin。 */
    protected function originUrl(string $path, string $host = ''): string
    {
        $base = (string) config('app.url');
        $parts = parse_url($base) ?: [];

        $scheme = $parts['scheme'] ?? 'http';

        if ($host !== '') {
            // --host 自带端口就照用（调用方负责写全）
            $authority = $host;
        } else {
            $authority = $parts['host'] ?? 'localhost';

            if ($port = ($parts['port'] ?? null)) {
                $authority .= ':'.$port;
            }
        }

        return $scheme.'://'.$authority.$path;
    }
}
