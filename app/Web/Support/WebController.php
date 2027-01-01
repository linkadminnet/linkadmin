<?php

namespace App\Web\Support;

use App\Common\Traits\HasViewBuilder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;

/** 用户端 controller 基类 —— 提供 requireWeb 鉴权 + webUser 取用户 + viewData 视图数据 helper；⚠️ 这三个方法是插件契约。 */
abstract class WebController extends Controller
{
    /** 视图构建器（`$this->view->make(...)`）—— 见 {@see HasViewBuilder}。 */
    use HasViewBuilder;

    public function __construct()
    {
        // 与 admin 端同款：只装视图构建器，**不**强制 init auth；⚠ 子类自定义 __construct 且不调 parent::__construct() 时由 __get() 兜底
        $this->initViewBuilder();
    }

    /** 当前请求未登录 web 用户 → 跳 web.login；已登录 → null。 */
    protected function requireWeb(Request $request): ?RedirectResponse
    {
        $user = Auth::guard('web')->user();
        if (! $user) {
            return redirect()->route('web.login');
        }

        return null;
    }

    /** 当前 web 登录用户。 */
    protected function webUser(Request $request)
    {
        return $request->user('web') ?? Auth::guard('web')->user();
    }

    /** 给视图数据兜底 `$errors` / `$site`。 */
    protected function viewData(array $data): array
    {
        if (! array_key_exists('errors', $data)) {
            $data['errors'] = View::shared('errors', new ViewErrorBag);
        }

        if (! array_key_exists('site', $data)) {
            $data['site'] = config('app.name');
        }

        return $data;
    }
}
