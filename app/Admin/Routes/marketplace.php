<?php

/* Framework addon 引擎 · 插件管理 admin 路由；⚠️ 前缀必须是 `marketplace`，不能用 `addon` —— 插件后台的 URL 命名空间是 `/admin/addon/<插件名>/`（引擎写死），会与 install 插件撞车。 */

use App\Admin\Controllers\Marketplace\BrowseController;
use App\Admin\Controllers\Marketplace\ConfigController;
use App\Admin\Controllers\Marketplace\DependencyController;
use App\Admin\Controllers\Marketplace\LifecycleController;
use App\Admin\Controllers\Marketplace\UploadController;
use App\Common\Support\Area\AreaRegistry;
use Illuminate\Support\Facades\Route;

Route::middleware(['web'])
    ->prefix(AreaRegistry::PREFIX_ADMIN.'/marketplace')
    ->name('admin.marketplace.')
    ->group(function () {

        // 浏览市场 / 市场账号代理 —— 统一 `admin.marketplace.market.public` 一条规则；市场页必须 admin 登录才能进 —— 未登录跳 /admin/login；market/list 也跟着 gate。
        Route::middleware('admin.auth:admin.marketplace.market.public')->group(function () {
            Route::get('/market', [BrowseController::class, 'marketPage'])->name('market.public');
            // ⚠️ 路径与市场端同名（`/v1/market/list`）—— 代理的转发目标也正是它 → 口径一眼可对。
            Route::get('/market/list', [BrowseController::class, 'marketData'])->name('market.public.list');
            // 市场站点级信息（站点地址 / 注册地址 / 插件分类）—— 一个接口拿全；⚠️ path 全字面量，别把插件名塞进 path。
            Route::get('/market/config', [BrowseController::class, 'marketConfig'])->name('market.config');

            // 「已购插件」清单 —— 返回形状与 market/list 同构 → 换数据源时表格不用改；⚠️ uid / token 走 query；⚠️ 必须是 GET（Tabulator ajax 默认 GET）。
            Route::get('/my-addons', [BrowseController::class, 'myAddons'])->name('my-addons');

            // login / logout 代理 —— 浏览器不直连 marketplace baseUrl
            Route::post('/login', [BrowseController::class, 'marketLoginProxy'])->name('login');
            // 图形验证码代理 —— 市场端出题自己验（防撞库）
            Route::post('/captcha', [BrowseController::class, 'marketCaptchaProxy'])->name('captcha');
            Route::post('/logout', [BrowseController::class, 'marketLogoutProxy'])->name('logout');
            // 用户信息代理 —— 「会员信息」弹窗要**实时**的已购插件数（不能读登录那次的快照）；⚠️ 路径与市场端同名（`/v1/market/user`）。
            Route::post('/user', [BrowseController::class, 'marketUserinfoProxy'])->name('user');
        });

        // ⚠️ 权限规则用框架自己的 `admin.marketplace.*`（= 安装 / 启停 / 升级 / 卸载 / 配置）—— 别用别的插件的规则名，否则没装那个插件的站点全员 403；`admin.marketplace.plugins.enable` 拆成按动作细分 —— 角色可以只给「查看」不给「卸载」，每个动作一条规则、各自成组。
        Route::middleware('admin.auth:admin.marketplace.plugins.config')->group(function () {
            // 配置 CRUD —— 配置页由**通用弹窗**（Admin.modal，iframe 模式）打开，所以只有整页端点，没有「只返表单片段」的 AJAX 端点。
            Route::get('/config', [ConfigController::class, 'configPage'])->name('plugins.config');
            Route::post('/config', [ConfigController::class, 'configStore'])->name('plugins.config.store');
        });

        Route::middleware('admin.auth:admin.marketplace.plugins.enable')->group(function () {
            Route::post('/enable', [LifecycleController::class, 'enable'])->name('plugins.enable');
            Route::post('/disable', [LifecycleController::class, 'disable'])->name('plugins.disable');
        });

        Route::middleware('admin.auth:admin.marketplace.plugins.uninstall')->group(function () {
            Route::post('/uninstall', [LifecycleController::class, 'uninstall'])->name('plugins.uninstall');
            // 卸载弹窗要显示「这个插件到底有没有配置 / 有没有数据表」—— 有才给对应的勾选项（原来「同时删除数据库表」是无条件显示的，插件一张表都没有时也照给一个点不动的勾选项）。
            Route::get('/uninstall-info', [LifecycleController::class, 'uninstallInfo'])->name('plugins.uninstall.info');
        });

        Route::middleware('admin.auth:admin.marketplace.plugins.upgrade')->group(function () {
            Route::post('/upgrade', [LifecycleController::class, 'upgrade'])->name('plugins.upgrade');
        });

        // ⚠️ **市场安装**与**本地安装**是两条链路、两条规则（`install` / `upload`）—— 别再拆细。
        Route::middleware('admin.auth:admin.marketplace.install')->group(function () {
            // ⚠️ **为什么 path 里不放 {name}** —— 插件名是**数据**不是固定字面量；框架自带的安装向导插件就叫 `install`，和「市场安装」端点撞名 → path 里写 {name} 就得靠「排除名单」避让（撞上静默 404）。

            // 安装 + 离线（本地）安装
            Route::post('/install', [LifecycleController::class, 'install'])->name('install');

            // 测试（演示）数据的探测与导入 —— seeders 里混着「基线种子」（装完自动跑）与「演示种子」（弱密码账号 / 假订单），演示种子默认不灌但用户有权主动导入；⚠️ 两个端点都是独立请求 —— 判别靠 `class_implements()`，新装插件的类要等 `composer dump-autoload` 之后才在 classmap 里（dump 是子进程，当前 loader 不变）。
            Route::get('/demo-data', [UploadController::class, 'demoData'])->name('plugins.demo-data');
            Route::post('/demo-data/import', [UploadController::class, 'importDemoData'])->name('plugins.demo-data.import');
        });

        // ⚠️ **本地安装三步共用一条规则**（`admin.marketplace.upload`）—— 打开页面 / 收包查依赖 / 真装是同一个「本地安装」能力的三个阶段。
        Route::middleware('admin.auth:admin.marketplace.upload')->group(function () {
            Route::get('/upload', [UploadController::class, 'uploadForm'])->name('upload');
            // ⚠️ 离线安装是**两阶段**：upload（收包 + peek 依赖）→ upload/install（按勾选装）
            Route::post('/upload', [UploadController::class, 'uploadStore'])->name('upload.store');
            Route::post('/upload/install', [UploadController::class, 'uploadInstall'])->name('upload.install');
        });

        Route::middleware('admin.auth:admin.marketplace.market.public')->group(function () {
            // ⚠️ 依赖查询（装之前的提示）—— **按版本**取依赖声明（市场接口随版本返回）；插件名走 query（?name=xxx），path 全字面量。
            Route::get('/dependencies', [DependencyController::class, 'dependencies'])->name('plugins.dependencies');

            // 已安装插件的依赖清单（后台「插件管理」操作列的「依赖」按钮）；与 /dependencies 的区别：后者是装之前（读市场包内 addon.json，要现拉包），这里是装好了（读本地 addon.json）；path 仍是全字面量（插件名走 query）。
            Route::get('/installed-dependencies', [DependencyController::class, 'installedDependencies'])
                ->name('plugins.installed.dependencies');

            // 谁依赖这个插件（禁用 / 卸载前弹窗提示用）—— 口径与引擎命令的反向保护一致。
            Route::get('/dependents', [DependencyController::class, 'dependents'])->name('plugins.dependents');
        });
    });
