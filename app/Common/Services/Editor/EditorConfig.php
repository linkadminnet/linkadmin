<?php

namespace App\Common\Services\Editor;

/** 编辑器配置 DTO；前端资源 `css_files` / `js_libs` / `js_files`（js_libs 必须先于 js_files 就绪）。 */
final class EditorConfig
{
    public function __construct(
        public readonly string $name,
        public readonly string $selector,
        public readonly array $options = [],
        public readonly array $css_files = [],
        public readonly array $js_libs = [],
        public readonly array $js_files = [],
        public readonly array $lang_files = [],
    ) {}

    /** 从 addon.json 的 `assets` 段 + 插件配置构造。
     * @param  string  $name  插件名（= 编辑器名）
     * @param  array  $assets  `assets` 段：css_files / js_libs / js_files / lang_files
     * @param  array  $options  编辑器初始化参数（config.php 的 `options` 字段）
     */
    public static function make(string $name, array $assets, array $options = []): self
    {
        return new self(
            name: $name,
            selector: self::defaultSelector($name),
            options: $options,
            css_files: array_values((array) ($assets['css_files'] ?? [])),
            js_libs: array_values((array) ($assets['js_libs'] ?? [])),
            js_files: array_values((array) ($assets['js_files'] ?? [])),
            lang_files: (array) ($assets['lang_files'] ?? []),
        );
    }

    /**
     * 默认选择器 —— `[data-editor="<name>"]`。
     * ⚠️ 不再让插件自写 `classname`：`<x-form.editor>` 已渲染该属性，插件再手写一份只会与属性漂移。
     */
    public static function defaultSelector(string $name): string
    {
        return '[data-editor="'.str_replace('"', '\"', $name).'"]';
    }
}
