<?php

namespace App\Common\Services\Attachment;

use App\Common\Support\Storage\StorageDiskService;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

/**
 * 本地私有文件的**签名直链** —— 不靠登录态，靠 URL 上的签名 + 有效期；签的是**具体路径 + 文件名**（改一个字符即失效）。⚠️ **只签本地私有文件**（`private/` 段）—— 内部档（`internal/`）永远不给地址；⚠️ **签名密钥 = `app.key`** —— 别另造一个（多一份要轮换的秘密）。
 */
class PrivateFileLinkService
{
    /** 签名有效期（秒）—— 与云端签名直链同口径。 */
    public const DEFAULT_TTL = 300;

    /** 路由名（**不在 `/admin` 前缀下**）。 */
    public const ROUTE = 'web.media.file';

    /**
     * 签一条本地私有文件的直链。
     *
     * @param  string  $path  附件 path（如 `private/2026/12/x.pem`）
     * @param  string|null  $name  下载时的文件名（**签进签名** → 改不了）
     * @param  int  $ttl  有效期（秒）
     * @return string|null 绝对 URL；**签不出来时返回 null**（不是空串）
     */
    public function url(string $path, ?string $name = null, int $ttl = self::DEFAULT_TTL): ?string
    {
        $path = $this->normalize($path);
        if ($path === null || ! $this->isPrivatePath($path)) {
            return null;
        }

        // ⚠️ web 端入口被关 → 路由不存在 → 不给一条 404 的死链
        if (! Route::has(self::ROUTE)) {
            return null;
        }

        $key = $this->key();
        if ($key === '') {
            Log::warning('[private-file-link] APP_KEY 为空 → 无法签名私有文件直链');

            return null;
        }

        $exp = time() + max(1, $ttl);
        $name = $this->safeName($name);

        return route(self::ROUTE).'?'.http_build_query([
            'path' => $path,
            'exp' => $exp,
            'sig' => $this->signature($path, $exp, $name, $key),
            'name' => $name,
        ]);
    }

    /**
     * 校验签名 + 有效期。⚠️ **path 必须逐字节相同** —— 签名覆盖 path + exp + name 三段。
     */
    public function verify(string $path, int $exp, string $sig, string $name = ''): bool
    {
        if ($path === '' || $sig === '' || $exp <= 0) {
            return false;
        }

        // 过期即失效（不续期 —— 续期等于永不过期）
        if ($exp < time()) {
            return false;
        }

        $key = $this->key();
        if ($key === '') {
            return false;
        }

        return hash_equals($this->signature($path, $exp, $name, $key), $sig);
    }

    /**
     * path 是不是「本地私有文件」的路径（`private/` 或 `local/private/`）。⚠️ **必须锁类别段** —— local 盘的 root 是整个 `storage/app`，不锁段名就能取到支付私钥。
     */
    public function isPrivatePath(string $path): bool
    {
        $path = trim(str_replace('\\', '/', $path), '/');
        if ($path === '') {
            return false;
        }

        $dir = StorageDiskService::sanitizeDir((string) config('upload.private_dir', 'private'), 'private');
        $marker = StorageDiskService::sanitizeDir((string) config('upload.local_prefix', 'local'), 'local');

        return str_starts_with($path, $dir.'/')
            || ($marker !== '' && str_starts_with($path, $marker.'/'.$dir.'/'));
    }

    /** 签名载荷：path + exp + name（任一字段改动 → 签名失效）。 */
    private function signature(string $path, int $exp, string $name, string $key): string
    {
        return hash_hmac('sha256', $path.'|'.$exp.'|'.$name, $key);
    }

    /** 签名密钥 = APP_KEY（`app.key`）。 */
    private function key(): string
    {
        return trim((string) config('app.key'));
    }

    /**
     * 文件名清洗 —— 只留下能安全放进响应头 / URL 的字符。⚠️ 去掉路径分隔符与控制字符（防响应头注入 / 目录穿越）。
     */
    private function safeName(?string $name): string
    {
        $name = str_replace('\\', '/', (string) $name);
        $name = basename(trim($name));
        $name = preg_replace('~[\x00-\x1F\x7F"\\\\/]~u', '', $name) ?? '';
        $name = trim($name);

        return $name === '' ? '' : mb_substr($name, 0, 120);
    }

    /** path 规范化 —— 去首尾斜杠 / 拒路径穿越 / 拒控制字符。 */
    private function normalize(string $path): ?string
    {
        $path = trim(str_replace('\\', '/', $path), '/');
        if ($path === '' || preg_match('/[\x00-\x1F\x7F]/', $path) === 1) {
            return null;
        }

        foreach (explode('/', $path) as $seg) {
            if ($seg === '..' || $seg === '.') {
                return null;
            }
        }

        return $path;
    }
}
