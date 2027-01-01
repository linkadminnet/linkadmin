<?php

namespace App\Admin\Controllers\Marketplace;

use App\Common\Http\ApiResponse;
use App\Common\Models\AddonConfig;
use App\Common\Services\Log\OperationLogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use LinkAdmin\AddonEngine\Exceptions\AddonInstallException;
use LinkAdmin\AddonEngine\Exceptions\AddonUninstallException;
use LinkAdmin\AddonEngine\Exceptions\MarketException;
use LinkAdmin\AddonEngine\Market\AddonLifecycleService;

/** 插件管理 · 生命周期（安装 / 升级 / 卸载 / 启用 / 禁用）；⚠️ 权限规则用框架自己的 `admin.marketplace.*`。 */
class LifecycleController extends BaseController
{
    /** POST /admin/marketplace/install — body: { name, version?, token?, deps?[] }（⚠️ 凭据**优先走 `X-Token` 头**） */
    public function install(Request $request): JsonResponse
    {
        $request->validate([
            'name' => ['required', 'string', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/'],
            'version' => ['nullable', 'string', 'max:50'],
            'token' => ['nullable', 'string', 'max:128'],
            // ⚠️ `deps` = 用户勾选的依赖插件名；缺省 = 一个都不装（与 CLI 一致）→ 本体照装，依赖后续再补。
            'deps' => ['nullable', 'array'],
            'deps.*' => ['string', 'max:100'],
        ]);

        $name = (string) $request->input('name');
        $version = (string) ($request->input('version') ?? '');
        // ⚠️ 市场端只认 token（**没有 uid**）；凭据**优先走请求头**（body 兜底）
        $token = $this->marketToken($request);
        $deps = $this->normalizeDeps($request->input('deps'));

        try {
            $result = $this->lifecycle()->installFromMarket(
                $name,
                $token,
                $version !== '' ? $version : null,
                $deps,
                // 依赖齐备时顺带启用本体（装完即用）；不齐 → 留 status=0 并说明。
                enableSelf: true,
                // ⚠️ **安装渠道 = admin** —— 合规校验开关在 marketplace 插件 config.php 的 `valid_admin`。
                channel: AddonLifecycleService::CHANNEL_ADMIN,
            );

            return $this->jsonSuccess($result);
        } catch (AddonInstallException $e) {
            return $this->jsonFail(
                __('admin.marketplace.installation_failed_msg', ['msg' => $this->humanizePluginNames($e->getMessage())]),
                1
            );
        } catch (MarketException $e) {
            // ⚠️ **401 = 没登录市场账号** → 前端弹登录窗（与市场页同一套 `auth_expired` 口径）。
            //    只认**市场自己说的**（信封 401/403）—— HTTP 层的 401/403 = 市场不可用，弹窗也登不上。
            if ($this->marketSessionExpired($e)) {
                return ApiResponse::error(
                    __('admin.marketplace.marketplace_login_expired_sign_again'),
                    401,
                    ['auth_expired' => true, 'reauth_action' => 'clear_session_and_relogin'],
                );
            }

            return $this->jsonFail(__('admin.marketplace.marketplace_error_msg', ['msg' => $e->getMessage()]), 1);
        }
    }

    /** POST /admin/marketplace/upgrade?name=xxx — body: { to?, token?, deps?[] }（⚠️ 凭据**优先走 `X-Token` 头**） */
    public function upgrade(Request $request): JsonResponse
    {
        $name = $this->addonName($request);
        $to = $request->input('to');
        // ⚠️ 市场端只认 token（**没有 uid**）；凭据**优先走请求头**（body 兜底）
        $token = $this->marketToken($request);
        $deps = $this->normalizeDeps($request->input('deps'));

        // ⚠️ **升级的判定全在引擎那一道**（`AddonLifecycleService::upgrade()` → `/valid` 落地前兜底裁决）——
        //    框架不再预检平台版本 / 升级来源；前端版本下拉的灰显只是提示。

        try {
            $result = $this->lifecycle()->upgrade(
                $name,
                (string) $to,
                $token,
                $deps,
            );

            return $this->jsonSuccess($result);
        } catch (AddonInstallException $e) {
            return $this->jsonFail(
                __('admin.marketplace.upgrade_failed_msg', ['msg' => $this->humanizePluginNames($e->getMessage())]),
                1
            );
        } catch (MarketException $e) {
            // ⚠️ 401 = 没登录市场账号 → 前端弹登录窗（同安装口径）；只认市场自己说的（信封 401/403），HTTP 层的 401/403 = 市场不可用
            if ($this->marketSessionExpired($e)) {
                return ApiResponse::error(
                    __('admin.marketplace.marketplace_login_expired_sign_again'),
                    401,
                    ['auth_expired' => true, 'reauth_action' => 'clear_session_and_relogin'],
                );
            }

            return $this->jsonFail(__('admin.marketplace.marketplace_error_msg', ['msg' => $e->getMessage()]), 1);
        }
    }

    /** POST /admin/marketplace/uninstall?name=xxx — body: { purge_tables?: bool, purge_config?: bool, force?: bool } */
    public function uninstall(Request $request): JsonResponse
    {
        $name = $this->addonName($request);
        $purge = $request->boolean('purge_tables');
        // 配置（sys_addon_config）也能选着删 —— **默认删**（与旧行为一致）。
        $purgeConfig = $request->boolean('purge_config', true);
        // 有插件依赖它时照卸（前端弹窗提示后用户点「继续」才带）。
        $force = $request->boolean('force');

        /*
         * ⚠️ 启用中的插件不许直接卸载 —— 「先禁用」必须是用户自己确认的独立一步；引擎的 `AddonLifecycleService::uninstall()` 里仍有一层 force-disable 兜底。
         */
        $row = DB::table('sys_addon')->where('name', $name)->first();
        if ($row && (int) $row->status === 1) {
            $label = $this->addonDisplayName($name) ?: $name;

            return $this->jsonFail(
                __('admin.marketplace.label_currently_enabled_disable', ['label' => $label]),
                1
            );
        }

        try {
            $this->lifecycle()->uninstall($name, $purge, $purgeConfig, $force);

            return $this->jsonSuccess([
                'name' => $name,
                'purged_tables' => $purge,
                'purged_config' => $purgeConfig,
                'forced' => $force,
            ]);
        } catch (AddonUninstallException $e) {
            return $this->jsonFail(__('admin.marketplace.uninstall_failed_msg', ['msg' => $e->getMessage()]), 1);
        }
    }

    /** GET /admin/marketplace/uninstall-info?name=xxx —— 卸载弹窗要显示什么；⚠️ 表的判定与引擎卸载删的是同一份逻辑（`addonTables()`）。 */
    public function uninstallInfo(Request $request): JsonResponse
    {
        $name = $this->addonName($request);
        $label = $this->addonDisplayName($name) ?: $name;

        $configCount = 0;
        try {
            $configCount = (int) AddonConfig::ofAddon($name)->count();
        } catch (\Throwable $e) {
            // 表未迁移等情况 → 当作 0 项
        }

        $tables = $this->lifecycle()->addonTables($name);

        return $this->jsonSuccess([
            'name' => $name,
            'label' => $label,
            'config_count' => $configCount,
            'has_config' => $configCount > 0,
            'tables' => $tables,
            'has_tables' => $tables !== [],
        ]);
    }

    /** POST /admin/marketplace/enable?name=xxx —— 复用 addon:enable 命令。 */
    public function enable(Request $request): JsonResponse
    {
        $name = $this->addonName($request);

        try {
            // ⚠️ Artisan::call 返 exit code，必须 check —— 漏判会让 enable 被拒（如互斥锁）时仍返 jsonSuccess。
            $exit = Artisan::call('addon:enable', ['addon' => $name]);
            if ($exit !== 0) {
                // 提示语里的插件**别名**换成**展示名**
                $msg = $this->humanizePluginNames(trim(Artisan::output()));
                OperationLogService::record('enable', 'addons', null, ['label' => $name], false, $msg);

                return $this->jsonFail($msg, 1);
            }

            return $this->jsonSuccess(['name' => $name]);
        } catch (\Throwable $e) {
            $msg = $this->humanizePluginNames($e->getMessage());
            OperationLogService::record('enable', 'addons', null, ['label' => $name], false, $msg);

            return $this->jsonFail($msg, 1);
        }
    }

    /** POST /admin/marketplace/disable?name=xxx — body: { force?: bool } —— 复用 addon:disable 命令。 */
    public function disable(Request $request): JsonResponse
    {
        $name = $this->addonName($request);
        // 有插件依赖它时照禁（前端弹窗提示后用户点「继续」才带）。
        $params = ['addon' => $name];
        if ($request->boolean('force')) {
            $params['--force'] = true;
        }

        try {
            // ⚠️ Artisan::call 返 exit code，必须 check —— 漏判会让 disable 被拒时仍返 jsonSuccess。
            $exit = Artisan::call('addon:disable', $params);
            if ($exit !== 0) {
                $msg = $this->humanizePluginNames(trim(Artisan::output()));
                OperationLogService::record('disable', 'addons', null, ['label' => $name], false, $msg);

                return $this->jsonFail($msg, 1);
            }

            return $this->jsonSuccess(['name' => $name]);
        } catch (\Throwable $e) {
            OperationLogService::record('disable', 'addons', null, ['label' => $name], false, $e->getMessage());

            return $this->jsonFail($e->getMessage(), 1);
        }
    }


    /** 插件的**展示名**（addon.json 的 title）—— 别名（yunstep / pay）用户看不懂。 */
    protected function addonDisplayName(string $name): string
    {
        try {
            // ⚠️ 走 `all()`（进程内 memo + manifest 缓存）—— 逐次 `fromPath()` 会重读一遍 addon.json。
            return (string) ($this->manager->all()->keyBy('name')->get($name)?->title ?: '');
        } catch (\Throwable $e) {
            // 取不到展示名不影响主流程 → 回落别名
        }

        return '';
    }
}
