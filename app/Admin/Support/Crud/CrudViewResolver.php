<?php

namespace App\Admin\Support\Crud;

use App\Common\Services\Addon\AddonViewNamespace;
use Illuminate\Support\Str;

/** CRUD 视图路径推导器 —— 「控制器 → 视图文件」的自动定位；⚠️ 只推视图位置，推不出就抛异常，不静默回落。 */
class CrudViewResolver
{
    /** 新增表单视图（create.blade.php） */
    public const CREATE = 'create';

    /** 编辑表单视图（edit.blade.php） */
    public const EDIT = 'edit';

    /** 列表视图 */
    public const INDEX = 'index';

    /**
     * 推导控制器对应的视图子路径（如 'admin.cms.article.create'）；推导不出返回 null。
     *
     * @param  class-string  $class  控制器类
     * @param  string  $kind  self::CREATE / self::EDIT / self::INDEX
     */
    public static function derive(string $class, string $kind): ?string
    {
        $root = self::viewRoot($class);

        if ($root === null) {
            return null;
        }

        $dirs = self::viewDirCandidates($class);

        foreach ($dirs as $dir) {
            if (is_file($root.'/'.$dir.'/'.$kind.'.blade.php')) {
                return self::toViewPath($dir, $kind);
            }
        }

        // 列表视图：取表单视图的**同目录兄弟**（create / edit 与 index 常同放）
        if ($kind === self::INDEX) {
            foreach ($dirs as $dir) {
                if (is_file($root.'/'.$dir.'/'.self::CREATE.'.blade.php')
                    || is_file($root.'/'.$dir.'/'.self::EDIT.'.blade.php')) {
                    return self::toViewPath($dir, self::INDEX);
                }
            }
        }

        return null;
    }

    /** 视图根目录（`resources/views`）—— 插件取自己的，框架取自己的。 */
    public static function viewRoot(string $class): ?string
    {
        $addon = AddonViewNamespace::addonName($class);

        if ($addon !== null) {
            $root = base_path('addons/'.$addon.'/resources/views');

            return is_dir($root) ? $root : null;
        }

        $root = resource_path('views');

        return is_dir($root) ? $root : null;
    }

    /** 视图目录候选（相对 `resources/views`）—— 业务按子目录分（center 的 cms / marketplace …）。 */
    public static function viewDirCandidates(string $class): array
    {
        $ns = self::namespaceOf($class);
        $after = str_contains($ns, 'Controllers\\') ? Str::after($ns, 'Controllers\\') : '';
        $dirs = $after === '' ? [] : array_map('strtolower', explode('\\', $after));

        // 类名去 Controller 后缀 → kebab（AddonUserController → addon-user）
        $leaf = Str::kebab(Str::before(class_basename($class), 'Controller'));

        $candidates = [];

        if ($dirs !== []) {
            $candidates[] = 'admin/'.implode('/', $dirs).'/'.$leaf;
        }

        $candidates[] = 'admin/'.$leaf;

        if (count($dirs) > 1) {
            $candidates[] = 'admin/'.$dirs[count($dirs) - 1].'/'.$leaf;
        }

        return $candidates;
    }

    /** 目录 + 视图名 → 视图子路径（'admin/cms/article' + 'form' → 'admin.cms.article.form'）。 */
    protected static function toViewPath(string $dir, string $kind): string
    {
        return str_replace('/', '.', $dir).'.'.$kind;
    }

    protected static function namespaceOf(string $class): string
    {
        if (! class_exists($class)) {
            return str_contains($class, '\\') ? Str::beforeLast($class, '\\') : '';
        }

        return (new \ReflectionClass($class))->getNamespaceName();
    }
}
