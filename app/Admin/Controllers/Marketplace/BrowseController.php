<?php

namespace App\Admin\Controllers\Marketplace;

use App\Common\Http\ApiResponse;
use App\Common\Models\AdminRule;
use App\Common\Services\Addon\AddonAbilityCatalog;
use App\Common\Services\Addon\AddonIconPalette;
use App\Common\Support\Rbac\RuleNaming;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use LinkAdmin\AddonEngine\Engine\AddonConfigDefinition;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Exceptions\MarketException;

/** 插件管理 · 市场浏览（浏览市场 / 已购清单 / 市场账号代理）；⚠️ 市场是可选增强 —— 不可用时页面照常打开，表格降级成「本地插件」。 */
class BrowseController extends BaseController
{
    /** 市场站点级信息的缓存键（60 秒）。 */
    protected const MARKET_CONFIG_KEY = 'admin.marketplace.market_config';

    /** 「市场不可达」标记的缓存键 —— **只标记不可达，不缓存任何市场内容**。 */
    protected const MARKET_DOWN_KEY = 'admin.marketplace.market_down';

    /** 「市场不可达」标记的存活秒数（与配置缓存同 TTL → 市场恢复后自愈）。 */
    protected const MARKET_DOWN_TTL = 60;

    /** 在线市场浏览页（Tabulator 渲染），数据走 market/list 服务端代理；⚠️ 本页不依赖市场可用性，不可达时降级成「本地插件」。 */
    public function marketPage(Request $request)
    {
        return $this->view->make('admin::marketplace.market', [
            'title' => __('common.marketplace.plugin_management'),
            'pageTitle' => __('admin.marketplace.browse_plugin_management'),
            'systemVersion' => system_version(),
            'maxMb' => $this->config()->maxUploadMb,
            'ajaxURL' => route('admin.marketplace.market.public.list'),
            // 一级 tab 分类由 JS 从 market/config 端点拉（站点地址 / 注册地址 / 分类一个接口）
        ]);
    }

    /**
     * GET /admin/marketplace/market/config —— 市场站点级信息（代理）。⚠️ 不做本地兜底：站点/注册地址只有市场自己知道；市场不可达或没装插件 → 一律返回空串，前端不显示登录/注册入口。
     * ⚠️ **市场不可达时不读也不写缓存**：不读 → 缓存里是市场还活着时的旧值 → 页面上出现**点不动的入口**和**点了没用的分类页签**；不写 → 一次抖动就把「空配置」钉住 60 秒。
     */
    public function marketConfig(): JsonResponse
    {
        // ⚠️ 市场刚被判为不可达 → 直接给空配置（**不碰缓存**）
        if (Cache::get(self::MARKET_DOWN_KEY, false)) {
            return $this->jsonSuccess($this->emptyMarketConfig());
        }

        $cached = Cache::get(self::MARKET_CONFIG_KEY);
        if (is_array($cached)) {
            return $this->jsonSuccess($cached);
        }

        $cfg = $this->client()->marketConfig();

        $siteUrl = (string) ($cfg['site_url'] ?? '');
        $registerUrl = (string) ($cfg['register_url'] ?? '');

        // ★ 「已购插件」列表页的绝对地址（市场端给）—— 后台「会员信息」弹窗里那个数字点它就跳这儿；⚠️ 代理是字段白名单式返回，不显式带上就会被丢掉（静默失效）。
        $myAddonsUrl = (string) ($cfg['my_addons_url'] ?? '');

        // 开发者个人主页的地址前缀（市场端给，形如 `https://中心站/u/`）；⚠️ 同样是白名单式代理，不显式带上就会被丢掉（链接点不动且零报错）。
        $developerUrlPrefix = (string) ($cfg['developer_url_prefix'] ?? '');

        // ⚠️ **市场不可达 → 空配置**（客户端把异常吞成了空数组 → 这里用「站点地址与注册地址都为空」判定）→ **不写缓存**（一次抖动不该把空配置钉住 60 秒），并记下「市场不可达」标记。
        if ($siteUrl === '' && $registerUrl === '') {
            Cache::put(self::MARKET_DOWN_KEY, true, self::MARKET_DOWN_TTL);

            return $this->jsonSuccess($this->emptyMarketConfig());
        }

        $data = [
            'site_url' => $siteUrl,
            'register_url' => $registerUrl,
            'categories' => array_values((array) ($cfg['categories'] ?? [])),
            'my_addons_url' => $myAddonsUrl,
            'developer_url_prefix' => $developerUrlPrefix,
            // ★ **能力目录**（能力标识 → 中文名）—— 市场前端用它把 `sms` 渲染成「短信服务」；⚠️ 白名单式代理：不显式带上就会被丢掉（静默失效）—— 这里**总是**带本地目录，市场端即使也返回了同名段也不覆盖（本地目录是权威）。
            'abilities' => AddonAbilityCatalog::all(),
        ];

        Cache::put(self::MARKET_CONFIG_KEY, $data, 60);

        return $this->jsonSuccess($data);
    }

    /** 空的市场站点级信息（市场不可达 / 没装市场插件时用）。 */
    protected function emptyMarketConfig(): array
    {
        return [
            'site_url' => '',
            'register_url' => '',
            'categories' => [],
            'my_addons_url' => '',
            'developer_url_prefix' => '',
            'abilities' => AddonAbilityCatalog::all(),
        ];
    }

    /**
     * 记下「市场不可达」（只标记，**不缓存任何市场内容**）。⚠️ 有了它，`market/config` 就**不再读旧配置**（页面只显示本地插件）；TTL 与配置缓存同长（60 秒）→ 市场恢复后自愈。
     */
    protected function markMarketDown(): void
    {
        Cache::put(self::MARKET_DOWN_KEY, true, self::MARKET_DOWN_TTL);
    }

    /** GET /admin/marketplace/market/list —— 市场列表 JSON 数据源；⚠️ dev（`php artisan serve` 单进程）调 list 会 HTTP 自调 mock → 死锁。 */
    public function marketData(Request $request)
    {
        // ⚠️ 市场端只认 token（**没有 uid**）；凭据**优先走请求头**（query 兜底）
        $token = $this->marketToken($request);
        // ★ **站点标识由服务端取**（`getHttpHost()` = host + 端口）—— ⚠️ **不读 query 的 `domain`**：那是**客户端可控**的外发字段（谁都能让本站往市场发任意域名）。市场端只回显这个值、不落库，但可被伪造就没意义了。
        $domain = $request->getHttpHost();
        // ★ **筛选 + 排序 + 分页全部下推给市场端** —— 市场端在 **SQL 层**过滤、排序、切页，客户端只拿**这一页**；⚠️ **框架不再保留一份匹配/排序规则**（避免两边口径漂移）—— 规则归市场端一份。
        $filters = $this->marketFilters($request);
        $show = (string) $request->query('show', 'market');
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(200, (int) $request->query('size', 20)));
        $filters['page'] = $page;
        $filters['size'] = $perPage;

        // ★ **站点语言** → 市场端按站点语言返目录字段与消息（框架自己的文案不归它管）。
        $filters['locale'] = (string) config('app.locale');

        // ★ **已装插件的版本表** → 市场端算「有没有更新」（版本规则归市场端一份）。
        $filters['installed'] = $this->installedVersions();

        // ★「本地插件」视图 —— 只要**本站装了的**那批：`names` = 已装插件的 slug（市场端按 slug 取回它们的元数据）；`local_rows` = 本地独有插件的行（市场端目录里没有 → 只能由框架送去，市场端把它们和自己的目录**一起筛 / 排 / 切页**）。
        $localView = ($show === 'local');
        if ($localView) {
            $filters['names'] = $this->installedSlugs();
            $filters['local_rows'] = $this->localOnlyRows();
        }

        // framework 当前版本由 framework 自动注入（不靠前端传），marketplace /list 在服务端算 versions[i].allowed / owned（按 token 查库，不采信客户端自称的已购名单）。
        $systemVersion = system_version();

        // 市场是**可选增强**：不可用时页面照常打开，表格降级成「本地插件」，本地 ZIP 安装 / 启停 / 卸载 / 配置全部照常可用。
        $marketAvailable = true;
        $marketError = '';
        $marketDomain = (string) $domain;
        $rows = [];
        $marketTotal = 0;

        try {
            $result = $this->client()->list(
                $token,
                (string) $domain,
                $systemVersion,
                $filters,
            );
            $rows = $result['rows'];
            $marketDomain = (string) ($result['domain'] ?? $marketDomain);
            // ★ **市场端已经筛好 + 排好 + 切好页** → 框架直接用它的行与总数。
            $marketTotal = (int) ($result['total'] ?? count($rows));
            // ⚠️ 市场活着 → 撤掉「不可达」标记（配置缓存恢复读）
            Cache::forget(self::MARKET_DOWN_KEY);
        } catch (MarketException $e) {
            // 401 / 403：**市场自己说的**会话过期 → 通知前端清掉 localStorage；⚠️ 只认信封来源 —— HTTP 层的 401/403 是网关 / 鉴权代理 → 那是「市场不可达」，归下面的降级分支（不弹登录框、不清空列表）。
            $expired = $this->marketSessionExpired($e);
            if ($expired) {
                // ⚠️ **市场答了话 = 它没挂** → 撤掉「不可达」标记（否则站点配置再降级 60 秒）
                Cache::forget(self::MARKET_DOWN_KEY);

                // ⚠️ **本地插件行照常返回** —— 市场会话过期 ≠ 本地插件不可用（原来返 `rows=[]` → 表格被清空 + 登录框弹出 → 用户连本地插件都点不到）。
                $localRows = $this->hydrateRowUrls($this->hydrateLocalState($this->localOnlyRows()));

                // 始终返 HTTP 200，让 Tabulator 走 ajaxResponse，前端 market.js 的 `response.auth_expired` 分支才会触发
                $localTotal = count($localRows);

                return ApiResponse::success([
                    'rows' => $localRows,
                    'total' => $localTotal,
                    'page' => 1,
                    // ⚠️ 与下面的降级分支同口径（本地行**没分页**）—— 写死 1 会让「共 N 条」和页数对不上（本地插件多于 perPage 时）。
                    'last_page' => max(1, (int) ceil($localTotal / max(1, $perPage))),
                    'per_page' => $perPage,
                    'auth_expired' => true,
                    'reauth_action' => 'clear_session_and_relogin',
                    // 市场**活着**（它回答了，只是说你的会话过期）→ 前端照常弹登录框让用户重登
                    'market_available' => true,
                    'market_error' => '',
                ], $this->humanizeMarketError($e));
            }
            // 其余（网络不通 / 5xx / 响应不是 JSON）= 市场不可达 → 降级到本地模式
            $marketAvailable = false;
            $marketError = $this->humanizeMarketError($e);
            Log::warning('[market] 市场不可达，降级为本地插件模式: '.$e->getMessage());
            $this->markMarketDown();
        }

        if (! $marketAvailable) {
            // ⚠️ **市场不可达 → 只显示本地插件**（口径：最多只显示本地插件，不加载任何缓存）；本地独有插件的元数据只有本地有 → 框架自己拼、**不过滤**（没有市场数据可筛）。
            $rows = $this->localOnlyRows();
            $total = count($rows);
        } else {
            // ★ **市场端已经筛好 + 排好 + 切好页** → 框架**不再重复**筛/排/切（规则归市场端一份；框架再筛一遍只会把市场端放行的行剔掉 → 页行数变少、总数对不上）；⚠️ **只有「市场视图」剔掉本地独有**（它们不在市场目录里）；本地视图要留着。
            if (! $localView) {
                $rows = array_values(array_filter($rows, fn ($r) => empty($r['is_local_only'])));
            }
            $total = $marketTotal;
        }

        // ⚠️ **两条路都要过这两步** —— 降级态的行是框架自己拼的（没经过市场端），不补的话「配置」按钮 / config_url / installed_version 会缺（静默少功能）。
        // 「是否本地已装」按 addons/<name>/ 目录是否存在判断（权威）—— 不看 sys_addon 表（DB 可能来自另一台服务器）；sys_addon 只存 status。
        $rows = $this->hydrateLocalState($rows);

        // 补 config_url（其余字段市场服务端已经给全）
        $rows = $this->hydrateRowUrls($rows);

        // 把「插件名 => 中文名」缓存下来 —— 提示语里出现没装的插件时本地没有 addon.json，只能显示别名（用户看不懂）；⚠️ 只读缓存，不在这里打市场（插件页已在拉 catalog）；⚠️ **市场不可达时不写** —— 此时表里只有本地插件 → 写进去会把市场的中文名**覆盖掉**（市场恢复后一个小时内，依赖提示里显示的是 slug 而不是中文名）。
        if ($marketAvailable) {
            $this->cachePluginTitles($rows);
        }

        return ApiResponse::success([
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'last_page' => max(1, (int) ceil($total / $perPage)),
            'per_page' => $perPage,
            'domain' => $marketDomain,
            // 市场可用性 —— 前端据此显示顶部提示条（不可用 ≠ 页面坏了）
            'market_available' => $marketAvailable,
            'market_error' => $marketError,
        ]);
    }

    /** POST /admin/marketplace/my-addons —— 「已购插件」清单（浏览器 → framework → marketplace 代理），只显示买过的插件并带状态。 */
    public function myAddons(Request $request): JsonResponse
    {
        $token = $this->marketToken($request);
        // ★ **筛选 + 分页 + 排序都下推给市场端**（与 marketData 同一口径 —— 市场端在 SQL 层过滤、切页）。
        $filters = $this->marketFilters($request);
        $page = max(1, (int) $request->query('page', 1));
        $perPage = max(1, min(200, (int) $request->query('size', 20)));
        $filters['page'] = $page;
        $filters['size'] = $perPage;

        // ★ 同 marketData()：站点语言 + 已装版本表（这一列的「有没有更新」也要）。
        $filters['locale'] = (string) config('app.locale');
        $filters['installed'] = $this->installedVersions();

        if ($token === null || $token === '') {
            // 没登录市场账号 → 空清单（不是 401 —— 前端自己判断要不要弹登录窗）
            return ApiResponse::success([
                'rows' => [],
                'total' => 0,
                'page' => 1,
                'last_page' => 1,
                'per_page' => 20,
                'market_available' => true,
                'market_error' => '',
            ]);
        }

        try {
            $result = $this->client()->myAddons((string) $token, $filters);
        } catch (MarketException $e) {
            // 401 / 403：**市场自己说的**token 过期 → 前端清 localStorage 重新登录（与 marketData 同一处理）
            if ($this->marketSessionExpired($e)) {
                return ApiResponse::success([
                    'rows' => [],
                    'total' => 0,
                    'auth_expired' => true,
                    'reauth_action' => 'clear_session_and_relogin',
                ], $this->humanizeMarketError($e));
            }

            return ApiResponse::success([
                'rows' => [],
                'total' => 0,
                'page' => 1,
                'last_page' => 1,
                'per_page' => 20,
                'market_available' => false,
                'market_error' => $this->humanizeMarketError($e),
            ]);
        }

        $rows = $result['rows'];

        // ⚠️ 与 marketData() 同一套「本地状态」合并（口径必须一致）
        $rows = $this->hydrateLocalState($rows, true);
        $rows = $this->hydrateRowUrls($rows);

        $total = (int) ($result['total'] ?? count($rows));

        return ApiResponse::success([
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'last_page' => max(1, (int) ceil($total / $perPage)),
            'per_page' => $perPage,
            'market_available' => true,
            'market_error' => '',
        ]);
    }

    // ─────────────── login / logout 代理（浏览器不直连 marketplace） ───────────────

    /** POST /admin/marketplace/login —— 浏览器 → framework → marketplace 代理：协议升级不影响浏览器，CSRF + 同源 cookie 由框架注入。 */
    public function marketLoginProxy(Request $request): JsonResponse
    {
        $payload = $request->validate([
            'account' => 'required|string|max:200',
            'password' => 'required|string|max:200',
            // ⚠️ **图形验证码**（形如 `<key>:<字符>`）—— 市场端出题自己验（`/v1/market/captcha`）
            'captcha_token' => 'nullable|string|max:200',
        ]);

        try {
            $result = $this->client()->login(
                $payload['account'],
                $payload['password'],
                $payload['captcha_token'] ?? null,
            );
        } catch (MarketException $e) {
            return $this->jsonFail(__('admin.marketplace.marketplace_login_failed_msg', ['msg' => $e->getMessage()]), 1);
        }

        return $this->jsonSuccess($result);
    }

    /**
     * POST /admin/marketplace/captcha —— 市场登录的**图形验证码**（图片 base64 + form_token）。⚠️ 浏览器**不直连市场主机** → 由框架代理转发（与 login / logout 同一口径）。
     */
    public function marketCaptchaProxy(Request $request): JsonResponse
    {
        try {
            $result = $this->client()->captcha();
        } catch (MarketException $e) {
            return $this->jsonFail(__('admin.marketplace.failed_marketplace_captcha_msg', ['msg' => $e->getMessage()]), 1);
        }

        return $this->jsonSuccess($result);
    }

    /**
     * POST /admin/marketplace/logout —— **吊销这枚市场会话** + 浏览器自己清 localStorage。⚠️ 市场 token 落 `sys_user_token`（可吊销）—— 只清浏览器那份的话，泄漏出去的 token 还能一直用到过期（7 天）⇒ 登出必须**服务端吊销**；吊销由市场端自己做（`POST /v1/market/logout`），框架只当客户端转发。
     */
    public function marketLogoutProxy(Request $request): JsonResponse
    {
        $token = (string) ($this->marketToken($request) ?? '');

        if ($token === '') {
            return $this->jsonSuccess(['logged_out' => true]);
        }

        try {
            $this->client()->logout($token);
        } catch (MarketException $e) {
            // ⚠️ 吊销失败**如实报错**（不假报成功）—— 浏览器那份清掉了，但这枚 token 仍然有效，用户得知道「没真登出」。
            Log::warning('[market] 吊销市场会话失败: '.$e->getMessage());

            return $this->jsonFail(__('admin.marketplace.failed_log_out_marketplace_msg', ['msg' => $this->humanizeMarketError($e)]), 1);
        } catch (\Throwable $e) {
            Log::warning('[market] 吊销市场会话失败: '.$e->getMessage());

            return $this->jsonFail(__('admin.marketplace.failed_log_out_marketplace_msg', ['msg' => $e->getMessage()]), 1);
        }

        return $this->jsonSuccess(['logged_out' => true]);
    }

    /** POST /admin/marketplace/user —— 实时取市场用户信息；⚠️ 不能读 `/login` 的返回值（存在 localStorage），否则授权变动后弹窗仍是登录那一刻的数字。 */
    public function marketUserinfoProxy(Request $request): JsonResponse
    {
        // ⚠️ 市场端只认 token（**没有 uid**）；凭据**优先走请求头**（body 兜底）
        $token = $this->marketToken($request);

        if ($token === null || $token === '') {
            return $this->jsonSuccess(['uid' => 0, 'owned_count' => 0, 'my_addons_url' => '']);
        }

        try {
            $data = $this->client()->user((string) $token);
        } catch (MarketException $e) {
            // ⚠️ 市场 token 失效（401 / 403）→ **与 `myAddons()` 同一口径**返 `auth_expired`，前端据此清会话 + 弹登录窗；否则「会员信息」弹窗会**默默显示 localStorage 里的旧信息**（用户看到「我还是登录着的」，实际什么操作都做不了）。
            if ($this->marketSessionExpired($e)) {
                return ApiResponse::success([
                    'uid' => 0,
                    'owned_count' => 0,
                    'my_addons_url' => '',
                    'auth_expired' => true,
                    'reauth_action' => 'clear_session_and_relogin',
                ], $this->humanizeMarketError($e));
            }

            return $this->jsonFail(__('admin.marketplace.failed_query_marketplace_user_information', ['msg' => $e->getMessage()]), 1);
        }

        // ⚠️ **null 也是「登录失效」** —— `AddonMarketClient::user()` 查不到 data 时返 null（它的注释写明「null 表示未登录 / 已过期」）；⚠️ 同源部署时市场端的 401 走 `dispatchLocal()` —— **HTTP 状态码被丢掉**，异常分支根本不会触发 ⇒ 只判异常会漏掉这条路。
        if ($data === null) {
            return ApiResponse::success([
                'uid' => 0,
                'owned_count' => 0,
                'my_addons_url' => '',
                'auth_expired' => true,
                'reauth_action' => 'clear_session_and_relogin',
            ], __('admin.marketplace.marketplace_login_expired_sign_again'));
        }

        return $this->jsonSuccess($data ?: ['uid' => 0, 'owned_count' => 0, 'my_addons_url' => '']);
    }

    /** 把 MarketException 翻译成对人友好的提示（base_url 不匹配 / 市场不可达）。 */
    protected function humanizeMarketError(MarketException $e): string
    {
        $raw = $e->getMessage();

        // ⚠️ HTTP 404 —— 最常见的是 **base_url 的路径段**与市场插件的 areas.market.url_prefix 不一致（约定 /v1/market）：base_url 后面直接拼端点路径，两边只改一边 = 404。
        if (str_contains($raw, 'HTTP 404')) {
            $base = (string) $this->config()->baseUrl;

            return __(
                'admin.marketplace.marketplace_api_returned_404_addon_market',
                ['url' => $base]
            );
        }

        if (str_contains($raw, 'Maximum execution time')
            || str_contains($raw, 'Connection refused')
            || str_contains($raw, 'cURL error 7')
            || str_contains($raw, 'cURL error 28')) {
            $base = (string) $this->config()->baseUrl;

            return __(
                'admin.marketplace.marketplace_service_unreachable_addon',
                ['url' => $base]
            );
        }

        return $raw;
    }

    // ─────────────── 列表筛选 / 排序 / 本地插件合并 ───────────────

    /**
     * 传给市场端的筛选条件（**下推**）—— 市场端在 **SQL 层**过滤。⚠️ **只有「市场维度」的条件下推** —— `show`（市场 / 本地插件）是**框架本地的概念** → 留在框架侧；`price=all` = 不过滤 → **别发**；键名 = 市场端的协议字段（`kw` / `category` / `price` / `type`）。
     *
     * @return array<string,string>
     */
    protected function marketFilters(Request $request): array
    {
        $price = trim((string) $request->query('price', ''));

        return [
            'kw' => trim((string) $request->query('kw', '')),
            'category' => trim((string) $request->query('category', '')),
            'price' => $price === 'all' ? '' : $price,
            'type' => trim((string) $request->query('type', '')),
            // ★ **排序也下推** —— 市场端先排再切页（框架侧再排一遍只会打乱跨页顺序）。
            'sort' => $this->sortParams($request),
        ];
    }

    /**
     * Tabulator 的远程排序参数 → `[[field, dir]]`。⚠️ **不能写 `$request->query('sort[0][field]')`** —— query bag 存的是嵌套数组，点号取值恒 null（静默不排序）⇒ 先取 `sort` 整个数组再按下标取。
     *
     * @return array<int,array<string,string>>
     */
    protected function sortParams(Request $request): array
    {
        $sort = $request->query('sort');
        if (! is_array($sort)) {
            return [];
        }

        $first = is_array($sort[0] ?? null) ? $sort[0] : [];
        $field = trim((string) ($first['field'] ?? ''));
        $dir = trim((string) ($first['dir'] ?? ''));

        // ⚠️ 没排序条件 = **不下发**（空数组 → 引擎侧不发这个键 → 市场端不排）
        if ($field === '' && $dir === '') {
            return [];
        }

        return [['field' => $field, 'dir' => $dir]];
    }

    /**
     * 本站**已安装**的插件版本表（`[slug => 版本]`）—— 发给市场端算「有没有更新」。⚠️ **版本规则归市场端一份** —— 框架与前端都不再自己比版本（前端原来那段 JS 逐段比数字，认不出预发布号）。
     *
     * @return array<string,string>
     */
    protected function installedVersions(): array
    {
        $out = [];
        foreach ($this->manager->all() as $manifest) {
            $name = trim((string) $manifest->name);
            $version = trim((string) $manifest->version);
            if ($name !== '' && $version !== '') {
                $out[$name] = $version;
            }
        }

        return $out;
    }

    /**
     * 本站**已安装**的插件名（slug 列表）——「本地插件」视图用：市场端按 slug 取回这批的元数据。⚠️ 真源 = **addons/ 目录**（权威）—— 不看 sys_addon 表（DB 可能来自另一台服务器）。
     *
     * @return array<int,string>
     */
    protected function installedSlugs(): array
    {
        return array_values(array_filter(
            array_map(fn ($m) => (string) $m->name, $this->manager->all()->all()),
            fn ($n) => $n !== ''
        ));
    }

    /** 把本地独有的插件追加到市场 catalog 后面。is_local_only = true（前端只渲染启停/卸载按钮）。 */
    protected function localOnlyRows(): array
    {
        $manifests = $this->manager->all()->keyBy('name');
        $addonRows = $this->addonStatusMap();
        $menuCounts = $this->addonMenuCounts();

        $rows = [];
        foreach ($manifests as $name => $manifest) {
            $row = $addonRows->get($name);

            // ⚠️ 本地插件也要按市场协议同构补齐图标三件套（icon / icon_url / gradient）—— 否则前端只能靠「字段缺失」猜，兜底各写一份极易漏；配色白名单的单一权威见 App\Common\Services\Addon\AddonIconPalette。
            $title = $manifest->displayName();

            $rows[] = [
                'name' => $name,
                'title' => $title,
                // 首文字（老字段语义 = 标题首字母，市场协议的一部分）
                'icon' => AddonIconPalette::initial($title),
                // 图标**图片**（市场协议新增字段）；本地插件没有图片 → 空串
                'icon_url' => '',
                // 方块背景色（Tailwind class 串）—— 必须在框架 admin.css 的 safelist 里
                'gradient' => AddonIconPalette::gradientFor($name),
                'image' => '',
                'intro' => (string) ($manifest->description ?: __('admin.marketplace.locally_developed_plugin')),
                'version' => (string) $manifest->version,
                'price' => 0,
                'category_name' => __('admin.marketplace.local'),
                // ⚠️ **开发者名称**取插件自己声明的 `addon.json` 的 `author` 段（可选）—— 缺失时后台「插件管理」的「开发者」列对本地插件是空白。
                'author' => $manifest->developerName(),
                // ★ **本地独有插件的开发者来自插件自己**（不是市场）→ 前端据此**不渲染成链接**（市场的开发者主页对它没有意义；市场没有对应条目 → 也没有可点的地址）。
                'author_local' => true,
                'installed_version' => (string) $manifest->version,
                // ★ 本地独有插件同样要带**依赖声明** —— 操作列的「依赖」按钮对「本地独有」和「市场已装」一视同仁。
                'requires' => (array) ($manifest->requires ?? []),
                'dependency_count' => count((array) ($manifest->requires ?? [])),
                // ★ 能力依赖声明（addon.json 的 `ability_requires` 段）—— 与 `requires` 并列，前端「依赖」弹窗一并展示。
                'ability_requires' => (array) ($manifest->abilityRequires ?? []),
                'ability_dependency_count' => count((array) ($manifest->abilityRequires ?? [])),
                'has_update' => false,
                // ★ system 插件恒装载（引擎 `AddonManager::systemAddons()` 绕开 `sys_addon`）→ 状态列给「系统」标记、不给启停开关（给了也拨不动）。
                'enabled' => $manifest->system ? true : ($row ? ((int) $row->status === 1) : false),
                'is_local_only' => true,
                // ★ system 标记 —— 前端据此显示「系统」而非开关、不给「卸载」；⚠️ 它仍要列进来：system 插件可能带 `config.php`，那个配置页的唯一入口就是本列表的「配置」按钮。
                'is_system' => (bool) $manifest->system,
                'menus_count' => $menuCounts[$name] ?? 0,
            ];
        }

        return $rows;
    }

    /**
     * 把本地安装状态合并进市场行（`installed_version` / `enabled` / `requires` / `dependency_count`）。`marketData()` 与 `myAddons()` 共用本方法 —— 两边口径必须一致（`myAddons()` 传 `$resetUninstalled = true`）。
     *
     * @param  bool  $resetUninstalled  本地没装的插件是否把这四个字段清零
     */
    protected function hydrateLocalState(array $rows, bool $resetUninstalled = false): array
    {
        // 「是否本地已装」按 addons/<name>/ 目录是否存在判断（权威）—— 不看 sys_addon 表（DB 可能来自另一台服务器）；sys_addon 只存 status。
        $localManifests = app(AddonManager::class)->all()->keyBy('name');
        $addonRows = $this->addonStatusMap();

        foreach ($rows as &$r) {
            $name = $r['name'] ?? '';
            $local = $localManifests->get($name);

            if (! $local) {
                if ($resetUninstalled) {
                    $r['installed_version'] = '';
                    $r['enabled'] = false;
                    $r['requires'] = [];
                    $r['dependency_count'] = 0;
                    $r['ability_requires'] = [];
                    $r['ability_dependency_count'] = 0;
                }

                continue;
            }

            $r['installed_version'] = (string) ($local->version ?? '');
            $addonRow = $addonRows->get($name);
            $r['enabled'] = ($addonRow && (int) $addonRow->status === 1);

            // ★ **市场没给开发者**（市场侧没有开发者主体 / 名字为空）→ 回落**本地 addon.json 的 `author`**（引擎 AddonManifest::developerName()）；`author_local` = true → 前端据此**不渲染成链接**（市场的开发者主页对它没有意义）。
            if (trim((string) ($r['author'] ?? '')) === '') {
                $developer = (string) $local->developerName();
                if ($developer !== '') {
                    $r['author'] = $developer;
                    $r['author_local'] = true;
                }
            }
            // ★ system 标记以本地 manifest 为准 —— 市场服务器不知道这个概念；本地是 system 时 `enabled` 恒 true（由 systemAddons() 恒装载，不看 sys_addon）。
            if ($local->system) {
                $r['is_system'] = true;
                $r['enabled'] = true;
            }
            // 已装插件的依赖声明（本地 addon.json 的 `requires` 段）—— 前端据此决定给不给「依赖」按钮；权威来源 = 本地 addon.json（插件就在磁盘上）。
            $r['requires'] = (array) ($local->requires ?? []);
            $r['dependency_count'] = count($r['requires']);
            // 能力依赖声明（`ability_requires` 段）—— 与 `requires` 并列。
            $r['ability_requires'] = (array) ($local->abilityRequires ?? []);
            $r['ability_dependency_count'] = count($r['ability_requires']);
        }
        unset($r);

        return $rows;
    }

    /** 补齐行内的链接字段（`config_url` / `has_config` / `addon_url`）；`marketData()` 与 `myAddons()` 共用 —— 两个端点必须返回同一份链接。 */
    protected function hydrateRowUrls(array $rows): array
    {
        foreach ($rows as &$r) {
            // ⚠️ config_url 一律用 framework 的 route() 覆盖 —— 市场服务端拼的是旧式路径 `/admin/marketplace/<name>`，路由改版后就是死链（一半新一半旧最难排查）。
            $r['config_url'] = route('admin.marketplace.plugins.config', ['name' => $r['name']]);
            // 有没有配置页看本地 addons/<name>/config.php 在不在（没有配置文件的插件不显示「配置」按钮）；⚠️ 声明了 `standalone => true`（自带配置页）的插件也不显示 —— 两处都显示会让用户不知道该改哪个。
            $r['has_config'] = $this->hasConfigPage((string) $r['name']);
            // ⚠️ addon_url = 插件在站点前台的详情地址；市场服务端给的已是绝对地址，框架原样透传（不再拼域名，免得出双域名）；本地独有插件没有 addon_url → 标题不渲染成链接。
            $r['addon_url'] = (string) ($r['addon_url'] ?? '');
        }
        unset($r);

        return $rows;
    }

    /**
     * ⚠️ 该插件在「插件管理」里要不要显示配置入口，两条判据缺一不可：① 本地 `addons/<name>/config.php` 存在；② 它没有声明 `standalone => true`（自带配置页时入口只有插件菜单那一个）。
     */
    protected function hasConfigPage(string $name): bool
    {
        $addonDir = $this->manager->path($name);

        if (! is_file(AddonConfigDefinition::filePath($addonDir))) {
            return false;
        }

        return ! AddonConfigDefinition::parse($addonDir)->standalone();
    }

    /**
     * 各插件启用中的菜单数（`addon.<x>.*` 前缀，`is_menu=1` + `status=1`）；一次查询在 PHP 里分组 —— 每个插件单独 COUNT 会退化成 N+1。
     *
     * @return array<string,int> 插件名 => 菜单数
     */
    protected function addonMenuCounts(): array
    {
        $names = AdminRule::query()
            ->where('is_menu', 1)
            ->where('status', 1)
            // ⚠️ 插件规则的形态是 `<端>.addon.<插件>.<路径>` —— 用 `addon.%` 会一条都匹配不到 → 每个插件的菜单数恒为 0（市场页静默显示空）。
            ->where(function ($q) {
                foreach (RuleNaming::addonNamePatterns() as $pattern) {
                    $q->orWhere('name', 'like', $pattern);
                }
            })
            ->pluck('name');

        $counts = [];
        foreach ($names as $name) {
            $addon = RuleNaming::addonOf($name);
            if ($addon === null) {
                continue;
            }
            $counts[$addon] = ($counts[$addon] ?? 0) + 1;
        }

        return $counts;
    }

    /** 缓存「插件名 => 中文名」（插件页拉 catalog 时顺带写）。 */
    protected function cachePluginTitles(array $rows): void
    {
        $map = [];
        foreach ($rows as $r) {
            $name = (string) ($r['name'] ?? '');
            $title = (string) ($r['title'] ?? '');
            // ⚠️ **脏数据防护**：市场里偶尔有**乱码标题**（导入 / 压平时字符集不对 → 中文整串变成 '?'）→ 拿它去替换别名反而更看不懂 → 这种直接丢掉，继续用别名。
            if ($title !== '' && str_contains($title, '?')) {
                $title = '';
            }
            if ($name !== '' && $title !== '' && $name !== $title) {
                $map[$name] = $title;
            }
        }
        if ($map !== []) {
            // ⚠️ **合并而不是覆盖** —— 分页后每次只拿到**这一页**的标题；覆盖会把别的页的中文名冲掉（依赖提示里就显示成 slug 了）。
            $merged = array_merge((array) Cache::get(self::PLUGIN_TITLES_CACHE_KEY, []), $map);
            Cache::put(self::PLUGIN_TITLES_CACHE_KEY, $merged, 3600);
        }
    }
}
