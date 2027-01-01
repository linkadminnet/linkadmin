<?php

namespace App\Common\Models;

use App\Common\Models\Traits\HasStatusList;
use App\Common\Support\TreeLabels;
use App\Common\Traits\SerializesDateTimes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * 行政区划（省/市/区/街道）。表 sys_region。数据由 admin 通过 `/admin/region` CRUD 配置；批量灌入走 `db:seed --class=RegionSeeder`。
 */
class Region extends BaseModel
{
    use HasStatusList;
    use SerializesDateTimes;

    protected $table = 'sys_region';

    protected $fillable = ['parent_id', 'code', 'name', 'level', 'weight', 'status'];

    protected $casts = [
        'parent_id' => 'integer',
        'weight' => 'integer',
        'status' => 'boolean',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /** 支持的级别（与 schema 注释保持一致）。 */
    public const LEVELS = ['province', 'city', 'district', 'street'];

    /** 级别中文名（翻译缺失时的兜底）。 */
    public const LEVEL_LABELS = [
        'province' => '省',
        'city' => '市',
        'district' => '区/县',
        'street' => '街道',
    ];

    /**
     * `simple` 模式要剥掉的行政后缀（按顺序匹配，长的在前）。⚠️ 不剥「区 / 县」「族」；与前端 `resources/js/shared/widgets/region.js` 的 `SUFFIXES` 是同一份规则的两处实现 → 改一处要同步另一处。
     */
    public const PLAIN_SUFFIXES = [
        '特别行政区',
        '自治区',
        '自治州',
        '自治县',
        '自治旗',
        '地区',
        '盟',
        '省',
        '市',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id')->orderByDesc('weight')->orderBy('id');
    }

    /** CRUD-MODULE-PATTERN：字段中文 label（`<x-form.field>` 经 FormData 自动取）。 */
    public static function labels(): array
    {
        return [
            'code' => __('common.region.region_number'),
            'name' => __('common.user.name'),
            'level' => __('common.region.level'),
            'parent_id' => __('common.region.parent'),
            'weight' => __('common.region.weight'),
            'status' => __('common.region.enabled'),
        ];
    }

    /** 级别下拉选项 [level => label]。 */
    public static function levelList(): array
    {
        // ⚠️ LEVEL_LABELS 是 const —— 常量里不能调 `__()`（PHP 常量表达式不允许函数调用）→ 这里在方法里按 locale 解析；下拉里只给中文名（「省」/「市」/「区/县」/「街道」），不再拼 ` (province)` 这类英文后缀。
        $labels = [
            'province' => __('common.region.province'),
            'city' => __('common.region.city'),
            'district' => __('common.region.district'),
            'street' => __('common.region.street'),
        ];

        return array_combine(self::LEVELS, array_map(
            fn ($l) => $labels[$l] ?? self::LEVEL_LABELS[$l],
            self::LEVELS
        ));
    }

    /**
     * 父级候选（树形：按父子排，label 带 ├─ / └─ 树线）。⚠️ 排除自身与全部后代（只排除自身会把「省」的父级选成它自己的「市」→ 成环 → 上溯转圈拿不到根）；街道级不进候选（父级最多选到「区」）。
     *
     * @param  int|null  $excludeId  编辑中的记录 id（排除它与它的后代）
     * @return array<int,array{id:int,label:string,level:string}> 父级候选（带级别 —— 前端据此定可选的子级）
     */
    public static function parentCandidates(?int $excludeId = null): array
    {
        // ⚠️ 街道级在 SQL 层就剔掉（4.5 万行里 92% 是街道，原来整表捞进内存再 reject）；依赖数据不变量「非 street 行的父一定不是 street」→ 手工插的「父是 street 的 district」只会少一个候选（方向安全）。
        $rows = self::query()
            ->where('level', '!=', 'street')
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'level', 'parent_id']);

        $excluded = self::selfAndDescendantIds($rows, $excludeId);

        $kept = $rows->reject(fn ($r) => isset($excluded[(int) $r->id]));

        // 行 → id 索引（walk 只回 id / 树线标签，级别从这里取）
        $levelById = [];
        foreach ($kept as $r) {
            $levelById[(int) $r->id] = (string) $r->level;
        }

        $out = [];
        foreach (TreeLabels::walk($kept, fn ($r) => self::parentLabel($r)) as $node) {
            $out[] = [
                'id' => $node['id'],
                'label' => $node['label'],
                'level' => $levelById[$node['id']] ?? '',
            ];
        }

        return $out;
    }

    /**
     * 父级之下的所有等级（父级是省 → 市 / 区 / 街道）。⚠️ 父级只管上限，具体落在哪一级由人定；没有父级 = 顶级 = 省或市（直辖市就是市级的顶级行政区）。
     *
     * @return array<int,string>
     */
    public static function levelsBelow(?string $parentLevel): array
    {
        if ($parentLevel === null || $parentLevel === '') {
            return ['province', 'city'];
        }

        $idx = array_search($parentLevel, self::LEVELS, true);

        return $idx === false ? [] : array_slice(self::LEVELS, $idx + 1);
    }

    /** 父级候选项的显示文本（名称 + 编号；层级由树线表达）。 */
    protected static function parentLabel($row): string
    {
        return $row->name.' ('.$row->code.')';
    }

    /**
     * 某节点的直接子级（只启用项）—— 地区选择器逐级懒加载用。⚠️ 顺序 = 权重倒序（与后台列表一致），同权重按 id 升序兜底；按 `parent_id` 缓存，key 带版本号（后台改过地区 → 版本号变 → 旧缓存自然失效）。
     *
     * @return array<int,self>
     */
    public static function childrenOf(int $parentId): array
    {
        $key = 'region:children:v'.self::cacheVersion().':'.$parentId;

        try {
            $rows = Cache::remember($key, (int) config('app.cache_ttl.region', 3600), fn () => self::query()
                ->where('parent_id', $parentId)
                ->where('status', true)
                ->orderByDesc('weight')
                ->orderBy('id')
                ->get()
                ->all());
        } catch (\Throwable $e) {
            $rows = self::query()
                ->where('parent_id', $parentId)
                ->where('status', true)
                ->orderByDesc('weight')
                ->orderBy('id')
                ->get()
                ->all();
        }

        return is_array($rows) ? $rows : [];
    }

    /**
     * 缓存版本号 —— 后台改过地区数据就 +1（旧的缓存条目自然作废）；与 `RbacEngine::cacheVersion()` 同一套思路。
     */
    public static function cacheVersion(): int
    {
        try {
            return (int) (Cache::get(self::VERSION_KEY) ?? 1);
        } catch (\Throwable $e) {
            return 1;
        }
    }

    /** 版本号 +1（地区数据有写操作时调）。 */
    public static function bumpCacheVersion(): void
    {
        try {
            Cache::forever(self::VERSION_KEY, self::cacheVersion() + 1);
        } catch (\Throwable $e) {
            // cache 不可用 — 忽略
        }
    }

    /** 版本号的缓存键。 */
    protected const VERSION_KEY = 'region:cache-version:v1';

    /** 地区数据有写操作 → 缓存版本号 +1（旧缓存作废）。 */
    protected static function booted(): void
    {
        static::saved(fn () => self::bumpCacheVersion());
        static::deleted(fn () => self::bumpCacheVersion());
    }

    /**
     * 由 id 反查「省 → 市 → 区 → 街道」整条链（含自身，顶级在前）。⚠️ 一次自连接取回「自己 + 各级祖先」的 id，再一次 `whereIn` 取行（原来逐级 `find()` 最多 9 条 SQL）；层级只有 4 层 → 4 次 LEFT JOIN 覆盖整条链，数据超过 4 层时超出部分不在链里。
     *
     * @return array<int,self>
     */
    public static function chainOf(int $id): array
    {
        if ($id <= 0) {
            return [];
        }

        return self::chainRows(self::chainQuery()->where('l1.id', $id)->first());
    }

    /**
     * 由 code 反查整条链 —— `sys_region.code` 上有唯一索引 → code 全局唯一。
     *
     * @return array<int,self>
     */
    public static function chainByCode(string $code): array
    {
        if ($code === '') {
            return [];
        }

        return self::chainRows(self::chainQuery()->where('l1.code', $code)->first());
    }

    /** 「自己 + 各级祖先」的 id —— 一次自连接（`chainOf` / `chainByCode` 共用）。 */
    private static function chainQuery(): Builder
    {
        $table = self::tableName();

        return self::query()
            ->from($table.' as l1')
            ->leftJoin($table.' as l2', 'l2.id', '=', 'l1.parent_id')
            ->leftJoin($table.' as l3', 'l3.id', '=', 'l2.parent_id')
            ->leftJoin($table.' as l4', 'l4.id', '=', 'l3.parent_id')
            ->select(['l4.id as l4', 'l3.id as l3', 'l2.id as l2', 'l1.id as l1']);
    }

    /**
     * 自连接查到的 id（顶级在前）→ 一次 `whereIn` 取回整条链的行。
     *
     * @param  self|null  $row  {@see chainQuery()} 的结果
     * @return array<int,self>
     */
    private static function chainRows(?self $row): array
    {
        if ($row === null) {
            return [];
        }

        // 成环的脏数据按「最高的那一次」去重（原来的逐级上溯会把同一行重复塞进链里）。
        $ordered = [];
        foreach (['l4', 'l3', 'l2', 'l1'] as $alias) {
            $one = (int) ($row->{$alias} ?? 0);
            if ($one > 0 && ! in_array($one, $ordered, true)) {
                $ordered[] = $one;
            }
        }

        if ($ordered === []) {
            return [];
        }

        $rows = self::query()->whereIn('id', $ordered)->get()->keyBy('id');

        $chain = [];
        foreach ($ordered as $one) {
            $hit = $rows->get($one);
            if ($hit) {
                $chain[] = $hit;
            }
        }

        return $chain;
    }

    /**
     * 去掉「省 / 市 / 自治区 / 自治州 …」后缀 —— 地区选择器的 simple 模式（显示用）。例：浙江省 → 浙江 · 内蒙古自治区 → 内蒙古。⚠️ 不剥「区 / 县」「族」（是名字的一部分）；与前端 `resources/js/shared/widgets/region.js` 的 `stripSuffix()` 是同一套规则的两份实现 → 改一处要同步另一处。
     */
    public static function plainName(string $name): string
    {
        foreach (self::PLAIN_SUFFIXES as $suffix) {
            if (str_ends_with($name, $suffix)) {
                return substr($name, 0, -strlen($suffix));
            }
        }

        return $name;
    }

    /**
     * 节点载荷 —— 地区选择器只认这 4 个键。
     *
     * @return array{id:int,name:string,code:string,level:string}
     */
    public static function node(self $row): array
    {
        return [
            'id' => (int) $row->id,
            'name' => (string) $row->name,
            'code' => (string) $row->code,
            'level' => (string) $row->level,
        ];
    }

    /**
     * 地区选择器的载荷 —— 按参数给「子级列表」或「整条链」。⚠️ admin 端与 web 端共用这一份（只有「谁来读」的差别，数据口径一致）。
     *
     * @param  string|null  $code      给了 → 返回到该节点的整条链（顶级在前）
     * @param  int  $id                给了 → 同上（按 id 找）
     * @param  int  $parentId          都没给 → 返回该节点的直接子级
     * @return array<int,array{id:int,name:string,code:string,level:string}>
     */
    public static function pickerPayload(?string $code = null, int $id = 0, int $parentId = 0): array
    {
        $code = trim((string) $code);

        if ($code !== '' || $id > 0) {
            $chain = $code !== '' ? self::chainByCode($code) : self::chainOf($id);

            return array_map(fn (self $r) => self::node($r), $chain);
        }

        return array_map(fn (self $r) => self::node($r), self::childrenOf($parentId));
    }

    /**
     * 某地区的全部后代 id（不含自身）—— 级联筛选「选了某省 → 列表里不再出现它自己」用。⚠️ 逐层下钻（MySQL 5.7 没有递归 CTE）—— 每层一次查询，层级只有 4 层。
     *
     * @return array<int,int>
     */
    public static function descendantIds(int $id): array
    {
        $ids = [$id];
        $frontier = [$id];

        while ($frontier !== []) {
            $children = self::query()->whereIn('parent_id', $frontier)->pluck('id')->map(fn ($v) => (int) $v)->all();
            $children = array_values(array_diff($children, $ids));
            if ($children === []) {
                break;
            }
            $ids = array_merge($ids, $children);
            $frontier = $children;
        }

        return array_values(array_diff($ids, [$id]));
    }

    /**
     * 自身 + 全部后代的 id 集合（后代闭包）。
     *
     * @param  Collection<int,Region>  $rows
     * @return array<int,bool>
     */
    private static function selfAndDescendantIds($rows, ?int $excludeId): array
    {
        if (! $excludeId) {
            return [];
        }

        $children = [];
        foreach ($rows as $r) {
            $children[(int) $r->parent_id][] = (int) $r->id;
        }

        $excluded = [$excludeId => true];
        $queue = [$excludeId];

        while ($queue) {
            $currentId = array_shift($queue);
            foreach ($children[$currentId] ?? [] as $cid) {
                if (isset($excluded[$cid])) {
                    continue;
                }
                $excluded[$cid] = true;
                $queue[] = $cid;
            }
        }

        return $excluded;
    }
}
