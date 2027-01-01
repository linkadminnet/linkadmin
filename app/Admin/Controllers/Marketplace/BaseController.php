<?php

namespace App\Admin\Controllers\Marketplace;

use App\Admin\Support\AdminController;
use App\Common\Http\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use LinkAdmin\AddonEngine\Engine\AddonManager;
use LinkAdmin\AddonEngine\Exceptions\MarketException;
use LinkAdmin\AddonEngine\Market\AddonLifecycleService;
use LinkAdmin\AddonEngine\Market\AddonMarketClient;
use LinkAdmin\AddonEngine\Market\MarketConfig;

/** 插件管理控制器基类 —— 只放跨分组共用的基础设施；⚠️ 插件名一律走 query（`?name=xxx`），不进 path —— `{name}` 会和字面量路径撞名。 */
abstract class BaseController extends AdminController
{
    /** 「插件名 => 中文名」缓存键 —— 依赖提示里出现没装的插件时本地没有 addon.json，只能显示别名，用这份缓存换回中文名。 */
    protected const PLUGIN_TITLES_CACHE_KEY = 'admin.marketplace.plugin_titles';

    /** `sys_addon` 全表（插件名 → 行）—— **一次查询**，多个控制器共用。 */
    protected ?Collection $addonRows = null;

    /** 懒加载的服务（不进构造器 —— MarketConfig 没有 interface，DI 会失败） */
    protected ?AddonLifecycleService $lifecycle = null;

    protected ?AddonMarketClient $client = null;

    protected ?MarketConfig $config = null;

    public function __construct(
        protected readonly AddonManager $manager,
    ) {}

    protected function lifecycle(): AddonLifecycleService
    {
        return $this->lifecycle ??= AddonLifecycleService::make();
    }

    protected function client(): AddonMarketClient
    {
        return $this->client ??= AddonMarketClient::make();
    }

    protected function config(): MarketConfig
    {
        // ⚠️ 市场地址写死在 `MarketConfig::BASE_URL`（引擎仓）⇒ 构造期不抛异常；市场挂掉是远端调用时的 MarketException，插件管理页仍要照常打开。
        return $this->config ??= MarketConfig::current();
    }

    /**
     * 这条异常是不是「市场会话过期」（该提示用户重新登录）；⚠️ 只认市场自己说的（`{code:401/403}` 信封）—— HTTP 层的 401/403 是网关 / WAF 返的 ⇒ 那是「市场不可用」，混为一谈 → 用户死锁。
     */
    protected function marketSessionExpired(MarketException $e): bool
    {
        return $e->fromEnvelope && ($e->httpStatus === 401 || $e->httpStatus === 403);
    }

    // ─────────────── 工具 ───────────────

    /** 取市场会话 token —— 请求头优先（`X-Token`），其次 body / query；⚠️ query 里的 token 会进 nginx access log / 浏览器历史 / Referer，query 只作兜底。 */
    protected function marketToken(Request $request): ?string
    {
        $header = trim((string) $request->header('X-Token', ''));
        if ($header !== '') {
            return $header;
        }

        $input = trim((string) ($request->input('token') ?? ''));

        return $input !== '' ? $input : null;
    }

    protected function guardName(string $name): string
    {
        if (! preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $name)) {
            abort(422, __('admin.marketplace.invalid_addon_name_name', ['name' => $name]));
        }

        return strtolower($name);
    }

    protected function addonName(Request $request): string
    {
        $name = trim((string) ($request->query('name') ?? ''));

        if ($name === '') {
            $name = trim((string) $request->input('name', ''));
        }

        if ($name === '') {
            abort(422, __('admin.marketplace.missing_required_parameter_name_plugin'));
        }

        return $this->guardName($name);
    }

    /**
     * 归一化前端传来的依赖勾选名单（去空白 / 去重 / 只留插件名）。
     *
     * @return string[]
     */
    protected function normalizeDeps(mixed $deps): array
    {
        if (! is_array($deps)) {
            return [];
        }

        $out = [];
        foreach ($deps as $dep) {
            if (! is_string($dep)) {
                continue;
            }
            $dep = trim($dep);
            if ($dep !== '' && ! in_array($dep, $out, true)) {
                $out[] = $dep;
            }
        }

        return $out;
    }

    protected function knownPluginTitles(): array
    {
        $map = [];

        // ① 本地 manifest（已装在磁盘上的插件）
        foreach ($this->manager->all() as $m) {
            $name = (string) $m->name;
            $title = (string) $m->displayName();
            if ($name !== '' && $title !== '' && $name !== $title) {
                $map[$name] = $title;
            }
        }

        // ② 市场 catalog 的缓存（**没装**但市场上有中文名 —— 就是缺依赖时的情况）
        foreach ((array) Cache::get(self::PLUGIN_TITLES_CACHE_KEY, []) as $n => $t) {
            $n = (string) $n;
            $t = (string) $t;
            if ($n !== '' && $t !== '' && $n !== $t) {
                $map[$n] = $t;
            }
        }

        return $map;
    }

    /** 把提示语里的插件别名换成展示名；⚠️ 只替换「名字 + 全角括号」这种形态（引擎文案形如「插件「X」缺少依赖插件：别名（未安装）」）。 */
    protected function humanizePluginNames(string $message): string
    {
        if ($message === '' || ! str_contains($message, '（')) {
            return $message;
        }

        foreach ($this->knownPluginTitles() as $alias => $title) {
            $message = str_replace($alias.'（', $title.'（', $message);
        }

        return $message;
    }

    /** 本地插件的安装状态（插件名 → `sys_addon` 行）—— 一次查询多处复用；⚠️ 逐行 `where()->first()` 会退化成 N+1。 */
    protected function addonStatusMap(): Collection
    {
        return $this->addonRows ??= DB::table('sys_addon')->get()->keyBy('name');
    }

    /** 统一成功响应：框架信封 {code:0, message, data:{...}}（前端认 res.code === 0）。 */
    protected function jsonSuccess(array $data = []): JsonResponse
    {
        return ApiResponse::success($data);
    }

    /** 统一失败响应：框架信封 {code:非0, message, data:null}（$code = 业务码；HTTP 恒 200）。 */
    protected function jsonFail(string $msg, int $code = 1): JsonResponse
    {
        return ApiResponse::error($msg, $code);
    }
}
