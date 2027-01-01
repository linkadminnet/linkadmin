<?php

namespace App\Common\Models;

use App\Common\Traits\SerializesDateTimes;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use LinkAdmin\AddonEngine\Engine\AddonConfigDefinition;

/**
 * 插件配置模型。表 `sys_addon_config`（addon + key UNIQUE）；⚠️ 纯值表（`addon` + `key` + `value`）—— 字段定义（类型 / 标题 / 候选项 / 分组 / 顺序）的唯一真源 = 插件自己的 `config.php`；`addon` 列是归属（哪个插件），不是 schema —— 保留。
 */
class AddonConfig extends BaseModel
{
    use SerializesDateTimes;

    protected $table = 'sys_addon_config';

    protected $primaryKey = 'id';

    public $timestamps = false;

    protected $fillable = [
        'addon',
        'key',
        'value',
        'updated_aid',
        'updated_at',
        'created_aid',
        'created_at',
    ];

    protected $casts = [
        'updated_aid' => 'integer',
        'updated_at' => 'datetime',
        'created_aid' => 'integer',
        'created_at' => 'datetime',
    ];

    public function scopeOfAddon($q, string $addon): Builder
    {
        return $q->where('addon', $addon);
    }

    /** 查找单行（addon + key）。 */
    public static function findRow(string $addon, string $key): ?self
    {
        return static::query()
            ->where('addon', $addon)
            ->where('key', $key)
            ->first();
    }

    /**
     * Upsert 一行。数组 `json_encode` 成字符串。写完后由 AddonConfigService 负责 forget cache；⚠️ 只写值 —— 字段定义在插件的 `config.php` 里，不入库。
     */
    public static function upsert(string $addon, string $key, mixed $value, ?int $userId = null): self
    {
        $row = static::findRow($addon, $key);
        $now = Carbon::now();
        $userId = $userId ?? 0;

        if ($row) {
            $row->value = static::encodeValue($value);
            $row->updated_aid = $userId;
            $row->updated_at = $now;
            $row->save();

            return $row;
        }

        return static::query()->create([
            'addon' => $addon,
            'key' => $key,
            'value' => static::encodeValue($value),
            'updated_aid' => $userId,
            'updated_at' => $now,
            'created_aid' => $userId,
            'created_at' => $now,
        ]);
    }

    /** 删一个 addon 的所有 KV（uninstall 时调用）。 */
    public static function purgeAddon(string $addon): int
    {
        return static::query()->where('addon', $addon)->delete();
    }

    /**
     * 播种：把 `config.php` 里的字段默认值写进表；⚠️ 只写值（字段定义不入库，展示与校验以插件的 `config.php` 为准）；值不覆盖（除非 `$force = true`）—— 管理员改过的值不动。
     *
     * @param  array<int, array<string, mixed>>  $fields
     * @return int 实际写入行数
     */
    public static function seed(string $addon, array $fields, bool $force = false, ?int $userId = null): int
    {
        if ($fields === []) {
            return 0;
        }

        $now = Carbon::now();
        $userId = $userId ?? 0;

        $existing = [];
        foreach (static::query()->where('addon', $addon)->get(['id', 'key', 'value']) as $row) {
            $existing[(string) $row->key] = $row;
        }

        $count = 0;
        foreach ($fields as $field) {
            $key = (string) ($field['name'] ?? '');
            if ($key === '') {
                continue;
            }

            $row = $existing[$key] ?? null;

            if ($row) {
                // ⚠️ 值不覆盖（除非 --force）
                $payload = [
                    'updated_aid' => $userId,
                    'updated_at' => $now,
                ];
                if ($force) {
                    $payload['value'] = static::encodeValue($field['value'] ?? null);
                }

                static::query()->where('id', $row->id)->update($payload);
                $count++;

                continue;
            }

            static::query()->insertGetId([
                'addon' => $addon,
                'key' => $key,
                'value' => static::encodeValue($field['value'] ?? null),
                'updated_aid' => $userId,
                'updated_at' => $now,
                'created_aid' => $userId,
                'created_at' => $now,
            ]);
            $count++;
        }

        return $count;
    }

    /** 任意 PHP 值编码成可入库字符串：bool → '1'/'0'；数组/对象 → JSON；其他 → (string)。 */
    public static function encodeValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? '1' : '0';
        }
        if (is_array($value) || is_object($value)) {
            return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        if ($value === null) {
            return '';
        }

        return (string) $value;
    }
}
