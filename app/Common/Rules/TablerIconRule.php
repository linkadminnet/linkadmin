<?php

namespace App\Common\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * 校验 Tabler 图标类串（如 `ti ti-trophy`）；⚠️ 项目里图标字体是子集（白名单 `resources/css/tabler-icons.json`）→ 白名单外的图标字体里没有字形 → 静默渲染成空白，光看 HTML 发现不了。
 */
class TablerIconRule implements ValidationRule
{
    /** 白名单缓存（一次请求只读一次 JSON） */
    protected static ?array $names = null;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $raw = trim((string) $value);

        if ($raw === '') {
            return; // 空值交给 required / nullable 处理
        }

        // 图片 URL —— 允许（部分字段的语义就是「图标类名或 URL」）
        if (preg_match('#^(https?:)?//#i', $raw) || str_starts_with($raw, 'data:image/')) {
            return;
        }

        // 取所有 `ti-xxx` 片段
        preg_match_all('/\bti-([a-z0-9-]+)\b/i', $raw, $m);

        if (! $m[1]) {
            // 一个 ti- 都没有 → 不是 Tabler 类名（多半是老的 heroicons 名）
            $fail(__('common.common.icon_must_be_tabler_class'));

            return;
        }

        $known = self::known();

        foreach ($m[1] as $name) {
            if (! isset($known[strtolower($name)])) {
                $fail(__('common.common.icon_not_found', ['name' => $name]));

                return;
            }
        }
    }

    /**
     * 白名单里的图标名（小写 → true）= 框架全局子集 ∪ 各插件的自有图标集；⚠️ 必须并上插件的自有集，否则插件图标会被判成「不存在」→ 管理员选不到。
     *
     * @return array<string,bool>
     */
    protected static function known(): array
    {
        if (self::$names !== null) {
            return self::$names;
        }

        $out = [];

        // ① 框架全局子集
        self::mergeManifest(resource_path('css/tabler-icons.json'), $out);

        // ② 各插件的自有图标集（`addons/<n>/resources/icons/tabler-icons.json`）—— ⚠️ 只读源码目录，不读 `public/addons/<n>/`，清单是构建期产物。
        foreach (glob(base_path('addons/*/resources/icons/tabler-icons.json')) ?: [] as $file) {
            self::mergeManifest($file, $out);
        }

        return self::$names = $out;
    }

    /**
     * 把一个图标清单 JSON 并进白名单。
     *
     * @param  array<string,bool>  $out
     */
    protected static function mergeManifest(string $path, array &$out): void
    {
        if (! is_file($path)) {
            return;
        }

        $json = json_decode((string) file_get_contents($path), true);
        foreach ((array) ($json['icons'] ?? []) as $name => $_) {
            $out[strtolower((string) $name)] = true;
        }
    }
}
