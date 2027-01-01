<?php

/**
 * upload.php —— 全局上传配置（类型限制 + 目录名 + 基础压缩）；三个目录名 = 附件 path 的第一段（uploads/ 公开 · private/ 私有 · internal/ 内部）。
 * ⚠️ 落盘位置（本地/云端 · 公开/私有/内部）由上传按钮上的 local / private / internal 三个标志决定，不在这里配。
 */

return [

    // 公开子目录名（本地 public 盘 + 云端 object key 共用）
    'public_dir' => env('UPLOAD_PUBLIC_DIR', 'uploads'),

    // 私有目录名 → 附件 path 的第一段（落 local 盘；写进 path 而不是盘根 → 改配置后老文件仍按旧目录名解析）
    'private_dir' => env('UPLOAD_PRIVATE_DIR', 'private'),

    // 内部目录名 → 附件 path 的第一段（落 internal 盘；只有程序能读）
    'internal_dir' => env('UPLOAD_INTERNAL_DIR', 'internal'),

    // 「强制本地」标记段 → 勾了 local 的文件，path 第一段加它（如 local/uploads/…）
    // ⚠️ 只给「强制留在本地」的文件加 —— 公开文件不加（加了会让已发出的公开 URL 全部失效），云端文件也不加（云端路径 = 插件的 object key）
    'local_prefix' => env('UPLOAD_LOCAL_PREFIX', 'local'),

    // 默认上限 10MB，超过被 UploadService 直接拒绝
    'max_file_size' => (int) env('UPLOAD_MAX_FILE_SIZE', 10 * 1024 * 1024),

    /**
     * 分片上传（**服务端中转**）—— 大文件拆成「一片一请求」，绕开 PHP 单请求的上传上限；总大小仍受 `max_file_size` / scope 上限约束（分片不放大任何上限）。
     * ⚠️ **分片大小必须 ≤ PHP 的 `upload_max_filesize`**（超了每一片都被 PHP 拒）；只管「浏览器 → 本站 → 落盘」，浏览器直传的分片由存储插件自己定。
     */
    'chunk' => [
        // 开关（默认关）—— 开启后多出 4 条路由 + 一个临时分片目录（local 盘内，不在 public 盘下）
        'enabled' => (bool) env('UPLOAD_CHUNK_ENABLED', false),

        // 分片大小（字节）—— 浏览器按它切；服务端按它校验每片的上限（默认 2MB = PHP 默认 upload_max_filesize）
        'chunk_size' => (int) env('UPLOAD_CHUNK_SIZE', 2 * 1024 * 1024),

        // 单个文件最多多少片（防御：声明 1TB 的文件会切出 50 万片）
        'max_chunks' => (int) env('UPLOAD_CHUNK_MAX_CHUNKS', 2000),

        // 临时分片的存活时间（秒）—— 超时的目录由 `system:purge-upload-chunks` 清掉
        'ttl' => (int) env('UPLOAD_CHUNK_TTL', 3600),
    ],

    /**
     * 全局允许的后缀（小写，不含点）。
     * ⚠️ 空数组 = 不限制（只受 block_svg 约束）→ env 配错成空值等于把白名单敞开，所以 env 为空时回落到默认清单。
     */
    'allowed_extensions' => (static function (): array {
        $fromEnv = array_filter(array_map('trim', explode(',', (string) env('UPLOAD_ALLOWED_EXT', ''))));

        return $fromEnv !== [] ? $fromEnv : [
            'jpg', 'jpeg', 'png', 'gif', 'webp',
            'pdf', 'zip',
            'doc', 'docx', 'xls', 'xlsx',
            'txt', 'csv',
        ];
    })(),

    /** 全局允许的 MIME 类型（小写）。空数组 = 不限制 —— 同上，env 为空时回落到默认清单。 */
    'allowed_mimes' => (static function (): array {
        $fromEnv = array_filter(array_map('trim', explode(',', (string) env('UPLOAD_ALLOWED_MIME', ''))));

        return $fromEnv !== [] ? $fromEnv : [
            'image/jpeg',
            'image/png',
            'image/gif',
            'image/webp',
            'application/pdf',
            'application/zip',
            'application/msword',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.ms-excel',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'text/plain',
            'text/csv',
        ];
    })(),

    // SVG 黑名单：永远拒绝 svg（XSS 风险），优先于上面两层白名单
    'block_svg' => (bool) env('UPLOAD_BLOCK_SVG', true),

    /**
     * 同内容去重 —— sha256 相同、且**位置完全对得上**（档位 / 盘 / 类别段 / 强制本地标记）时，直接复用现成那份附件（**不落盘、不建行**）。
     * ⚠️ **跨档位一律不复用**（拿 `public` 顶替 `internal` = 公网能直接下载 = 越权，宁可多存一份）；**不按上传者隔离** —— 同一身份域内谁传过同一份都复用。
     */
    'dedupe' => [
        'enabled' => (bool) env('UPLOAD_DEDUPE_ENABLED', true),

        /**
         * 复用范围：`site` = **全站共享**（跨人、跨身份域）；`guard` = 只在同一身份域内共享。
         * ⚠️ 跨域共享会让附件行的 `created_by` 指向另一套 id → 按归属做校验的逻辑会「取错人」。
         */
        'scope' => (string) env('UPLOAD_DEDUPE_SCOPE', 'site'),
    ],

    /**
     * 图片压缩（框架基础能力）—— 落盘前把图片缩到上限尺寸并按质量重编码。
     * ⚠️ 默认关闭 —— 开启会改变所有站点的上传产物（图片被缩放 / 重编码），该由站点自己决定。
     */
    'compress' => [
        'enabled' => (bool) env('UPLOAD_COMPRESS_ENABLED', false),

        // 最大宽高（**只缩不放**）；0 = 该维度不限
        'max_width' => (int) env('UPLOAD_COMPRESS_MAX_WIDTH', 1920),
        'max_height' => (int) env('UPLOAD_COMPRESS_MAX_HEIGHT', 1920),

        // 重编码质量 1-100（仅 jpeg / webp 生效；png 是无损的，走最高压缩级别）
        'quality' => (int) env('UPLOAD_COMPRESS_QUALITY', 85),

        // 小于这个字节数不压（压了也省不下几个字节，还白费 CPU）
        'min_size' => (int) env('UPLOAD_COMPRESS_MIN_SIZE', 50 * 1024),

        // ⚠️ **保留原图** —— 开启后，压缩掉的原图会另存一份（同名加 `-original` 后缀），
        //    地址记进 `sys_attachment.original_path`（不开启就没有这一列的值）。
        'keep_original' => (bool) env('UPLOAD_COMPRESS_KEEP_ORIGINAL', false),

        // 参与压缩的 mime（gif 不在其中 —— 动图缩放要逐帧处理）
        'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
    ],

    /**
     * 上传范围（scope）—— 服务端定义的白名单，前端只能选名字、不能自定义策略。
     * ⚠️ 未知 scope 一律 422 —— 绝不「找不到就用默认」（那等于让客户端绕过私有盘策略）。
     */
    'scopes' => [

        // 默认范围：不覆盖任何策略 → 走全局配置（全局白名单 + 按钮标志决定位置）
        'default' => [],

        // 图片：只收图片（MIME + 扩展名双限 → 非图片一律拒）
        // ⚠️ MIME 用 `image/*` 通配 —— 同一后缀在不同来源的 MIME 不一致（.avif / .heic 各家不同）
        'image' => [
            'allowed_extensions' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'ico', 'avif'],
            'allowed_mimes' => ['image/*'],
        ],

        // 视频：只收视频（⚠️ 除 `video/*` 外还要列 `application/*` 那几个 —— 浏览器声明 `video/mp4`，而 Symfony 按扩展名猜的是 `application/mp4` → 只列一种会误拒）
        'video' => [
            'allowed_extensions' => ['mp4', 'webm', 'mov', 'avi', 'mkv', 'm4v'],
            'allowed_mimes' => [
                'video/*',
                'application/mp4', 'application/x-matroska', 'application/x-msvideo',
            ],
            'max_file_size' => 200 * 1024 * 1024,
        ],

        // 头像：图片 + 更小上限（5MB）
        'avatar' => [
            'allowed_extensions' => ['jpg', 'jpeg', 'png', 'webp'],
            'allowed_mimes' => ['image/*'],
            'max_file_size' => 5 * 1024 * 1024,
        ],

        'document' => [
            'allowed_extensions' => ['pdf', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'csv'],
            'allowed_mimes' => [
                'application/pdf',
                'application/msword',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
                'application/vnd.ms-excel',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'text/plain', 'text/csv',
                // ⚠️ docx / xlsx 的**内容嗅探**结果是 application/zip（它们就是 zip 包）
                'application/zip',
            ],
        ],

        // 插件包（市场 ZIP）：只收 zip
        'package' => [
            'allowed_extensions' => ['zip'],
            'allowed_mimes' => ['application/zip', 'application/x-zip-compressed'],
            'max_file_size' => 50 * 1024 * 1024,
        ],

        // 证书 / 密钥：极窄白名单；⚠️ `allowed_mimes => []` = 该维度不限制（不写这一行会被全局 MIME 清单挡掉）
        // ⚠️ `force_private` = **强制落私有盘**（凭据落 public 盘 = 公网可直接下载 = 私钥泄露）；不能只靠按钮上的 `private` —— **令牌缺失时标志全是 false** → fail-open。
        'cert' => [
            'allowed_extensions' => ['pem', 'crt', 'cer', 'key', 'p12', 'pfx'],
            'allowed_mimes' => [],
            'max_file_size' => 512 * 1024,
            'force_private' => true,
        ],

        // 压缩包 + 文档（附件包 / 手册 / 模板）
        'archive' => [
            'allowed_extensions' => ['zip', 'rar', '7z', 'tar', 'gz'],
            'allowed_mimes' => [
                'application/zip', 'application/x-zip-compressed',
                'application/vnd.rar', 'application/x-rar-compressed',
                'application/x-7z-compressed', 'application/gzip', 'application/x-tar',
            ],
            'max_file_size' => 100 * 1024 * 1024,
        ],

    ],

];
