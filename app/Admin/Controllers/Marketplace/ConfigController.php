<?php

namespace App\Admin\Controllers\Marketplace;

use App\Admin\Support\AddonConfigPage;
use Illuminate\Http\Request;

/**
 * 插件管理 · 配置编辑（插件自己的 config.php ↔ sys_addon_config 表）；⚠️ 字段构建 / 分组 / 取值 / 落库归一化都在 `App\Admin\Support\AddonConfigPage`（插件自带配置页复用同一份，两处不会走偏）。
 */
class ConfigController extends BaseController
{
    /** 配置页服务（懒加载 —— BaseController 的构造器吃 AddonManager，不能在构造器里再注入）。 */
    protected ?AddonConfigPage $page = null;

    protected function page(): AddonConfigPage
    {
        return $this->page ??= app(AddonConfigPage::class);
    }

    /**
     * 插件配置编辑页。GET /admin/marketplace/config?name=xxx。★ `?modal=1` —— 以通用弹窗（Admin.modal，iframe）打开时隐去页内标题条（标题由弹窗顶栏承担），页签条顶到面板最上方。
     */
    public function configPage(Request $request)
    {
        $name = $this->addonName($request);

        $payload = $this->page()->viewData($name, [
            'inModal' => $request->boolean('modal'),
            'backUrl' => route('admin.marketplace.market.public'),
            'formAction' => route('admin.marketplace.plugins.config.store', ['name' => $name]),
            'successClose' => true,
        ]);

        // 标题块：**默认没有**（不传 title 就不渲染）—— 这里显式给一个短的（插件名）。
        $payload['pageTitle'] = (string) $payload['manifest']->displayName();

        return $this->view->make('admin::addon.config', $payload);
    }

    /** 保存插件配置。POST /admin/marketplace/config?name=xxx；⚠️ 没提交的字段一律保留现值，绝不用默认值覆盖。 */
    public function configStore(Request $request)
    {
        $name = $this->addonName($request);

        // 归一化 → 校验 → setMany → 审计 → 响应 都在 AddonConfigPage 里（两个配置入口共用）
        return $this->page()->respond(
            $request,
            $this->page()->save($name, $this->page()->fieldsOf($name), (array) $request->input('values', [])),
            fn () => redirect()->route('admin.marketplace.plugins.config', ['name' => $name]),
        );
    }
}
