<?php

namespace App\Common\Support\Locale;

use App\Providers\AppServiceProvider;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;

/**
 * 框架自有的语言包加载器 —— 把「按端分区」的文案包并进 Laravel 的 **JSON 命名空间**，并让插件的端目录语言包也能被命名空间机制找到。
 * ⚠️ Laravel 的 JSON 语言包文件名必须等于 locale；★ 文案 key 形态：`<端>.<模块>.<叶子>`，全小写 snake_case；英文兜底 = `lang/en/` 恒等包兼作 key 登记表 —— 缺 key → 回落到英文原文。
 *
 * @see AppServiceProvider::register()
 */
class AppFileLoader extends FileLoader
{
    /** 公共文案包在语言目录下的文件名（PHP 数组）。 */
    public const COMMON_PACK = 'common';

    /** 框架**前端字典**的公共包文件名（PHP 数组）—— 前端 `__()` 查的就是它。 */
    public const JS_PACK = 'js';

    /** 端标识 → 端目录名（**框架与插件同口径**）：框架 `app/{目录}/lang`，插件 `addons/<n>/{目录}/lang`。 */
    public const AREA_DIRS = ['admin' => 'Admin', 'web' => 'Web', 'api' => 'Api'];

    /**
     * @param  (callable():?string)|null  $areaResolver  返回本次请求的端标识（admin/web/api）；null = **不分区**（命令行等无「端」上下文 → 全部端都加载）
     * @param  string|null  $appBase  应用根目录（框架的端根 = `<应用根>/app/{端目录}/lang`）
     */
    public function __construct(
        Filesystem $files,
        array|string $path,
        protected ?string $langRoot = null,
        protected $areaResolver = null,
        protected ?string $appBase = null,
    ) {
        parent::__construct($files, $path);
    }

    /**
     * JSON 命名空间 = 各 jsonPath 的 `{path}/{locale}.json` **+** 框架的「公共 + 本端」文案包与前端字典。
     *
     * @param  string  $locale
     * @return array<string, string>
     */
    protected function loadJsonPaths($locale)
    {
        // 真实值（各 jsonPath 的 `{path}/{locale}.json`）
        $lines = parent::loadJsonPaths($locale);

        // ⚠️ 没有语言根目录 → 本类不介入（恒等兜底那几处会 glob 到文件系统根目录，必须挡住）
        if ($this->langRoot === null || $this->langRoot === '') {
            return $lines;
        }

        // ⚠️ 框架的前端字典也要进 JSON 命名空间 —— 否则 `trans('js')` 取不到整组 → 前端字典一直是空的。
        $lines[self::JS_PACK] = $this->publishPacks(
            $this->readFrameworkPacks($locale, self::JS_PACK),
            $locale,
            self::JS_PACK,
        );

        // 服务端文案包：公共 + 本端
        return array_merge(
            $this->builtinGroupNames(),
            $lines,
            $this->publishPacks($this->readFrameworkPacks($locale, self::COMMON_PACK), $locale, self::COMMON_PACK),
        );
    }

    /**
     * 把「按端分好的文案包」发布成一份可查的 map —— 框架包一律是**分模块**形态
     * （`['模块' => ['叶子' => '译文']]` → `<端>.<模块>.<叶子>`）；缺译文的 key 用 `lang/en/` 恒等包兜底。
     *
     * @param  array<string, array<string, mixed>>  $packs  端名 => 包内容
     * @param  string  $locale  当前 locale
     * @param  string  $base  包基名（`common` = 服务端文案 · `js` = 前端字典）
     * @return array<string, string>
     */
    protected function publishPacks(array $packs, string $locale, string $base): array
    {
        $out = [];

        foreach ($packs as $area => $pack) {
            if ($pack === []) {
                continue;
            }

            if ($this->isNestedPack($pack)) {
                // 模块 → 叶子 → 译文
                foreach ($pack as $module => $leaves) {
                    foreach ($leaves as $leaf => $value) {
                        $out[$area.'.'.$module.'.'.$leaf] = (string) $value;
                    }
                }

                // ⚠️ 英文兜底：当前 locale 缺的 key → 用 `lang/en/` 恒等包里的英文原文顶上
                foreach ($this->readFallbackPack($area, $base, $locale) as $module => $leaves) {
                    foreach ($leaves as $leaf => $text) {
                        $key = $area.'.'.$module.'.'.$leaf;

                        if (! array_key_exists($key, $out)) {
                            $out[$key] = (string) $text;
                        }
                    }
                }
            }
        }

        return $out;
    }

    /**
     * 包是不是「分模块」形态（顶层值是数组）。
     *
     * @param  array<string, mixed>  $pack
     */
    protected function isNestedPack(array $pack): bool
    {
        foreach ($pack as $value) {
            return is_array($value);
        }

        return false;
    }

    /**
     * 读某端的**英文兜底包**（`lang/en/` 下的恒等包）—— 新形态包缺译文时用英文原文顶上。
     *
     * @param  string  $area  端名（common / admin / web / api）
     * @param  string  $base  包基名（common / js）
     * @param  string  $locale  当前 locale（= en 时本方法不介入，避免自我覆盖）
     * @return array<string, array<string, string>>  模块 => 叶子 => 英文原文
     */
    protected function readFallbackPack(string $area, string $base, string $locale): array
    {
        if ($locale === 'en') {
            return [];
        }

        $root = $area === 'common' ? $this->langRoot : $this->frameworkAreaRoot($area);

        if ($root === null || $root === '') {
            return [];
        }

        $pack = $this->readPackIn($root, 'en', $this->areaFileName($base, $area));

        if ($pack === null || ! $this->isNestedPack($pack)) {
            return [];
        }

        return $pack;
    }

    /**
     * 覆写：命名空间（插件）的语言包加载 —— **公共根 + 端根**一起搜（Laravel 的 `FileLoader::addNamespace()` 是**覆盖**语义）。
     *
     * @param  string  $locale
     * @param  string  $group
     * @param  string  $namespace
     * @return array
     */
    protected function loadNamespaced($locale, $group, $namespace)
    {
        if (! isset($this->hints[$namespace])) {
            return [];
        }

        $hint = $this->hints[$namespace];

        $paths = [$hint];

        $area = $this->currentArea();

        if ($group === self::JS_PACK && $area !== null) {
            // 前端字典按端隔离 → 只并入本端的端根
            $root = $this->addonAreaRoot($hint, $area);
            if ($root !== null) {
                $paths[] = $root;
            }
        } else {
            foreach (array_keys(self::AREA_DIRS) as $each) {
                $root = $this->addonAreaRoot($hint, $each);
                if ($root !== null) {
                    $paths[] = $root;
                }
            }
        }

        $lines = $this->loadPaths($paths, $locale, $group);

        return $this->loadNamespaceOverrides($lines, $locale, $group, $namespace);
    }

    /**
     * 本次请求的端标识（admin / web / api）；**null = 不分区**（全端都加载）。
     * ⚠️ 解析器由 `AppServiceProvider` 注入（构造期拿不到请求上下文）→ 调用时才求值。
     */
    protected function currentArea(): ?string
    {
        if (! is_callable($this->areaResolver)) {
            return null;
        }

        $area = ($this->areaResolver)();

        // ⚠️ 判的是**键**（端标识 admin/web/api），不是值（目录名 Admin/Web/Api）
        return is_string($area) && array_key_exists($area, self::AREA_DIRS) ? $area : null;
    }

    /** 框架自己的端根：`app/{端目录}/lang`。 */
    protected function frameworkAreaRoot(string $area): ?string
    {
        $dir = self::AREA_DIRS[$area] ?? null;

        if ($dir === null || $this->appBase === null || $this->appBase === '') {
            return null;
        }

        return $this->appBase.'/app/'.$dir.'/lang';
    }

    /** 插件的端根：`<插件目录>/{端目录}/lang`（hint = `<插件目录>/lang`）。 */
    protected function addonAreaRoot(string $hint, string $area): ?string
    {
        $dir = self::AREA_DIRS[$area] ?? null;

        return $dir === null ? null : dirname($hint).'/'.$dir.'/lang';
    }

    /**
     * 读「公共 + 本端」的框架包，**按端分开**（端名 = 寻址用的前缀：`common` / `admin` / `web` / `api`）。
     *
     * @param  string  $base  包基名（`common` = 服务端文案 · `js` = 前端字典）
     * @return array<string, array<string, mixed>>  端名 => 包内容（不存在的端不出现）
     */
    protected function readFrameworkPacks(string $locale, string $base): array
    {
        $out = [];

        // 公共根：`lang/{locale}/{base}.php`（服务端文案是 common.php，前端字典是 js.php）
        $data = $this->readPackIn($this->langRoot, $locale, $base);
        if ($data !== null) {
            $out['common'] = $data;
        }

        $area = $this->currentArea();

        // 不分区（命令行 / 无端上下文）→ 三端都读，保证 artisan 命令里的 `__()` 也有译文。
        $areas = $area === null ? array_keys(self::AREA_DIRS) : [$area];

        foreach ($areas as $each) {
            $root = $this->frameworkAreaRoot($each);
            $data = $root === null ? null : $this->readPackIn($root, $locale, $this->areaFileName($base, $each));
            if ($data !== null) {
                $out[$each] = $data;
            }
        }

        return $out;
    }

    /** 端根里的包文件名：服务端文案 = 端名（`admin.php`）；前端字典 = `js.php`。 */
    protected function areaFileName(string $base, string $area): string
    {
        return $base === self::COMMON_PACK ? $area : $base;
    }

    /**
     * 读某个根目录下的语言包文件（PHP 数组）；不存在返回 null。
     *
     * @return array<string, mixed>|null
     */
    protected function readPackIn(?string $root, string $locale, string $pack): ?array
    {
        if ($root === null || $root === '') {
            return null;
        }

        $file = $root.'/'.$locale.'/'.$pack.'.php';

        if (! $this->files->exists($file)) {
            return null;
        }

        $data = $this->files->getRequire($file);

        return is_array($data) ? $data : null;
    }

    /**
     * Laravel **内置分组名**的恒等映射（挡住「大小写不敏感的文件系统」这个洞）。
     * ⚠️ macOS / Windows 的文件系统大小写不敏感 → `__('Validation')` 会命中 `validation.php` 整组数组，故在 JSON 命名空间里放恒等映射挡住。
     *
     * @return array<string, string>
     */
    protected function builtinGroupNames(): array
    {
        $names = [];

        foreach (['auth', 'pagination', 'password', 'passwords', 'validation'] as $group) {
            $names[$group] = $group;
            $names[ucfirst($group)] = ucfirst($group);
        }

        return $names;
    }
}
