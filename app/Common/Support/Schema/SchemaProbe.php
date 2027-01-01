<?php

namespace App\Common\Support\Schema;

use Illuminate\Support\Facades\Schema;

/**
 * 「这张表有哪些列」的**唯一探测入口**。⚠️ 只剩「取整表列名」这一种用法 —— 「某一列在不在」一律用 `in_array($col, SchemaProbe::columns($table), true)`；表结构由迁移固定，迁移没跑就该报错。
 */
class SchemaProbe
{
    /** 「整表列名」的结果（**按表分桶**）。 */
    protected static array $columns = [];

    /**
     * 表的**全部列名**（一次性取回，供「列名在不在里面」这类判据用）。⚠️ 缓存按表分桶 —— 不分桶时先查 A 表再查 B 表会把 A 的列清单当成 B 的返回。
     *
     * @return array<int,string>
     */
    public static function columns(string $table): array
    {
        if (! isset(self::$columns[$table])) {
            try {
                self::$columns[$table] = Schema::getColumnListing($table);
            } catch (\Throwable $e) {
                self::$columns[$table] = [];
            }
        }

        return self::$columns[$table];
    }

    /** 清掉探测缓存 —— 迁移刚跑完（表结构变了）时调。 */
    public static function flush(): void
    {
        self::$columns = [];
    }
}
