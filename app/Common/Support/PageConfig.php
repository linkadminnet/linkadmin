<?php

namespace App\Common\Support;

use App\Common\Services\Editor\EditorRegistry;
use App\Common\Services\Locale\LocaleService;
use App\Common\Support\Asset\AssetVersion;
use App\Common\Support\Asset\CdnUrl;
use Illuminate\Support\Facades\Route;

/**
 * PageConfig —— 页面级配置的**单点装配器**。
 * ⚠️ 本类不认识 Admin（perms 由 page-config 组件按 area 装配）—— Common 层不许反向依赖 Admin 层。
 */
final class PageConfig
{
    /** @var array<string,mixed> 配置项 */
    protected array $items = [];

    /** @var array<string,array<string,string>> 页面文案（服务端翻译好的文案 → 前端 JS 用） */
    protected array $strings = [];

    protected static ?self $instance = null;

    public static function instance(): self
    {
        return self::$instance ??= new self;
    }

    // ── 配置项 ──────────────────────────────────────────────────────────

    /** 覆盖写入。 */
    public function set(string $key, mixed $value): static
    {
        $this->items[$key] = $value;

        return $this;
    }

    /**
     * 合并写入（数组与已有值**递归合并**；已有值不是数组时直接覆盖）。
     * ⚠️ 用 `array_replace_recursive` 而不是 `array_merge` —— 后者会把列表按下标覆盖。
     */
    public function merge(string $key, array $value): static
    {
        $cur = $this->items[$key] ?? null;

        $this->items[$key] = is_array($cur)
            ? array_replace_recursive($cur, $value)
            : $value;

        return $this;
    }

    /**
     * 批量写入（键 → 值）。
     * ⚠ 键名请带命名空间（`'rbacRole'`）—— 顶层还有框架自带键（csrf / asset / routes …）。
     *
     * @param  array<string,mixed>  $items
     */
    public function mergeMany(array $items): static
    {
        foreach ($items as $key => $value) {
            if (is_array($value)) {
                $this->merge($key, $value);
            } else {
                $this->set($key, $value);
            }
        }

        return $this;
    }

    /** 只在**还没有**值时写入 —— 「先写的赢」（与旧的 `window.__config.x = window.__config.x || …` 同口径）。 */
    public function setDefault(string $key, mixed $value): static
    {
        if (! $this->has($key)) {
            $this->items[$key] = $value;
        }

        return $this;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->items);
    }

    // ── 页面文案 ────────────────────────────────────────────────────────

    /**
     * 写页面文案（**服务端翻译**好的句子 → 前端 JS 拿去用）。
     * ⚠️ 命名空间（$ns）按组件分 —— 多个组件的文案各存各的桶、互不覆盖；同一个 $ns 重复调用按 key 合并。
     */
    public function setStrings(string $ns, array $strings): static
    {
        $this->strings[$ns] = array_replace($this->strings[$ns] ?? [], $strings);

        return $this;
    }

    // ── 装配 ────────────────────────────────────────────────────────────

    /**
     * 装配「基础段」—— csrf / asset / 上传端点 / 语言包地址 / 编辑器清单。
     * ⚠️ **编辑器清单会读 DB**（`sys_setting` 的 editor.active）
     *
     * @param  string|null  $area  'admin' / 'web'；null = 按当前路由自动判定
     */
    public function boot(?string $area = null, bool $withEditors = true): static
    {
        $area = $area ?: app(LocaleService::class)->areaFor(request());

        $this->setDefault('csrf', csrf_token());

        // asset 段 —— 取代旧的 `<meta name="asset-version">` + `<meta name="asset-base">`
        $this->setDefault('asset', [
            'base' => CdnUrl::base(),
            'paths' => CdnUrl::paths(),
            'version' => AssetVersion::get(),
        ]);

        // 上传端点 —— admin / web 是两个 guard 的端点
        $this->setDefault('upload', ['url' => self::uploadUrl($area)]);

        // 地区选择器数据源 —— admin / web 各一条路由（同一份 sys_region 数据）
        $this->setDefault('region', ['url' => self::regionUrl($area)]);

        // 编辑器插图上传端点（统一 bridge）—— 响应形状按编辑器分派，编辑器的 adapter 读它
        $this->setDefault('editorUploadUrl', self::editorUploadUrl($area));

        // 当前站点语言 —— 编辑器按它选语言包（框架的 i18n 机制不覆盖第三方编辑器 UI）
        $this->setDefault('locale', (string) config('app.locale'));

        // 登录页地址 —— 前端「未登录就点收藏 / 立即购买」时拼 ?redirect=<当前页> 跳过去
        $this->setDefault('loginUrl', self::loginUrl($area));

        // 语言包地址（字典走 ajax，不内联）
        $this->setDefault('langUrl', self::langUrl($area));

        // 主题色板 —— 只有 admin 端有（壳页 / 内容页共用 self::theme() 这一份，前端不再自带副本）
        if ($area === LocaleService::AREA_ADMIN) {
            $this->setDefault('theme', self::theme());
        }

        // 编辑器清单（两端都要 —— web 端也有富文本）
        if ($withEditors) {
            $this->setDefault('editors', app(EditorRegistry::class)->payload());
        }

        return $this;
    }

    /**
     * 主题色板 —— **唯一真源**：壳页端点 `/admin/config` 与内容页 `window.__config.theme` 都取这一份。
     * ⚠️ colors[].label 是英文原文（i18n key）—— 面板渲染时由 theme.js 走 __() 翻译，别在这里包翻译函数。
     *
     * @return array<string,mixed>
     */
    public static function theme(): array
    {
        return [
            'defaultColor' => config('admin.default_theme', 'blue'),
            'defaultDark' => false,
            'allowCustom' => true,
            'colors' => [
                ['id' => 'blue',    'label' => 'Blue', 'primary' => 'oklch(0.55 0.21 260)'],
                ['id' => 'teal',    'label' => 'Cyan', 'primary' => 'oklch(0.62 0.13 182)'],
                ['id' => 'violet',  'label' => 'Purple', 'primary' => 'oklch(0.55 0.24 293)'],
                ['id' => 'emerald', 'label' => 'Emerald', 'primary' => 'oklch(0.60 0.15 163)'],
                ['id' => 'amber',   'label' => 'Amber', 'primary' => 'oklch(0.68 0.16 68)'],
                ['id' => 'rose',    'label' => 'Rose', 'primary' => 'oklch(0.60 0.21 15)'],
            ],
        ];
    }

    /** 上传端点 —— admin 端限定 `scope=image`（服务端 MIME + 扩展名双限）。 */
    public static function uploadUrl(string $area): string
    {
        if ($area === LocaleService::AREA_ADMIN && Route::has('admin.upload')) {
            return route('admin.upload').'?scope=image';
        }

        if ($area === LocaleService::AREA_WEB && Route::has('web.upload')) {
            return route('web.upload');
        }

        return '';
    }

    /** 编辑器插图上传端点 —— admin / web 各一条路由（同一 controller，归属按路由所在端取 guard）。 */
    public static function editorUploadUrl(string $area): string
    {
        $name = $area === LocaleService::AREA_ADMIN ? 'admin.editor.upload' : 'web.editor.upload';

        return Route::has($name) ? route($name) : '';
    }

    /** 登录页地址 —— 前端未登录跳转用（取代旧的 `<meta name="login-url">`）。 */
    public static function loginUrl(string $area): string
    {
        if ($area === LocaleService::AREA_ADMIN && Route::has('admin.login')) {
            return route('admin.login');
        }

        // ⚠️ 非 admin 端一律回落 web 登录页（与改造前一致）
        if (Route::has('web.login')) {
            return route('web.login');
        }

        return '';
    }

    /** 语言包地址 —— admin / web 是两个身份域，多语言开关也按端独立 → 端点分开。 */
    public static function langUrl(string $area): string
    {
        if ($area === LocaleService::AREA_ADMIN && Route::has('admin.ajax.lang')) {
            return route('admin.ajax.lang');
        }

        // ⚠️ 非 admin 端一律回落 web 语言包端点（与改造前一致）
        if (Route::has('web.ajax.lang')) {
            return route('web.ajax.lang');
        }

        return '';
    }

    /**
     * 地区选择器（`<x-form.region>`）的数据源端点 —— admin / web 各一条路由（同一份 `sys_region` 数据）。
     *
     * ⚠️ 前端只用这一个 URL：`?parent_id=` 拉子级、`?code=` / `?id=` 拉整条链。
     */
    public static function regionUrl(string $area): string
    {
        $name = $area === LocaleService::AREA_ADMIN ? 'admin.region.tree' : 'web.region.tree';

        return Route::has($name) ? route($name) : '';
    }

    /** 最终 payload —— 前端 `window.__config` 的内容。 */
    public function toArray(): array
    {
        $data = $this->items;

        if ($this->strings !== []) {
            $data['strings'] = array_replace_recursive($data['strings'] ?? [], $this->strings);
        }

        return $data;
    }
}
