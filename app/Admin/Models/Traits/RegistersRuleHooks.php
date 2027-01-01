<?php

namespace App\Admin\Models\Traits;

use App\Common\Services\Log\OperationLogService;
use App\Common\Support\Rbac\RuleRegistrar;
use Illuminate\Validation\ValidationException;

/**
 * 权限规则（后台 `AdminRule` / 前台 `UserRule`）的**写库钩子骨架** —— 两边只差「引用方模型类」与文案 key + 占位符名。⚠️ **框架规则不拦删除**（`config/rbac.php` 是真源 → `system:rbac-sync` 能同步回来）。
 */
trait RegistersRuleHooks
{
    /**
     * 注册规则的写库钩子 —— 在本模型自己的 `booted()` 里调。
     *
     * @param  class-string  $referenceModel  引用方模型（后台 = `AdminRole`，前台 = `UserGroup`）
     * @param  string  $messageKey  「被引用不可删」的语言包 key
     * @param  string  $messageField  该文案里放引用方别名的占位符名（`role` / `group`）
     */
    protected static function registerRuleHooks(string $referenceModel, string $messageKey, string $messageField): void
    {
        static::deleting(function (self $rule) use ($referenceModel, $messageKey, $messageField): void {
            foreach ($referenceModel::query()->get(['id', 'alias', 'rules']) as $owner) {
                $ids = $owner->getRuleIds();

                /* ⚠️ 通配授权（rules='*'）**不阻塞**删除 —— 它没持有任何一条规则的 id → 删规则不会在引用方留下悬空引用。 */
                if ($ids === []) {
                    continue;
                }

                if (in_array($rule->id, $ids, true)) {
                    throw ValidationException::withMessages([
                        'id' => __($messageKey, [$messageField => $owner->alias]),
                    ]);
                }
            }
        });

        // 写库后（副作用 + 审计）—— 新增 / 修改分开注册，不靠 wasRecentlyCreated 判（同一实例「先建后改」时它不复位）
        static::created(function (self $rule): void {
            $rule->afterSaved('create');
        });

        static::updated(function (self $rule): void {
            $rule->afterSaved('update');
        });

        static::deleted(function (self $rule): void {
            // ⚠️ **删规则也要清缓存** —— 菜单树 / 启用规则名集合 / 用户授权名各自缓存着这一条（TTL 60s）→ 不清则侧栏菜单还在、ruleExists() 仍返回 true。
            self::forgetRuleCache();

            OperationLogService::record('destroy', 'rules', $rule);
        });
    }

    /** 写库后 —— 清 RBAC 缓存 + 记审计；⚠️ 清缓存是必须的：权限变了要立刻生效（鉴权按规则表查，缓存不清就还能用满 TTL）。 */
    protected function afterSaved(string $action): void
    {
        self::forgetRuleCache();

        OperationLogService::record($action, 'rules', $this);
    }

    private static function forgetRuleCache(): void
    {
        try {
            app(RuleRegistrar::class)->forgetCache();
        } catch (\Throwable $e) {
            // 清缓存失败不阻塞保存 / 删除
        }
    }
}
