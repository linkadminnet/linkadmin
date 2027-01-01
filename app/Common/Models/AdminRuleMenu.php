<?php

namespace App\Common\Models;

use App\Common\Support\Rbac\RuleNaming;
use App\Common\Traits\SerializesDateTimes;
use Illuminate\Support\Facades\Route;

/**
 * 后台菜单（菜单与权限统一表 `sys_admin_rule`）。
 * ⚠️ 与 `AdminRule` 同表 —— 本类是「菜单视角」= `AdminRule` + `is_menu=1` 全局 scope。
 */
class AdminRuleMenu extends BaseModel
{
    use SerializesDateTimes;

    protected $table = 'sys_admin_rule';

    public $timestamps = true;

    public const CREATED_AT = 'created_at';

    public const UPDATED_AT = 'updated_at';

    /** @var array<int,string> */
    protected $fillable = [
        'parent_id', 'name', 'title', 'title_i18n', 'type', 'guard',
        'menu_icon', 'menu_route', 'menu_url', 'sort',
        'status', 'is_active', 'is_menu',
        'is_expand',
        'addon_name',
        'created_at', 'updated_at',
    ];

    protected $casts = [
        'parent_id' => 'integer',
        'sort' => 'integer',
        'is_menu' => 'boolean',
        'status' => 'boolean',
        'is_expand' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /** LinkAdmin 自研风格 `type` 枚举。 */
    public const TARGET_TYPES = ['route', 'url'];

    protected static function booted(): void
    {
        static::addGlobalScope('menu', function ($builder) {
            $builder->where('is_menu', 1);
        });
    }

    public function getTitleAttribute(): ?string
    {
        return $this->attributes['title'] ?? null;
    }

    /**
     * 菜单标题的多语言取值（JSON 列，形状 `{"zh_CN": "演示插件", "en": "Demo"}`；缺失 / 非数组时返 []）。
     */
    public function getTitleI18nAttribute(): array
    {
        $raw = $this->attributes['title_i18n'] ?? null;

        if (is_array($raw)) {
            return $raw;
        }
        if (! is_string($raw) || $raw === '') {
            return [];
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : [];
    }

    public function getSortAttribute(): int
    {
        return (int) ($this->attributes['sort'] ?? 0);
    }

    /**
     * 所属插件名 —— 从 name 前缀反推（`addon.<x>.…` → `<x>`）；插件归属只靠 name 前缀，没有 `source` 元数据列。
     */
    public function getAddonNameAttribute(): ?string
    {
        return RuleNaming::addonOf($this->attributes['name'] ?? null);
    }

    /**
     * 目标类型（view-only）—— 有 `menu_route` = 路由型 / 只有 `menu_url` = 外链型。
     */
    public function getTargetTypeAttribute(): string
    {
        if (! empty($this->attributes['menu_route'])) {
            return 'route';
        }

        return ! empty($this->attributes['menu_url']) ? 'url' : 'route';
    }

    /**
     * 解析最终 href（静态版 —— 只吃两个原始值）。
     * ⚠️ 菜单树是跨请求共享的缓存产物，`route()` 生成的是带 host 的绝对地址 → 缓存 key 不含 host 时 A 主机的树会被 B 主机复用 → 侧栏链接指到别的域名 ⇒ href 在缓存外解析；`menu_route` 不参与鉴权（鉴权比的是 `name` 列）。
     *
     * @param  string|null  $menuUrl  表里的地址（站内路径 / http(s) 绝对地址）
     * @param  string|null  $menuRoute  路由名（`menu_url` 为空时才用）
     */
    public static function resolveHrefOf(?string $menuUrl, ?string $menuRoute): ?string
    {
        $url = trim((string) $menuUrl);
        if ($url !== '') {
            // 只放行站内路径与 http(s) 绝对地址 —— 挡住 javascript: / data: 等伪协议（存储型 XSS：有规则编辑权限的人写一条规则，其他管理员点菜单即在后台域里执行脚本）
            return preg_match('#^(?:/(?!/)|https?://)#i', $url) ? $url : null;
        }

        $routeName = $menuRoute;
        if ($routeName && Route::has($routeName)) {
            $route = Route::getRoutes()->getByName($routeName);
            if ($route && empty($route->parameterNames())) {
                return route($routeName);
            }
        }

        return null;
    }
}
