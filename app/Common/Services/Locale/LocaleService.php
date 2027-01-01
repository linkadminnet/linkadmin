<?php

namespace App\Common\Services\Locale;

use App\Common\Support\Area\AreaRegistry;
use App\Common\Support\Locale\LocaleCode;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * locale 解析 / 切换 / 可用语言列表（i18n 机制层）；站点语言唯一设置点 = `config('app.locale')`（`.env` 的 `APP_LOCALE`）。
 * ⚠️ 刻意**不读** `sys_setting` —— DB 那份会静默覆盖 `.env` 的选择；**每端一份 locale 状态**（session key 按端分开）→ 前台切语言不连带后台。
 */
class LocaleService
{
    /**
     * session key 前缀 —— **每端一个 key**（`locale.web` / `locale.admin`）。
     * ⚠️ admin 与 web 共用同一个 session（同一个 cookie）→ 共用一个 key 会让「前台切语言连带后台变」。
     */
    public const SESSION_KEY_PREFIX = 'locale.';

    /** 端标识：后台。 */
    public const AREA_ADMIN = 'admin';

    /** 端标识：前台（公开侧）。 */
    public const AREA_WEB = 'web';

    /** 端标识：接口端（`/api/**`）—— 文案包独立分区（`lang/{locale}/api.php`）。 */
    public const AREA_API = 'api';

    /**
     * 语言显示名 —— 每种语言用**自己的语言**写自己的名字（标准 i18n 惯例）。
     * ⚠️ **这里不是 i18n key**，刻意不翻译（'English' 不该被翻成「英文」）。i18n-lint: skip
     */
    public const LABELS = [
        'zh_CN' => '中文',
        'zh' => '中文',
        'en' => 'English',
        'en-US' => 'English',
        'ja' => '日本語',
        'ko' => '한국어',
        'fr' => 'Français',
        'de' => 'Deutsch',
        'es' => 'Español',
        'ru' => 'Русский',
    ];

    /** 站点可选的语言列表（`config('app.available_locales')`）。
     * @return array<int,string>
     */
    public function availableLocales(): array
    {
        $list = config('app.available_locales', []);

        if (is_string($list)) {
            $list = LocaleCode::canonicalList($list);
        }

        $out = [];
        foreach ((array) $list as $code) {
            // ⚠️ 归一：`zh-CN` → `zh_CN` —— 语言码必须与 lang/{locale}/ 目录同名，否则翻译器找不到语言包 → 文案回落英文原文（**零报错**）。
            $code = LocaleCode::canonical((string) $code);
            if ($code !== '' && ! in_array($code, $out, true)) {
                $out[] = $code;
            }
        }

        return $out !== [] ? $out : ['zh_CN'];
    }

    /**
     * 某一端的多语言是否开启（`config('locale.enabled.<area>')`）；关掉即强制站点默认语言，切换器不渲染、切换端点 404。
     * ⚠️ **API 端跟随 web 开关** —— 接口端没有切换器，但与前台同属公开侧。
     */
    public function isEnabled(string $area): bool
    {
        if ($area === self::AREA_API) {
            $area = self::AREA_WEB;
        }

        return (bool) config('locale.enabled.'.$area, true);
    }

    /** 某一端**可切换**的语言列表；多语言关闭 → 空数组（调用方据此判断「没有可切的东西就别渲染」）。
     * @return array<int,string>
     */
    public function switchableLocales(string $area): array
    {
        return $this->isEnabled($area) ? $this->availableLocales() : [];
    }

    /**
     * 某一端的 session key（`locale.web` / `locale.admin`）。
     * ⚠️ api 跟随 web —— 接口端与前台同属公开侧。
     */
    public function sessionKey(string $area): string
    {
        if ($area === self::AREA_API) {
            $area = self::AREA_WEB;
        }

        return self::SESSION_KEY_PREFIX.$area;
    }

    /** 判定本次请求属于哪一端（`admin` / `web` / `api`）；多语言开关仍是 api 跟随 web → 见 {@see isEnabled()}。 */
    public function areaFor(Request $request): string
    {
        $route = $request->route();
        $name = (is_object($route) && method_exists($route, 'getName')) ? (string) $route->getName() : '';

        if ($name !== '') {
            if (str_starts_with($name, 'admin.') || preg_match('/^addons\.[^.]+\.admin\./', $name)) {
                return self::AREA_ADMIN;
            }
            if (str_starts_with($name, 'api.') || preg_match('/^addons\.[^.]+\.api\./', $name)) {
                return self::AREA_API;
            }
            if (str_starts_with($name, 'web.') || preg_match('/^addons\.[^.]+\.web\./', $name)) {
                return self::AREA_WEB;
            }
        }

        $prefix = trim(AreaRegistry::PREFIX_ADMIN, '/');
        if ($prefix !== '' && ($request->is($prefix) || $request->is($prefix.'/*'))) {
            return self::AREA_ADMIN;
        }

        $apiPrefix = AreaRegistry::PREFIX_API;
        if ($apiPrefix !== '' && ($request->is($apiPrefix) || $request->is($apiPrefix.'/*'))) {
            return self::AREA_API;
        }

        // ⚠️ **插件的自定义端归入 web 端**（语言分区是框架三端的功能；
        //    插件的语言包在自己的命名空间下，不走框架的分区机制）。
        return self::AREA_WEB;
    }

    /** 站点默认语言（`config('app.locale')`）。若不在可选列表里（配错了），回落到列表第一个 —— 保证 locale 一定可用。 */
    public function defaultLocale(): string
    {
        $code = (string) config('app.locale', 'zh_CN');
        $available = $this->availableLocales();

        return in_array($code, $available, true) ? $code : ($available[0] ?? 'zh_CN');
    }

    /** 该 locale 是否在站点可选列表内。 */
    public function isSupported(?string $locale): bool
    {
        // ⚠️ 归一后再比 —— 切换端点传来的 / session 里存的旧码都可能是 `zh-CN`。
        $locale = LocaleCode::canonical($locale);

        return is_string($locale) && $locale !== ''
            && in_array($locale, $this->availableLocales(), true);
    }

    /** 解析本次请求应使用的 locale。
     * @param  string|null  $area  端标识；不传则按请求自动判定
     */
    public function resolve(Request $request, ?string $area = null): string
    {
        $area = $area ?? $this->areaFor($request);

        // ⚠️ 多语言关闭 → **直接返回**站点默认语言，不读 session / Accept-Language / 用户偏好 ——
        //    关闭多语言 = 「这一端只有一种语言」，不是「只有一种语言可切」。
        if (! $this->isEnabled($area)) {
            return $this->defaultLocale();
        }

        $available = $this->availableLocales();

        // 1) session（用户显式选择过 —— 只对该用户的这个会话生效，**且只对该端生效**）
        if ($request->hasSession()) {
            $session = $request->session()->get($this->sessionKey($area));
            // ⚠️ 归一：session 里可能是旧码 `zh-CN`（归一前写的）→ 归一后才能匹配上。
            $session = LocaleCode::canonical(is_string($session) ? $session : null);
            if ($session !== '' && in_array($session, $available, true)) {
                return $session;
            }
        }

        // 2) Accept-Language 请求头（首次访问探测）—— **只在前台 / 接口端**；后台不跟随访客的浏览器语言。
        if ($area !== self::AREA_ADMIN) {
            $header = $this->fromHeader($request);
            if ($header !== null && in_array($header, $available, true)) {
                return $header;
            }
        }

        // 3) 站点默认
        return $this->defaultLocale();
    }

    /**
     * 切换 locale —— **只写当前用户的 session（按端分开）** + 该用户自己的偏好列，不改站点设置（其他用户不受影响）；偏好 NULL = 跟随站点。
     *
     * @param  string|null  $guard  用户偏好写到哪个 guard 的账号（admin / web）
     */
    public function switch(Request $request, string $locale, ?string $guard = null): bool
    {
        // ⚠️ 归一后再存 —— session / 用户偏好里只留 `zh_CN` 这种与语言包目录同名的码。
        $locale = LocaleCode::canonical($locale);

        // 多语言关闭 → 不允许切换（也不写 session / 用户偏好）
        $area = $guard === self::AREA_ADMIN ? self::AREA_ADMIN : $this->areaFor($request);
        if (! $this->isEnabled($area)) {
            return false;
        }

        if (! $this->isSupported($locale)) {
            return false;
        }

        if ($request->hasSession()) {
            $request->session()->put($this->sessionKey($area), $locale);
        }

        if ($guard !== null) {
            $user = Auth::guard($guard)->user();

            // ⚠️ 判据走 **schema 有没有这一列**，不是「模型实例的属性里有没有这一项」—— 后者在新建模型 / select 子集查询下压根没有这一项 → 会**静默跳过写库**。
            if ($user && $this->hasLocaleColumn($user)) {
                $user->forceFill(['locale' => $locale])->save();
            }
        }

        return true;
    }

    /**
     * 账号表有没有 `locale` 列（迁移没跑 / 旧表结构 → 没有 → 不写库，否则整条 UPDATE 报错）。
     * ⚠️ 列**允许为 NULL**（NULL = 跟随站点设置）—— 所以不能用 `isset` 判列。
     */
    protected function hasLocaleColumn(Model $user): bool
    {
        try {
            return $user->getConnection()->getSchemaBuilder()->hasColumn($user->getTable(), 'locale');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** 语言显示名（未知语言回退为语言码本身）。 */
    public function labelFor(string $locale): string
    {
        $locale = LocaleCode::canonical($locale);

        return self::LABELS[$locale] ?? $locale;
    }

    /**
     * 站点**已装**的语言包（扫 `lang/` 目录，目录名 = 语言码）。
     * ⚠️ 返回**规范码**（`zh-CN` 归一成 `zh_CN`）—— 码必须与语言包目录同名才找得到包（见 LocaleCode）。
     */
    public function installedLocales(): array
    {
        $dir = lang_path();

        if (! is_dir($dir)) {
            return [];
        }

        $out = [];

        foreach ((array) scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..' || ! is_dir($dir.DIRECTORY_SEPARATOR.$entry)) {
                continue;
            }
            if (! glob($dir.DIRECTORY_SEPARATOR.$entry.DIRECTORY_SEPARATOR.'*.php')) {
                continue;
            }
            $code = LocaleCode::canonical($entry);
            if ($code !== '' && ! in_array($code, $out, true)) {
                $out[] = $code;
            }
        }

        usort($out, function (string $a, string $b): int {
            if ($a === 'zh_CN') {
                return -1;
            }
            if ($b === 'zh_CN') {
                return 1;
            }

            return strcmp($a, $b);
        });

        return $out;
    }

    /** 已装语言包的「码 => 显示名」表（给下拉 / 勾选列表用）。 */
    public function installedLocaleOptions(): array
    {
        $out = [];

        foreach ($this->installedLocales() as $code) {
            $out[$code] = $this->labelFor($code);
        }

        return $out;
    }

    /**
     * 解析 `Accept-Language` 头 → 站点可选列表内的第一个匹配项。
     * ⚠️ **连字符归一**：头是 BCP-47（浏览器发 `zh-CN`），站点 locale 用下划线（`zh_CN`）→ 匹配前先归一。
     */
    protected function fromHeader(Request $request): ?string
    {
        $header = $request->header('Accept-Language');
        if (! is_string($header) || $header === '') {
            return null;
        }

        $available = $this->availableLocales();

        foreach (explode(',', $header) as $part) {
            $code = trim(explode(';', $part)[0]);
            if ($code === '') {
                continue;
            }
            // BCP-47 → 站点 locale（`zh-CN` → `zh_CN` · `en-US` → `en`）
            $normalized = LocaleCode::canonical($code);
            if (in_array($normalized, $available, true)) {
                return $normalized;
            }
        }

        return null;
    }
}
