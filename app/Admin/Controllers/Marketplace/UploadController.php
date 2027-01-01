<?php

namespace App\Admin\Controllers\Marketplace;

use App\Common\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LinkAdmin\AddonEngine\Engine\AddonManifest;
use LinkAdmin\AddonEngine\Engine\AddonRequires;
use LinkAdmin\AddonEngine\Exceptions\AddonInstallException;
use LinkAdmin\AddonEngine\Exceptions\MarketException;
use LinkAdmin\AddonEngine\Market\AddonDependencyInspector;

/** 插件管理 · 本地安装（ZIP 离线安装两阶段）+ 测试数据导入；`admin.marketplace.upload` = 本地安装页（GET）。 */
class UploadController extends BaseController
{
    /** 本地安装页（标题由「离线安装」改为「本地安装」，与市场页的按钮口径一致）。 */
    public function uploadForm(Request $request)
    {
        return $this->view->make('admin::marketplace.upload', [
            'title' => __('common.marketplace.local_install'),
            'pageTitle' => __('admin.marketplace.install_uploading_zip_package'),
            'maxMb' => $this->config()->maxUploadMb,
        ]);
    }

    /** POST /admin/marketplace/upload —— 阶段 1：收包 + peek 依赖（不安装）；⚠️ 两阶段的原因：本地安装也要「勾选依赖」，必须先知道依赖再装。 */
    public function uploadStore(Request $request): JsonResponse
    {
        // 本地安装（本地 ZIP）—— 本体不依赖市场，**依赖**才从市场装；⚠️ 市场端只认 token（**没有 uid**）；凭据**优先走请求头**（body 兜底）
        $token = (string) ($this->marketToken($request) ?? '');

        // ★ **凭据要验真**，不能只看「有没有」—— token 失效时浏览器 localStorage 里还留着旧凭据 → 只判存在 → 装到一半才炸，用户看到「安装失败」而不是「请重新登录」；⚠️ **null 也算「登录失效」**（`user()` 查不到 data 时返 null），且**没 token 也问一次市场** → 市场**不可达**时本地安装仍要能用（离线装），只有市场**活着**并说「要登录」才挡
        $expired = false;
        $marketReachable = true;

        try {
            $expired = ($this->client()->user($token) === null);
        } catch (MarketException $e) {
            // ⚠️ 只认**市场自己说的**会话过期 —— HTTP 层的 401/403 是网关 / 鉴权代理 ⇒ 那是「市场不可达」，不该拦（本地包的本体本来就不依赖市场）
            if ($this->marketSessionExpired($e)) {
                $expired = true;
            } else {
                // 市场**不可达** → 离线装：本地包的本体不依赖市场（依赖装不上会在后面另行回报）
                $marketReachable = false;
            }
        }

        if ($expired) {
            // ⚠️ **没带凭据**与**凭据过期**分开说 —— 前者是「先去登录市场账号」，后者是「登录失效了」。
            if ($token === '') {
                return $this->jsonFail(__('admin.marketplace.local_plugin_installation_requires'), 1);
            }

            return ApiResponse::error(
                __('admin.marketplace.marketplace_login_expired_sign_again'),
                401,
                ['auth_expired' => true, 'reauth_action' => 'clear_session_and_relogin'],
            );
        }

        $request->validate([
            'file' => [
                'required', 'file',
                'max:'.(($this->config()->maxUploadMb) * 1024),  // KB
                'mimes:zip',
            ],
        ]);

        $file = $request->file('file');

        // 落 staging（避免 /tmp 被 PHP 自动清理）
        $stagingDir = storage_path('app/addons-staging');
        if (! is_dir($stagingDir) && ! @mkdir($stagingDir, 0755, true) && ! is_dir($stagingDir)) {
            return $this->jsonFail(__('admin.marketplace.unable_create_staging_directory'), 1);
        }

        $this->purgeStaleUploads($stagingDir);

        // ⚠️ 随机 token（**不是 uniqid** —— 那个可预测）→ 文件名 upload-<token>.zip
        $uploadToken = bin2hex(random_bytes(16));
        $stagingPath = $stagingDir.'/upload-'.$uploadToken.'.zip';
        if (! @move_uploaded_file($file->getPathname(), $stagingPath)) {
            return $this->jsonFail(__('admin.marketplace.unable_save_uploaded_file'), 1);
        }

        try {
            $meta = $this->lifecycle()->peekManifest($stagingPath);
        } catch (\Throwable $e) {
            @unlink($stagingPath);

            return $this->jsonFail(__('admin.marketplace.failed_parse_plugin_package_msg', ['msg' => $e->getMessage()]), 1);
        }

        $name = (string) ($meta['name'] ?? '');
        $version = (string) ($meta['version'] ?? '');
        $title = (string) ($meta['title'] ?? '');
        // ⚠️ `requires` 段只认**对象写法**（旧的字符串数组直接报错）—— 市场里可能还有旧包 → 给一条能看懂的 422，而不是裸 500
        try {
            $requires = AddonRequires::parse($meta['requires'] ?? []);
        } catch (\Throwable $e) {
            @unlink($stagingPath);

            return $this->jsonFail(__('admin.marketplace.failed_parse_requires_section_plugin', [
                'msg' => $e->getMessage(),
            ]), 1);
        }

        if ($name === '' || $version === '') {
            @unlink($stagingPath);

            return $this->jsonFail(__('admin.marketplace.plugin_package_missing_name_version_addon'), 1);
        }

        // ⚠️⚠️ name / version 白名单 —— 这两个值会直接拼进路径（`addons/<name>` / staging / 备份目录）：ZIP 里 `addon.json` 写 `name = "../../public"` → 落点跑出 `addons/` → 先删目录再拷 ZIP 内容 → 任意文件写 → RCE。引擎侧也有一道同样的闸，这里是提前拦。
        if (! AddonManifest::isValidName($name) || ! AddonManifest::isValidVersion($version)) {
            @unlink($stagingPath);

            return $this->jsonFail(
                __('admin.marketplace.name_version_plugin_package_addon_json'),
                1
            );
        }

        // token 已在方法入口做过「必须登录市场账号」的校验
        $inspected = AddonDependencyInspector::make($this->client())->inspect($requires, $token);

        return $this->jsonSuccess([
            'upload_token' => $uploadToken,
            'name' => $name,
            // ⚠️ **展示名**（addon.json 的 title）—— 用户看的是这个，不是 yunstep 这种别名。
            'title' => $title !== '' ? $title : $name,
            'version' => $version,
            'requires' => $inspected['requires'],
            'has_dependencies' => $inspected['has_dependencies'],
            'dependencies' => $inspected['dependencies'],
            // ⚠️ **离线装标记** —— 市场不可达（本地安装仍可继续，但依赖装不上、也没做校验）
            'offline' => ! $marketReachable,
        ]);
    }

    /** 市场此刻**能不能连上** —— 本地安装在市场挂掉时要能继续（离线装）；⚠️ 用「市场自己说会话无效」当「市场活着」的证据：它能应答 401/403 ⇒ 服务在跑；连不上 ⇒ 市场不可达 → 离线放行。 */
    protected function marketReachable(): bool
    {
        try {
            $this->client()->user('');   // 探一次：能不能应答（带不带 token 都行）

            return true;
        } catch (MarketException $e) {
            return $this->marketSessionExpired($e);
        }
    }

    /** POST /admin/marketplace/upload/install —— 阶段 2：按勾选的依赖真正安装。body: { upload_token, deps?[], token? } */
    public function uploadInstall(Request $request): JsonResponse
    {
        // 本地安装也要先登录市场账号（同 uploadStore 的理由）—— 阶段 1 的 upload_token 已落盘，单独拿它调阶段 2 不该绕开登录这道门；⚠️ 市场端只认 token（**没有 uid**）；凭据**优先走请求头**（body 兜底）
        $token = (string) ($this->marketToken($request) ?? '');

        // ⚠️ **没带凭据时先探市场能不能连上** —— 连不上 → **离线装**（本地包的本体不依赖市场；依赖装不上会另行回报）；连得上 → 仍要求先登录市场账号（付费依赖要凭据）
        if ($token === '' && $this->marketReachable()) {
            return $this->jsonFail(__('admin.marketplace.local_plugin_installation_requires'), 1);
        }

        $request->validate([
            'upload_token' => ['required', 'string', 'regex:/^[a-f0-9]{32}$/'],
            'token' => ['nullable', 'string', 'max:128'],
            'deps' => ['nullable', 'array'],
            'deps.*' => ['string', 'max:100'],
        ]);

        $uploadToken = (string) $request->input('upload_token');

        // ⚠️ token 白名单化（只允许 32 位 hex）→ 拼不出路径穿越。
        $stagingPath = storage_path('app/addons-staging/upload-'.$uploadToken.'.zip');
        if (! is_file($stagingPath)) {
            return $this->jsonFail(__('admin.marketplace.uploaded_package_expired_upload_again'), 1);
        }

        $deps = $this->normalizeDeps($request->input('deps'));

        try {
            // ⚠️ 先 peek 展示名（addon.json 的 title）—— 用户看的是它，不是 yunstep 这种别名。
            $title = '';
            try {
                $meta = $this->lifecycle()->peekManifest($stagingPath);
                $title = (string) ($meta['title'] ?? '');
            } catch (\Throwable $e) {
                // peek 失败不影响安装（install 内部会再校验一次）
            }

            $result = $this->lifecycle()->installFromLocal(
                $stagingPath,
                $token,
                $deps,
                enableSelf: true,
            );

            $result['title'] = $title !== '' ? $title : (string) ($result['name'] ?? '');

            return $this->jsonSuccess($result);
        } catch (AddonInstallException $e) {
            return $this->jsonFail(
                __('admin.marketplace.installation_failed_msg', ['msg' => $this->humanizePluginNames($e->getMessage())]),
                1
            );
        } catch (MarketException $e) {
            return $this->jsonFail(__('admin.marketplace.marketplace_error_msg', ['msg' => $e->getMessage()]), 1);
        } finally {
            // 上传件用完即删（installFromLocal 内部另有一份自己的 staging 副本）
            if (is_file($stagingPath)) {
                @unlink($stagingPath);
            }
        }
    }

    /**
     * GET /admin/marketplace/demo-data?name=X —— 这个插件带不带测试数据；基线种子（实现 `BaselineSeeder`）安装时自动跑。
     *
     * @return array{available:bool, count:int, seeders:array<int,array{class:string,name:string,label:string,marked:bool}>}
     */
    public function demoData(Request $request): JsonResponse
    {
        $name = $this->addonName($request);

        try {
            $seeders = $this->lifecycle()->demoSeeders($name);
        } catch (\Throwable $e) {
            Log::warning('[market] 读取插件测试数据清单失败: '.$e->getMessage(), ['addon' => $name]);

            return $this->jsonFail(__('admin.marketplace.failed_read_plugin_test_data_list_msg', ['msg' => $e->getMessage()]), 1);
        }

        return $this->jsonSuccess([
            'name' => $name,
            'available' => count($seeders) > 0,
            'count' => count($seeders),
            'seeders' => $seeders,
        ]);
    }

    /** POST /admin/marketplace/demo-data/import —— 导入测试数据（用户点了「导入」才走）；⚠️ 单个种子失败不阻断其余种子 → 失败清单随返回带给前端。 */
    public function importDemoData(Request $request): JsonResponse
    {
        $name = $this->addonName($request);

        try {
            $result = $this->lifecycle()->importDemoData($name);
        } catch (AddonInstallException $e) {
            return $this->jsonFail(
                __('admin.marketplace.failed_import_test_data_msg', ['msg' => $this->humanizePluginNames($e->getMessage())]),
                1
            );
        } catch (\Throwable $e) {
            Log::warning('[market] 导入插件测试数据失败: '.$e->getMessage(), ['addon' => $name]);

            return $this->jsonFail(__('admin.marketplace.failed_import_test_data_msg', ['msg' => $e->getMessage()]), 1);
        }

        return $this->jsonSuccess([
            'name' => $name,
            'imported' => $result['imported'],
            'failed' => $result['failed'],
            'ok' => count($result['failed']) === 0,
        ]);
    }

    /** 清理过期的上传暂存件（用户传了包却没确认安装 → 残留）。 */
    protected function purgeStaleUploads(string $stagingDir): void
    {
        try {
            $files = glob($stagingDir.'/upload-*.zip') ?: [];
        } catch (\Throwable $e) {
            return;
        }

        $expire = time() - 3600;
        foreach ($files as $file) {
            try {
                if (@filemtime($file) < $expire) {
                    @unlink($file);
                }
            } catch (\Throwable $e) {
                // 单个文件清不掉不影响主流程
            }
        }
    }
}
