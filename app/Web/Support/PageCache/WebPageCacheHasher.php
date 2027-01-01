<?php

namespace App\Web\Support\PageCache;

use App\Common\Support\Asset\AssetVersion;
use App\Web\Registries\PageCacheKeyRegistry;
use Illuminate\Http\Request;
use Spatie\ResponseCache\Hasher\DefaultHasher;

/** 整页缓存 key 生成器 —— 与父类 DefaultHasher 的差异见下面各条注释；⚠️ locale / 站点信息那一条是同一类问题的插件版：框架不能硬编码某个插件的配置 key。 */
class WebPageCacheHasher extends DefaultHasher
{
    /**
     * 请求级 memo —— spatie 一次请求会调 `getHashFor()` 2~3 遍，而 `RequestHasher` 在容器里是 `bind`（每次 new）⇒ memo 只能放 static。
     * ⚠️ 按 **Request 实例**分桶（WeakMap：请求对象回收即失效）→ 长驻进程也不会跨请求串味。
     */
    private static ?\WeakMap $memo = null;

    public function getHashFor(Request $request): string
    {
        $queryString = $this->getNormalizedQueryString($request);

        if ($queryString !== '') {
            $queryString = '?'.$queryString;
        }

        $origin = $request->getSchemeAndHttpHost();
        $uri = $request->getBaseUrl().$request->getPathInfo().$queryString;
        $method = $request->getMethod();
        $suffix = $this->getCacheNameSuffix($request);
        $locale = app()->getLocale();

        // 入参分桶 —— 同一次请求里这些都不变；变了（多 origin / 多语言 / 后缀）就各算各的。
        $bucket = implode('|', [$method, $origin, $uri, $suffix, $locale]);

        $memo = self::$memo ??= new \WeakMap;
        $cached = $memo[$request] ?? [];

        if (isset($cached[$bucket])) {
            return $cached[$bucket];
        }

        $hash = hash('xxh128', implode('-', [
            'responsecache',
            // ⚠️ **origin（scheme + host + port）必须在 key 里**：整页 HTML 里的静态资源地址是**按请求 origin 渲染的绝对 URL**，
            //   父类去掉 host → 同一份 HTML 被**另一个 origin** 命中 → 那个 origin 的浏览器把资源当**跨源**加载 → **整页没有 JS、图标全空**（零报错）。
            //   ⚠️ 副作用：`system:pagecache-flush --url=` 重算 key 时必须带上同一个 origin（见该命令）。
            $origin,
            $uri,
            $method,
            $suffix,
            $locale,
            config('locale.enabled.web') ? 'i18n-on' : 'i18n-off',
            // 站点图标 + 站点名 + 网站标题 + 网站描述是**烘进 HTML** 的 → 不进 key 的话，改完设置缓存仍命中旧页面
            (string) site_icon(),
            (string) config('app.name'),
            (string) setting('site_title'),
            (string) setting('site_description'),
            // Vite 产物的内容哈希：产物一重编，缓存里的旧 HTML 还指着旧文件名（404 → 整页无样式）→ 必须换 key。
            AssetVersion::viteBuildHash(),
            // 插件贡献值（插件把后台可改值渲染进页面时登记 → 改值 = 换一批 key）。
            app(PageCacheKeyRegistry::class)->fingerprint(),
        ]));

        $cached[$bucket] = $hash;
        $memo[$request] = $cached;

        return $hash;
    }
}
