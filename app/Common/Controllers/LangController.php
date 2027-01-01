<?php

namespace App\Common\Controllers;

use App\Common\Http\ApiResponse;
use App\Common\Middleware\SetLocale;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use LinkAdmin\AddonEngine\Engine\AddonManager;

/**
 * 前端语言包端点（i18n 机制层，框架横切）；⚠️ **locale 由请求上下文决定**（session → Accept-Language → 站点默认），与页面渲染时**同一个** `SetLocale` 中间件 → 服务端渲染文案与 ajax 字典**必然同语言**。
 *
 * @see LocaleService
 * @see SetLocale
 */
class LangController extends Controller
{
    public function __construct(protected AddonManager $addons) {}

    /** 返回当前 locale 的前端字典（admin 端 `GET /admin/ajax/lang` · web 端 `GET /ajax/lang`）。 */
    public function __invoke(): JsonResponse
    {
        return ApiResponse::success($this->dictionary(), 'ok');
    }

    /**
     * 「本端 + 公共」的前端字典（扁平 map）。
     *
     * @return array<string, string>
     */
    protected function dictionary(): array
    {
        $dict = [];

        // ① 框架自己的前端字典（公共 `js.php` + 本端 `js_{端}.php`）；⚠️ 该 locale 没有这些文件时 trans('js') 返回**字符串** 'js'（Laravel 的 key 回退）→ 必须判类型。
        $framework = trans('js');
        if (is_array($framework)) {
            foreach ($framework as $k => $v) {
                $dict[$k] = (string) $v;
            }
        }

        // ② 已启用插件的前端字典；⚠️ 插件没装语言包 / 没这个 group → trans() 回退成字符串 → 判类型跳过；端专用字典由 `AppFileLoader::loadNamespaced()` 按当前端合并进 `js` group。
        foreach ($this->addons->enabled() as $manifest) {
            $name = (string) ($manifest->name ?? '');
            if ($name === '') {
                continue;
            }

            $pack = trans($this->addons->viewNamespace($name).'::js');
            if (! is_array($pack)) {
                continue;
            }
            foreach ($pack as $k => $v) {
                // ⚠️ 框架优先 —— 同名 key 不覆盖（插件应加自己的前缀）
                if (! array_key_exists($k, $dict)) {
                    $dict[$k] = (string) $v;
                }
            }
        }

        return $dict;
    }
}
