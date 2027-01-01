<?php

namespace App\Common\Support\Env;

/**
 * **系统是否已装完** —— 两个物理标记任一命中即「已装完」。
 * ⚠️ 判据必须与 install 插件的 `Installer::isInstalledStatic()` 一致 —— 框架层不引用 install 插件 ⇒ 两边各写一份，改一处要同步改另一处；两个标记：`storage/install.lock`（安装向导最后一步写的）· `.env` 的 `INSTALL_COMPLETED=true`（前者被删时的兜底），不要读 `env()`（`config:cache` 之后它返默认值）。
 */
final class InstallState
{
    /** 系统是否已装完。 */
    public static function installed(): bool
    {
        // 物理标记：安装向导最后一步写的
        if (is_file(storage_path('install.lock'))) {
            return true;
        }

        // 环境标记：install.lock 被手工删掉时的兜底（读 .env 文件内容，不走 env()）
        $env = base_path('.env');
        if (is_file($env)) {
            $contents = @file_get_contents($env);
            if ($contents !== false && preg_match('/^INSTALL_COMPLETED=(true|1)\s*$/m', $contents)) {
                return true;
            }
        }

        return false;
    }
}
