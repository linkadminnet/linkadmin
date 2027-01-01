<?php

namespace App\Admin\Controllers\Marketplace;

use App\Common\Services\Addon\AddonAbilityCatalog;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use LinkAdmin\AddonEngine\Engine\AddonAbilityChecker;
use LinkAdmin\AddonEngine\Engine\AddonDependencyChecker;
use LinkAdmin\AddonEngine\Market\AddonDependencyInspector;

/** 插件管理 · 依赖清单（装之前提示 / 已装查看）；`admin.marketplace.plugins.dependencies` = 装之前的依赖清单。 */
class DependencyController extends BaseController
{
    /**
     * GET /admin/marketplace/dependencies?name=X&version=Y&uid=&token=；⚠️ 市场 API 不返回 addon.json → 想读包里的声明只能把包拉下来 peek。
     *
     * @return array{has_dependencies:bool, requires:array<string,string>, dependencies:array<int,array<string,mixed>>}
     */
    public function dependencies(Request $request): JsonResponse
    {
        $name = $this->guardName((string) $request->query('name', ''));
        $version = (string) ($request->query('version') ?? '');
        // ⚠️ 市场端只认 token（**没有 uid**）；凭据**优先走请求头**（query 兜底）
        $token = $this->marketToken($request);

        // ① 拉包 → peek 包内 addon.json（权威来源）
        try {
            $peek = $this->lifecycle()->peekFromMarket(
                $name,
                $version !== '' ? $version : null,
                $token,
            );
        } catch (\Throwable $e) {
            // ⚠️ 拿不到包 → 没有依赖清单（不回落市场元数据）：元数据只是同一份声明的缓存，可能与实际安装的包对不上 —— 宁可不给，也不要给一份与包不一致的清单。
            Log::warning('[market] 读取插件包失败，无法给出依赖清单: '.$e->getMessage(), ['addon' => $name]);

            return $this->jsonFail(
                __('admin.marketplace.failed_read_plugin_package_dependencies', ['msg' => $e->getMessage()]),
                1
            );
        }

        $requires = $peek['requires'];

        // ⚠️ 复用控制器自己的 client，别新建 —— 它构造时快照了外层请求的 host:port；派发过一次本地市场请求后 `app('request')` 已被子请求替换 → 新建 client 拿到错的 host → 误判跨源 → 真 cURL → dev server 自调死锁
        $result = AddonDependencyInspector::make($this->client())->inspect($requires, $token);

        return $this->jsonSuccess([
            'name' => $name,
            'version' => $version !== '' ? $version : (string) $peek['version'],
            'title' => (string) $peek['title'],
            'requires' => $result['requires'],
            'has_dependencies' => $result['has_dependencies'],
            'dependencies' => $result['dependencies'],
        ]);
    }

    /**
     * GET /admin/marketplace/installed-dependencies?name=X[&uid=&token=]；⚠️ 只认本地 addon.json —— 插件就在磁盘上，不必回市场拉包。
     *
     * @return array{code:int, data:array}
     */
    public function installedDependencies(Request $request): JsonResponse
    {
        $name = $this->addonName($request);
        $addonDir = $this->manager->path($name);

        if (! is_dir($addonDir)) {
            return $this->jsonFail(__('admin.addon.plugin_name', ['name' => $name]), 1);
        }

        // ⚠️ 只读**本地** addon.json —— 不回市场 ⇒ **不需要任何凭据**
        //    走 `all()`（进程内 memo + manifest 缓存）；清单缺失 / 非法时 `discover()` 直接跳过该插件 → 按「读不到清单」处理
        $localManifests = $this->manager->all()->keyBy('name');
        $manifest = $localManifests->get($name);

        if (! $manifest) {
            return $this->jsonFail(__('admin.marketplace.failed_read_plugin_manifest_msg', ['msg' => $addonDir.'/addon.json']), 1);
        }

        $requires = (array) ($manifest->requires ?? []);

        // ★ 能力依赖（`ability_requires` 段）—— 与插件依赖并列，缺了就装不了/启不了。
        $abilityRequires = (array) ($manifest->abilityRequires ?? []);
        $abilityDeps = $this->abilityDependencies($abilityRequires);

        $addonRows = $this->addonStatusMap();

        $deps = [];

        foreach ($requires as $depName => $constraint) {
            $depName = (string) $depName;
            $constraint = (string) $constraint;

            if ($depName === '') {
                continue;
            }

            $depManifest = $localManifests->get($depName);

            // ① 本地 manifest → 中文名（addon.json 的 title）
            $title = (string) ($depManifest?->displayName() ?? '');
            if ($title === '' || $title === $depName) {
                $title = '';   // 本地没有真中文名 → 继续往市场找
            }

            // ② 市场 catalog → 中文名（市场不可用就跳过 → 回落英文）
            if ($title === '') {
                try {
                    // ⚠️ 复用控制器自己的 client，别新建（同 dependencies()）
                    $info = $this->client()->info($depName, $token);
                    $t = is_array($info) ? (string) ($info['title'] ?? '') : '';
                    if ($t !== '') {
                        $title = $t;
                    }
                } catch (\Throwable $e) {
                    // 市场不可达 / 该插件不在市场里 → 保持空 → 回落英文
                }
            }

            $row = $addonRows->get($depName);

            $deps[] = [
                'name' => $depName,
                // ⚠️ 拿不到中文 → 给**英文插件名**
                'title' => $title !== '' ? $title : $depName,
                'constraint' => $constraint,
                // 版本范围的**展示**口径：空约束 = 不限版本
                'version_range' => $constraint !== '' ? $constraint : __('admin.marketplace.any_version'),
                'installed' => $row !== null,
                'enabled' => $row !== null && (int) $row->status === 1,
                'installed_version' => (string) ($depManifest?->version ?? ''),
            ];
        }

        return $this->jsonSuccess([
            'name' => $name,
            'title' => $manifest->displayName(),
            'version' => (string) $manifest->version,
            'requires' => $requires,
            'has_dependencies' => $deps !== [],
            'dependencies' => $deps,
            'ability_requires' => $abilityRequires,
            'has_ability_dependencies' => $abilityDeps !== [],
            'ability_dependencies' => $abilityDeps,
        ]);
    }

    /**
     * GET /admin/marketplace/dependents?name=X —— 谁依赖这个插件（禁用 / 卸载前弹窗提示用）。
     * ⚠️ 口径与引擎 `addon:disable` / `addon:uninstall` 的反向保护一致（同一个 `dependents()`）。
     *
     * @return array{has_dependents:bool, dependents:array<int,array{name:string,title:string}>, ability_dependents:array<int,array{name:string,title:string}>}
     */
    public function dependents(Request $request): JsonResponse
    {
        $name = $this->addonName($request);

        try {
            $checker = app(AddonDependencyChecker::class);
            $names = $checker->dependents($name);
            $abilityNames = app(AddonAbilityChecker::class)->dependents($name);
        } catch (\Throwable $e) {
            // 检查器不可用（引擎未就绪 / DB 断）→ 不拦（与引擎侧同款：fail open）
            return $this->jsonSuccess([
                'name' => $name,
                'title' => $name,
                'has_dependents' => false,
                'dependents' => [],
                'ability_dependents' => [],
            ]);
        }

        $rows = fn (array $list) => array_map(
            fn (string $n) => ['name' => $n, 'title' => $checker->label($n)],
            array_values($list),
        );

        return $this->jsonSuccess([
            'name' => $name,
            'title' => $checker->label($name),
            'has_dependents' => $names !== [] || $abilityNames !== [],
            'dependents' => $rows($names),
            'ability_dependents' => $rows($abilityNames),
        ]);
    }

    /**
     * 某个插件的**能力依赖**清单 —— 「需要哪种能力」→ 中文名 + 当前由谁提供 + 满不满足。
     *
     * @param  array<string,string>  $abilityRequires  「能力标识 => 版本约束」
     * @return array<int, array<string, mixed>>
     */
    protected function abilityDependencies(array $abilityRequires): array
    {
        if ($abilityRequires === []) {
            return [];
        }

        try {
            $checker = app(AddonAbilityChecker::class);
        } catch (\Throwable $e) {
            return [];
        }

        $out = [];

        foreach ($abilityRequires as $ability => $constraint) {
            $ability = (string) $ability;
            $constraint = (string) $constraint;

            if ($ability === '') {
                continue;
            }

            $d = $checker->describe($ability, $constraint);

            $out[] = [
                'name' => $ability,
                // 中文名来自框架的能力目录（`config/abilities.php`）—— 没登记就回落成标识本身。
                'title' => AddonAbilityCatalog::titleOf($ability),
                'constraint' => $constraint,
                'version_range' => $constraint !== '' ? $constraint : __('admin.marketplace.any_version'),
                'provided' => (bool) $d['provided'],
                'version' => (string) $d['version'],
                'providers' => array_values((array) $d['providers']),
                'satisfied' => $d['state'] === AddonAbilityChecker::STATE_PROVIDED && (bool) $d['version_ok'],
                'reason' => (string) ($d['reason'] ?? ''),
            ];
        }

        return $out;
    }
}
