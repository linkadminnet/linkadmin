<?php

namespace App\Common\Models;

use App\Common\Models\Traits\HasStatusList;
use App\Common\Support\Rbac\GrantSet;
use App\Common\Traits\HasSortById;
use App\Common\Traits\SerializesDateTimes;

/**
 * 后台角色模型。表 `sys_admin_role`。⚠️ 无 `guard` 列 —— 授权编码在 `rules` 列（`*` / 规则 ID，见 {@see GrantSet}）。
 * ⚠️ 上级角色 = 权限上限（自身授权 ∩ 上级的有效授权）；`owner` = `framework` 或插件名（卸载时删掉）；审计列记管理员 id（`created_aid` / `updated_aid`）。
 */
class AdminRole extends BaseModel
{
    use HasStatusList;
    use HasSortById;
    use SerializesDateTimes;

    protected $table = 'sys_admin_role';

    public $timestamps = true;

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = 'updated_at';

    /** 归属 = 框架内置。 */
    public const OWNER_FRAMEWORK = 'framework';

    protected $fillable = [
        'parent_id',
        'alias',
        'name',
        'rules',
        'note',
        'status',
        'sort',
        'owner',
        'created_aid',
        'updated_aid',
        'created_at',
        'updated_at',
    ];

    protected $casts = [
        'parent_id' => 'integer',
        'status' => 'boolean',
        'sort' => 'integer',
        'created_aid' => 'integer',
        'updated_aid' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /** 字段中文 label（`<x-form.field>` 经 FormData 自动取）。 */
    public static function labels(): array
    {
        return [
            'alias' => __('common.user.alias'),
            'name' => __('common.user.name'),
            'parent_id' => __('common.rbac.parent_role'),
            'status' => __('common.administrator.status'),
            'note' => __('common.common.remark'),
            'owner' => __('common.administrator.owner'),
            'rule_ids' => __('common.administrator.permission_rules'),
        ];
    }

    /** 本角色的授权单元（自身，未叠加上级上限）。 */
    public function getGrants(): GrantSet
    {
        return GrantSet::parse((string) $this->rules);
    }

    /**
     * 解析 `rules` 字段 → 规则 ID 数组（只含具体规则 ID，不含 `*`）。
     *
     * @return array<int, int>
     */
    public function getRuleIds(): array
    {
        return $this->getGrants()->ruleIds();
    }

    /** 写回 `rules` 字段（授权单元 → 字符串）。 */
    public function setGrants(GrantSet $grants): self
    {
        $this->rules = $grants->toString();

        return $this;
    }

    /** 移除 rule IDs（已是 `*` 时 no-op）。 */
    public function detachRuleIds(array $removeIds): array
    {
        $grants = $this->getGrants();
        if ($grants->isUniversal()) {
            return ['*'];
        }
        $removeSet = array_flip(array_map('intval', $removeIds));
        $kept = array_values(array_filter($grants->ruleIds(), fn ($id) => ! isset($removeSet[$id])));
        $this->setGrants(new GrantSet(false, $kept));

        return $kept;
    }

    /** 管理员 —— 后台端全量（`*`）。 */
    public const ADMIN_ROLE = 'admin';

    /** 是否框架内置（`owner = framework`）。 */
    public function isFrameworkOwned(): bool
    {
        return ((string) $this->owner) === self::OWNER_FRAMEWORK;
    }

    /**
     * 是否全权角色（授权 = `*`）。
     * ⚠️ 全权角色不可编辑、不可删除 —— 改没了谁都进不了后台；删了持有它的管理员集体失去权限。
     */
    public function isFullAccess(): bool
    {
        return $this->getGrants()->isUniversal();
    }
}
