<?php

namespace App\Console\Commands;

use App\Common\Services\Attachment\ChunkUploadService;
use Illuminate\Console\Command;

/** 清理超时的分片上传临时目录（`storage/app/upload-chunks/`）；⚠️ 分片没传完的文件会一直留在盘上 → 必须有定时任务兜底。 */
class PurgeUploadChunksCommand extends Command
{
    protected $signature = 'system:purge-upload-chunks';

    protected $description = '清理超时的分片上传临时目录（storage/app/upload-chunks）';

    public function handle(ChunkUploadService $chunks): int
    {
        try {
            $count = $chunks->purgeExpired();
        } catch (\Throwable $e) {
            $this->error('清理失败：'.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("已清理过期分片会话 {$count} 个");

        return self::SUCCESS;
    }
}
