<?php

namespace App\Common\Traits;

use Illuminate\Database\Eloquent\Model;

/**
 * HasSortById —— 新建行时把 `sort` 列定成自己的 id。
 * ⚠️ 排序值 = id ⇒ 排序值 = 建行顺序（谁先建谁在前），之后只有「拖动排序」会改这一列（值在两行之间交换）→ 同步 / 升级都不碰它；用 `saveQuietly()` 不触发 `updated` 事件，走 `insert()` 的写入路径不触发模型事件 → 那条路径要自己补这一句（见 `RuleWriter::upsert()`）。
 */
trait HasSortById
{
    public static function bootHasSortById(): void
    {
        static::created(function (Model $model): void {
            $model->forceFill(['sort' => (int) $model->getKey()])->saveQuietly();
        });
    }
}
