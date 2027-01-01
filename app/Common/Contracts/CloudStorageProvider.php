<?php

namespace App\Common\Contracts;

/** 云存储插件的「私有对象签名下载」契约（框架定契约 · 插件给实现）；⚠️ 对象设成私有后没有公网直链，鉴权下载端点要跳到带时效的签名 URL。 */
interface CloudStorageProvider
{
    /**
     * 生成私有对象的带时效直链。
     *
     * @param  string  $key  object key（附件的 path，如 `private/2026/11/x.pem`）
     * @param  int  $ttl  有效期秒数（建议 300 —— 链接进了日志 / referer 就等于泄露）
     * @return string 可直接 GET 的完整 URL
     */
    public function signedUrl(string $key, int $ttl): string;
}
