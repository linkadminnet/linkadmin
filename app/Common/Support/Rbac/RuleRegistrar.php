<?php

namespace App\Common\Support\Rbac;

use App\Common\Models\AdminRole;
use App\Common\Models\AdminRoleAssign;
use App\Common\Models\AdminRule;
use App\Common\Models\UserGroup;
use App\Common\Models\UserRule;
use App\Common\Services\Menu\AdminMenuTreeService;
use App\Common\Support\Area\AreaRegistry;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use LinkAdmin\AddonEngine\Contracts\AddonRuleRegistrar;

/**
 * 插件规则注册器 —— 把插件规则（菜单 + 权限）sync 进**规则表**，把插件声明的内置角色 sync 进 `sys_admin_role`；⚠️ 声明写规则名、表里存 ID → 换算走 `GroupRuleResolver`（必须在规则落库之后）；规则表按域拆：`web`/`api`→`sys_user_rule`，`admin` 与自定义端→`sys_admin_rule`。
 */
class RuleRegistrar implements AddonRuleRegistrar
{
    use WritesGrantUnits;

    /**
     * 单入口 sync：把**已解析的规则节点列表**upsert 进规则表，再把**插件声明的内置角色 / 用户组**upsert 进去；⚠️ 只导入 name 形如 `<端>.addon.<name>.…` 的规则；返回的是真实写入结果，不是声明条数 —— 声明了几条 ≠ 写进去几条。
     *
     * @param  array<int, array<string, mixed>>  $rules  归一化后的规则节点
     * @param  array<int, array<string, mixed>>  $roles  插件声明的内置角色（后台侧）
     * @param  array<int, array<string, mixed>>  $groups  插件声明的内置用户组（前台侧）
     * @return array<string, array<string, int>> 写入结果（`rules` / `roles` / `groups` 三段，各段含 written / unchanged / skipped / failed）
     */
    public function syncAddon(string $addonName, array $rules, array $roles = [], array $groups = []): array
    {
        $stats = [
            'rules' => $this->emptyStats(),
            'roles' => $this->emptyStats(),
            'groups' => $this->emptyStats(),
        ];

        if ($rules === [] && $roles === [] && $groups === []) {
            return $stats;
        }

        $specs = $this->flattenRules($rules, $addonName);

        if ($specs !== []) {
            try {
                // 单事务：子菜单需要父菜单 row id，顺序不能乱
                DB::transaction(function () use ($addonName, $specs, &$stats) {
                    foreach ($specs as $spec) {
                        $this->upsertSpec($addonName, $spec, $stats['rules']);
                    }
                });

                $this->pruneStaleAddonRules($addonName, $specs);
            } catch (\Throwable $e) {
                // ⚠️ 表 / 列还没到位（fresh install 早期、库表落后于代码）→ **记成失败并放行**；别让 addon enable 因 RBAC 中断；但**不许再静默吞掉** —— 命令要如实报出来。
                $stats['rules']['failed']++;
                Log::warning("[admin-menu] {$addonName}: 规则同步失败：".$e->getMessage());

                if (! $this->isRecoverableSyncError($e)) {
                    throw $e;
                }
            }
        }

        // ⚠️ 角色必须在**规则落库之后**导入 —— rules 里写的是规则名，要换算成 id
        $stats['roles'] = $this->syncAddonRoles($addonName, $roles);
        $stats['groups'] = $this->syncAddonGroups($addonName, $groups);

        $this->forgetCache();

        return $stats;
    }

    /** 统计位（全零）。 */
    protected function emptyStats(): array
    {
        return ['written' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0];
    }

    /**
     * 「可恢复」的同步异常 —— 表 / 列还没到位（fresh install 早期、库表落后于代码）；⚠️ 这类错要记成失败（不是成功），但不许抛（别打断 addon enable）。
     */
    protected function isRecoverableSyncError(\Throwable $e): bool
    {
        $msg = $e->getMessage();

        return str_contains($msg, "doesn't exist")
            || str_contains($msg, 'Base table or view not found')
            || str_contains($msg, 'Unknown column');
    }

    /**
     * 圈定「某插件的全部规则行」—— LIKE **中缀**匹配；⚠️ 规则名首段是端 → 一个前缀圈不住全部端 → 用 `%.addon.<名>.%` / `%.addon.<名>` 两条一起 OR。
     *
     * @param  Builder  $query
     * @return Builder
     */
    protected function scopeAddonRules($query, string $addonName)
    {
        // ⚠️ 中缀匹配 —— 圈定该插件在所有端下的规则，不依赖运行期的端注册表（装/启/停时注册表会变 → 前缀法会漏）；代价是走不了索引（规则表几百～几千行，sync 低频）。
        return $query->where(function ($q) use ($addonName) {
            $q->where('name', 'like', '%.addon.'.$addonName.'.%')
                ->orWhere('name', 'like', '%.addon.'.$addonName);
        });
    }

    /**
     * 停用 addon 的所有 rule + menu（单 SQL：`status = 0`）；⚠️ 不再有 `is_disabled` 列 —— 停用只体现为 `status = 0`（展示用；授权判定不看 status）。
     */
    public function disableAddon(string $addonName): int
    {
        $now = now();
        $affected = 0;

        foreach ($this->addonRuleModels() as $model) {
            $affected += (int) $this->scopeAddonRules($model::query(), $addonName)
                ->update([
                    'status' => 0,
                    'updated_at' => $now,
                ]);
        }

        $this->forgetCache();

        return $affected;
    }

    /** 重新启用（单 SQL：`status = 1`）。 */
    public function reEnableAddon(string $addonName): int
    {
        $now = now();
        $affected = 0;

        foreach ($this->addonRuleModels() as $model) {
            $affected += (int) $this->scopeAddonRules($model::query(), $addonName)
                ->update([
                    'status' => 1,
                    'updated_at' => $now,
                ]);
        }

        $this->forgetCache();

        return $affected;
    }

    /**
     * 卸载 addon：从后台角色上解除绑定（保留 rule 行用于 audit / 再装恢复）；与 `disableAddon` 差异：本方法彻底断开后台角色与 addon rule 的绑定。
     */
    public function hardDeleteAddon(string $addonName): int
    {
        // 后台侧的规则 id → 从后台角色上摘掉（前台侧的规则由用户组授权，不在这里处理）
        $adminRuleIds = $this->scopeAddonRules(AdminRule::query(), $addonName)->pluck('id')->all();

        $total = 0;
        foreach ($this->addonRuleModels() as $model) {
            $total += (int) $this->scopeAddonRules($model::query(), $addonName)->count();
        }

        if ($total === 0) {
            return 0;
        }

        if ($adminRuleIds !== []) {
            // ⚠️ 只从显式列了这些规则 id 的角色上摘；`*` / `<端>:*` 的角色一律不碰 —— 旧实现连端级通配一起丢掉 → 卸载任何插件都会清空它的权限。
            AdminRole::query()->chunkById(200, function ($roles) use ($adminRuleIds) {
                foreach ($roles as $role) {
                    if (array_intersect($adminRuleIds, $role->getRuleIds()) === []) {
                        continue;
                    }

                    $role->detachRuleIds($adminRuleIds);
                    $role->save();
                }
            });
        }

        $this->forgetCache();

        return $total;
    }

    /** uninstall 真删 addon 的**全部**规则行（菜单 + 权限），按 name 前缀圈定。 */
    public function deleteAddonRules(string $addonName): int
    {
        $count = 0;

        foreach ($this->addonRuleModels() as $model) {
            $count += (int) $this->scopeAddonRules($model::query(), $addonName)->delete();
        }

        $this->forgetCache();

        return $count;
    }

    /**
     * 规则表清单（后台侧 + 前台侧两张表）。
     *
     * @return array<int, class-string>
     */
    protected function addonRuleModels(): array
    {
        return [AdminRule::class, UserRule::class];
    }

    /**
     * 按端路由规则模型 —— 判据是**端所属的域**（见方法内说明），不是「guard 是不是 web/api」。
     *
     * @return class-string
     */
    protected function ruleModelForGuard(string $guard, ?string $domain = null): string
    {
        // ⚠️ 落表判据 = 端所属的域：端 `teacher` 落 admin 表，端 `student` 落 user 表；优先用引擎解析规则时给的 `domain`（来自插件 addon.json 的 `areas` 段）—— 插件尚未启用时运行期注册表里还没有这个端，只靠它会落错表。
        $domain ??= AreaRegistry::domainOfOrDefault($guard);

        return $domain === 'user' ? UserRule::class : AdminRule::class;
    }

    /**
     * 同步插件声明的**内置角色** → `sys_admin_role`；⚠️ 解析不到任何规则时不动 `rules` —— 规则可能还没导入（别的插件未启用）。
     *
     * @param  array<int, array<string, mixed>>  $roles  引擎解析出的角色声明
     * @return array<string, int> 真实写入结果（written / unchanged / skipped / failed）
     */
    protected function syncAddonRoles(string $addonName, array $roles): array
    {
        $stats = $this->emptyStats();

        if ($roles === []) {
            return $stats;
        }

        // ⚠️ 必须用 `Schema::hasTable()` —— `DB::table('x')` 不会因为表不存在而抛异常
        if (! Schema::hasTable(AdminRole::tableName())) {
            return $stats;   // 表未迁移（fresh install 早期）→ 跳过
        }

        // ⚠️ 角色是**后台侧**授权单元 → 前缀取 admin 端那条
        $prefix = RuleNaming::addonPrefix($addonName, 'admin');

        foreach ($roles as $cfg) {
            if (! is_array($cfg)) {
                $stats['skipped']++;

                continue;
            }

            // ⚠️ 声明键跟表的列名一致：`alias` = 机器键（唯一）· `name` = 显示名 · `note` = 备注
            $alias = trim((string) ($cfg['alias'] ?? ''));

            if ($alias === '') {
                Log::warning("[admin-menu] {$addonName}: 内置角色缺少 alias，跳过");
                $stats['skipped']++;

                continue;
            }

            try {
                $this->upsertGrantUnit(
                    AdminRole::class,
                    $cfg,
                    $alias,
                    // ⚠️ 归属 = 插件名 —— 插件卸载时按 owner 删掉它声明的角色
                    $addonName,
                    // 别覆盖别的归属的角色（框架内置 / 别的插件）—— 插件路径专属的保护
                    true,
                    '内置角色',
                    function (AdminRole $role) use ($cfg): void {
                        $role->parent_id = $this->resolveAddonRoleParent($role, $cfg);
                    },
                    function (AdminRole $role) use ($cfg, $prefix, $addonName, $alias): void {
                        $declared = $cfg['rules'] ?? null;

                        if ($declared === '*') {
                            $role->rules = '*';
                        } elseif (is_array($declared) && $declared !== []) {
                            // ⚠️ 规则表按身份域拆开 → 插件角色（后台侧）只能引用后台侧规则；前台侧（web / api）的规则归用户组管。
                            [$adminNames, $userNames] = $this->splitByGuard($declared);
                            if ($userNames !== []) {
                                Log::warning("[admin-menu] {$addonName}: 内置角色 '{$alias}' 引用了前台侧规则（".implode('、', $userNames).'）—— 角色是后台侧授权单元，前台规则请在后台「用户组管理」里配置');
                            }

                            $ids = app(GroupRuleResolver::class)->resolve($adminNames, $prefix, null, RbacDomain::admin());

                            if ($ids === '') {
                                Log::warning("[admin-menu] {$addonName}: 内置角色 '{$alias}' 的规则一条都没解析到 → 保持原有权限绑定不变");
                            } else {
                                $role->rules = $ids;
                            }
                        } elseif (is_string($declared) && $declared !== '') {
                            // ⚠️ **授权串**（`*` / 规则名逗号串）
                            $role->rules = $this->resolveMixedRules($declared, $prefix);
                        }
                    },
                    ['name', 'note', 'status', 'parent_id', 'owner', 'rules'],
                    $stats,
                );
            } catch (\Throwable $e) {
                Log::warning("[admin-menu] {$addonName}: 内置角色 '{$alias}' 同步失败：".$e->getMessage());
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /**
     * 插件内置角色的**上级角色** id；⚠️ 没声明上级时必须挂到框架根角色下 —— 角色列表与「管理员管理」的角色下拉都按 `RoleScope::visibleRoleIds()` 过滤，落在根上的角色谁都看不见、也分配不了；不覆盖手工挂的位置。
     */
    protected function resolveAddonRoleParent(AdminRole $role, array $cfg): int
    {
        $declared = trim((string) ($cfg['parent_id'] ?? ''));

        if ($declared !== '') {
            return $this->resolveRoleId($declared);
        }

        $current = (int) ($role->getAttributes()['parent_id'] ?? 0);

        if ($current > 0) {
            return $current;   // 已经有上级（多半是后台手工挂的）→ 不动
        }

        return $this->frameworkRootRoleId();
    }

    /**
     * 框架**根角色** id —— 内置的「管理员」角色（`alias=admin` · `owner=framework` · 自己没有上级）；⚠️ 角色树的根 —— 插件内置角色默认挂在它下面；取不到（还没播种）→ 0 = 留根级。
     */
    protected function frameworkRootRoleId(): int
    {
        $id = (int) (AdminRole::query()
            ->where('alias', AdminRole::ADMIN_ROLE)
            ->value('id') ?: 0);

        if ($id > 0) {
            return $id;
        }

        // 兜底：框架归属、且自己没有上级的那个角色
        return (int) (AdminRole::query()
            ->where('owner', AdminRole::OWNER_FRAMEWORK)
            ->where('parent_id', 0)
            ->orderBy('id')
            ->value('id') ?: 0);
    }

    /**
     * 同步插件声明的**内置用户组** → `sys_user_group`（前台侧授权单元）；⚠️ 用户组 ≠ 角色 —— 用户组没有上级，授权里的规则 id 指向 `sys_user_rule` → 换算必须指定前台域；且必须在规则落库之后。
     *
     * @param  array<int, array<string, mixed>>  $groups  引擎解析出的用户组声明
     * @return array<string, int> 真实写入结果（written / unchanged / skipped / failed）
     */
    protected function syncAddonGroups(string $addonName, array $groups): array
    {
        $stats = $this->emptyStats();

        if ($groups === []) {
            return $stats;
        }

        // ⚠️ 必须用 `Schema::hasTable()` —— `DB::table('x')` 不会因为表不存在而抛异常
        if (! Schema::hasTable(UserGroup::tableName())) {
            return $stats;   // 表未迁移（fresh install 早期）→ 跳过
        }

        foreach ($groups as $cfg) {
            if (! is_array($cfg)) {
                $stats['skipped']++;

                continue;
            }

            // ⚠️ 声明键跟表的列名一致：`alias` = 机器键（唯一）· `name` = 显示名 · `note` = 备注
            $alias = trim((string) ($cfg['alias'] ?? ''));

            if ($alias === '') {
                Log::warning("[admin-menu] {$addonName}: 内置用户组缺少 alias，跳过");
                $stats['skipped']++;

                continue;
            }

            try {
                $this->upsertGrantUnit(
                    UserGroup::class,
                    $cfg,
                    $alias,
                    // ⚠️ 归属 = 插件名 —— 插件卸载时按 owner 删掉它声明的用户组
                    $addonName,
                    // 别覆盖别的归属的组（框架内置 / 别的插件）—— 插件路径专属的保护
                    true,
                    '内置用户组',
                    // 用户组**没有上级** → 没有域相关的列要写
                    null,
                    function (UserGroup $group) use ($cfg, $addonName, $alias): void {
                        $declared = $cfg['rules'] ?? null;
                        if ($declared !== null && $declared !== '' && $declared !== []) {
                            $rules = $this->resolveGroupRules($declared);
                            if ($rules !== '') {
                                $group->rules = $rules;
                            } else {
                                Log::warning("[admin-menu] {$addonName}: 内置用户组 '{$alias}' 的规则一条都没解析到 → 保持原有权限绑定不变");
                            }
                        }
                    },
                    ['name', 'note', 'status', 'owner', 'rules'],
                    $stats,
                );
            } catch (\Throwable $e) {
                Log::warning("[admin-menu] {$addonName}: 内置用户组 '{$alias}' 同步失败：".$e->getMessage());
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /**
     * 用户组声明的 `rules` → 规则 ID 串（**前台域**解析）；⚠️ 授权串：`'*'` = 本域全量；其余是规则名（换算成 id）。
     */
    protected function resolveGroupRules(mixed $declared): string
    {
        if ($declared === '*') {
            return '*';
        }

        if (is_array($declared)) {
            $names = array_values(array_filter(array_map('trim', $declared), fn ($n) => $n !== ''));
            if ($names === []) {
                return '';
            }

            // ⚠️ 域 = 前台 → 解析到 `sys_user_rule`（后台侧规则不在这里）
            return app(GroupRuleResolver::class)->resolve($names, null, null, RbacDomain::user());
        }

        $tokens = array_values(array_filter(array_map('trim', explode(',', (string) $declared)), fn ($n) => $n !== ''));
        if ($tokens === []) {
            return '';
        }

        $names = [];
        foreach ($tokens as $token) {
            if ($token === '*') {
                return '*';
            }
            $names[] = $token;
        }

        return app(GroupRuleResolver::class)->resolve($names, null, null, RbacDomain::user());
    }

    /**
     * 解析插件角色声明的**授权串**（`*` / 规则名逗号串）。
     *
     * @param  string  $prefix  插件规则前缀（`admin.addon.<name>.`）—— 只接受该前缀的规则名
     */
    protected function resolveMixedRules(string $declared, string $prefix): string
    {
        $tokens = array_values(array_filter(array_map('trim', explode(',', $declared)), fn ($n) => $n !== ''));
        if ($tokens === []) {
            return '';
        }

        $names = [];
        foreach ($tokens as $token) {
            if ($token === '*') {
                return '*';
            }
            $names[] = $token;
        }

        // ⚠️ 只解析后台侧规则（前台侧规则归用户组）
        [$adminNames, $userNames] = $this->splitByGuard($names);
        if ($userNames !== []) {
            Log::warning('[admin-menu] 内置角色引用了前台侧规则（'.implode('、', $userNames).'）—— 角色是后台侧授权单元，前台规则请在后台「用户组管理」里配置');
        }

        return app(GroupRuleResolver::class)->resolve($adminNames, $prefix, null, RbacDomain::admin());
    }

    /**
     * 把规则名按**端**分成两组（后台侧 / 前台侧）—— 判据 = 首段的端所属的域（`RuleNaming::guardOf()` + `AreaRegistry`），不是固定的 web/api。
     *
     * @param  array<int,string>  $names
     * @return array{0: array<int,string>, 1: array<int,string>} [后台侧, 前台侧]
     */
    protected function splitByGuard(array $names): array
    {
        $adminNames = [];
        $userNames = [];

        foreach ($names as $name) {
            $name = trim((string) $name);
            if ($name === '') {
                continue;
            }

            // `<端>.addon.<插件>.<路径>` → 首段是端
            $guard = RuleNaming::guardOf($name) ?? '';

            // ⚠️ 落表判据 = 端所属的域（见 ruleModelForGuard() 的说明）
            if (AreaRegistry::domainOfOrDefault($guard) === 'user') {
                $userNames[] = $name;
            } else {
                $adminNames[] = $name;
            }
        }

        return [$adminNames, $userNames];
    }

    /**
     * 删除**某个插件归属**的角色（插件卸载时调用）；⚠️ 判据 = `owner` 列 = 插件名 —— 不依赖「这次声明了哪些角色」（插件升级后改了声明，卸载时也要把旧角色清干净）。
     */
    public function deleteAddonRoles(string $addonName): int
    {
        if (! Schema::hasTable(AdminRole::tableName())) {
            return 0;
        }

        $roleIds = AdminRole::query()
            ->where('owner', $addonName)
            ->pluck('id')
            ->map(fn ($v) => (int) $v)
            ->all();

        if ($roleIds === []) {
            return 0;
        }

        // ⚠️ 先清用户关联行 —— 角色删了还留着关联行 = 悬空引用
        AdminRoleAssign::query()->whereIn('role_id', $roleIds)->delete();

        $deleted = AdminRole::query()->whereIn('id', $roleIds)->delete();

        $this->forgetCache();

        return (int) $deleted;
    }

    /**
     * 删除**某个插件归属**的用户组（插件卸载时调用）；⚠️ 判据 = 用户组的 `owner` 列 = 插件名 —— 与 `deleteAddonRoles()` 同一口径。
     *
     * @return int 删除行数
     */
    public function deleteAddonGroups(string $addonName): int
    {
        if (! Schema::hasTable(UserGroup::tableName())) {
            return 0;
        }

        $deleted = UserGroup::query()->where('owner', $addonName)->delete();

        $this->forgetCache();

        return (int) $deleted;
    }

    /**
     * 清理**某个插件**的规则残留 —— 孤儿 parent_id / 未声明的行；⚠️ `syncAddon()` 只 upsert、从不删 → 改过规则名后旧行永久残留（授权指向死 id）、父菜单被删后子菜单 parent_id 悬空；仍被授权引用的行一律不动。
     *
     * @param  array<int, array<string, mixed>>  $rules  本次声明解析出的规则节点（判定「已声明」用）
     * @param  bool  $deleteStale  残留行真删（false = 只停用）
     * @param  bool  $dryRun  只统计不写库
     * @return array<string, int>
     */
    public function pruneAddon(string $addonName, array $rules, bool $deleteStale = false, bool $dryRun = false): array
    {
        $stats = ['disabled' => 0, 'deleted' => 0, 'orphan_fixed' => 0, 'orphan_reset' => 0, 'kept' => 0];

        if (! Schema::hasTable(AdminRule::tableName()) || ! Schema::hasTable(UserRule::tableName())) {
            return $stats;
        }

        $specs = $this->flattenRules($rules, $addonName);

        // 「已声明」集合 —— 按表分域（两张规则表的 id 空间独立）
        $declared = [];
        foreach ($specs as $spec) {
            $model = $this->ruleModelForGuard((string) $spec['guard'], isset($spec['domain']) ? (string) $spec['domain'] : null);
            $declared[$model][$spec['name'].'|'.$spec['guard']] = true;
        }

        foreach ($this->addonRuleModels() as $model) {
            $rows = $this->scopeAddonRules($model::query(), $addonName)
                ->get(['id', 'name', 'guard', 'parent_id', 'status']);

            if ($rows->isEmpty()) {
                continue;
            }

            // ── 1) 孤儿 parent_id：父行不存在 → 按名字重挂 / 置根 ──
            foreach ($rows as $row) {
                $parentId = (int) $row->parent_id;
                if ($parentId <= 0 || $model::query()->where('id', $parentId)->exists()) {
                    continue;
                }

                $newParentId = $this->resolveOrphanParentId($model, (string) $row->name, (string) $row->guard);

                if ($newParentId > 0) {
                    $stats['orphan_fixed']++;
                } else {
                    $stats['orphan_reset']++;
                }

                if (! $dryRun) {
                    $model::query()->where('id', $row->id)->update(['parent_id' => $newParentId, 'updated_at' => now()]);
                }
            }

            // ── 2) 未声明的行 ──
            $referenced = $model === AdminRule::class
                ? $this->referencedRuleIds()
                : $this->referencedGroupRuleIds();

            foreach ($rows as $row) {
                $key = $row->name.'|'.$row->guard;
                if (isset($declared[$model][$key])) {
                    continue;   // 声明里有 → 不动
                }

                if ((int) $row->status === 1) {
                    // ⚠️ 被角色 / 用户组显式引用的行不停用；授权表读不到（null）→ 保守不动
                    if ($referenced === null || isset($referenced[(int) $row->id])) {
                        $stats['kept']++;

                        continue;
                    }

                    $stats['disabled']++;
                    if (! $dryRun) {
                        $model::query()->where('id', $row->id)->update(['status' => 0, 'updated_at' => now()]);
                    }

                    continue;
                }

                // ⚠️ 授权表读不到（null）→ 保守保留，不删
                if ($deleteStale && $referenced !== null && ! isset($referenced[(int) $row->id])) {
                    $stats['deleted']++;
                    if (! $dryRun) {
                        $model::query()->where('id', $row->id)->delete();
                    }

                    continue;
                }

                $stats['kept']++;
            }
        }

        if (! $dryRun) {
            $this->forgetCache();
        }

        return $stats;
    }

    /**
     * 孤儿 parent_id 的新父行 id —— 按规则名**逐级往上找**同名的父菜单；⚠️ 找不到 → 0（留根级）—— 宁可挂在根上，也别留一个指向不存在行的 parent_id。
     *
     * @param  class-string  $model  规则模型（后台侧 / 前台侧）
     */
    protected function resolveOrphanParentId(string $model, string $name, string $guard): int
    {
        $segments = explode('.', $name);

        while (count($segments) > 2) {
            array_pop($segments);
            $candidate = implode('.', $segments);

            $parentId = (int) $model::query()
                ->where('name', $candidate)
                ->where('guard', $guard)
                ->value('id');

            if ($parentId > 0) {
                return $parentId;
            }
        }

        return 0;
    }

    /** 清 RbacEngine 内部 cache。 */
    public function forgetCache(): void
    {
        try {
            app(RbacEngine::class)->forgetCache(null);
        } catch (\Throwable $e) {
            // RbacEngine 未注册
        }

        // ⚠️ 规则变了 → 「路由名 = 规则名」推导式校验用的启用规则名集合缓存也得失效，否则 sync 完新规则要等一个 TTL 才生效；端分桶后 key 变多 → 交给 `RbacEngine::forgetEnabledRulesCache()` 统一清。
        try {
            app(RbacEngine::class)->forgetEnabledRulesCache();
        } catch (\Throwable $e) {
            // RbacEngine 未注册 / Cache 不可用 — 忽略
        }

        // ⚠️ 规则变了 → 菜单树缓存也得失效：核心菜单改成「安装时 / 手工触发」后 boot 不再写库，市场安装链路也不一定跑 optimize:clear → 这里补上。
        try {
            app(AdminMenuTreeService::class)->flushCache();
        } catch (\Throwable $e) {
            // AdminMenuTreeService 不可用 — 忽略
        }
    }

    // ── 内部 — syncAddon 拆解 ──

    /**
     * 把规则节点列表拍平为统一 spec 列表（**按依赖排序：父先于子**）；upsert 时子节点要拿父节点的 row id → 父必须先落库。
     *
     * @param  array<int, array<string, mixed>>  $rules
     * @return array<int, array<string, mixed>>
     */
    protected function flattenRules(array $rules, string $addonName): array
    {
        // 规则名 → 节点（去重：同名后者覆盖前者）
        $byName = [];
        foreach ($rules as $rule) {
            if (! is_array($rule) || empty($rule['name'])) {
                continue;
            }
            $name = (string) $rule['name'];

            // ⚠️ 只导入属于本插件的规则 —— name 必须形如 `<端>.addon.<addon>.…`，防止插件配置里误写框架规则名把框架规则覆盖掉。
            if (! RuleNaming::belongsTo($name, $addonName)) {
                Log::warning("[admin-menu] {$addonName}: rule '{$name}' 不属于本插件命名空间 '<端>.addon.{$addonName}.*', skipping");

                continue;
            }

            $byName[$name] = $rule;
        }

        $specs = [];
        $emitted = [];

        // 深度优先：先确保父节点已出 spec，再出自己的
        $visit = function (string $name) use (&$visit, &$specs, &$emitted, $byName, $addonName): void {
            if (isset($emitted[$name])) {
                return;
            }
            $node = $byName[$name] ?? null;
            if ($node === null) {
                return;
            }
            $emitted[$name] = true;   // 先置位 → 环形 parent 也不会无限递归

            $parent = $node['parent'] ?? null;
            if (is_string($parent) && $parent !== '' && isset($byName[$parent])) {
                $visit($parent);
            }

            $specs[] = $this->normalizeRuleSpec($node, $addonName);
        };

        foreach (array_keys($byName) as $name) {
            $visit((string) $name);
        }

        return $specs;
    }

    /**
     * 归一化一个规则节点 → 统一 spec；菜单节点（`is_menu => true`）：写 `is_menu=1` + `menu_icon` / `menu_route` / `menu_url`；非菜单节点（或 `hidden` 的菜单）：`is_menu=0`，三个菜单列留 null；`sort` 只在插件声明时带过来（没声明 = null → 不写这一列）。
     *
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    protected function normalizeRuleSpec(array $node, string $addonName): array
    {
        $name = (string) $node['name'];
        $isMenu = (bool) ($node['is_menu'] ?? false);

        $routeName = $node['menu_route'] ?? null;
        $url = $node['menu_url'] ?? null;

        // 防 menu 引用已删除 route —— 渲染时 link 会 404
        if ($isMenu && $routeName && ! Route::has($routeName)) {
            Log::warning("[admin-menu] {$addonName}: menu_route '{$routeName}' 未注册到 Route::has() — menu 渲染时 link 会 404", [
                'rule' => $name,
                'title' => $node['title'] ?? '',
            ]);
        }

        $parent = $node['parent'] ?? null;
        if (! is_string($parent) || $parent === '') {
            $parent = null;
        }

        return [
            'name' => $name,
            'title' => (string) ($node['title'] ?? ''),
            'guard' => (string) ($node['guard'] ?? 'admin'),
            // ⚠️ 端所属的域（`admin` / `user`）—— 引擎解析规则时给的（来自插件 addon.json 的 `areas` 段）；落表与残留清理都靠它，不依赖运行期的端注册表。
            'domain' => isset($node['domain']) ? (string) $node['domain'] : null,
            // 隐藏菜单：保留路由 / 图标，但不进侧栏（旧格式的 `is_menu => 0`）
            'is_menu' => ($isMenu && empty($node['hidden'])) ? 1 : 0,
            'menu_icon' => $isMenu ? ($node['menu_icon'] ?? null) : null,
            'menu_route' => $isMenu ? $routeName : null,
            'menu_url' => $isMenu ? $url : null,
            // 权限说明（声明键 `note`）
            'note' => (string) ($node['note'] ?? ''),
            // ⚠️ 排序值：插件声明了（`sort` 键）→ 位置由插件说了算；没声明 → null → 不写这一列 → 排序值 = 建行 id。
            'sort' => isset($node['sort']) ? (int) $node['sort'] : null,
            'parent_name' => $parent,
            'title_i18n' => $this->normalizeTitleI18n($node['title_i18n'] ?? null),
            // 「展开」标记 —— 插件可声明 `expand => true` 让顶级菜单的二级菜单在侧栏按一级平铺；⚠️ null = 插件**没声明** → upsert 时不写这一列 → 后台手工标记的值不会被 sync 冲掉。
            'is_expand' => array_key_exists('expand', $node) ? (int) (bool) $node['expand'] : null,
            // 权限节点没写 parent → 兜底按路径猜父菜单（老行为）
            'parent_menu' => (! $isMenu && $parent === null)
                ? $this->parentMenuCandidatesFor($name, $addonName)
                : [],
        ];
    }

    /**
     * 动作权限 → 候选父菜单 rule name（多个变体，按优先级排）；`admin.addon.center.forum.update` → `admin.addon.center.forum`
     *
     * @return array<int,string> 候选父菜单名（可能为空数组 = 该权限没有对应菜单）
     */
    protected function parentMenuCandidatesFor(string $permissionName, string $addonName): array
    {
        // ⚠️ 形态 `<端>.addon.<插件>.<路径>.<动词>` → 端与插件名从权限名里反解
        $segments = explode('.', $permissionName);
        $guard = $segments[0] ?? '';

        if ($guard === ''
            || ($segments[1] ?? '') !== RuleNaming::ADDON_ROOT
            || ($segments[2] ?? '') !== $addonName) {
            return [];
        }

        // segments[3..] = path（含末段动词）
        $path = array_slice($segments, 3);

        if (count($path) < 2) {
            return [];   // 只有一段 → 没有更细的父路径
        }

        array_pop($path);   // 去掉最后一段（动词）→ 剩下的就是父菜单的 path

        if ($path === []) {
            return [];
        }

        $dotted = implode('.', $path);

        // 4 种分隔形态：`.` → `_` / `-` / 保持；段内 `_` → `-`（菜单用连字符、权限用下划线）
        $variants = [
            str_replace('.', '_', $dotted),
            str_replace('.', '-', $dotted),
            str_replace(['.', '_'], '-', $dotted),
            $dotted,
        ];

        // 末段兜底：权限 path 比菜单 path 深一截时，全路径候选必然失配 → 放在最后。
        $last = end($path);
        if (is_string($last) && $last !== '') {
            foreach ([$last, str_replace('_', '-', $last)] as $v) {
                $variants[] = $v;
            }
        }

        $candidates = [];
        foreach ($variants as $variant) {
            // ⚠️ guard 用权限自己的 guard，不是写死 'admin' —— web guard 的权限要去 web guard 的父节点下找。
            $name = RuleNaming::addonRuleName($addonName, $guard, $variant);
            if (! in_array($name, $candidates, true)) {
                $candidates[] = $name;
            }
        }

        return $candidates;
    }

    /**
     * 停用「Config 已删、DB 还在」的残留规则；⚠️ 两张规则表都要过一遍 —— 后台侧与前台侧的残留各清各的。
     *
     * @param  array<int, array<string, mixed>>  $specs  本次 Config 拍平出来的 spec
     */
    protected function pruneStaleAddonRules(string $addonName, array $specs): void
    {
        foreach ($this->addonRuleModels() as $model) {
            $this->pruneStaleRulesIn($addonName, $specs, $model);
        }
    }

    /**
     * 单表口径的残留清理。
     *
     * @param  class-string  $model  规则模型（后台侧 / 前台侧）
     */
    protected function pruneStaleRulesIn(string $addonName, array $specs, string $model): void
    {
        // ⚠️ 按表过滤 —— 同一个端落在哪张表由域决定；同一个规则名在两张表里都存在 = 跨表残留 → 必须清掉。
        $isUserModel = ($model === UserRule::class);
        $scoped = [];

        foreach ($specs as $spec) {
            $domain = $spec['domain'] ?? null;

            if ($domain !== null && (($domain === 'user') !== $isUserModel)) {
                continue;
            }

            $scoped[] = $spec;
        }

        $specs = $scoped;

        $declared = [];
        foreach ($specs as $spec) {
            $declared[$spec['name'].'|'.$spec['guard']] = true;
        }

        $stale = $this->scopeAddonRules($model::query(), $addonName)
            ->where('status', 1)
            ->get(['id', 'name', 'guard']);

        if ($stale->isEmpty()) {
            return;
        }

        $ids = [];
        $referenced = $model === AdminRule::class
            ? $this->referencedRuleIds()
            : $this->referencedGroupRuleIds();
        foreach ($stale as $row) {
            if (isset($declared[$row->name.'|'.$row->guard])) {
                continue;
            }
            // ⚠️ 被显式引用的一律不动 —— 那多半是后台手工建的，不该被 Config 的清理顺手停用；插件改了规则名时旧行也落在这里 → 授权搬引用要显式跑 `system:rbac-rename-map`；`null` = 授权表读不到 → 保守：这一轮什么都不清。
            if ($referenced === null || isset($referenced[(int) $row->id])) {
                continue;
            }
            $ids[] = (int) $row->id;
        }

        if ($ids === []) {
            return;
        }

        $model::query()->whereIn('id', $ids)->update([
            'status' => 0,
            'updated_at' => now(),
        ]);

        Log::info("[admin-menu] {$addonName}: 停用残留规则（Config 已删）", [
            'count' => count($ids),
            'table' => $model::tableName(),
        ]);
    }

    /**
     * 角色授权迁移：把 `sys_admin_role.rules` 里指向旧行的 id 换成新行的 id。
     *
     * @param  array<int,int>  $renames  旧行 id => 新行 id
     * @param  bool  $dryRun  只统计不写库
     * @return int 迁移的角色数
     */
    protected function migrateRoleReferences(array $renames, bool $dryRun = false): int
    {
        if ($renames === []) {
            return 0;
        }

        try {
            $roles = AdminRole::query()->get(['id', 'rules']);
        } catch (\Throwable $e) {
            return 0;
        }

        $touched = 0;
        foreach ($roles as $g) {
            $raw = trim((string) $g->rules, ", \t\n\r\0\x0B");
            if ($raw === '' || $raw === '*') {
                continue;
            }

            $ids = array_map('intval', array_filter(explode(',', $raw), fn ($v) => $v !== ''));
            $out = [];
            $changed = false;
            foreach ($ids as $id) {
                if (isset($renames[$id])) {
                    $newId = $renames[$id];
                    if (! in_array($newId, $out, true)) {
                        $out[] = $newId;
                    }
                    $changed = true;   // 旧 id 被替换掉

                    continue;
                }
                $out[] = $id;
            }
            if (! $changed) {
                continue;
            }

            $out = array_values(array_unique($out));
            if (! $dryRun) {
                AdminRole::query()->where('id', $g->id)->update([
                    'rules' => implode(',', $out),
                    'updated_at' => now(),
                ]);
            }
            $touched++;
        }

        if ($touched > 0) {
            Log::info('[admin-menu] 迁移角色授权（规则改名映射）', [
                'rules' => count($renames),
                'roles' => $touched,
                'dry_run' => $dryRun,
            ]);
        }

        return $touched;
    }

    /**
     * **显式**搬授权引用：把「旧规则」在角色 / 用户组里的引用换成「新规则」的 id，并停用旧行；⚠️ 不再自动猜改名 —— 旧的启发式会把同组同动词的两条规则配错 → 授权被静默搬到错误的规则上；改名由 `system:rbac-rename-map` 显式指定。
     *
     * @param  array<string, string>  $pairs  旧规则名 => 新规则名
     * @param  bool  $dryRun  只统计不写库
     * @return array{roles:int,groups:int,disabled:int,missing:array<int,string>}
     */
    public function mapRuleReferences(array $pairs, bool $dryRun = false): array
    {
        $result = ['roles' => 0, 'groups' => 0, 'disabled' => 0, 'missing' => []];

        foreach ($this->addonRuleModels() as $model) {
            foreach ($pairs as $from => $to) {
                $fromRow = $model::query()->where('name', $from)->first();
                if (! $fromRow) {
                    // 旧规则不在这张表 → 这张表不归它管（规则名按端分表，不跨表）
                    continue;
                }

                $toRow = $model::query()->where('name', $to)->first();
                if (! $toRow) {
                    $result['missing'][] = $to;

                    continue;
                }

                $renames = [(int) $fromRow->id => (int) $toRow->id];
                if ($model === AdminRule::class) {
                    $result['roles'] += $this->migrateRoleReferences($renames, $dryRun);
                } else {
                    $result['groups'] += $this->migrateGroupReferences($renames, $dryRun);
                }

                if (! $dryRun) {
                    $model::query()->where('id', $fromRow->id)->update([
                        'status' => 0,
                        'updated_at' => now(),
                    ]);
                }
                $result['disabled']++;
            }
        }

        return $result;
    }

    /**
     * 被角色**显式引用**的规则 id 集合（`sys_admin_role.rules` 逗号串里的 id）；⚠️ 逐条规则查一次 = 每条规则全表扫一遍角色 → N 条残留规则 = N 次全表读。
     *
     * @return array<int,true>|null `null` = 角色表读不到（调用方要保守处理）
     */
    protected function referencedRuleIds(): ?array
    {
        try {
            $ids = [];
            foreach (AdminRole::query()->get(['rules']) as $group) {
                $raw = trim((string) $group->rules, ", \t\n\r\0\x0B");
                if ($raw === '' || $raw === '*') {
                    continue;
                }
                foreach (explode(',', $raw) as $v) {
                    $v = (int) $v;
                    if ($v > 0) {
                        $ids[$v] = true;
                    }
                }
            }

            return $ids;
        } catch (\Throwable $e) {
            return null;    // 查不到 → 调用方保守处理
        }
    }

    /**
     * 用户组授权迁移：把 `sys_user_group.rules` 里指向旧行的 id 换成新行的 id。
     *
     * @param  array<int,int>  $renames  旧行 id => 新行 id
     * @param  bool  $dryRun  只统计不写库
     * @return int 迁移的用户组数
     */
    protected function migrateGroupReferences(array $renames, bool $dryRun = false): int
    {
        if ($renames === []) {
            return 0;
        }

        try {
            $groups = UserGroup::query()->get(['id', 'rules']);
        } catch (\Throwable $e) {
            return 0;
        }

        $touched = 0;
        foreach ($groups as $group) {
            $raw = trim((string) $group->rules, ", \t\n\r\0\x0B");
            if ($raw === '' || $raw === '*') {
                continue;
            }

            $ids = array_map('intval', array_filter(explode(',', $raw), fn ($v) => $v !== ''));
            $out = [];
            $changed = false;
            foreach ($ids as $id) {
                if (isset($renames[$id])) {
                    $newId = $renames[$id];
                    if (! in_array($newId, $out, true)) {
                        $out[] = $newId;
                    }
                    $changed = true;

                    continue;
                }
                $out[] = $id;
            }
            if (! $changed) {
                continue;
            }

            if (! $dryRun) {
                UserGroup::query()->where('id', $group->id)->update([
                    'rules' => implode(',', array_values(array_unique($out))),
                    'updated_at' => now(),
                ]);
            }
            $touched++;
        }

        if ($touched > 0) {
            Log::info('[admin-menu] 迁移用户组授权（规则改名映射）', [
                'rules' => count($renames),
                'groups' => $touched,
                'dry_run' => $dryRun,
            ]);
        }

        return $touched;
    }

    /**
     * 被**用户组**显式引用的规则 id 集合（`sys_user_group.rules` 逗号串里的 id）。
     *
     * @return array<int,true>|null `null` = 用户组表读不到（调用方要保守处理）
     */
    protected function referencedGroupRuleIds(): ?array
    {
        try {
            $ids = [];
            foreach (UserGroup::query()->get(['rules']) as $group) {
                $raw = trim((string) $group->rules, ", \t\n\r\0\x0B");
                if ($raw === '' || $raw === '*') {
                    continue;
                }
                foreach (explode(',', $raw) as $v) {
                    $v = (int) $v;
                    if ($v > 0) {
                        $ids[$v] = true;
                    }
                }
            }

            return $ids;
        } catch (\Throwable $e) {
            return null;    // 查不到 → 调用方保守处理
        }
    }

    /**
     * 把一个 spec upsert 到规则表（子菜单依赖父菜单 row id，靠 BFS 层序保证）。
     *
     * @param  array<string, int>  $stats  写入统计（就地累加）
     */
    protected function upsertSpec(string $addonName, array $spec, array &$stats): void
    {
        // ⚠️ 按端路由表 —— web / api 的规则进前台规则表
        $model = $this->ruleModelForGuard((string) $spec['guard'], isset($spec['domain']) ? (string) $spec['domain'] : null);

        $parentId = 0;
        if ($spec['parent_name'] !== null) {
            $parentId = $model::query()
                ->where('name', $spec['parent_name'])
                ->where('guard', $spec['guard'])
                ->value('id');
            $parentId = (int) ($parentId ?? 0);
            if ($parentId === 0) {
                Log::warning("[admin-menu] {$addonName}: parent '{$spec['parent_name']}' not found for child '{$spec['name']}'");
            }
        } elseif (! empty($spec['parent_menu']) && $model === AdminRule::class) {
            // 动作权限 → 挂到同名父菜单；⚠️ 只后台表有菜单 —— 前台规则表没有 `is_menu` 列 → 别去查
            foreach ((array) $spec['parent_menu'] as $candidate) {
                $parentId = $model::query()
                    ->where('name', $candidate)
                    ->where('guard', $spec['guard'])   // 用权限自己的 guard
                    ->where('is_menu', 1)
                    ->value('id');
                if ($parentId) {
                    $parentId = (int) $parentId;
                    break;
                }
            }
        }

        $payload = [
            'name' => $spec['name'],
            'title' => $spec['title'],
            'guard' => $spec['guard'],
            'condition' => '',
            'status' => 1,
            'note' => $spec['note'] ?? '',
            'title_i18n' => $spec['title_i18n'] ?? null,
        ];

        // ⚠️ 排序值只在插件声明时进载荷 —— 没声明就不带这一列：载荷里多一个 sort 就会让「内容一致」判定恒为不一致 → 每次 sync 都空转写库。
        if (($spec['sort'] ?? null) !== null) {
            $payload['sort'] = (int) $spec['sort'];
        }

        // ⚠️ 菜单字段只有后台规则表有 —— 前台规则表只有能力规则（无 is_menu / is_expand / menu_* 列）
        if ($model === AdminRule::class) {
            $payload['is_menu'] = $spec['is_menu'];
            $payload['menu_icon'] = $spec['menu_icon'];
            $payload['menu_route'] = $spec['menu_route'];
            $payload['menu_url'] = $spec['menu_url'];

            // ⚠️ `is_expand` 只在插件显式声明 `expand` 时才写 —— 没声明就不碰这一列；且只对顶级菜单有效（$parentId === 0）。
            if ($parentId === 0 && array_key_exists('is_expand', $spec) && $spec['is_expand'] !== null) {
                $payload['is_expand'] = (int) $spec['is_expand'];
            }
        }

        // ⚠️ 写入统一走 {@see RuleWriter}（框架 / 插件共用一份写入实现）；`compare=true` → 内容没变就不写。
        $result = app(RuleWriter::class)->upsert($model, $payload, $parentId, true);

        $stats[$result['status'] === 'unchanged' ? 'unchanged' : 'written']++;
    }

    /**
     * 归一化 addon Config 里的 `title_i18n`（接受数组或 JSON 字符串两种写法）。
     *
     * @return array<string,string>|null
     */
    protected function normalizeTitleI18n(mixed $raw): ?array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        if (! is_array($raw) || $raw === []) {
            return null;
        }

        $out = [];
        foreach ($raw as $locale => $text) {
            if (! is_string($locale) || $locale === '') {
                continue;
            }
            if (! is_string($text) || $text === '') {
                continue;
            }
            $out[$locale] = $text;
        }

        return $out !== [] ? $out : null;
    }
}
