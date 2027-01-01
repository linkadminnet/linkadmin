<?php

namespace App\Common\Services\Editor;

/**
 * 编辑器注册表：插件引擎 boot 时 `register()` 注入，清单落到 `window.__config.editors`，资源由前端 `editor.js` 按需加载。
 * ⚠️ **同一时刻只有一个编辑器插件能启用**（`exclusive_groups` 含 `editor` 互斥）。
 */
final class EditorRegistry
{
    /** @var array<string, EditorConfig> */
    private array $byName = [];

    /** 同 name 二次 register → 后者覆盖前者（一个插件只注册一次，覆盖只是兜底）。 */
    public function register(EditorConfig $cfg): void
    {
        $this->byName[$cfg->name] = $cfg;
    }

    /** 已注册的编辑器（注册顺序）。
     * @return EditorConfig[]
     */
    public function all(): array
    {
        return array_values($this->byName);
    }

    /**
     * 序列化给前端 `@json`；字段名用 `selector` / `init` 而非 `classname` / `init_js`（避开关键字）。
     * ⚠️ `weight` 仍在协议里（前端按它倒序派发），但不再由插件配置：synthetic 固定 999，单个编辑器固定 0。
     *
     * @return array<int, array<string, mixed>>
     */
    public function toArray(): array
    {
        $all = $this->all();
        $entries = [];

        $active = '';
        try {
            $active = (string) setting('editor.active', '');
        } catch (\Throwable $e) {
            // settings 表不可用（迁移未跑 / DB 断）→ 静默 fallback
        }
        $syntheticSource = null;
        if ($active !== '' && isset($this->byName[$active])) {
            $syntheticSource = $this->byName[$active];
        } elseif (! empty($all)) {
            $syntheticSource = $all[0]; // fallback: 第一个已注册的编辑器
        }

        if ($syntheticSource !== null) {
            $a = $syntheticSource;
            $entries[] = [
                'name' => 'editor',
                'weight' => 999,
                // ⚠️ `:not([data-editor])` —— 显式写了编辑器的字段归**它自己**，没写编辑器的字段才归 active 那家（synthetic）
                'selector' => '.editor:not([data-editor]), [data-editor="editor"]',
                'options' => $a->options,
                'css' => $a->css_files,
                'jsLibs' => $a->js_libs,
                'js' => $a->js_files,
                'langFiles' => $a->lang_files,
                'init' => $a->name,
            ];
        }

        foreach ($all as $c) {
            $entries[] = [
                'name' => $c->name,
                'weight' => 0,
                'selector' => $c->selector,
                'options' => $c->options,
                'css' => $c->css_files,
                'jsLibs' => $c->js_libs,
                'js' => $c->js_files,
                'langFiles' => $c->lang_files,
                'init' => $c->name,
            ];
        }

        return $entries;
    }

    /**
     * 前端 payload —— 资源 URL 已转成**绝对 URL**（前端是动态 append `<script>`，相对路径会解析到当前页）。
     * ⚠️ 语言包按当前站点 locale 选一份（`assets.lang_files`）；选不到就不带 → 用编辑器内置语言。
     */
    public function payload(): array
    {
        $locale = (string) config('app.locale');

        return array_map(function (array $cfg) use ($locale) {
            foreach (['css', 'jsLibs', 'js'] as $k) {
                $cfg[$k] = array_map(fn ($u) => asset($u), $cfg[$k] ?? []);
            }

            $lang = self::langFileFor($cfg['langFiles'] ?? [], $locale);
            if ($lang !== null) {
                $cfg['js'][] = asset($lang);
            }

            return $cfg;
        }, $this->toArray());
    }

    /** 按 locale 选语言包路径 —— 精确匹配 → 语言前缀匹配（zh_CN ↔ zh）→ `default`。
     * @param  array<string,string>  $map  locale → 路径
     */
    private static function langFileFor(array $map, string $locale): ?string
    {
        if ($map === []) {
            return null;
        }

        if (isset($map[$locale])) {
            return $map[$locale];
        }

        foreach ($map as $key => $path) {
            if ($key === 'default') {
                continue;
            }
            if (str_starts_with($locale, substr($key, 0, 2))) {
                return $path;
            }
        }

        return $map['default'] ?? null;
    }
}
