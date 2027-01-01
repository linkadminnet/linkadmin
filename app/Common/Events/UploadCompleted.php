<?php

namespace App\Common\Events;

use App\Common\Models\Attachment;

/**
 * 上传完成事件：附件已落库 + 磁盘文件已写入。
 * ⚠️ 云存储插件靠 `$plan` 决定「推哪个 key、删哪个本地副本」—— `local_path` 是本地盘内相对路径，`object_key` 是云端 object key。
 */
class UploadCompleted
{
    /**
     * @param  Attachment  $attachment  已落库的附件行（监听器可改 disk / path / visibility）
     * @param  array{
     *     local:       bool,
     *     private:     bool,
     *     visibility:  string,
     *     local_disk:  string,
     *     local_dir:   string,
     *     public_dir:  string,
     *     private_dir: string,
     *     cloud_disk:  ?string,
     *     local_path:  string,
     *     object_key:  ?string,
     * }  $plan                  本次上传的最终落盘计划
     */
    public function __construct(
        public Attachment $attachment,
        public array $plan = [],
    ) {}
}
