<?php

namespace App\Web\Controllers;

use App\Web\Support\Attributes\CacheablePage;
use App\Web\Support\WebController;
use Illuminate\Http\Request;
use LinkAdmin\AddonEngine\Service\AddonService;

/** 框架 web home 路由（`/`），命名 `web.home`；⚠️ 默认值仍读 `config('web.home.controller_class')` → 存量插件的 config 写法继续有效。 */
class WelcomeController extends WebController
{
    /** ⚠️ attribute 必须标在 route action 上：本类才是 `/` 的 action（center 被 app()->call() 转发，attribute 读不到）→ 标在这里 center 接管后同样命中。 */
    #[CacheablePage(lifetime: 300)]
    public function index(Request $request)
    {
        $homeController = app(AddonService::class)->get('web.home.controller');

        if ($homeController && class_exists($homeController)) {
            return app()->call(
                [app($homeController), 'index'],
                ['request' => $request]
            );
        }

        return $this->view->make('web::welcome', [
            'site' => config('app.name'),
        ]);
    }
}
