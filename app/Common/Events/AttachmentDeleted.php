<?php

namespace App\Common\Events;

use App\Common\Models\Attachment;

/**
 * Attachment 行删除前事件（`AttachmentService::delete` 派发）；`$deletedAttributes` 是删行前的字段快照 —— 监听器据此前置清理副作用（同步删 OSS object 等）。
 */
class AttachmentDeleted
{
    /**
     * @param  array{
     *     disk?:          string,
     *     path?:          string,
     *     original_name?: ?string,
     *     mime?:          ?string,
     *     size?:          int,
     * }  $deletedAttributes
     */
    public function __construct(
        public Attachment $attachment,
        public array $deletedAttributes = [],
    ) {}
}
