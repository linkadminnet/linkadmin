<?php

namespace App\Common\Models\Traits;

/**
 * 静态取表名 —— 让「表名」有唯一真源；⚠️ 不含数据库连接前缀（`config('database.connections.*.prefix')`）—— 前缀由 SQL 编译器在生成语句时统一加。
 */
trait HasTableName
{
    /** 本模型对应的表名（不含数据库连接前缀）—— 与 `getTable()` 同源，只是静态可调（关系定义、原生 SQL 拼接这些拿不到实例的地方用它）。 */
    public static function tableName(): string
    {
        return (new static)->getTable();
    }
}
