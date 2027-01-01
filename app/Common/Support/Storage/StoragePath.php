<?php

namespace App\Common\Support\Storage;

/**
 * 附件 path 的语义 —— 「**位置标记** + 类别段 + 相对路径」：`uploads/…` 公开 · `private/…` 私有 · `internal/…` 内部 · `local/<类别>/…` 强制留本地。
 * ⚠️ `local/` 只在 path 上，磁盘上没有这一段 → 落盘 / 读盘 / 拼 URL 用 {@see diskPath()} 剥掉；云端 path 由插件自定。
 */
final class StoragePath
{
    /** 「强制留在本地」的标记段（默认 `local`）。 */
    public static function marker(): string
    {
        return trim((string) config('upload.local_prefix', 'local'), '/');
    }

    /**
     * 三个已知类别段（公开 / 私有 / 内部）。
     * ⚠️ 必须与落盘时写进 path 的名字逐字一致 —— 落盘与这里都走 `StorageDiskService::sanitizeDir()` → 判定不会因 env 写错而错位。
     */
    public static function categories(): array
    {
        return array_values(array_filter([
            StorageDiskService::sanitizeDir((string) config('upload.public_dir', 'uploads'), 'uploads'),
            StorageDiskService::sanitizeDir((string) config('upload.private_dir', 'private'), 'private'),
            StorageDiskService::sanitizeDir((string) config('upload.internal_dir', 'internal'), 'internal'),
        ], static fn ($d) => $d !== ''));
    }

    /** path 是否带「强制留在本地」标记。 */
    public static function isForcedLocal(string $path): bool
    {
        $marker = self::marker();

        return $marker !== '' && (explode('/', trim($path, '/'))[0] ?? '') === $marker;
    }

    /** 类别段（剥掉标记后的第一段）：`uploads` / `private` / `internal`；认不出 → null。 */
    public static function category(string $path): ?string
    {
        $first = explode('/', trim($path, '/'))[0] ?? '';
        if (self::isForcedLocal($path)) {
            $parts = explode('/', trim($path, '/'));
            array_shift($parts);
            $first = $parts[0] ?? '';
        }

        return in_array($first, self::categories(), true) ? $first : null;
    }

    /** 剥掉标记段 → **盘内相对路径**（落盘 / 读盘 / 拼 URL 都用这个）。 */
    public static function diskPath(string $path): string
    {
        $path = trim($path, '/');
        if (! self::isForcedLocal($path)) {
            return $path;
        }

        $parts = explode('/', $path);
        array_shift($parts);

        return implode('/', $parts);
    }
}
