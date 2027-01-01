<?php

namespace App\Common\Support\Rbac;

use App\Common\Models\Admin;
use App\Common\Models\AdminRole;
use App\Common\Models\AdminRule;
use App\Common\Models\User;
use App\Common\Models\UserGroup;
use App\Common\Models\UserRule;
use App\Common\Support\Area\AreaRegistry;

/**
 * **权限域** —— 后台 `sys_admin`/`sys_admin_role`/`sys_admin_rule`，前台 `sys_user`/`sys_user_group`/`sys_user_rule`。
 * ⚠️ 拆表后规则 id 不再全局唯一 → 求交 / 通配判定必须在域内完成，不能拿裸 id 跨表比。
 */
final class RbacDomain
{
    /** 后台域（管理员体系）。 */
    public const ADMIN = 'admin';

    /** 前台域（用户组体系）。 */
    public const USER = 'user';

    public const ADMIN_RULE_ROUTE_PREFIX = 'admin.rule.';

    /** 前台规则页的路由名前缀（前台域）—— 「用户规则」菜单。 */
    public const USER_RULE_ROUTE_PREFIX = 'admin.user_rule.';

    /**
     * @param  string  $key  域标识（`admin` / `user`）
     * @param  class-string  $subjectModel  授权主体模型
     * @param  class-string  $roleModel  授权单元模型（角色 / 用户组）
     * @param  class-string  $ruleModel  规则模型
     * @param  array<int,string>  $guards  本域覆盖的端
     */
    private function __construct(
        public readonly string $key,
        public readonly string $subjectModel,
        public readonly string $roleModel,
        public readonly string $ruleModel,
        public readonly array $guards,
    ) {}

    /** 后台域 —— 管理员 / 角色 / 后台规则。 */
    public static function admin(): self
    {
        return new self(
            self::ADMIN,
            Admin::class,
            AdminRole::class,
            AdminRule::class,
            AreaRegistry::areasOfDomain(self::ADMIN),
        );
    }

    /** 前台域 —— 用户 / 用户组 / 前台规则（`sys_user.group_id` 单组，无中间表）。 */
    public static function user(): self
    {
        return new self(
            self::USER,
            User::class,
            UserGroup::class,
            UserRule::class,
            AreaRegistry::areasOfDomain(self::USER),
        );
    }

    /**
     * 从请求里解析**当前管理的域** —— 判据 = 路由族：
     * `admin.rule.*` = 后台域（`sys_admin_rule`）· `admin.user_rule.*` = 前台域（`sys_user_rule`）。
     *
     * @param  string|null  $key  `admin` / `user`；缺省 = 按当前请求解析
     */
    public static function fromRequest(?string $key = null): self
    {
        $key ??= self::domainKeyOfCurrentRoute() ?? self::ADMIN;

        return $key === self::USER ? self::user() : self::admin();
    }

    /**
     * 当前请求落在哪个域 —— **按路由族判**（认不出返回 null，交给调用方兜底）。
     * ⚠️ 不用 `?domain=`：菜单拆开后「权限规则」与「用户规则」各占一个路由族，域跟着路由走 → 控制器与表单校验读到的域天然一致。
     */
    protected static function domainKeyOfCurrentRoute(): ?string
    {
        $name = request()->route()?->getName();

        if (! is_string($name) || $name === '') {
            return null;
        }

        if (str_starts_with($name, self::USER_RULE_ROUTE_PREFIX)) {
            return self::USER;
        }

        if (str_starts_with($name, self::ADMIN_RULE_ROUTE_PREFIX)) {
            return self::ADMIN;
        }

        return null;
    }

    /**
     * 按**端**取域（端注册表声明的归属）。
     * ⚠️ 问的是「**这个端用哪套账户**」—— 与登录态是谁无关；端 4（账户来自 admin 体系）的域 = admin，即使它的登录 guard 是独立的。
     */
    public static function forEnd(string $end): self
    {
        return AreaRegistry::domainOfOrDefault($end) === self::USER ? self::user() : self::admin();
    }
}
