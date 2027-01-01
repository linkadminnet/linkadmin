<?php

namespace App\Common\Models;

use App\Common\Traits\SerializesDateTimes;

/**
 * UserProfile —— `sys_user` 的 1:1 扩展表模型（`User->profile()` HasOne）。
 * 框架只留「个人简介」（bio）；`tagline` / `level` / `location` / `website` 属业务数据，归 center 插件的 `center_user_profile`。
 */
class UserProfile extends BaseModel
{
    use SerializesDateTimes;

    protected $table = 'sys_user_profile';

    protected $primaryKey = 'id';

    public $timestamps = true;

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = 'updated_at';

    protected $fillable = [
        'user_id', 'bio',
        'created_at', 'updated_at',
    ];

    protected $casts = [
        'user_id' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * 便捷查找：按 user_id 拿 profile（不存在返回 null）。
     * `deleted_at` 列已删 → profile 是硬删；一个用户最多一行（唯一索引 `uk_user_id`）。
     */
    public static function forUser(int $userId): ?self
    {
        return self::query()
            ->where('user_id', $userId)
            ->first();
    }

    /** 属性 → 显示名（ProfileForm::attributes 用） */
    public static function labels(): array
    {
        return [
            'user_id' => __('common.user.user_id'),
            'bio' => __('common.user.personal_bio'),
        ];
    }
}
