<?php

namespace App\Web\Contracts;

/** 认证方式扩展点 —— 插件往框架的登录 / 注册 / 找回密码页追加一种认证方式；⚠️ 别与「view 接管 hook」混用：那是整页接管，这是追加一种方式。 */
interface AuthMethod
{
    /** 场景：login（登录）/ register（注册）/ password（找回密码）。 */
    public function scene(): string;

    /** 场景内唯一标识（同一 scene 内重复注册 = 后者覆盖前者）。 */
    public function key(): string;

    /** tab 上的显示名，如「手机号登录」。 */
    public function label(): string;

    /** panel 视图（blade 视图名，带命名空间，如 `addons-phone-auth::web.panels.login`）。 */
    public function view(): string;

    /** 排序，小的在前。 */
    public function order(): int;

    /** 当前是否可用 —— 渲染时求值，不是 boot 时；⚠️ 插件加载顺序不保证 → boot 期求值会把「依赖的 provider 还没注册」误判成不可用。 */
    public function available(): bool;
}
