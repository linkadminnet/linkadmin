<?php

namespace App\Admin\Support;

use App\Common\Traits\HasViewBuilder;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ViewErrorBag;

/**
 * AdminController —— 后台 controller 基类（视图 / auth helper）；⚠️ CRUD 统一走 `CrudController`，本类不再承担 CRUD。
 */
abstract class AdminController extends Controller
{
    /** 视图构建器（`$this->view->make(...)`）—— 见 {@see HasViewBuilder}。 */
    use HasViewBuilder;

    public function __construct()
    {
        // 构造器仍**不强制 init auth**（子类需要时显式调 parent::__construct()），只把视图构建器装上 —— 子类不调 parent::__construct() 时由 __get() 兜底。
        $this->initViewBuilder();
    }

    // ─────────────── auth helper ───────────────

    protected function adminUser(Request $request)
    {
        return $request->user('admin') ?? Auth::guard('admin')->user();
    }

    // ─────────────── 视图 helper（子类可覆写） ───────────────

    /**
     * 注入 $errors 兜底到视图数据（blade 里永远可用）。⚠️ 别往这里塞 `$__adminModule`：没有模板把它输出成 `window.__config.adminModule`。
     */
    protected function viewData(array $data): array
    {
        if (! array_key_exists('errors', $data)) {
            $data['errors'] = View::shared('errors', new ViewErrorBag);
        }

        return $data;
    }

    /**
     * admin 视图通用 payload：name / email / role；'name' 沿用 blade key（值为 nickname 新列名）。
     */
    protected function adminPayload(Request $request): array
    {
        $u = $request->user('admin');

        // ⚠️ 显示**当前登录者本人**的名字与角色 —— 写死「管理员」会让所有后台账号都显示成管理员。
        $name = trim((string) ($u?->nickname ?: $u?->username ?: ''));
        $roleTitles = $u ? $u->roleTitles() : [];

        return [
            'name' => $name !== '' ? $name : 'Admin',
            'initial' => $name !== '' ? mb_substr($name, 0, 1) : mb_substr(__('common.administrator.administrator'), 0, 1),
            'email' => $u?->email ?? '-',
            'role' => $u?->isAdmin() ? 'admin' : 'user',
            'role_titles' => $roleTitles,
            'role_text' => implode(' / ', $roleTitles),
        ];
    }
}
