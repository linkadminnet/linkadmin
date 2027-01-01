<?php

namespace App\Common\Support\Env;

use Dotenv\Repository\Adapter\AdapterInterface;
use PhpOption\Option;

/**
 * 把 .env 里「有键但没有有效值」的条目从环境里剪掉。
 * ⚠️ 不能改 Laravel 的 `env()` —— 覆盖全局函数只能靠 composer `autoload.files`，根包 files 恒排在 vendor 之后 → 我们的实现会被静默跳过，故在数据源头修。
 */
class PruneEmptyEnvAdapter implements AdapterInterface
{
    /** 视作「未设置」的原始值（与 `Env::getOption()` 的转换表对齐）：`''` / `'empty'` / `'(empty)'` → `''`；`'null'` / `'(null)'` → `null`。 */
    private const BLANK_VALUES = ['', 'empty', '(empty)', 'null', '(null)'];

    public static function create()
    {
        return Option::fromValue(new self);
    }

    public function read(string $name)
    {
        return Option::fromValue($_SERVER[$name] ?? $_ENV[$name] ?? null);
    }

    public function write(string $name, string $value): bool
    {
        if (self::isBlank($value)) {
            self::forget($name);
        }

        return true;
    }

    public function delete(string $name): bool
    {
        self::forget($name);

        return true;
    }

    /**
     * 剪掉**进程环境里已经存在的空值**（docker / systemd / FPM 注入的那种）。
     * ⚠️ 必须单独剪：phpdotenv 的 immutable 语义是「环境里已有的键不覆盖」→ 进程环境里的空值会一直生效。
     */
    public static function pruneProcessEnvironment(): void
    {
        foreach ([$_SERVER, $_ENV] as $bag) {
            foreach (array_keys($bag) as $name) {
                if (! is_string($name) || ! preg_match('/^[A-Z_][A-Z0-9_]*$/', $name)) {
                    continue;
                }

                if (self::isBlank($bag[$name] ?? null)) {
                    self::forget($name);
                }
            }
        }

        // putenv 那一份 —— getenv() 无参返回**全量**进程环境（CLI / FPM 都拿得到）。
        // ⚠️ 三个载体必须一起清：只清 $_SERVER/$_ENV → getenv() 仍返 ''（不是 false）→ 空值照样被读出来。
        $all = getenv();
        if (is_array($all)) {
            foreach ($all as $name => $value) {
                if (is_string($name) && self::isBlank($value)) {
                    self::forget($name);
                }
            }
        }
    }

    /** 是不是「视作未设置」的值。非字符串一律**不算**空（数组 / null 由调用方自己判）。 */
    private static function isBlank(mixed $value): bool
    {
        return is_string($value) && in_array(strtolower($value), self::BLANK_VALUES, true);
    }

    /**
     * 把一个键从**所有**环境载体里抹掉。
     * ⚠️ 三处都要清，漏一处就还会漏值：`$_SERVER` · `$_ENV` · putenv（`PutenvAdapter::read()` 直接读 `getenv()`）。
     */
    private static function forget(string $name): void
    {
        unset($_SERVER[$name], $_ENV[$name]);

        if (function_exists('putenv')) {
            putenv($name);
        }
    }
}
