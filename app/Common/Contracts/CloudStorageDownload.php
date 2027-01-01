<?php

namespace App\Common\Contracts;

/**
 * 云存储插件的「带文件名 + 带时效」的直链契约（框架定契约 · 插件给实现 · 可选）。⚠️ 私有对象没有公网直链 → 下载走带时效的签名 URL，且要带上建议文件名。
 */
interface CloudStorageDownload
{
    /**
     * 带**文件名**的带时效直链。
     *
     * @param  string  $key  object key（附件的 path，如 `private/2026/11/x.zip`）
     * @param  int  $ttl  有效期（秒）
     * @param  string  $filename  建议的文件名（如 `yunstep-1.0.0.zip`）
     */
    public function signedUrlWithName(string $key, int $ttl, string $filename): string;
}
