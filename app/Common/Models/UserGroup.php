<?php

namespace App\Common\Models;

use App\Common\Models\Traits\HasStatusList;
use App\Common\Support\Rbac\GrantSet;
use App\Common\Support\Rbac\RuleRegistrar;
use App\Common\Traits\HasSortById;
use App\Common\Traits\SerializesDateTimes;

/**
 * 前台用户组模型。表 `sys_user_group`。
 * ⚠️ 扁平分组（没有上级）；`rules` 的规则 id 指向 `sys_user_rule`（`web` / `api` 端），不是 `sys_admin_rule`；一个用户只挂一个组。
 */
class UserGroup extends BaseModel
{
    use HasStatusList;
    use HasSortById;
    use SerializesDateTimes;

    protected $table = 'sys_user_group';

    public $timestamps = true;

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = 'updated_at';

    /** 归属 = 框架内置。 */
    public const OWNER_FRAMEWORK = 'framework';

    /**
     * 用户组改了授权 → 组里所有成员的授权缓存都得失效。
     * ⚠️ 走「版本号 bump」的全量失效（`RbacEngine::forgetCache(null)`）—— 改的是授权单元，受影响的是所有挂在这个组的人；不失效的话授权改了要等一个 TTL（出厂 300 秒）才生效。
     */
    protected static function booted(): void
    {
        parent::booted();

        static::saved(fn (self $group) => app(RuleRegistrar::class)->forgetCache());
        static::deleted(fn (self $group) => app(RuleRegistrar::class)->forgetCache());
    }

    /** 追加到 JSON 的字段（前端按 `is_locked` 隐藏编辑 / 删除按钮）。 */
    protected $appends = ['is_locked'];

    protected $fillable = [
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
        'status' => 'boolean',
        'sort' => 'integer',
        'created_aid' => 'integer',
        'updated_aid' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /** CRUD-MODULE-PATTERN：字段中文 label。 */
    public static function labels(): array
    {
        return [
            'alias' => __('common.user.group_alias'),
            'name' => __('common.user.group_name'),
            'status' => __('common.administrator.status'),
            'note' => __('common.common.remark'),
            'owner' => __('common.administrator.owner'),
            'rule_ids' => __('common.administrator.permission_rules'),
        ];
    }

    /** 本组的授权单元（自身）。 */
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

    /**
     * 是否全权用户组（授权 = `*`）。
     * ⚠️ 全权用户组不可编辑、不可删除 —— 改没了前台用户集体失去权限。
     */
    public function isFullAccess(): bool
    {
        return $this->getGrants()->isUniversal();
    }

    /** 锁定标记（JSON 输出用 → 前端据此隐藏编辑 / 删除按钮）。 */
    public function getIsLockedAttribute(): bool
    {
        return $this->isFullAccess();
    }

    /** 是否框架内置（`owner = framework`）。 */
    public function isFrameworkOwned(): bool
    {
        return ((string) $this->owner) === self::OWNER_FRAMEWORK;
    }

    /** 后台下拉选项 [id => title]（只有组名，不加任何后缀）。 */
    public static function options(): array
    {
        return static::query()
            ->orderBy('sort')
            ->orderBy('id')
            ->get(['id', 'alias', 'name'])
            ->mapWithKeys(fn ($g) => [
                $g->id => (string) ($g->name ?: $g->alias),
            ])
            ->all();
    }
}
