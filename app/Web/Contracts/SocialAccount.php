<?php

namespace App\Web\Contracts;

use App\Common\Models\User;

/** 第三方账号（社交登录 / 社交绑定）扩展点 —— 插件往框架注册「一种第三方账号」。为什么是图标而不是一行：每项做成独立行会把账户设置页撑得很长（与 center 既有版式一致）。 */
interface SocialAccount
{
    /** 账号类型标识，如 `wechat` / `github`（全局唯一，绑定表按它分区）。 */
    public function key(): string;

    /** 展示名，如「微信」。 */
    public function label(): string;

    /** Tabler 图标类名（**必须带 `ti` 基础类**），如 `ti ti-brand-wechat`。 */
    public function icon(): string;

    /** 主题色（图标与 hover 态用），如 `#07C160`。 */
    public function color(): string;

    /** 登录授权弹窗视图（blade 视图名，带命名空间）。 */
    public function view(): string;

    /** 当前是否可用 —— 渲染时求值，不是 boot 时（插件加载顺序不保证 → boot 期求值会误判成不可用）。 */
    public function available(): bool;

    /** 当前用户的绑定状态 —— 返回账号标识（如 openid 尾号），未绑定返回 null；只给展示用的短标识，不要返回完整 openid。 */
    public function bound(User $user): ?string;
}
