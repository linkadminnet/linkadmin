<?php

namespace App\Console\Commands;

use App\Common\Services\Verify\VerifyCodeService;
use Illuminate\Console\Command;

/** 清理过期的验证码（`sys_verify_code`，按 `expires_at` 一次清完）。 */
class PurgeVerifyCodesCommand extends Command
{
    protected $signature = 'system:purge-verify-codes';

    protected $description = '清理已过期的验证码（sys_verify_code）';

    public function handle(VerifyCodeService $codes): int
    {
        try {
            $deleted = $codes->purgeExpired();
        } catch (\Throwable $e) {
            $this->error('清理失败：'.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("已清理过期验证码 {$deleted} 行");

        return self::SUCCESS;
    }
}
