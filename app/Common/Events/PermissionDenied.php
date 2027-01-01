<?php

namespace App\Common\Events;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

/**
 * 鉴权被拒事件（RBAC 授权闸 / 身份闸不通过 → 403）。
 * ⚠️ 只覆盖框架 RBAC 判定的越权，不含 401 与业务语义的 403；派发点在判定点（输出点会漏 admin 端），整段包在 try/catch 里 → 监听器抛异常不影响 403 响应。
 */
class PermissionDenied
{
    /** 身份闸不通过（不是管理员 / 身份不符）。 */
    public const KIND_IDENTITY = 'identity';

    /** 授权闸不通过（缺规则）。 */
    public const KIND_RULE = 'rule';

    /**
     * @param  Request  $request  被拒的请求
     * @param  Authenticatable|null  $user  当前登录主体（身份闸不通过时可能是「不是管理员」的那个已登录用户）
     * @param  string  $kind  `self::KIND_IDENTITY` / `self::KIND_RULE`
     * @param  array<int,string>  $requirements  缺的规则名（`KIND_RULE` 时有值）
     * @param  string  $guard  登录态身份域
     * @param  string  $end  规则命名空间所属的端
     */
    public function __construct(
        public readonly Request $request,
        public readonly ?Authenticatable $user,
        public readonly string $kind,
        public readonly array $requirements = [],
        public readonly string $guard = 'web',
        public readonly string $end = 'web',
    ) {}
}
