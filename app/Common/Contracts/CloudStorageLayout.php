<?php

namespace App\Common\Contracts;

/** 云存储插件的存储布局契约（框架定契约 · 插件给实现）；⚠️ 公网基址与私有目录都是厂商私有知识 → 框架不猜，一律问插件。 */
interface CloudStorageLayout
{
    /**
     * 盘内相对路径 → 云端 object key。
     * ⚠️ 入参是去掉本地目录名的相对路径（如 `2026/11/x.zip`）—— 本地目录名归框架，云端前缀（插件的 `key_prefix` / `private_dir`）归插件。
     *
     * @param  string  $relativePath  去掉本地目录名的相对路径
     * @param  bool  $private  是否私有对象（决定用私有目录还是公有前缀）
     */
    public function objectKey(string $relativePath, bool $private): string;

    /**
     * 该插件的公网基址（不含尾部斜杠）—— 空串 = 框架走声明驱动的降级解析。
     * ⚠️ 必须与该插件上传时返回的 URL 同源（委托给它自己的 uploader）—— 框架自己拼会漏掉 bucket 与 scheme。
     */
    public function baseUrl(): string;
}
