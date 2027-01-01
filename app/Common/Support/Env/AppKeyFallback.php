<?php

namespace App\Common\Support\Env;

use Illuminate\Support\Facades\Log;

/**
 * APP_KEY 缺失时的**框架级兜底** —— 全新环境 + 安装向导缺席时，`EncryptCookies` 解析 `Encrypter` 会抛 `MissingAppKeyException` → 整页 500。
 * 做法：取一把**持久化**的临时 key 写进运行时 config，落盘 `storage/app.key`。
 */
class AppKeyFallback
{
    /** 兜底 key 的落盘位置（相对 `storage/`）。命中 `.gitignore` 的 `/storage/*.key`。 */
    public const FILE = 'app.key';

    /** 兜底：有 key 就不动；没有就补一把并写进运行时 config。必须在**任何 Encrypter 被解析之前**调用。
     * ⚠️ console 下不兜底 —— `config:cache` 会把当前 config 写进 `bootstrap/cache/config.php`，兜底 key 会被烘进缓存配置分发 → 所有站点共用同一把 key。
     *
     * @return string|null 实际生效的兜底 key；没兜底（本来就有 key / console）时返回 null
     */
    public static function apply(): ?string
    {
        if (app()->runningInConsole()) {
            return null;
        }

        $current = trim((string) config('app.key', ''));

        if ($current !== '') {
            // .env 里配了（或 config:cache 里烘进去了）→ 不碰
            return null;
        }

        $path = storage_path(self::FILE);
        $key = is_file($path) ? trim((string) @file_get_contents($path)) : '';
        $fresh = false;

        if ($key === '' || strlen($key) < 16) {
            $key = 'base64:'.base64_encode(random_bytes(32));
            $fresh = true;

            if (@file_put_contents($path, $key) === false) {
                // storage 不可写 → 本次请求仍能用这把 key 渲染页面，但跨请求不稳定 → session 会掉。必须留下日志。
                Log::warning('[app-key] 兜底 key 落盘失败(storage 不可写)，session 将无法跨请求保持');
            } else {
                @chmod($path, 0600);
            }
        }

        config(['app.key' => $key]);

        // 只在首次生成时记 info —— 兜底是每请求都走的路径，每次都打日志会把日志刷爆。
        if ($fresh) {
            Log::info('[app-key] APP_KEY 缺失，已启用兜底 key（storage/'.self::FILE.'）');
        }

        return $key;
    }
}
