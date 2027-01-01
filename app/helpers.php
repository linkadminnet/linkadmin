<?php

/*
 * app/helpers.php —— 框架全局函数的登记处。
 * ⚠️ 函数名不要带 `la_` 前缀 —— `la_` 是样式层的命名空间。
 */

use App\Admin\Services\AdminPermissionService;
use App\Admin\Support\Crud\FormAction;
use App\Common\Helpers\Timestamp;
use App\Common\Services\Addon\AddonConfigReader;
use App\Common\Services\Attachment\StorageResourceService;
use App\Common\Services\Config\SettingsService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

if (! function_exists('build_crud_route')) {
    /**
     * build_crud_route() —— FormCrud 路由注册 helper（CRUD-MODULE-PATTERN）。
     * ⚠️ 不要在这里拼规则名 —— 外层 group 的 `name('admin.')` 要等 group 退出时才合并，函数体内拿到的只是 'role'。
     *
     * @param  string  $module  URL + 路由名前缀（单数，如 'member-log'）
     * @param  class-string  $controllerClass  extends App\Admin\Support\Crud\CrudController
     * @param  array|null  $actions  要注册的 action 子集；默认全开（第二层防御在 controller 的 $actions）
     */
    function build_crud_route(string $module, string $controllerClass, ?array $actions = null): void
    {
        $actions ??= ['index', 'create', 'update', 'delete', 'sort', 'bulk'];

        Route::prefix($module)->name("{$module}.")->middleware('admin.auth')->group(function () use ($controllerClass, $actions) {
            if (in_array('index', $actions, true)) {
                Route::get('/', [$controllerClass, 'index'])->name(FormAction::Index->value);
            }
            if (in_array('create', $actions, true)) {
                Route::match(['get', 'post'], 'create', [$controllerClass, 'create'])->name(FormAction::Create->value);
            }
            if (in_array('update', $actions, true)) {
                Route::match(['get', 'post'], 'update', [$controllerClass, 'update'])
                    ->whereNumber('id')
                    ->name(FormAction::Update->value);
            }
            if (in_array('delete', $actions, true)) {
                Route::post('delete', [$controllerClass, 'delete'])->name(FormAction::Delete->value);
            }
            // 批量改单字段的写端点 —— 前端 crud-table 的 bulk-update 按钮调用（载荷 {ids, field, value}）。
            if (in_array('bulk', $actions, true)) {
                Route::post('bulk-update', [$controllerClass, 'bulk'])->name('bulk-update');
            }
            // 列表拖动排序的写端点 —— 前端 crud-table 的 sortable 能力调用；表里没有 sort 列的模块，controller 内部 abort(404)。
            if (in_array('sort', $actions, true)) {
                Route::post('sort', [$controllerClass, 'sort'])->name(FormAction::Sort->value);
            }
        });
    }
}

if (! function_exists('guard_user_id')) {
    /**
     * guard_user_id() —— 取某个身份域的登录用户 id。
     * ⚠️ 返回 null 而不是 0：0 不是合法的 `sys_user.id`，返 null 才能区分「没登录」与「id 是 0」；要 0 口径就自己 `?? 0`。
     *
     * @param  string  $guard  `admin` / `web` / `api`
     * @return int|null 登录用户 id；未登录 / guard 不可用 → null
     */
    function guard_user_id(string $guard): ?int
    {
        try {
            $id = Auth::guard($guard)->id();
        } catch (Throwable) {
            return null;
        }

        return ($id !== null && (int) $id > 0) ? (int) $id : null;
    }
}

if (! function_exists('current_user_id')) {
    /**
     * current_user_id() —— 当前登录用户 id（不限身份域）。
     * ⚠️ web 与 admin 共用同一个 session cookie，两端登录态可以同时存在 → 会取错人，特定端请用 admin_user_id() / web_user_id()。
     *
     * @return int|null 登录用户 id；三端都没登录 → null
     */
    function current_user_id(): ?int
    {
        foreach (['admin', 'web', 'api'] as $guard) {
            $id = guard_user_id($guard);

            if ($id !== null) {
                return $id;
            }
        }

        return null;
    }
}

if (! function_exists('admin_user_id')) {
    /**
     * admin_user_id() —— 当前后台登录用户 id。
     * 不要用 current_user_id()（web 端也登录了 admin 的话会串）。
     *
     * @return int|null 未登录 → null
     */
    function admin_user_id(): ?int
    {
        return guard_user_id('admin');
    }
}

if (! function_exists('admin_can')) {
    /**
     * admin_can() —— 当前登录的后台管理员是否持有某条权限规则（视图里按规则显隐功能入口用，与路由鉴权同口径）。
     * ⚠️ 规则在库里不存在 → 放行（fail-open，与 AdminAuth 中间件同口径）—— 存量站没跑 `system:rbac-sync` 时入口照常显示；⚠️ 高危模块（管理员 / 角色 / 权限规则）例外 → 规则缺失即隐藏（那边已改成 fail-closed）。
     */
    function admin_can(string $rule): bool
    {
        $service = app(AdminPermissionService::class);

        return $service->can($service->user(), $rule);
    }
}

if (! function_exists('admin_can_route')) {
    /**
     * admin_can_route() —— 当前登录的后台管理员**能不能访问这个端点**（路由级，与 `admin.auth` 中间件同口径）。
     * ⚠️ 与 `admin_can()` 区分：那个按**规则**判（`admin_can('admin.order.create')`），这个按**路由**判（`admin_can_route('admin.user.options')`）—— 端点自己声明规则，视图不用列。
     */
    function admin_can_route(string $routeName): bool
    {
        return app(AdminPermissionService::class)->canAccessRoute($routeName);
    }
}

if (! function_exists('web_user_id')) {
    /**
     * web_user_id() —— 当前前台登录用户 id。
     *
     * @return int|null 未登录 → null
     */
    function web_user_id(): ?int
    {
        return guard_user_id('web');
    }
}

if (! function_exists('api_user_id')) {
    /**
     * api_user_id() —— 当前开放 API（Bearer token）身份的用户 id。
     *
     * @return int|null 未鉴权 / token 失效 → null
     */
    function api_user_id(): ?int
    {
        return guard_user_id('api');
    }
}

if (! function_exists('system_version')) {
    /**
     * system_version() —— 系统版本号（用户自己定义的、当前这套系统的版本）。
     * ⚠️ 真源 = `bootstrap/version.php`（发版流水线写入）；市场拿它判兼容性（协议字段 `systemVersion`）；别处不要再抄版本字面量（抄了就会漂）。
     *
     * @return string 形如 `3.6.0`（不带 `v` 前缀；市场侧版本比较靠这个形态）
     */
    function system_version(): string
    {
        static $version = null;

        if ($version !== null) {
            return $version;
        }

        $file = base_path('bootstrap/version.php');
        $data = is_file($file) ? (include $file) : null;
        $version = (is_array($data) && ! empty($data['version'])) ? (string) $data['version'] : '1.0.0';

        return $version;
    }
}

if (! function_exists('format_date')) {
    /**
     * format_date() —— 任意时间值 → 格式化字符串（带默认值）。
     * ⚠️ 命名是 `format_date` 而不是 `date_format`（去掉 `la_` 前缀时踩到的坑）。
     *
     * @param  mixed  $value  int unix 秒 / Carbon / DateTimeInterface / 'Y-m-d H:i:s' 字符串 / null
     * @param  string  $format  见 Carbon::format()；默认 'Y-m-d H:i:s'
     * @param  string  $default  没有日期（或值解析不出来）时返回什么；默认空串
     */
    function format_date(mixed $value, string $format = 'Y-m-d H:i:s', string $default = ''): string
    {
        if ($value === null || $value === '' || $value === 0 || $value === '0' || $value === false) {
            return $default;
        }

        $carbon = Timestamp::carbon($value);

        // 解析不出来（脏数据 / 非法日期串）→ 同样走默认值，不吐空串
        return $carbon === null ? $default : $carbon->format($format);
    }
}

if (! function_exists('setting')) {
    /**
     * setting() —— 读系统设置（`sys_setting` 表）；⚠️ **key 全局唯一** → 取值**不带组名**（`setting('app_name')`），`group` 列只管后台页签归属。
     * ⚠️ **应用名读 `config('app.name')`，别读 `setting('app_name')`** —— 后台设置的值 boot 期投影进 `config('app.name')`（DB > `.env` > 出厂值），config 才是唯一出口；`sys_setting` 表还不存在（安装向导阶段）→ 返回默认值，不抛。
     *
     * @param  string  $key  配置键
     * @param  mixed  $default  取不到时的默认值
     */
    function setting(string $key, mixed $default = null): mixed
    {
        return SettingsService::get($key, $default);
    }
}

if (! function_exists('addon_config')) {
    /**
     * addon_config() —— 读插件配置（`sys_addon_config` 表，owner = 插件名）；`setting()` 读的是框架自己的 `sys_setting`。
     * ⚠️ **(插件, 键) 唯一** → 取值**不带分组**（`group` 列只管配置页的分组展示）。
     *
     * @param  string  $addon  插件名（`addons/<name>`）
     * @param  string  $key  配置键（插件 `config.php` 里的字段名）
     * @param  mixed  $default  取不到时的默认值
     */
    function addon_config(string $addon, string $key, mixed $default = null): mixed
    {
        return app(AddonConfigReader::class)->valueOf($addon, $key, $default);
    }
}

if (! function_exists('addon_configs')) {
    /**
     * addon_configs() —— 取整个插件的配置（`[键 => 值]`）。
     * ⚠️ 与插件的 `config.php` 出厂默认的差别：这里直接读表 + config.php 出厂默认，不依赖插件是否启用。
     *
     * @param  string  $addon  插件名（`addons/<name>`）
     * @return array<string, mixed>
     */
    function addon_configs(string $addon): array
    {
        return app(AddonConfigReader::class)->all($addon);
    }
}

if (! function_exists('addon_config_var')) {
    /**
     * addon_config_var() —— 引用插件配置页的一个**变量**（值由插件监听 `AddonConfigVarsResolving` 提供）；⚠️ 返回的是**标记数组**，不是值 —— 值在**渲染配置页时**才产出（袋里放闭包则那一刻调用），这样 config.php 里写查询**不会每个请求都跑**（config.php 是 boot 期 require 的普通 PHP）。
     * ⚠️ 变量名**不带插件前缀** —— 袋是「这一页的」，一次渲染只有一个目标插件。
     *
     * @param  string  $name  变量名（由插件的监听器提供）
     * @return array<string, mixed>  标记数组（框架解引用时换成真值）
     */
    function addon_config_var(string $name): array
    {
        $name = trim($name);

        // ⚠️ **两个键** —— 单键标记会跟「候选项里恰好有一个 value 叫 @var 的选项」撞车
        return $name === '' ? [] : ['@var' => $name, '@lazy' => 1];
    }
}

if (! function_exists('site_icon')) {
    /**
     * site_icon() —— 站点图标的可显示地址；没配返回空串。
     * ⚠️ 不能用 `setting('site_icon')` 代替 —— 设置里存的是裸 path，要按站点当前存储配置解析（云存储启用 → CDN；否则 → `/storage/…`）。
     */
    function site_icon(): string
    {
        $icon = trim((string) setting('site_icon'));

        if ($icon === '') {
            return '';
        }

        // 完整 URL（外部图床 / CDN）→ 原样
        if (preg_match('#^https?://#i', $icon)) {
            return $icon;
        }

        // 裸 path → 按存储配置解析
        return app(StorageResourceService::class)->webUrl($icon) ?? '';
    }
}

if (! function_exists('sms_code_ttl_minutes')) {
    /**
     * sms_code_ttl_minutes() —— 短信验证码的有效期（分钟，向上取整）；⚠️ **文案里的有效期必须跟它走** —— 真源是 `config('sms.ttl_seconds')`（默认 300 = 5 分钟），文案写死「10 分钟」会跟实际有效期对不上（用户照文案等，码却已经过期了）。
     */
    function sms_code_ttl_minutes(): int
    {
        return max(1, (int) ceil((int) config('sms.ttl_seconds', 300) / 60));
    }
}

if (! function_exists('email_code_ttl_minutes')) {
    /**
     * email_code_ttl_minutes() —— 邮件验证码的有效期（分钟，向上取整）。
     * ⚠️ 真源是**验证码渠道档案**（VerifyCodeService::profile('email')）—— 邮件侧没有独立 config 键。
     */
    function email_code_ttl_minutes(): int
    {
        $ttl = (int) (app(\App\Common\Services\Verify\VerifyCodeService::class)->profile('email')['ttl'] ?? 600);

        return max(1, (int) ceil($ttl / 60));
    }
}

if (! function_exists('password_reset_token_minutes')) {
    /**
     * password_reset_token_minutes() —— 密码重置**链接**的有效期（分钟）。
     * ⚠️ 真源是 `config('auth.passwords.users.expire')`（与 PasswordResetService::TOKEN_EXPIRE_MINUTES 对齐）。
     */
    function password_reset_token_minutes(): int
    {
        return max(1, (int) config('auth.passwords.users.expire', 60));
    }
}

if (! function_exists('html_clean')) {
    /**
     * html_clean() —— 净化富文本 HTML（**输出前**的最后一道闸）；⚠️ **什么时候必须用**：任何把「富文本 / 原始 HTML」原样吐出去的出口（`{!! $content !!}`）—— 不净化 = **存储型 XSS**（前台访客中招；后台编辑页的编辑器控件把值塞进 contenteditable ⇒ `<img onerror=…>` 在**管理员会话里**执行 = **可越权**）。
     * ⚠️ 实现是 **DOM 白名单**（`App\Common\Services\Html\HtmlSanitizer`），不是正则（正则净化器必被绕过）；三条防线都要有：写入前净化（表单 `normalizeInput()`）⇒ 库里不留脏数据 · 输出前净化（本 helper）⇒ **存量脏数据**也安全 · 后台编辑页回显前净化 ⇒ 编辑器控件注入时也安全。
     */
    function html_clean(?string $html): string
    {
        return \App\Common\Services\Html\HtmlSanitizer::clean($html);
    }
}

if (! function_exists('html_url')) {
    /**
     * html_url() —— 净化 URL（`href` / `src`）；⚠️ `javascript:` / `vbscript:` / `data:text/html` 一律清空；`data:image/*` 只放行位图（**不含 svg** —— svg 能带脚本）。
     */
    function html_url(?string $url): string
    {
        return \App\Common\Services\Html\HtmlSanitizer::url($url);
    }
}

if (! function_exists('scalar_query')) {
    /**
     * scalar_query() —— **安全**地读一个 query 参数（永远是标量）；⚠️ **为什么需要**（安全审计 P1-5b）：query 参数**可以是数组**（`?id[]=1`）—— `BindQueryParameters` 只管**控制器签名里声明过**的参数，没声明的控制器只能自己 `$request->query('x')` 取，而 `(string)` 遇数组会抛 **「Array to string conversion」** ⇒ **整页 500**；未认证可达的页面 500 + `APP_DEBUG` 开着 ⇒ **泄露全站源码 + 堆栈 + 请求 Cookie**。
     * 📌 **用法**：`scalar_query($request, 'slug', '')` —— 数组 → 回落默认值（不抛异常）；⚠️ 真的需要数组时用 `$request->query('ids', [])` 并**自己判 `is_array()`**。
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  string  $key
     * @param  string|null  $default  缺省 / 非标量时的回落值
     */
    function scalar_query($request, string $key, $default = null): ?string
    {
        $value = $request->query($key, $default);

        if (is_scalar($value)) {
            return (string) $value;
        }

        return is_scalar($default) ? (string) $default : null;
    }
}

if (! function_exists('debug_code_exposed')) {
    /**
     * ⚠️ 为什么要单独的开关：预发站常开 debug 且外网可达 ⇒ 匿名一次发码就能读到任意手机号的验证码。
     *    ⚠️ 不能用「来源 IP 是回环」当闸 —— 配了 `TRUSTED_PROXIES` 时它取自 X-Forwarded-For，可被伪造。
     */
    function debug_code_exposed(): bool
    {
        return (bool) config('app.debug') && (bool) config('app.debug_code_expose');
    }
}
