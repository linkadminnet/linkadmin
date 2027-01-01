<?php

namespace App\Common\Contracts;

/**
 * 云存储插件的「浏览器直传」契约（框架定契约 · 插件给实现 · 可选）。
 * ⚠️ 直传绕过 `UploadService`（文件不经过本站）→ 不触发 `UploadStarting` / `UploadCompleted`；签名算法 / bucket 域名 / 分片规则归插件。
 */
interface CloudStorageDirectUpload
{
    /** 站点当前是否走直传（插件自己的「上传模式」开关）。 */
    public function enabled(): bool;

    /**
     * 单请求直传的文件上限（字节）—— 超过它走分片。
     * ⚠️ 插件自己的天花板；框架另有全局上限（`upload.max_file_size`）→ 取更小的那个。
     */
    public function postMaxSize(): int;

    public function chunkSize(): int;

    /**
     * 分片上传的文件上限（字节）—— 直传的总天花板。
     * ⚠️ 超过它 → 框架回「不可用」→ 浏览器回落服务端中转（不是报错）。
     */
    public function multipartMaxSize(): int;

    /**
     * 单请求直传的表单签名（PostObject 类）。
     *
     * @param  string  $key  object key（框架按 `CloudStorageLayout` 算好）
     * @param  int  $maxSize  字节上限（写进签名策略）
     * @param  string  $visibility  public | private（决定对象 ACL）
     * @param  string  $mime  **服务端定的** MIME（已过白名单）→ 写进签名策略并作为表单字段
     * @return array{host: string, fields: array<string, string>}
     *                                                            fields = 要按此顺序原样 POST 给 host 的表单字段（`file` 由框架的浏览器端追加，恒在最后）
     *                                                            ⚠️ 顺序敏感 —— 部分厂商要求 `key` 必须是第一个字段（OSS PostObject）→ 顺序由插件决定。
     */
    public function signPost(string $key, int $maxSize, string $visibility, string $mime): array;

    /**
     * 发起分片上传 → uploadId。
     *
     * @param  string  $mime  **服务端定的** MIME（已过白名单）→ 作为对象的 Content-Type
     */
    public function initMultipart(string $key, string $visibility, string $mime): string;

    /**
     * 给分片上传的每一片签 PUT 地址与请求头（签名有时效 → 传太久要续签）。
     * ⚠️ headers 必须原样发出（一个字节都不能改）—— 它们是签名串的一部分。
     *
     * @return array<int, array{
     *     number: int,
     *     url: string,
     *     headers: array<string, string>,
     *     etag_source?: array{type: 'header'|'body', name: string}
     * }>
     *                                                  etag_source = 这一片的块标识从响应哪儿取（默认 `{type:'header', name:'ETag'}`；七牛分片放响应体 JSON 里 → `{type:'body', name:'etag'}`）
     */
    public function signParts(string $key, string $uploadId, int $partCount): array;

    /**
     * 合并分片。
     *
     * @param  array<int, array{number: int, etag: string}>  $parts
     * @param  string  $mime  **服务端定的** MIME（有的厂商在合并这步才写对象的类型 → 客户端改不了）
     */
    public function completeMultipart(string $key, string $uploadId, array $parts, string $mime = ''): void;

    /** 放弃分片上传（清理云端残留分片）。 */
    public function abortMultipart(string $key, string $uploadId): void;

    /**
     * 云端对象的**真实**大小与类型 —— 框架落库前复核（客户端申报的体积不可信）。
     *
     * @return array{size: int, mime: string}
     */
    public function stat(string $key): array;

    /** 删掉一个云端对象（复核不通过时清理）。 */
    public function delete(string $key): void;
}
