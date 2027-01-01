<?php

namespace App\Common\Support\Rbac;

use App\Common\Models\AdminRole;
use App\Common\Models\AdminRule;
use App\Common\Models\UserGroup;
use App\Common\Support\Area\AreaRegistry;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * ⚠️ 为什么不能只留在 Seeder 里：安装向导的 `RuleSeeder` 只在首次安装跑一次 → 发版后往 `config/rbac.php` 加的规则存量库里永远不出现 → 角色勾不上、鉴权 403 且零报错。
 * ⚠️ 规则表按域拆两张：`rbac.admin`→`sys_admin_rule`，`rbac.web`/`rbac.api`→`sys_user_rule`；角色→`sys_admin_role`，用户组→`sys_user_group`。
 */
class BuiltinRuleService
{
    use WritesGrantUnits;

    /**
     * 同步**框架规则树**（菜单 + 动作权限）→ 规则表（后台侧 / 前台侧各一张）。
     * ⚠️ parent_id 在这里一次建好 —— 节点列表「父在前」，子节点写入时父行 id 已就位。
     *
     * @return array{written:int,unchanged:int,skipped:int,failed:int}
     */
    public function syncRules(): array
    {
        $stats = ['written' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0];

        $nodes = app(FrameworkRuleTree::class)->nodes();
        if ($nodes === []) {
            return $stats;
        }

        // ⚠️ 必须用 `Schema::hasTable()` —— `DB::table('x')` 只是建查询构造器，不会因为表不存在而抛异常
        //    → 拿它当守卫 = 守卫失效 → 后面每条规则都报 SQL 错误。
        if (! Schema::hasTable(AdminRule::tableName())) {
            return $stats;   // 表未迁移（fresh install 早期）→ 跳过
        }

        $now = now();

        // name → row id（父先子后 ⇒ 取子节点的 parent_id 时父的 id 一定已就位）
        // ⚠️ key 带域前缀 —— 两张规则表的 id 空间独立
        $ids = [];

        foreach ($nodes as $node) {
            $name = (string) ($node['name'] ?? '');

            if ($name === '') {
                $stats['skipped']++;

                continue;
            }

            try {
                $id = $this->upsertNode($node, $ids, $now, $stats);

                if ($id !== null) {
                    $ids[$this->domainKeyOf($node).':'.$name] = $id;
                }
            } catch (\Throwable $e) {
                Log::warning('[builtin-rule] sync failed for '.$name.': '.$e->getMessage());
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /**
     * 同步 `config('rbac.builtin_roles')` → `sys_admin_role`（含 `rules` 授权绑定）。
     * ⚠️ 会覆盖内置角色的授权 —— 内置角色的权限由 config 定义（config 是真源），后台手工改过的勾选跑本方法会被还原。
     *
     * @return array{written:int,unchanged:int,skipped:int,failed:int}
     */
    public function syncRoles(): array
    {
        $stats = ['written' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0];

        $cfgs = (array) config('rbac.builtin_roles', []);
        if ($cfgs === []) {
            return $stats;
        }

        if (! Schema::hasTable(AdminRole::tableName())) {
            return $stats;   // 表未迁移 → 跳过
        }

        $now = now();

        foreach ($cfgs as $cfg) {
            if (! is_array($cfg) || ! isset($cfg['name'])) {
                $stats['skipped']++;

                continue;
            }

            try {
                $this->upsertRole($cfg, $now, $stats);
            } catch (\Throwable $e) {
                Log::warning('[builtin-role] sync failed for '.($cfg['name'] ?? '?').': '.$e->getMessage());
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /**
     * 同步 `config('rbac.builtin_groups')` → `sys_user_group`（前台侧的用户组）。
     * ⚠️ 用户组与后台角色是两套：用户组没有上级，授权里的规则 id 指向 `sys_user_rule`。
     *
     * @return array{written:int,unchanged:int,skipped:int,failed:int}
     */
    public function syncGroups(): array
    {
        $stats = ['written' => 0, 'unchanged' => 0, 'skipped' => 0, 'failed' => 0];

        $cfgs = (array) config('rbac.builtin_groups', []);
        if ($cfgs === []) {
            return $stats;
        }

        if (! Schema::hasTable(UserGroup::tableName())) {
            return $stats;   // 表未迁移 → 跳过
        }

        $now = now();

        foreach ($cfgs as $cfg) {
            if (! is_array($cfg) || ! isset($cfg['name'])) {
                $stats['skipped']++;

                continue;
            }

            try {
                $this->upsertGroup($cfg, $now, $stats);
            } catch (\Throwable $e) {
                Log::warning('[builtin-group] sync failed for '.($cfg['name'] ?? '?').': '.$e->getMessage());
                $stats['failed']++;
            }
        }

        return $stats;
    }

    /** 把一个 builtin 用户组 upsert 进 `sys_user_group`，并按语义写回 `rules` 字段。 */
    protected function upsertGroup(array $cfg, mixed $now, array &$stats): void
    {
        // ⚠️ 声明键跟表的列名一致：`alias` = 机器键（唯一）· `name` = 显示名 · `note` = 备注
        $alias = (string) $cfg['alias'];

        $this->upsertGrantUnit(
            UserGroup::class,
            $cfg,
            $alias,
            UserGroup::OWNER_FRAMEWORK,
            // 框架内置组是 config 真源 → 不做「别覆盖别的归属」检查（那是插件路径专属的保护）
            false,
            '内置用户组',
            // 用户组**没有上级** → 没有域相关的列要写
            null,
            function (UserGroup $group) use ($cfg, $alias): void {
                $rules = $this->resolveRoleRules($alias, $cfg['rules'] ?? null, RbacDomain::user());
                if ($rules !== null) {
                    $group->rules = $rules;
                }
            },
            ['name', 'note', 'status', 'owner', 'rules'],
            $stats,
        );
    }

    /**
     * 把一条规则树节点 upsert 进规则表（后台侧 / 前台侧），返回它的 row id。
     * ⚠️ parent_id 在这里一次写对 —— `$ids` 里是已写入的行（父先子后）；父找不到 → 留根级 + 记 warning（不报错，规则照样建出来）。
     *
     * @param  array<string,mixed>  $node  规则树节点（`FrameworkRuleTree::nodes()` 的形状）
     * @param  array<string,int>  $ids  已写入的 name → row id
     * @return int|null 写成功返回 row id；失败返回 null
     */
    protected function upsertNode(array $node, array $ids, mixed $now, array &$stats): ?int
    {
        $name = (string) $node['name'];
        $guard = (string) $node['guard'];
        $isMenu = (bool) ($node['is_menu'] ?? false);

        // ⚠️ 按端路由规则表 —— web / api 的规则进前台规则表
        $domain = $this->domainForGuard($guard);
        $model = $domain->ruleModel;

        $parentName = $node['parent'] ?? null;
        $parentId = 0;

        if (is_string($parentName) && $parentName !== '') {
            $parentId = (int) ($ids[$domain->key.':'.$parentName] ?? 0);

            if ($parentId <= 0) {
                Log::warning("[builtin-rule] 规则 '{$name}' 的父 '{$parentName}' 尚未就位 → 留根级");
            }
        }

        $payload = [
            'name' => $name,
            'guard' => $guard,
            'title' => (string) ($node['title'] ?? ''),
            'note' => (string) ($node['note'] ?? ''),
            'condition' => (string) ($node['condition'] ?? ''),
            'status' => 1,
        ];

        // ⚠️ 菜单字段只有后台规则表有 —— 前台规则表只有能力规则（无 is_menu / is_expand / menu_* 列）
        if ($model === AdminRule::class) {
            $payload['is_menu'] = $isMenu;
        }

        // ⚠️ 可选列：只在配置里显式声明时才写 —— 没声明就不碰这一列，后台手工填的值不会被 sync 冲掉。
        if (array_key_exists('title_i18n', $node)) {
            $payload['title_i18n'] = $this->normalizeTitleI18n($node['title_i18n']);
        }

        // ⚠️ 不写 `sort` —— 排序值 = 建行 id（见 {@see RuleWriter::upsert()}），同步不碰它 → 后台拖动排出来的顺序不会被 sync 冲掉。

        // 菜单的展示字段 —— 只有菜单节点写这三列；动作权限不碰（后台手工填的值不被 sync 冲掉）。
        if ($isMenu && $model === AdminRule::class) {
            $payload['menu_icon'] = $node['menu_icon'] ?? null;
            $payload['menu_route'] = $node['menu_route'] ?? null;
            $payload['menu_url'] = $node['menu_url'] ?? null;
        }

        // 「展开」标记 —— 只在顶级菜单（parent_id=0）且配置显式声明 `expand` 时才写。
        if ($parentId === 0 && array_key_exists('expand', $node) && $model === AdminRule::class) {
            $payload['is_expand'] = (int) (bool) $node['expand'];
        }

        // ⚠️ 写入统一走 {@see RuleWriter}（框架 / 插件共用一份写入实现）。
        $result = app(RuleWriter::class)->upsert($model, $payload, $parentId, true);

        if ($result['status'] === 'unchanged') {
            $stats['unchanged']++;
        } else {
            $stats['written']++;
        }

        return $result['id'];
    }

    protected function domainForGuard(string $guard): RbacDomain
    {
        // ⚠️ 域由端注册表决定（端与域正交 → 不再是「web/api → user，其余 → admin」）
        return AreaRegistry::domainOfOrDefault($guard) === 'user' ? RbacDomain::user() : RbacDomain::admin();
    }

    /** 节点的域 key（用于 name → row id 的分区缓存）。 */
    protected function domainKeyOf(array $node): string
    {
        return $this->domainForGuard((string) ($node['guard'] ?? 'admin'))->key;
    }

    /** 把一个 builtin 角色 upsert 进 `sys_admin_role`，并按语义写回 `rules` 字段。 */
    protected function upsertRole(array $cfg, mixed $now, array &$stats): void
    {
        // ⚠️ 角色别名全局唯一 —— 不再有 guard 维度
        $alias = (string) $cfg['alias'];

        $this->upsertGrantUnit(
            AdminRole::class,
            $cfg,
            $alias,
            AdminRole::OWNER_FRAMEWORK,
            false,
            '内置角色',
            function (AdminRole $role) use ($cfg): void {
                // ⚠️ parent_id 写的是角色名（config 是声明式的，不该写死 id）→ 落库前换算成 id；父角色不存在 → 留 0（根级）。
                if (array_key_exists('parent_id', $cfg)) {
                    $role->parent_id = $this->resolveRoleId((string) $cfg['parent_id']);
                }
            },
            function (AdminRole $role) use ($cfg, $alias): void {
                // ⚠️ rules 先算好后一次写入 —— 不要「先写空串再补」（中间失败会把内置角色的权限清空，且不留痕迹）。
                $rules = $this->resolveRoleRules($alias, $cfg['rules'] ?? null);
                if ($rules !== null) {
                    $role->rules = $rules;
                }
            },
            ['name', 'note', 'status', 'parent_id', 'owner', 'rules'],
            $stats,
        );
    }

    /**
     * 内置角色的 `rules` 字段取值（只算，不落库）。
     * ⚠️ 授权串：`*` = 本域全量；其余是规则名（落库前换算成 id）。
     */
    protected function resolveRoleRules(string $roleName, mixed $declared = null, ?RbacDomain $domain = null): ?string
    {
        $domain ??= RbacDomain::admin();

        if ($declared === null || $declared === '') {
            return null;   // 没声明 → 保持库里原样
        }

        if ($declared === '*') {
            return '*';
        }

        // 数组声明 = 规则名集合
        if (is_array($declared)) {
            $names = array_values(array_filter(array_map('trim', $declared), fn ($n) => $n !== ''));
            if ($names === []) {
                return null;
            }

            return app(GroupRuleResolver::class)->resolve($names, null, null, $domain);
        }

        // 字符串声明 = 规则名逗号串
        $names = array_values(array_filter(array_map('trim', explode(',', (string) $declared)), fn ($n) => $n !== ''));
        if ($names === []) {
            return null;
        }

        foreach ($names as $token) {
            if ($token === '*') {
                return '*';
            }
        }

        return app(GroupRuleResolver::class)->resolve($names, null, null, $domain);
    }

    /**
     * 归一化 `title_i18n`（接受数组或 JSON 字符串）→ **JSON 字符串或 null**。
     * ⚠️ 必须返回字符串：`Builder::update()` / `insert()` 不走 Eloquent setAttribute → array cast 不生效 → 塞数组抛 "Array to string conversion"。
     */
    protected function normalizeTitleI18n(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_string($value)) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? json_encode($decoded, JSON_UNESCAPED_UNICODE) : null;
        }

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return null;
    }
}
