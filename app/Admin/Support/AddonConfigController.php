<?php

namespace App\Admin\Support;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * 插件自带配置页的公共 controller —— 插件自己注册路由指向本类；入参 `addon`（插件名）与 `groups`（配置分组，不传 = 全部分组）。
 * ⚠️ 没给 title → 页面不渲染标题块；权限由路由 middleware 决定，本类不自判。
 */
class AddonConfigController extends AdminController
{
    public function __construct(
        protected readonly AddonConfigPage $page,
    ) {
        parent::__construct();
    }

    public function page(Request $request)
    {
        $name = $this->addonName($request);
        $groups = $this->configGroups($request, $name);

        // ⚠️ 面板标题 / 说明选填（路由 `->defaults('title', '…')` 或 query）；没给 title → 不渲染标题块（只剩页签条），别拿默认的「插件名 · Configuration」顶上去 —— 那是浏览器标签页标题。
        $title = $this->customText($request, 'title');
        $desc = $this->customText($request, 'description');

        $extra = [
            // 表单提交地址：路由显式给了就用它，否则用当前 URL（GET/POST 同路径时成立）
            'formAction' => $this->formAction($request, $groups),
            'pageTitle' => $title !== '' ? $title : null,
            'pageDesc' => $desc !== '' ? $desc : null,
        ];

        if ($title !== '') {
            $extra['title'] = $title;   // 浏览器标签页跟着换
        }

        $payload = $this->page->viewData($name, $extra, $groups);

        return $this->view->make('admin::addon.config', $payload);
    }

    /**
     * @param  string  $key  'title' / 'description'
     */
    protected function customText(Request $request, string $key): string
    {
        $value = $request->route($key);

        if (! is_scalar($value) || trim((string) $value) === '') {
            $value = $request->query($key, '');
        }

        return is_scalar($value) ? trim((string) $value) : '';
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $name = $this->addonName($request);
        $groups = $this->configGroups($request, $name);

        $fields = $this->page->fieldsOf($name);

        // ★ 只管本次分组内的字段 —— 别的分组的值既不展示也不落库
        if ($groups !== null) {
            $fields = $this->page->filterByGroups($fields, $groups);
        }

        // 归一化 → 校验 → setMany → 审计 → 响应 都在 AddonConfigPage 里（两个配置入口共用）
        return $this->page->respond(
            $request,
            $this->page->save($name, $fields, (array) $request->input('values', [])),
            fn () => redirect()->back(),
        );
    }

    /** 插件名 —— 路由参数/默认值优先，其次 query。 */
    protected function addonName(Request $request): string
    {
        $name = trim((string) ($request->route('addon') ?? $request->query('name', '')));

        // ⚠️ 插件名只认 `小写-连字符` —— 名字会拼进 addons 目录路径（`AddonManager::path()` 也会拦越界，这里先按 404 收掉）。
        if ($name === '' || ! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name)) {
            abort(404, __('admin.addon.plugin'));
        }

        return $name;
    }

    /**
     * 配置分组 —— 路由默认（`->defaults('groups', 'basic')`）或 query（`?groups=basic,seo`）都能传。
     *
     * @return array<int, string>|null null = 不限分组（展示该插件的全部分组）
     */
    protected function configGroups(Request $request, string $name): ?array
    {
        $raw = $request->route('groups', $request->query('groups'));

        if (is_array($raw)) {
            $candidates = $raw;
        } elseif (is_scalar($raw)) {
            $candidates = explode(',', (string) $raw);
        } else {
            return null;
        }

        $groups = array_values(array_unique(array_filter(
            array_map(fn ($g) => trim((string) $g), $candidates),
            fn (string $g) => $g !== '',
        )));

        if ($groups === []) {
            return null;   // 没传 / 传空了 → 不限分组
        }

        // ⚠️ 未知分组 → 404（路由配错要当场暴露，不能静默出一个空配置页）
        $known = $this->page->effectiveGroups($name);
        foreach ($groups as $g) {
            if (! in_array($g, $known, true)) {
                abort(404, __('admin.addon.plugin_config_group_group', ['group' => $g]));
            }
        }

        return $groups;
    }

    /**
     * 表单提交地址 —— 路由显式给了就用它，否则用当前 URL；⚠️ 带分组时必须把 `groups` 带上 —— 否则 POST 落回「全部分组」，页面看着全对、存的值却是错的。
     */
    protected function formAction(Request $request, ?array $groups): string
    {
        $explicit = (string) ($request->route('form_action') ?? '');
        if ($explicit !== '') {
            return $explicit;
        }

        if ($groups === null) {
            return url()->current();
        }

        return $request->fullUrlWithQuery(['groups' => implode(',', $groups)]);
    }
}
