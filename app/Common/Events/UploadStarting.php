<?php

namespace App\Common\Events;

use Illuminate\Http\UploadedFile;

/**
 * 上传前事件。插件可修改配置 / 追加白名单 / 拒绝上传 / 替换文件本身。
 * 用法：`Event::listen(UploadStarting::class, function (UploadStarting $e) { … })`
 */
class UploadStarting
{
    /**
     * @param  string  $guard  'admin' | 'web'，仅用于溯源（uploaded_by_guard）
     * @param  int|null  $userId  上传者 user id
     * @param  array{
     *     allowed_extensions?: string[],
     *     allowed_mimes?:      string[],
     *     max_file_size?:      int,
     *     local?:              bool,   // true = 一定落本地（不上云）
     *     private?:            bool,   // true = 不可直接访问
     * }  $overrides  引用。插件可追加 / 修改这些键。
     * @param  array{
     *     local:       bool,
     *     private:     bool,
     *     visibility:  string,
     *     local_disk:  string,
     *     local_dir:   string,
     *     public_dir:  string,
     *     private_dir: string,
     *     cloud_disk:  ?string,
     * }  $policy  已解析的落盘策略（只读参考）。
     *             ⚠️ 插件若改了 `$e->overrides['local'|'private']`，框架会在事件后重算策略 → 这里看到的可能不是最终值。
     */
    public function __construct(
        public UploadedFile $file,
        public string $guard = 'web',
        public ?int $userId = null,
        public array $overrides = [],
        public array $policy = [],
    ) {}
}
