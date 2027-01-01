<?php

namespace App\Common\Support\Asset;

/**
 * CDN 静态资源域名解析；CDN 同步 `public/static`、`public/addons` 与 `public/storage`（本地公开附件）。
 * ⚠️ 不能开 Laravel 自带的全局 `ASSET_URL` —— 云端对象在 OSS / COS 上不在 CDN 里，搬走会图片全挂。
 */
class CdnUrl
{
    /** 本地公开附件的 web 路径段（`public/storage` → web 路径 `/storage/…`）。 */
    public const STORAGE_PATH = 'storage';

    /** CDN 根地址（去掉尾部斜杠）。未配置 → 空串（= 不走 CDN）。 */
    public static function base(): string
    {
        $base = trim((string) config('cdn.url', ''));

        if ($base === '') {
            return '';
        }

        return rtrim($base, '/');
    }

    public static function enabled(): bool
    {
        return self::base() !== '';
    }

    /** 走 CDN 的 public 子目录清单。
     * @return array<int,string>
     */
    public static function paths(): array
    {
        return array_values(array_filter(
            array_map('strval', (array) config('cdn.paths', [])),
            static fn ($p) => $p !== ''
        ));
    }

    /** 这个 public 相对路径是否走 CDN。
     * @param  string  $path  形如 `static/build/entry/admin-<hash>.css`（可带前导 `/`）
     */
    public static function matches(string $path): bool
    {
        if (! self::enabled()) {
            return false;
        }

        // 已经是绝对 URL（http:// / https:// / //）→ 不是「public 相对路径」，不接管
        if (preg_match('#^(?:[a-z][a-z0-9+.\-]*:)?//#i', $path)) {
            return false;
        }

        $first = explode('/', ltrim($path, '/'))[0] ?? '';

        return in_array($first, self::paths(), true);
    }

    /**
     * 拼 CDN 完整 URL。
     * ⚠️ 调用前先判 `matches()` —— 这里**不**做路径校验，免得两处口径漂移。
     */
    public static function url(string $path): string
    {
        return self::base().'/'.ltrim($path, '/');
    }

    /**
     * 本地公开附件 → 绝对地址（CDN 域名）；不适用 → null（调用方回落站点地址）。
     * ⚠️ 调用方必须先确认「这个文件确实在本地公开盘上」—— 云端对象走云域名，私有 / 内部档不在 `public/storage` 下 → 永远不给公网地址；`storage` 不在 `cdn.paths` 里也 → null。
     *
     * @param  string  $diskPath  盘内相对路径（`uploads/2026/12/x.png`）
     */
    public static function storageUrl(string $diskPath): ?string
    {
        if (! self::enabled() || ! in_array(self::STORAGE_PATH, self::paths(), true)) {
            return null;
        }

        return self::url(self::STORAGE_PATH.'/'.ltrim($diskPath, '/'));
    }
}
