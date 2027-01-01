<?php

namespace App\Common\Support\Rbac;

use App\Common\Models\Admin;
use App\Common\Models\AdminRole;
use App\Common\Models\AdminRoleAssign;
use App\Common\Models\User;
use App\Common\Models\UserGroup;
use App\Common\Support\Area\AreaRegistry;
use App\Common\Support\Env\InstallState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use LinkAdmin\AddonEngine\Service\Deny;

/**
 * LinkAdmin 自研 RBAC 核心引擎 —— 自研 `check()` 算法；授权链路 = **主体 → 授权单元 → 授权规则**，分后台 / 前台两个域（见 {@see RbacDomain}）；⚠️ `rules` 列只有两种形态（`*` / 规则 ID，见 {@see GrantSet}）；后台角色有效授权 = 自身 ∩ 上级角色（上级即**权限上限**），前台用户组无上级。
 */
class RbacEngine
{
    /**
     * 授权判定缓存 TTL（秒）—— 出厂 300 秒，见 `config/app.php` 的 `cache_ttl.rbac`；⚠️ 只是兜底：改用户组授权 / 用户换组 / 改规则行都有写时失效（版本号 bump / 按主体清）。
     */
    public function cacheTtl(): int
    {
        return (int) config('app.cache_ttl.rbac', 300);
    }

    public const CACHE_PREFIX = 'rbac:user:';

    /**
     * 「启用规则名集合」的缓存 key（TTL = `app.cache_ttl.rbac`）—— **后台域**；⚠️ 权威值在本仓（Common/Support/Rbac）。
     */
    public const ENABLED_RULES_CACHE_KEY = 'admin-perm:enabled-rules:v1';

    /** 「启用规则名集合」的缓存 key —— **前台域**。 */
    public const USER_ENABLED_RULES_CACHE_KEY = 'user-perm:enabled-rules:v1';

    /**
     * 请求级 memo：`{subjectId}:{domain}` → 有效授权集合。
     *
     * @var array<string, GrantSet>
     */
    protected array $grantMemo = [];

    /**
     * 请求级 memo：`{subjectId}:{guard}` → rule name 列表。
     *
     * @var array<string, array<int, string>>
     */
    protected array $memo = [];

    /**
     * 请求级 memo：`{domain}:{role id}` → 角色模型；上限递归（`effectiveGrants`）会重复取同一行 → 避免 N+1。
     *
     * @var array<string, mixed>
     */
    protected array $roleMemo = [];

    /**
     * 请求级 memo：全部后台角色（id → 模型）；⚠️ 角色表很小 → 一次读；上级角色链（{@see allRoles()}）也靠它不再查库。
     *
     * @var \Illuminate\Support\Collection<int, mixed>|null
     */
    protected ?Collection $allRolesMemo = null;

    /**
     * 请求级 memo：能进后台的角色 id 列表（{@see adminCapableRoleIds()}）。
     *
     * @var array<int,int>|null
     */
    protected ?array $adminCapableRoleIdsMemo = null;

    /**
     * 请求级 memo：能进后台的管理员数（{@see countAdmins()}）。
     *
     * @var int|null
     */
    protected ?int $countAdminsMemo = null;

    /**
     * 请求级 memo：管理员 → 角色 id 列表（键 = 这批管理员 id 的集合）。
     *
     * @var array<string, array<int, array<int,int>>>
     */
    protected array $adminRoleLinksMemo = [];

    /**
     * 请求级 memo：已存在规则名里的**通配 pattern** 列表（键 = `{域}:{端}`）。
     *
     * @var array<string, array<int,string>>
     */
    protected array $wildcardRuleNamesMemo = [];

    /**
     * 请求级 memo：`{domain}:{rule id}` → 端（规则表的 `guard`）。
     *
     * @var array<string, string>
     */
    protected array $ruleGuardMemo = [];

    /**
     * 请求级 memo：`{域}:{端}` → 库里已存在的规则名集合（`name => true`）；⚠️ 加这层是因为 web / api 端的规则闸每个请求都要调 `existingRules()` → 请求内重复读同一份共享缓存；请求级 ≠ 进程级（本引擎是容器单例，每请求重建）。
     *
     * @var array<string, array<string, true>>
     */
    protected array $existingRulesMemo = [];

    /**
     * 请求级 memo：`{域}:{端}` → 已存在规则名的**列表**（`array_keys` 不再每次重算）。
     *
     * @var array<string, array<int, string>>
     */
    protected array $existingRuleNamesMemo = [];

    /**
     * 请求级 memo：缓存版本号；⚠️ 加这层是因为版本号进每一个缓存 key ⇒ 每次算 key 都要读一次共享缓存；跨进程 bump 后本请求仍用旧版本号 → 权限变更对「变更前已在处理中的请求」有最多一个请求的延迟（一致性换性能）。
     */
    protected ?int $cacheVersionMemo = null;

    /**
     * 主入口：检查主体是否有指定 permission。
     *
     * @param  string|array  $name  规则名 / 列表 / 逗号串
     * @param  int  $subjectId  主体 id（后台 = `sys_admin.id`；前台 = `sys_user.id`）
     * @param  string  $guard  **端**（`admin` / `web` / `api` / 插件端如 `staff`）—— 域由端注册表推导
     * @param  string  $relation  'or' / 'and'
     */
    public function check(string|array $name, int $subjectId, string $guard, string $relation = 'or'): bool
    {
        $targets = is_string($name) ? explode(',', $name) : $name;
        $targets = array_values(array_filter(array_map('trim', $targets), fn ($v) => $v !== ''));
        if ($targets === []) {
            return false;
        }

        // ⚠️ **遮罩优先于超管直通** —— 被遮罩的权限**任何角色都拿不到**（含 rules='*' 的超管）。
        $denied = [];
        foreach ($targets as $t) {
            if ($this->isDeniedPermission($t)) {
                $denied[$t] = true;
            }
        }

        if ($relation === 'and' && $denied !== []) {
            return false;   // AND 里有一项永远拿不到 → 整体不成立
        }

        if ($denied !== []) {
            $targets = array_values(array_filter(
                $targets,
                fn (string $t): bool => ! isset($denied[$t]),
            ));
            if ($targets === []) {
                return false;
            }
        }

        $ruleNames = $this->getRuleNames($subjectId, $guard);
        if (in_array('*', $ruleNames, true)) {
            return true;
        }

        if ($relation === 'and') {
            foreach ($targets as $t) {
                if (! $this->anyMatch($t, $ruleNames)) {
                    return false;
                }
            }

            return true;
        }
        foreach ($targets as $t) {
            if ($this->anyMatch($t, $ruleNames)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 主体在指定 guard 下持有的有效 rule name 列表（评估过 condition）；含 `'*'` = 该主体持有**本域全量** → 全部规则放行。
     *
     * @return array<int, string>
     */
    public function getRuleNames(int $subjectId, string $guard): array
    {
        $memoKey = $subjectId.':'.$guard;
        if (isset($this->memo[$memoKey])) {
            return $this->memo[$memoKey];
        }

        $cacheKey = $this->userCacheKey($subjectId, $guard);
        try {
            $names = Cache::remember($cacheKey, $this->cacheTtl(), fn () => $this->computeRuleNames($subjectId, $guard));
        } catch (\Throwable $e) {
            // cache 不可用（CI / fresh install）— 实时算
            $names = $this->computeRuleNames($subjectId, $guard);
        }

        $this->memo[$memoKey] = $names;

        return $names;
    }

    /** 与 `getRuleNames` 类似，Collection 形式（OperationLogService 等复用）。 */
    public function getUserPermissions(int $subjectId, string $guard): Collection
    {
        return collect($this->getRuleNames($subjectId, $guard));
    }

    // ── 授权单元（GrantSet）—— 主体 → 有效授权 ──

    /**
     * 主体持有的**有效授权**（该域所有启用授权单元的有效集之并）；⚠️ 这是权限判定的唯一来源 —— 不再有任何 uid 直通。
     */
    public function subjectGrants(int $subjectId, string $guard): GrantSet
    {
        // ⚠️ 域由「端」决定（端注册表）—— 同一个域里可以有多个端（端 `admin` 与端 `staff` 的规则同在 `sys_admin_rule`）。
        $domain = RbacDomain::forEnd($guard);
        $memoKey = $subjectId.':'.$domain->key;
        if (isset($this->grantMemo[$memoKey])) {
            return $this->grantMemo[$memoKey];
        }

        $cacheKey = self::CACHE_PREFIX.$this->cacheVersion().':'.$subjectId.':grants:'.$domain->key;
        try {
            $grants = Cache::remember($cacheKey, $this->cacheTtl(), fn () => $this->computeSubjectGrants($subjectId, $domain));
        } catch (\Throwable $e) {
            $grants = $this->computeSubjectGrants($subjectId, $domain);
        }

        $this->grantMemo[$memoKey] = $grants;

        return $grants;
    }

    /** 后台域的**管理员**有效授权。 */
    public function adminGrants(int $adminId): GrantSet
    {
        return $this->subjectGrants($adminId, RbacDomain::ADMIN);
    }

    /**
     * **批量**取多个管理员的有效授权（后台域）；⚠️ 逐个 {@see subjectGrants()} 每个管理员一次 join → 列表页每行一次；这里一次读角色表 + 一次读中间表，剩下的全是内存里的集合运算（结果与逐个算同口径）。
     *
     * @param  array<int,int>  $adminIds
     * @return array<int,GrantSet>  管理员 id → 有效授权（没有启用角色的管理员不入表）
     */
    protected function adminGrantsBatch(array $adminIds): array
    {
        $domain = RbacDomain::admin();
        $out = [];
        $pending = [];

        foreach (array_unique(array_map('intval', $adminIds)) as $id) {
            if ($id <= 0) {
                continue;
            }
            $memoKey = $id.':'.$domain->key;
            if (isset($this->grantMemo[$memoKey])) {
                $out[$id] = $this->grantMemo[$memoKey];

                continue;
            }
            $pending[] = $id;
        }

        if ($pending === []) {
            return $out;
        }

        // ① 一次读完全部角色（**含停用** —— 上级链要判「停用 → 不限制」，见 resolveParentRole）
        $roles = $this->allRoles();
        // ② 一次读完这些管理员的直接角色
        $links = $this->adminRoleLinks($pending);

        foreach ($pending as $id) {
            $grants = new GrantSet;

            foreach ($links[(int) $id] ?? [] as $roleId) {
                $role = $roles->get((int) $roleId);
                // ⚠️ 停用的角色不持有授权（与 {@see subjectRoles()} 同口径）
                if (! $role || ! $role->status) {
                    continue;
                }
                $grants = $grants->union($this->effectiveGrantsOf($role, [], $domain));
            }

            $this->grantMemo[$id.':'.$domain->key] = $grants;
            $out[$id] = $grants;
        }

        return $out;
    }

    /**
     * **批量**判「哪些管理员是全权管理员」（有效授权含 `*`）；⚠️ 判据与 {@see \App\Common\Models\Admin::isSuperAdmin()} 同一口径，只是把逐行 N+1 的授权计算合并成一次。
     *
     * @param  array<int,int>  $adminIds
     * @return array<int,bool>  管理员 id → 是否全权
     */
    public function superAdminIds(array $adminIds): array
    {
        $out = [];

        foreach ($this->adminGrantsBatch($adminIds) as $id => $grants) {
            $out[$id] = $grants->isUniversal();
        }

        return $out;
    }

    /**
     * 已存在规则名里的**通配 pattern**（`*` 或以 `.*` 结尾）—— 请求级 memo；⚠️ 规则闸只需要这一小撮 —— 「逐字相同」那部分用哈希表（{@see existingRules()}）就能 O(1) 判掉，真正要遍历的只有通配 pattern（个位数）。
     *
     * @return array<int,string>
     */
    public function wildcardRuleNames(?RbacDomain $domain = null, ?string $guard = null): array
    {
        $domain ??= RbacDomain::admin();
        $memoKey = $domain->key.':'.($guard ?? '');

        if (! isset($this->wildcardRuleNamesMemo[$memoKey])) {
            $out = [];

            foreach ($this->existingRuleNames($domain, $guard) as $rule) {
                $rule = (string) $rule;

                if ($rule === '*' || str_ends_with($rule, '.*')) {
                    $out[] = $rule;
                }
            }

            $this->wildcardRuleNamesMemo[$memoKey] = $out;
        }

        return $this->wildcardRuleNamesMemo[$memoKey];
    }

    /**
     * 全部**后台角色**（id → 模型）—— 请求级 memo；⚠️ 含停用角色 —— 上级角色链要判「上级停用 → 不限制」；角色表很小 → 一次读，之后全是内存运算。
     */
    public function allRoles(): Collection
    {
        if (! isset($this->allRolesMemo)) {
            $roles = AdminRole::query()->orderBy('sort')->orderBy('id')->get()->keyBy('id');
            $this->allRolesMemo = $roles;

            // 塞进角色 memo → 上级角色链（findRole）不再查库
            $domainKey = RbacDomain::ADMIN;
            foreach ($roles as $rid => $role) {
                $this->roleMemo[$domainKey.':'.$rid] = $role;
            }
        }

        return $this->allRolesMemo;
    }

    /**
     * 一批管理员的**角色分配**（admin_id → role_id 列表）—— 请求级 memo；⚠️ 键 = 这批 id 的集合 —— 同一批人再算一次（列表页同时算「角色映射」和「是不是全权」）不再查库。
     *
     * @param  array<int,int>  $adminIds
     * @return array<int, array<int,int>>  admin_id → role_id 列表
     */
    public function adminRoleLinks(array $adminIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $adminIds))));
        sort($ids);
        $key = 'links:'.sha1(implode(',', $ids));

        if (! isset($this->adminRoleLinksMemo[$key])) {
            $map = [];

            if ($ids !== []) {
                $rows = AdminRoleAssign::query()
                    ->whereIn('admin_id', $ids)
                    ->get(['admin_id', 'role_id']);

                foreach ($rows as $row) {
                    $map[(int) $row->admin_id][] = (int) $row->role_id;
                }
            }

            $this->adminRoleLinksMemo[$key] = $map;
        }

        return $this->adminRoleLinksMemo[$key];
    }

    /**
     * 某授权单元的**有效**授权 —— 后台角色 = 自身授权 ∩ 上级角色的有效集（上级即**权限上限**）；前台用户组**没有上级** → 自身授权。
     *
     * @param  AdminRole|UserGroup|int  $role  授权单元模型或 id
     */
    public function effectiveRoleGrants(AdminRole|UserGroup|int $role, ?RbacDomain $domain = null): GrantSet
    {
        // ⚠️ 域**按模型类型**推（传 UserGroup 却按 admin 域跑 → resolveParentRole 的类型声明不匹配 → TypeError）
        $domain ??= ($role instanceof UserGroup ? RbacDomain::user() : RbacDomain::admin());
        $model = $role instanceof AdminRole || $role instanceof UserGroup
            ? $role
            : $this->findRole((int) $role, $domain);

        if (! $model) {
            return new GrantSet;
        }

        return $this->effectiveGrantsOf($model, [], $domain);
    }

    /**
     * 授权单元自身的有效授权（递归版）。
     *
     * @param  array<int, true>  $chain  当前正在遍历的**祖先链**（防 `parent_id` 环）
     */
    protected function effectiveGrantsOf(AdminRole|UserGroup $role, array $chain, RbacDomain $domain): GrantSet
    {
        $own = GrantSet::parse((string) $role->rules);

        // 前台用户组没有上级概念 → 直接返回自身授权
        if ($domain->key !== RbacDomain::ADMIN) {
            return $own;
        }

        if (isset($chain[$role->id])) {
            return new GrantSet;                 // 环 → 收窄成空（fail closed）
        }
        $chain[$role->id] = true;

        $parent = $this->resolveParentRole($role, $domain);
        if (! $parent) {
            return $own;                        // 无上级 / 上级不存在 / 已停用 → 不限制
        }

        $parentEffective = $this->effectiveGrantsOf($parent, $chain, $domain);
        if ($parentEffective->isEmpty()) {
            return new GrantSet;                 // 上级没有任何权限 → 下级也没有
        }

        return $own->intersect($parentEffective);
    }

    /** 取上级角色；上级角色不存在 / 已停用 → 返回 `null`（= 不限制）。 */
    protected function resolveParentRole(AdminRole $role, RbacDomain $domain): ?AdminRole
    {
        $parentId = (int) $role->parent_id;
        if ($parentId <= 0) {
            return null;
        }

        $parent = $this->findRole($parentId, $domain);
        if (! $parent) {
            return null;
        }
        if (! $parent->status) {
            return null;
        }

        return $parent;
    }

    /** 授权单元自身的授权（不含上级收窄）。 */
    public function roleGrants(AdminRole|UserGroup|int $role, ?RbacDomain $domain = null): GrantSet
    {
        $domain ??= ($role instanceof UserGroup ? RbacDomain::user() : RbacDomain::admin());
        $model = $role instanceof AdminRole || $role instanceof UserGroup
            ? $role
            : $this->findRole((int) $role, $domain);

        return $model ? GrantSet::parse((string) $model->rules) : new GrantSet;
    }

    // ── 启用规则名集合（fail-open 判据） ──

    /**
     * 库里**存在**的规则名集合（`name => true`）；TTL 缓存，**按端分桶**（`$guard = null` = 整域）；⚠️ 不看 `status` —— 权限判定只看「规则在不在表里 + 角色有没有授权」；同一张规则表里躺着多个端的规则 → 只拉本端。
     *
     * @param  RbacDomain|null  $domain  缺省 = 后台域
     * @param  string|null  $guard  端（`admin` / `web` / `api` / 插件自定义端）；null = 整域
     * @return array<string, true>
     */
    public function existingRules(?RbacDomain $domain = null, ?string $guard = null): array
    {
        $domain ??= RbacDomain::admin();
        $memoKey = $domain->key.':'.($guard ?? '');

        // ⚠️ 请求级 memo —— 共享缓存那层是跨进程的，这层是请求内的。
        if (isset($this->existingRulesMemo[$memoKey])) {
            return $this->existingRulesMemo[$memoKey];
        }

        try {
            $rules = Cache::remember(
                $this->existingRulesCacheKey($domain, $guard),
                $this->cacheTtl(),
                fn () => $this->queryExistingRules($domain, $guard)
            );
        } catch (\Throwable $e) {
            // cache 不可用 → 实时查（CI / fresh install）
            $rules = $this->queryExistingRules($domain, $guard);
        }

        $this->existingRulesMemo[$memoKey] = $rules;

        return $rules;
    }

    /**
     * 已存在规则名**列表**（给前端用 —— 判断「这条规则在库里存不存在」）。
     *
     * @param  string|null  $guard  端；null = 整域
     * @return array<int, string>
     */
    public function existingRuleNames(?RbacDomain $domain = null, ?string $guard = null): array
    {
        $domain ??= RbacDomain::admin();
        $memoKey = $domain->key.':'.($guard ?? '');

        // ⚠️ 请求级 memo —— `array_keys()` 每次都重建一份数组，白算。
        return $this->existingRuleNamesMemo[$memoKey] ??= array_keys($this->existingRules($domain, $guard));
    }

    /**
     * 这条规则在库里**存在**吗？（fail-open 判据）；⚠️ 按端分桶判 —— 规则名首段就是端、规则表按 `guard` 分端 → 只在本端集合里找；首段认不出已注册的端 → 退回整域判定。
     */
    public function ruleExists(string $name, ?RbacDomain $domain = null): bool
    {
        if ($name === '') {
            return false;
        }

        $guard = AreaRegistry::areaByRouteName($name);

        if ($guard === null) {
            return isset($this->existingRules($domain)[$name]);
        }

        $domain ??= RbacDomain::forEnd($guard);

        return isset($this->existingRules($domain, $guard)[$name]);
    }

    /**
     * 「已存在规则名集合」的缓存 key —— **域 + 端**两级分桶；⚠️ 端分桶后 key 变多 → 失效时必须**连同各端的一起清**（见 `forgetEnabledRulesCache()`）。
     */
    protected function existingRulesCacheKey(RbacDomain $domain, ?string $guard): string
    {
        $base = $domain->key === RbacDomain::ADMIN
            ? self::ENABLED_RULES_CACHE_KEY
            : self::USER_ENABLED_RULES_CACHE_KEY;

        return ($guard === null || $guard === '') ? $base : $base.':'.$guard;
    }

    /**
     * 查「已存在」的规则名集合；⚠️ `$guard` 非空 → 下推到 SQL 的 `guard` 列；user 域（web / api 端）查不到 ⇒ 返空（fail-open），不抛 —— 规则表还不存在 / 连不上库，都意味着「此刻没有任何规则可判」；只对 user 域放行，admin 域照旧抛（后台端是 fail-closed，见 {@see \App\Admin\Services\AdminPermissionService::missingRuleDenied()}）。
     */
    protected function queryExistingRules(RbacDomain $domain, ?string $guard): array
    {
        $model = $domain->ruleModel;
        $query = $model::query();

        if ($guard !== null && $guard !== '') {
            $query->where('guard', $guard);
        }

        try {
            return $query->pluck('name')->flip()->all();
        } catch (\Throwable $e) {
            // ⚠️ 只在「user 域」+「系统还没装完」+「表确实读不到」三者同时成立时才降级放行；admin 域或已装完 ⇒ 照旧抛（库故障是真故障，绝不静默放行）。
            if ($domain->key !== RbacDomain::USER
                || InstallState::installed()
                || ! $this->isRulesUnreadable($e)) {
                throw $e;
            }

            Log::debug('[rbac] 规则表读不到（安装向导期）→ 本次按「无规则」放行：'.$e->getMessage());

            return [];
        }
    }

    /**
     * 异常是否只是「规则表读不到」（安装向导期 / 库未就绪）；⚠️ 判据 = 表不存在 + 连不上库两类，不是任意异常 —— 真故障（schema 漂移 / SQL 语法错）必须照旧抛出去，否则会静默变成「放行」；判据只看消息文本，不看 `getCode()`（`QueryException` 的 code 恒为 `0`）。
     */
    protected function isRulesUnreadable(\Throwable $e): bool
    {
        $msg = strtolower($e->getMessage());

        // 表不存在（库已连上、但表还没迁移）
        if (str_contains($msg, "doesn't exist")
            || str_contains($msg, 'base table or view not found')
            || str_contains($msg, 'no such table')
            || str_contains($msg, 'undefined table')) {
            return true;
        }

        // 连不上库（安装向导期：.env 还没有 ⇒ 连不上）
        return str_contains($msg, 'access denied')
            || str_contains($msg, 'connection refused')
            || str_contains($msg, 'could not connect')
            || str_contains($msg, 'no such host')
            || str_contains($msg, 'timed out')
            || str_contains($msg, 'connection reset')
            || str_contains($msg, 'lost connection');
    }

    /**
     * 清「启用规则名集合」的全部缓存（整域 + 每个已注册端各一份）；⚠️ 端分桶后 key 变多，只清整域那两份会漏掉端分桶的副本 → 新规则要等一个 TTL 才出现。
     */
    public function forgetEnabledRulesCache(): void
    {
        try {
            Cache::forget(self::ENABLED_RULES_CACHE_KEY);
            Cache::forget(self::USER_ENABLED_RULES_CACHE_KEY);

            foreach (array_keys(AreaRegistry::all()) as $guard) {
                $domain = RbacDomain::forEnd((string) $guard);
                Cache::forget($this->existingRulesCacheKey($domain, (string) $guard));
            }
        } catch (\Throwable $e) {
            // Cache 不可用 — 忽略
        }

        // ⚠️ **请求内的副本也要清** —— 否则规则改了，本请求内仍读到旧集合（静默失效）。
        $this->existingRulesMemo = [];
        $this->existingRuleNamesMemo = [];
    }

    // ── 后台管理员判定（判定源 = RBAC 角色表） ──

    /**
     * 是否**后台全权** —— 有效授权含 `*`（本域全量）；⚠️ 这一级 = 「管理员」角色：**后台端全部规则放行**，前端按钮全显示。
     */
    public function hasAdminScope(int $adminId): bool
    {
        $grants = $this->subjectGrants($adminId, RbacDomain::ADMIN);

        return $grants->isUniversal();
    }

    /**
     * 是否**能进后台** —— 有效授权里至少有一条 admin 端权限；⚠️ 分级：`*` → 后台全权（按钮全放行）；只有部分 admin 权限 → 能进后台但按钮受控；一条都没有 → 进不了后台。
     */
    public function hasAnyAdminPermission(int $adminId): bool
    {
        $grants = $this->subjectGrants($adminId, RbacDomain::ADMIN);
        if ($grants->isUniversal()) {
            return true;
        }

        $ids = $grants->ruleIds();
        if ($ids === []) {
            return false;
        }

        // ⚠️ **判据 = 持有 `guard='admin'` 的规则** —— 「能进后台」= 持有**后台端**的权限；端与域正交后 `sys_admin_rule` 里可能同时躺着多个端的规则，但**只有 admin 端**算数：自定义端（首段 `staff`）的管理员进的是**自己那一端**。
        foreach ($this->ruleGuards($ids, RbacDomain::admin()) as $guard) {
            if ($guard === 'admin') {
                return true;
            }
        }

        return false;
    }

    /**
     * 是否后台管理员 —— **能进后台**的口径（`hasAnyAdminPermission` 的别名）；⚠️ 不再有 uid 直通 —— 管理员身份只由角色决定；缓存只有 `subjectGrants()` 那一层。
     */
    public function hasAdminRole(int $adminId): bool
    {
        return $this->hasAnyAdminPermission($adminId);
    }

    /**
     * 是否后台管理员 —— 与 {@see self::hasAdminRole()} 同一口径（原先多绕一层 `:admin-role` 缓存，现已并掉）；给「保存前/删除前」这类判据用。
     */
    public function hasAdminRoleFresh(int $adminId): bool
    {
        return $this->hasAnyAdminPermission($adminId);
    }

    /**
     * 管理员角色的**管理员 id**（持有 `admin` 角色的第一个）；⚠️ 「管理员是谁」不写死在配置里（取代 `config('admin.permission.super_admin_id')`），而是「谁挂着管理员角色」。
     *
     * @return int 找不到返回 0
     */
    public function superAdminId(): int
    {
        $roleId = (int) AdminRole::query()
            ->where('alias', AdminRole::ADMIN_ROLE)
            ->value('id');

        if ($roleId <= 0) {
            return 0;
        }

        return (int) AdminRoleAssign::query()
            ->where('role_id', $roleId)
            ->orderBy('admin_id')
            ->value('admin_id');
    }

    /**
     * 能进后台的**管理员 id** 列表（持有 admin 端权限的角色）。
     *
     * @return array<int,int>
     */
    public function adminIds(): array
    {
        $roleIds = $this->adminCapableRoleIds();
        if ($roleIds === []) {
            return [];
        }

        return AdminRoleAssign::query()
            ->whereIn('role_id', $roleIds)
            ->distinct()
            ->pluck('admin_id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * 持有 admin 端权限的**角色** id 列表（角色自身启用 + 有效授权覆盖 admin 端）。
     *
     * @return array<int, int>
     */
    public function adminCapableRoleIds(): array
    {
        // ⚠️ 请求级 memo —— 仪表盘一次要数几次管理员 ⇒ 这个方法被调多次 → 每次都重走一遍角色树。
        if ($this->adminCapableRoleIdsMemo !== null) {
            return $this->adminCapableRoleIdsMemo;
        }

        $out = [];
        $domain = RbacDomain::admin();
        $roles = $this->allEnabledRoles($domain);

        // ⚠️ 先把所有角色用到的规则 id 合成一批 —— 原来每个角色各调一次 ruleGuards() → 每角色 1 条 SQL；合成一批后一次查回 (id, guard)，后面全是内存查。
        $allRuleIds = [];
        $grantsByRole = [];

        foreach ($roles as $role) {
            $grants = $this->effectiveGrantsOf($role, [], $domain);
            $grantsByRole[(int) $role->id] = $grants;

            if ($grants->isUniversal()) {
                continue;
            }
            foreach ($grants->ruleIds() as $rid) {
                $allRuleIds[$rid] = true;
            }
        }

        $guards = $this->ruleGuards(array_keys($allRuleIds), $domain);

        foreach ($roles as $role) {
            $grants = $grantsByRole[(int) $role->id];

            if ($grants->isUniversal()) {
                $out[] = (int) $role->id;

                continue;
            }
            $ids = $grants->ruleIds();
            if ($ids === []) {
                continue;
            }
            foreach ($ids as $rid) {
                if (($guards[$rid] ?? '') === 'admin') {
                    $out[] = (int) $role->id;

                    break;
                }
            }
        }

        return $this->adminCapableRoleIdsMemo = $out;
    }

    /**
     * 能进后台的**管理员所绑定的用户** id 列表（**前台用户** id 空间）；⚠️ 两套 id 空间独立（`sys_admin.id` ≠ `sys_user.id`）—— 「派单候选 = 持有 admin 角色的用户」要的是**用户 id**，拿管理员 id 查 `sys_user` 会取到**错的人**。
     *
     * @return array<int,int>
     */
    public function adminUserIds(): array
    {
        $adminIds = $this->adminIds();
        if ($adminIds === []) {
            return [];
        }

        return Admin::query()
            ->whereIn('id', $adminIds)
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->map(fn ($v) => (int) $v)
            ->all();
    }

    /**
     * 超级管理员所绑定的**用户** id（= 前台用户 id 空间）；⚠️ 同 {@see adminUserIds()} —— **用户 id 空间**，不是管理员 id。
     *
     * @return int 找不到 / 没绑定 → 0
     */
    public function superAdminUserId(): int
    {
        $adminId = $this->superAdminId();
        if ($adminId <= 0) {
            return 0;
        }

        return (int) (Admin::query()->where('id', $adminId)->value('user_id') ?? 0);
    }

    /**
     * 能进后台的管理员数（角色启用中）；⚠️ 与 {@see adminIds()} 同口径。
     */
    public function countAdmins(): int
    {
        // ⚠️ 请求级 memo —— 仪表盘一次要数两次管理员（卡片 + 待办）→ 原来每次都重查一次 `count(distinct admin_id)`。
        if (isset($this->countAdminsMemo)) {
            return $this->countAdminsMemo;
        }

        $roleIds = $this->adminCapableRoleIds();
        if ($roleIds === []) {
            return $this->countAdminsMemo = 0;
        }

        return $this->countAdminsMemo = (int) AdminRoleAssign::query()
            ->whereIn('role_id', $roleIds)
            ->distinct()
            ->count('admin_id');
    }

    // ── 通配匹配与条件表达式 ──

    /**
     * 通配匹配：`admin.*` 匹配 `admin.user.create`；`*` 匹配一切；注意：本方法只判「pattern 是否能 match target」，精确等值请用 `===`。
     */
    public function matchRule(string $pattern, string $target): bool
    {
        if ($pattern === '*') {
            return true;
        }
        if (str_ends_with($pattern, '.*')) {
            $prefix = substr($pattern, 0, -2);

            return str_starts_with($target, $prefix.'.');
        }

        return false;
    }

    /**
     * LinkAdmin 自研风格 condition 表达式：`{field}>5 and {level}>=3 || {vip}=1`；用 `version_compare` 不用 eval（无注入风险；只支持数字 / 版本比较）。空 condition 永真。
     */
    public function evaluateCondition(string $condition, Model $subject): bool
    {
        $condition = trim($condition);
        if ($condition === '') {
            return true;
        }

        $parts = preg_split('/\s*(\&\&|\|\|)\s*/', $condition, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false || $parts === []) {
            return true;
        }

        $clauses = [];
        $operators = [];
        for ($i = 0, $n = count($parts); $i < $n; $i += 2) {
            $clauses[] = trim($parts[$i]);
            if (isset($parts[$i + 1])) {
                $operators[] = $parts[$i + 1];
            }
        }

        $result = null;
        foreach ($clauses as $i => $clause) {
            $clauseResult = $this->evalSingleClause($clause, $subject);
            if ($i === 0) {
                $result = $clauseResult;

                continue;
            }
            $op = $operators[$i - 1];
            $result = ($op === '&&') ? ($result && $clauseResult) : ($result || $clauseResult);
        }

        return (bool) $result;
    }

    // ── 内部 ──

    /** 主体有效授权的实时计算（该域所有启用授权单元的有效集之并）。 */
    protected function computeSubjectGrants(int $subjectId, RbacDomain $domain): GrantSet
    {
        $grants = new GrantSet;

        foreach ($this->subjectRoles($subjectId, $domain) as $role) {
            $grants = $grants->union($this->effectiveGrantsOf($role, [], $domain));
        }

        return $grants;
    }

    /**
     * 主体持有的**授权单元**（启用的）；后台域：经 `sys_admin_role_assign` 中间表（多对多）；前台域：`sys_user.group_id`（**一个用户只挂一个组**）。
     *
     * @return Collection<int, AdminRole|UserGroup>
     */
    public function subjectRoles(int $subjectId, RbacDomain $domain): Collection
    {
        if ($domain->key === RbacDomain::USER) {
            $groupId = (int) User::query()->where('id', $subjectId)->value('group_id');
            if ($groupId <= 0) {
                return collect();
            }

            $group = UserGroup::query()->where('id', $groupId)->where('status', 1)->first();

            return $group ? collect([$group]) : collect();
        }

        return AdminRole::query()
            ->join(AdminRoleAssign::tableName().' as rr', 'rr.role_id', '=', AdminRole::tableName().'.id')
            ->where('rr.admin_id', $subjectId)
            ->where(AdminRole::tableName().'.status', 1)
            ->select(AdminRole::tableName().'.*')
            ->get();
    }

    /** 全部启用的授权单元（后台统计 / 管理员判定用）。 */
    protected function allEnabledRoles(RbacDomain $domain): Collection
    {
        // ⚠️ **后台域走请求级 memo**（2026-12-27 性能整改）—— 角色表很小 → 一次读；后面「角色树遍历 / 上级链 / 规则 guard」全是内存运算。
        if ($domain->key === RbacDomain::ADMIN) {
            return $this->allRoles()
                ->filter(fn ($r) => (bool) $r->status)
                ->values();
        }

        $model = $domain->roleModel;

        return $model::query()->where('status', 1)->get();
    }

    protected function computeRuleNames(int $subjectId, string $guard): array
    {
        $domain = RbacDomain::forEnd($guard);
        $grants = $this->subjectGrants($subjectId, $guard);

        // 本域全量（`*`）—— 与端无关
        if ($grants->isUniversal()) {
            return ['*'];
        }

        $allRuleIds = $grants->ruleIds();
        if ($allRuleIds === []) {
            return [];
        }

        $ruleModel = $domain->ruleModel;
        $rules = $ruleModel::query()
            ->whereIn('id', $allRuleIds)
            // ⚠️ 按端过滤下推到 SQL —— 规则表的 `guard` 列就是规则所属的端（唯一键 `(name, guard)`）→ 各端只拖自己的行。
            ->where('guard', $guard)
            // ⚠️ 不看 `status` —— 授权判定只有两条：规则在表里 + 角色/用户组授了它。
            ->get(['id', 'name', 'condition']);

        // ⚠️ 按端过滤（规则名首段 = 端）—— 鉴权只认本端的规则：admin 端只看 `admin.*`，staff 端只看 `staff.*`。
        $rules = $rules->filter(fn ($r): bool => str_starts_with((string) $r->name, $guard.'.'));

        // ⚠️ 主体惰性取 —— 只有真的存在带 `condition` 的规则才查这一行（框架写入路径恒为空串 ⇒ 通常零查询）。
        $subject = $rules->contains(fn ($r): bool => $r->condition !== '' && $r->condition !== null)
            ? $domain->subjectModel::query()->find($subjectId)
            : null;
        $validNames = [];
        foreach ($rules as $r) {
            if ($r->condition !== '' && $r->condition !== null) {
                if (! $subject || ! $this->evaluateCondition($r->condition, $subject)) {
                    continue;
                }
            }
            $validNames[] = $r->name;
        }

        // ⚠️ 遮罩的规则不进主体的权限集合（`getUserPermissions()` 等复用方也一致）
        $validNames = array_values(array_filter($validNames, fn (string $n): bool => ! $this->isDeniedPermission($n)));

        return array_values(array_unique($validNames));
    }

    /**
     * 该权限规则是否被**收回**（`Deny::permission($ruleName)`）；⚠️ 「收回权限」与「关掉功能」（`Mask`）是**两个语义**：收回权限 → 规则不进任何人的权限集合 → **非超管 403，超管仍能进**（路由还在）。
     */
    protected function isDeniedPermission(string $ruleName): bool
    {
        if ($ruleName === '' || $ruleName === '*') {
            return false;
        }

        try {
            return app(Deny::class)->isDenied($ruleName);
        } catch (\Throwable $e) {
            return false;   // 引擎包不可用 → 不收回（fail-open）
        }
    }

    /**
     * 规则 ID → 端（规则表的 `guard`）；⚠️ **必须在域内查** —— 两张规则表的 id 空间独立。
     *
     * @param  array<int, int>  $ids
     * @return array<int, string>
     */
    public function ruleGuards(array $ids, ?RbacDomain $domain = null): array
    {
        $domain ??= RbacDomain::admin();
        $ids = array_values(array_filter(array_map('intval', $ids), fn ($v) => $v > 0));
        if ($ids === []) {
            return [];
        }

        $prefix = $domain->key.':';
        // ⚠️ 只取没进 memo 的那些 —— memo 的键是「域:id」的字符串，拿 array_keys() 去 array_diff 会把字符串喂进 int 类型回调 → TypeError。
        $missing = array_values(array_filter(
            $ids,
            fn (int $id): bool => ! isset($this->ruleGuardMemo[$prefix.$id])
        ));
        if ($missing !== []) {
            $ruleModel = $domain->ruleModel;
            try {
                $rows = $ruleModel::query()
                    ->whereIn('id', $missing)
                    ->pluck('guard', 'id');

                foreach ($rows as $id => $guard) {
                    $this->ruleGuardMemo[$prefix.(int) $id] = (string) $guard;
                }

                // ⚠️ 查不到的行也要记进 memo —— 规则表里已没有的那一行（角色授权串里残留的旧 id）不补记 → 每次调用都多一条 SQL。
                foreach ($missing as $id) {
                    if (! isset($this->ruleGuardMemo[$prefix.$id])) {
                        $this->ruleGuardMemo[$prefix.$id] = '';
                    }
                }
            } catch (\Throwable $e) {
                // 查不到 → 当作「不属于任何端」（交集时不会被 scope 命中）
                foreach ($missing as $id) {
                    $this->ruleGuardMemo[$prefix.$id] = '';
                }
            }
        }

        $out = [];
        foreach ($ids as $id) {
            $out[$id] = $this->ruleGuardMemo[$prefix.$id] ?? '';
        }

        return $out;
    }

    /** 清缓存：null = 全部；int = 该主体 id。 */
    public function forgetCache(?int $subjectId = null): void
    {
        // 请求级 memo 也要一起清 —— 否则 forgetCache 之后本进程仍会读到旧值
        $this->memo = [];
        $this->grantMemo = [];
        $this->roleMemo = [];
        $this->ruleGuardMemo = [];
        $this->existingRulesMemo = [];
        $this->existingRuleNamesMemo = [];
        // ⚠️ 批量 / 角色分配 / 通配 pattern 这几层也要清 —— 否则「改了角色 → 同请求再读」会拿到改之前的角色表与角色分配。
        $this->allRolesMemo = null;
        $this->adminRoleLinksMemo = [];
        $this->adminCapableRoleIdsMemo = null;
        $this->countAdminsMemo = null;
        $this->wildcardRuleNamesMemo = [];

        try {
            if ($subjectId === null) {
                // ⚠️⚠️ 全量失效 = **版本号 +1**（版本号进 key → 旧 key 全部失效）。
                $this->bumpCacheVersion();
            } else {
                $prefix = self::CACHE_PREFIX.$this->cacheVersion().':'.$subjectId.':';
                Cache::forget($prefix.'admin');
                Cache::forget($prefix.'web');
                // ⚠️ **api guard 也要清** —— 开放 API 的授权闸已并入 RBAC（guard='api'）
                Cache::forget($prefix.'api');
                // 授权单元缓存（授权变更后必须同步失效）
                Cache::forget($prefix.'grants:'.RbacDomain::ADMIN);
                Cache::forget($prefix.'grants:'.RbacDomain::USER);
            }
        } catch (\Throwable $e) {
            // cache 不可用 — 忽略
        }
    }

    /**
     * 主体权限缓存的 key（带**版本号**）；版本号让「全量失效」变成 O(1)：改一个角色的 rules → 谁的权限都可能变
     */
    protected function userCacheKey(int $subjectId, string $guard): string
    {
        return self::CACHE_PREFIX.$this->cacheVersion().':'.$subjectId.':'.$guard;
    }

    /** 当前缓存版本号（不存在则初始化为 1）。 */
    public function cacheVersion(): int
    {
        // ⚠️ **请求级 memo** —— 版本号进每一个缓存 key（见属性注释）。
        if ($this->cacheVersionMemo !== null) {
            return $this->cacheVersionMemo;
        }

        try {
            $v = Cache::get(self::CACHE_PREFIX.'version');
            if ($v === null) {
                $v = 1;
                Cache::forever(self::CACHE_PREFIX.'version', $v);
            }

            return $this->cacheVersionMemo = (int) $v;
        } catch (\Throwable $e) {
            return 1;
        }
    }

    /** 缓存版本号 +1 → 所有已缓存的主体权限集一次性失效。 */
    protected function bumpCacheVersion(): void
    {
        try {
            $v = (int) (Cache::get(self::CACHE_PREFIX.'version') ?? 1);
            Cache::forever(self::CACHE_PREFIX.'version', $v + 1);
        } catch (\Throwable $e) {
            // cache 不可用 — 忽略
        }

        // ⚠️ 本进程的版本号 memo 也要清 —— 否则写侧之后，同一个请求里再算 key 仍用旧版本号 → 读到旧缓存 → 「改了不生效」（静默）。
        $this->cacheVersionMemo = null;
    }

    /** 按 id 取授权单元（请求级 memo —— 上限递归会重复取同一行）。 */
    protected function findRole(int $id, RbacDomain $domain): AdminRole|UserGroup|null
    {
        if ($id <= 0) {
            return null;
        }

        $key = $domain->key.':'.$id;
        if (! array_key_exists($key, $this->roleMemo)) {
            $model = $domain->roleModel;
            $this->roleMemo[$key] = $model::query()->find($id);
        }

        return $this->roleMemo[$key];
    }

    /** @param  array<int, string>  $ruleNames */
    protected function anyMatch(string $target, array $ruleNames): bool
    {
        foreach ($ruleNames as $r) {
            if ($r === $target) {
                return true;
            }
            if ($this->matchRule($r, $target)) {
                return true;
            }
        }

        return false;
    }

    protected function evalSingleClause(string $clause, Model $subject): bool
    {
        $clause = trim($clause);
        if ($clause === '') {
            return true;
        }

        // {field}opvalue 或 field>value
        if (! preg_match('/^(?:\{(\w+)\}|(\w+))\s*([<>=!]+)\s*(.+)$/', $clause, $m)) {
            return true; // 无法解析 → 当 true（不挡）
        }

        $field = $m[1] ?: $m[2];
        $op = $m[3];
        $value = trim($m[4], " \t'\"");
        $actual = $subject->{$field} ?? null;

        if ($actual === null) {
            return false;
        }

        return version_compare((string) $actual, $value, $this->normalizeOp($op));
    }

    /** 把 == / != / <> 映射成 version_compare 等价值。 */
    protected function normalizeOp(string $op): string
    {
        return match ($op) {
            '==', '!=', '<>' => str_replace('<>', '!=', $op),
            default => $op,
        };
    }
}
