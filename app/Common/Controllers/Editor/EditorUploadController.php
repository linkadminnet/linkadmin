<?php

namespace App\Common\Controllers\Editor;

use App\Common\Models\Admin;
use App\Common\Services\Attachment\UploadService;
use App\Common\Services\Editor\EditorShapeRegistry;
use App\Common\Services\Editor\EditorUploadBridgeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * 富文本编辑器插图上传的统一端点（admin 与 web 各一条路由共用）；形状由 addon 自己注册（{@see EditorShapeRegistry}）。
 * ⚠️ 路由不挂 `admin.auth` / `web.auth`，鉴权在本 controller 做：web 或 admin 任一登录即可（admin 身份须过 `Admin::isAdmin()`），未登录不做 302 而是返回该形状的失败体（HTTP 200）；归属 guard = 实际登录的那个身份域。
 */
class EditorUploadController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $registry = app(EditorShapeRegistry::class);

        $name = strtolower(trim((string) $request->input('editor', 'generic')));
        $spec = $registry->get($name) ?? $registry->get('generic') ?? [];

        [$guard, $user] = $this->resolveUser($request);

        if (! $user) {
            return EditorUploadBridgeService::fail(__('common.auth.sign_first'), $spec);
        }

        $file = EditorUploadBridgeService::pickFile($request, $spec['fields'] ?? ['file']);
        if (! $file) {
            return EditorUploadBridgeService::fail(__('common.attachment.no_file_received'), $spec);
        }

        // ⚠️ 默认只收图片（addon 可在形状里用 `scope` 覆盖）；空串不能当「没声明」—— `UploadService::policy('')` 会回落到 `default`（全局白名单）→ 用 `?:` 兜成 image。
        $scope = trim((string) ($spec['scope'] ?? '')) ?: 'image';
        $policy = UploadService::policy($scope);
        if ($policy === null) {
            return EditorUploadBridgeService::fail(__('common.attachment.unknown_upload_scope_scope', ['scope' => $scope]), $spec);
        }

        try {
            $att = EditorUploadBridgeService::store($file, (int) $user->getAuthIdentifier(), $guard, $policy);
        } catch (\Throwable $e) {
            return EditorUploadBridgeService::fail($e->getMessage(), $spec);
        }

        return EditorUploadBridgeService::success($att, $spec);
    }

    /**
     * GET `?editor=<名字>&action=config` —— 编辑器拉**服务端配置**（UEditor 初始化时用）。
     * ⚠️ 拿不到配置 UEditor 不会触发 `serverConfigLoaded` → 上传按钮等 `afterConfigReady` 初始化全不跑；与上传同一套鉴权（登录才给），路由上挂了 `throttle:60,1`。
     */
    public function config(Request $request): JsonResponse
    {
        $registry = app(EditorShapeRegistry::class);

        $name = strtolower(trim((string) $request->query('editor', 'generic')));
        $spec = $registry->get($name) ?? [];

        if (! $this->resolveUser($request)[1]) {
            return EditorUploadBridgeService::fail(__('common.auth.sign_first'), $spec);
        }

        if ((string) $request->query('action') !== 'config') {
            return EditorUploadBridgeService::fail(__('common.attachment.editor_no_server_config'), $spec);
        }

        $fn = $spec['config'] ?? null;
        if (! is_callable($fn)) {
            return EditorUploadBridgeService::fail(__('common.attachment.editor_no_server_config'), $spec);
        }

        return response()->json($fn());
    }

    /**
     * 登录身份 —— 先看路由所在端，对端没有就回落（任一登录即可）；⚠️ admin guard 上有会话**不等于**是管理员，必须过 `Admin::isAdmin()`。
     *
     * @return array{0: string, 1: \Illuminate\Contracts\Auth\Authenticatable|null}
     */
    private function resolveUser(Request $request): array
    {
        $preferred = str_starts_with((string) $request->route()?->getName(), 'admin.') ? 'admin' : 'web';
        $other = $preferred === 'admin' ? 'web' : 'admin';

        foreach ([$preferred, $other] as $guard) {
            $user = $request->user($guard);
            if (! $user) {
                continue;
            }
            if ($guard === 'admin' && ! ($user instanceof Admin && $user->isAdmin())) {
                continue;
            }

            return [$guard, $user];
        }

        return [$preferred, null];
    }
}
