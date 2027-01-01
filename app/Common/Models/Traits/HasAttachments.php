<?php

namespace App\Common\Models\Traits;

use App\Common\Models\Attachment;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/** 给任意 Model 加 attachments 关联 + 字段同步：`attachments`（全部）· `syncAttachments()`。 */
trait HasAttachments
{
    /** 所有关联 attachments（任意 field）。 */
    public function attachments(): MorphMany
    {
        return $this->morphMany(Attachment::class, 'owner');
    }

    /**
     * 同步一组 attachment 到当前 model 的某字段；⚠️ 回写字段用 `saveQuietly()`（不触发模型事件）—— 这里要把「附件 id 串」写回模型列，必须再 save 一次；
     *
     * @param  array<int>  $ids  已去重、已 intval 的 id 列表
     */
    public function syncAttachments(string $field, array $ids): void
    {
        if ($ids === []) {
            $this->{$field} = null;
            $this->saveQuietly();

            return;
        }

        // ⚠️ `sys_attachment` 没有 sort 列 → 多个附件的先后只认 id（上传顺序）。

        $sql = sprintf(
            // `sys_attachment` 没有 updated_at 列 → 去掉；表名是 `sys_attachment`（不是 `attachments`）
            'UPDATE sys_attachment SET owner_type = ?, owner_id = ?, `field` = ? WHERE id IN (%s)',
            implode(',', array_fill(0, count($ids), '?'))
        );
        $bindings = array_merge(
            [static::class, $this->getKey(), $field],
            array_values($ids)
        );

        \DB::update($sql, $bindings);

        $this->{$field} = count($ids) === 1
            ? (string) $ids[0]
            : implode(',', $ids);
        $this->saveQuietly();
    }
}
