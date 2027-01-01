<?php

namespace App\Common\Controllers;

use App\Common\Services\Locale\LocaleService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * 语言切换端点（i18n 机制层，框架横切）—— 未登录也能切（写 session 即可）；⚠️ 某一端的多语言被关闭 → 该端切换端点视为不存在（404）。
 *
 * @see LocaleService
 */
class LocaleController extends Controller
{
    public function __construct(protected LocaleService $locales) {}

    /** web 端语言切换。 */
    public function switch(Request $request): RedirectResponse
    {
        return $this->apply($request, 'web');
    }

    /** admin 端语言切换。 */
    public function switchAdmin(Request $request): RedirectResponse
    {
        return $this->apply($request, 'admin');
    }

    /**
     * 公共实现：校验 → 写 session / 用户偏好 → 回跳；⚠️ **切换成功不回 flash 提示**（两端都是）—— admin 的 flash 是页面顶部一条绿条（壳页 / 登录页都不渲染它），web 端则渲染在页头最显眼的位置，两端都不要。
     *
     * @param  string  $guard  用户偏好写入哪个 guard 的账号
     */
    protected function apply(Request $request, string $guard): RedirectResponse
    {
        // 该端多语言已关闭 → 切换端点视为不存在（404）；⚠️ **必须带文案** —— 光 `abort(404)` 会让信封的 message 是空串，前端拿不到任何可读原因。
        $area = $guard === LocaleService::AREA_ADMIN ? LocaleService::AREA_ADMIN : LocaleService::AREA_WEB;
        if (! $this->locales->isEnabled($area)) {
            abort(404, __('common.locale.locale_switch_disabled'));
        }

        $locale = (string) $request->input('locale', '');

        if (! $this->locales->switch($request, $locale, $guard)) {
            return back()->with('error', __('common.locale.unsupported_language'));
        }

        return back();
    }
}
