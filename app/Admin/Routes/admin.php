<?php

use App\Admin\Controllers\admin\AdminController;
use App\Admin\Controllers\Auth\CaptchaController;
use App\Admin\Controllers\Auth\ForgotPasswordController;
use App\Admin\Controllers\Auth\LoginController;
use App\Admin\Controllers\Auth\PasswordController;
use App\Admin\Controllers\Auth\ProfileController;
use App\Admin\Controllers\Rbac\RoleController;
// ⚠️ 「权限规则」与「用户规则」同名 → 后台端那个必须**起别名**（否则两个 use 撞名 → fatal）。
use App\Admin\Controllers\Rbac\RuleController as RbacRuleController;
use App\Admin\Controllers\Shell\ConsoleController;
use App\Admin\Controllers\Shell\DashboardController;
use App\Admin\Controllers\System\CacheController;
use App\Admin\Controllers\System\ChunkUploadController;
use App\Admin\Controllers\System\DirectUploadController;
use App\Admin\Controllers\System\MediaController;
use App\Admin\Controllers\System\OperationLogController;
use App\Admin\Controllers\System\RegionController;
use App\Admin\Controllers\System\SettingController;
use App\Admin\Controllers\System\UploadController;
use App\Admin\Controllers\User\GroupController;
use App\Admin\Controllers\User\RuleController;
use App\Admin\Controllers\User\UserController;
use App\Common\Controllers\Editor\EditorUploadController;
use App\Common\Controllers\LangController;
use App\Common\Controllers\LocaleController;
use App\Common\Support\Area\AreaRegistry;
use App\Common\Support\EntryGate;
use Illuminate\Support\Facades\Route;

// build_crud_route() 是全局函数（composer autoload.files 注册）→ 直接用，不 require。

/*
 * ⚠️ 命名不变式：路由名 = 规则名（模块段一律单数）—— 「这条路由受哪条规则管」不需要映射表，中间件 `admin.auth` 按路由名直接查规则。
 */

// 后台端 URL 前缀 —— 全仓唯一真源（常量）。
$adminPrefix = AreaRegistry::PREFIX_ADMIN;

Route::middleware('web')->prefix($adminPrefix)->name('admin.')->group(function () {
    Route::get('/login', [LoginController::class, 'showLoginForm'])->name('login');
    // ⚠️ 登录端点挂 **throttle:login**（2026-12-26 安全审计 P1-1）—— 图形验证码挡的是**人**，挡不住脚本
    //   ⇒ 真正管用的是这层请求级限流，与 `LoginLimitService` 的账号 / IP 维度计数。
    Route::post('/login', [LoginController::class, 'login'])
        ->middleware('throttle:login')
        ->name('login.attempt');

    // iframe 内 admin.js fetch 菜单端点必须在 admin.auth 外（未登录返 401 JSON 不 redirect）
    Route::get('/menu', [ConsoleController::class, 'menu'])->name('iframe.menu');

    // ⚠️ 壳配置端点 —— **挂 admin.auth**（2026-12-26 安全审计 P2-2）：唯一消费者是后台壳页（shell.js ← shell-entry.js ← admin::shell，而壳页本身在 admin.auth 内）⇒ 未登录无正当用途。
    // ⚠️ `admin.auth` 对 **AJAX 请求**返 401 JSON 信封（不 302 跳登录页）—— shell.js 的 fetch 带 `Accept: application/json` ⇒ 走的是 JSON 分支，壳页不会拿到 HTML。
    Route::get('/config', [ConsoleController::class, 'config'])->middleware('admin.auth')->name('iframe.config');

    // 富文本编辑器插图上传（统一 bridge）—— **admin.auth 外**：鉴权在 controller 里做（web / admin 任一登录即可，
    // 未登录返回该编辑器形状的失败体而不是 302 —— 编辑器拿到 HTML 会报「解析失败」）；⚠️ 不挂权限规则（与 admin.upload 同口径）。
    Route::post('/editor/upload', [EditorUploadController::class, '__invoke'])->name('editor.upload');
    Route::get('/editor/upload', [EditorUploadController::class, 'config'])->middleware('throttle:60,1')->name('editor.config');

    // ⚠️ 框架的插件管理用 `/admin/marketplace/*` 而不是 `/admin/addon/*` —— 后者是**插件后台**的命名空间（引擎写死 `/admin/addon/<插件名>/`），占了会与 install 插件的 `POST /admin/addon/install` 撞路由。

    // 忘记密码（admin.auth 外）
    Route::prefix('password')->name('password.')->group(function () {
        Route::get('/forgot', [ForgotPasswordController::class, 'showForgot'])->name('forgot');
        Route::post('/forgot', [ForgotPasswordController::class, 'sendLink'])->name('forgot.send');
        Route::get('reset', [ForgotPasswordController::class, 'showReset'])->name('reset');
        Route::post('reset', [ForgotPasswordController::class, 'reset'])->name('reset.store');
    });

    // 一键登录 admin：复用 web 端会话（不在 admin.auth 内 —— admin 未登录才能进）；同时允许 GET（banner 改成 <a href> 链接后不再需要 form）。
    // ⚠️ 跨端入口：web 端关闭或 `CROSS_LOGIN_ENABLED=false` 时不注册，视图侧同步隐藏。
    if (EntryGate::crossLoginAvailable('web')) {
        Route::match(['get', 'post'], '/login/switch-from-web', [LoginController::class, 'switchFromWeb'])->name('login.switch-from-web');
    }

    // ⚠️ GET 登出天然可被第三方站点用 <img src> 触发（logout CSRF）—— 危害仅限「强制登出」；★ **POST 不能删**：
    //   后台壳的「退出登录」按钮走 fetch POST（resources/js/admin/shell/shell.js，带 X-XSRF-TOKEN 头）→ 只留 GET 会让登出直接 405。
    Route::match(['get', 'post'], '/logout', [LoginController::class, 'logout'])->name('logout');

    // 登出确认页：admin 登出后若对端（web）仍有同用户登录，重定向到这里
    // ⚠️ 同上：**跨端入口** —— web 端关闭 → 不注册；controller 的 $shouldConfirm 也同步判开关。
    if (EntryGate::enabled('web')) {
        Route::get('/logout/confirm', [LoginController::class, 'showLogoutConfirm'])->name('logout.confirm');
    }

    // /admin/logout-all 必须在 admin.auth 外：confirm 页提交时 admin 已被 logoutGuard 退出
    Route::get('/logout-all', [LoginController::class, 'logoutAll'])->name('logout.all');

    // ★ 前端语言包（ajax 拉取）—— admin.auth 外：登录页也要用字典；与 web 端 `/ajax/lang` 是**两个端点**（admin / web 是两个身份域，locale 开关各自独立）。
    Route::get('/ajax/lang', [LangController::class, '__invoke'])->name('ajax.lang');

    // 验证码（admin.auth 外）
    Route::get('/captcha/image', [CaptchaController::class, 'image'])->name('captcha.image');
    Route::post('/captcha/refresh', [CaptchaController::class, 'refresh'])->name('captcha.refresh');

    // 语言切换（admin.auth 外：未登录也能切，登录页用得上）；同时允许 GET —— 切换器改成 `<a href="?locale=xx">` 链接后不再需要 form
    //   （LocaleController 用 `$request->input()` 读参 → query / body 都兼容）。
    Route::match(['get', 'post'], '/locale', [LocaleController::class, 'switchAdmin'])->name('locale.switch');

    Route::middleware('admin.auth')->group(function () {

        // 多 tab + iframe 控制台（**壳页**）—— 只要求「是后台管理员」（壳里能开什么由**侧栏菜单**按权限过滤 → 菜单一个都没有的账号在 controller 里 403）。
        // ⚠️ 别把 `admin.dashboard` 挂在这（那条规则管的是**仪表盘页面**）—— 会把「有菜单、但没仪表盘」的账号挡在门外；`console.alias` 是 `/admin/console` 的别名入口 → 与 `/admin/` 同一条规则。
        Route::get('/', [ConsoleController::class, 'index'])->name('console');
        Route::get('/console', [ConsoleController::class, 'index'])->name('console.alias');

        // 仪表盘页面 —— 仍要 `admin.dashboard` 规则（它是**一个页面**，不是壳）。
        Route::middleware('admin.auth:admin.dashboard')->group(function () {
            Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
            // ⚠️ 以前还有一条 /dashboard/stats（图表换天数 → 回服务端渲染片段）→ 改用 Chart.js 后**区间切换在前端**（两个区间一次性下发）→ 端点已删。
        });

        // —— 个人资料 / 改密码 / 绑定账号（右上角操作）—— 四条能力规则（真源 `config/rbac.php`）：`admin.profile.view` / `admin.profile.update` / `admin.password.update` / `admin.profile.bind-user`。
        // ⚠️ 「自己」= 当前登录的那个 admin 账号（控制器一律取 `$request->user('admin')`）；不要用「用户名相同」当身份判据 —— 只认 `sys_admin.user_id` 绑定关系。
        Route::middleware('admin.auth:admin.password.update')->prefix('password')->name('password.')->group(function () {
            Route::get('/', [PasswordController::class, 'edit'])->name('edit');
            Route::post('/', [PasswordController::class, 'update'])->name('update');
        });

        // 个人资料（嵌套 name('profile.')->prefix('profile') → admin.profile.*）；⚠️ 没有头像上传端点 —— 头像走通用上传端点（admin.upload，登录即用），随资料表单一起提交。
        Route::middleware('admin.auth:admin.profile.view')->name('profile.')->prefix('profile')->group(function () {
            Route::get('/', [ProfileController::class, 'edit'])->name('edit');
            Route::get('/logs', [ProfileController::class, 'logs'])->name('logs');
        });

        // 修改个人资料；⚠️ 没有「删除头像」端点 —— 换头像 = 上传后随资料表单（POST /admin/profile，字段 avatar）一起提交。
        Route::middleware('admin.auth:admin.profile.update')->name('profile.')->prefix('profile')->group(function () {
            Route::post('/', [ProfileController::class, 'update'])->name('update');
        });

        // —— 绑定 / 解绑前台用户 —— 输入用户账号（用户名/邮箱/手机号）+ 该用户的密码 → 绑定到当前登录的 admin；GET 版 = 弹窗页，POST 版 = 弹窗表单的提交端点。
        Route::middleware('admin.auth:admin.profile.bind-user')->name('profile.')->prefix('profile')->group(function () {
            Route::get('/bind-user', [ProfileController::class, 'bindUserForm'])->name('bind-user.form');
            Route::post('/bind-user', [ProfileController::class, 'bindUser'])->name('bind-user');
            Route::post('/unbind-user', [ProfileController::class, 'unbindUser'])->name('unbind-user');
        });

        // 文件上传（JSON 接口，组件用）；⚠️ scope = 服务端策略（`config('upload.scopes')`）：scope=cert → **强制落 private 盘**（公网取不到，即使没带 policy 令牌）。
        // ⚠️ 登录即用 —— 不挂权限规则（`RouteAccess::FREE_ACCESS_ROUTES` 豁免「路由名 → 规则」的推导）。
        Route::post('/upload', [UploadController::class, '__invoke'])->name('upload');

        // 浏览器直传（云存储插件开了「客户端直传」才生效；否则前端不渲染直传参数）—— 登录即用，同 `admin.upload`
        Route::post('/upload/direct/params', [DirectUploadController::class, 'params'])->name('upload.direct.params');
        Route::post('/upload/direct/complete', [DirectUploadController::class, 'complete'])->name('upload.direct.complete');
        Route::post('/upload/direct/abort', [DirectUploadController::class, 'abort'])->name('upload.direct.abort');

        // 分片上传（服务端中转的大文件；开关在 config/upload.php 的 chunk.enabled）—— 登录即用，同 `admin.upload`
        // ⚠️ 路由**恒注册**（不按配置开关）—— 开关只管「服务端收不收」，配置改动不用重挂路由。
        Route::post('/upload/chunk/init', [ChunkUploadController::class, 'init'])->name('upload.chunk.init');
        Route::post('/upload/chunk/part', [ChunkUploadController::class, 'part'])->name('upload.chunk.part');
        Route::post('/upload/chunk/complete', [ChunkUploadController::class, 'complete'])->name('upload.chunk.complete');
        Route::post('/upload/chunk/abort', [ChunkUploadController::class, 'abort'])->name('upload.chunk.abort');

        // 「从附件管理选择」的选择器列表 —— 同一个上传组件。
        Route::get('/upload/list', [UploadController::class, 'list'])
            ->name('upload.list');

        // 证书 / 密钥上传 —— **只读内容、不落盘**（/upload 存到 public 盘，公网可下载 → 证书 / 私钥绝不能进 public；要**持久化**证书用 scope=cert → 落 private 盘）。
        Route::post('/upload/cert', [UploadController::class, 'cert'])->name('upload.cert');

        // —— admin.cache.* —— 顶栏「清除缓存」下拉。类型清单由 CacheManager 单点定义；`cache.types` 是 `cache.clear` 的附属（列类型）→ 复用同一条规则。
        Route::middleware('admin.auth:admin.cache.clear')->group(function () {
            Route::get('/cache/types', [CacheController::class, 'types'])->name('cache.types');
            Route::post('/cache/clear', [CacheController::class, 'clear'])->name('cache.clear');
        });

        // —— admin.region / role / rule / user_group.* —— 模块名单数，与规则名逐字对应（`role` = 后台角色、`user_group` = 前台用户组、`rule` = 后台规则、`user_rule` = 前台规则）。
        // ⚠️ 其它列表**不注册 sort / bulk** —— 规则已删而端点还在 → 派生规则名不存在 → fail-open（谁都能调）；只有两张规则表注册 sort。
        build_crud_route('region', RegionController::class, ['index', 'create', 'update', 'delete', 'bulk']);
        build_crud_route('role', RoleController::class, ['index', 'create', 'update', 'delete']);
        build_crud_route('rule', RbacRuleController::class);
        build_crud_route('user_group', GroupController::class, ['index', 'create', 'update', 'delete']);
        build_crud_route('user_rule', RuleController::class, ['index', 'create', 'update', 'delete', 'bulk', 'sort']);

        // 地区**级联筛选**的候选项：GET /admin/region/options?parent_id=&level=（省 → 市 → 区 联动；只列启用项）→ 复用 `admin.region.index`。
        Route::middleware('admin.auth:admin.region.index')->get('/region/options', [RegionController::class, 'options'])->name('region.options');

        // 地区**选择器**组件的数据源：GET /admin/region/tree?parent_id=（该节点的直接子级，逐级懒加载）· ?code= / ?id= → 到该节点的整条链。
        // ⚠️ **不挂 `admin.region.index`** —— 选择器会被塞进**任意**后台表单（含插件表单），要求「能看地区列表」的权限才能选地区 = 越权耦合；行政区划是公开参考数据 → 只要登录即可。
        Route::middleware('admin.auth')->get('/region/tree', [RegionController::class, 'tree'])->name('region.tree');

        // 角色**树形**列表（Tabulator dataTree 用）：GET /admin/role/tree → {items:[…含 _children], total}；与 CRUD 的 index 并存 → 复用 `admin.role.index`。
        Route::middleware('admin.auth:admin.role.index')->get('/role/tree', [RoleController::class, 'tree'])->name('role.tree');

        // 某个角色的授权集 —— GET /admin/role/permissions?id=N → {id, rules:[rule ids], all:bool, guards:[端]}；同样复用 `admin.role.index`。
        Route::middleware('admin.auth:admin.role.index')
            ->get('role/permissions', [RoleController::class, 'permissions'])
            ->whereNumber('id')
            ->name('role.permissions');

        // 权限规则**树形**列表（Tabulator dataTree 用）：GET /admin/rule/tree[?q=keyword]；与 CRUD 的 index 并存 → 复用 `admin.rule.index`。
        Route::middleware('admin.auth:admin.rule.index')->get('/rule/tree', [RbacRuleController::class, 'tree'])->name('rule.tree');

        // ⚠️ **用户规则**（前台端 `sys_user_rule`）的树形列表 —— 与「权限规则」同一套页面，但**路由族不同**（`admin.user_rule.*`）→ 域由路由决定，表格落在前台规则表上。
        Route::middleware('admin.auth:admin.user_rule.index')->get('/user_rule/tree', [RuleController::class, 'tree'])->name('user_rule.tree');

        // —— admin.log.* —— Tabulator 远程分页复用 index 路由的 ?format=json；删除走 delete 动作（单条 `{id}` / 批量 `{ids}` 共用一条端点、同一条规则 `admin.log.delete`）。
        build_crud_route('log', OperationLogController::class, ['index', 'delete']);

        // —— admin.user.* —— 路由层不再按 action 分 perm（admin.auth 已守住身份）。
        build_crud_route('user', UserController::class, ['index', 'create', 'update', 'delete', 'bulk']);

        // —— admin.admin.* —— **管理员**（`sys_admin`）—— 后台是独立的管理员体系，与「用户管理」（`sys_user`）不是一回事。
        //   ⚠️ 模块段用 `admin`（不是 administrator）—— 与表 `sys_admin` / 模型 `Admin` / 控制器 `AdminController` 逐字一致。
        build_crud_route('admin', AdminController::class, ['index', 'create', 'update', 'delete', 'bulk']);

        // —— admin.setting.* —— 分组独立表单 → 每组一个提交端点（POST /admin/setting/save?group=xxx）；
        //   ⚠️ `mail-test` 是附属操作（能保存配置的人自然也能发测试邮件）→ 复用 `admin.setting.save`。
        Route::prefix('setting')->name('setting.')->group(function () {
            Route::get('/', [SettingController::class, 'index'])->name('index');
            Route::middleware('admin.auth:admin.setting.save')
                ->post('save', [SettingController::class, 'updateGroup'])
                ->where('group', '[a-z0-9_-]+')
                ->name('save');

            // —— 发送测试邮件 —— GET 弹窗页 + POST 真发；弹窗页由设置页的「发送测试邮件」按钮经全局 [data-modal] 委托打开（iframe 模式）。
            Route::middleware('admin.auth:admin.setting.save')->get('mail-test', [SettingController::class, 'mailTest'])->name('mail-test');
            Route::middleware('admin.auth:admin.setting.save')->post('mail-test', [SettingController::class, 'sendTestMail'])->name('mail-test.send');
        });

        // —— admin.media.* —— `index` 规则名 = 路由名；`show` / `thumb` 是附属 → 复用 index；`download` 与 `destroy` 是独立写/读动作 → 各自一条规则。
        Route::prefix('media')->name('media.')->group(function () {
            Route::get('/', [MediaController::class, 'index'])->name('index');
            Route::middleware('admin.auth:admin.media.index')->get('show', [MediaController::class, 'show'])->name('show');
            // 缩略图（展示用小图）—— 附件管理列表 / 上传控件预览格子不再拉原图
            Route::middleware('admin.auth:admin.media.index')->get('thumb', [MediaController::class, 'thumb'])->name('thumb');
            // 「下载原文件」拆成**独立动作权限** → 角色可以「能看列表但不能下载」。
            Route::middleware('admin.auth:admin.media.download')->get('download', [MediaController::class, 'download'])->name('download');
            // ⚠️ **按路径取私有文件的端点已移出 admin** → `GET /media/file`（签名鉴权，不靠登录态；见 App\Common\Controllers\Media\PrivateFileController）。
            Route::middleware('admin.auth:admin.media.destroy')->post('destroy', [MediaController::class, 'destroy'])->name('destroy');
        });
    });
});
