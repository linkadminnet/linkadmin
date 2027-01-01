<?php

namespace App\Common\Services\Editor;

use App\Common\Models\Attachment;
use App\Common\Services\Attachment\AttachmentService;

/**
 * 富文本编辑器**上传响应形状**注册表 —— 各编辑器要的 JSON 形状不同（UEditor `{state,url}` / CKEditor `{uploaded,url}` …）。
 * ⚠️ 形状由各自的 addon 在 `plugin.php` 注册，框架只给机制 + `generic` 兜底 → 新增编辑器插件不需要改框架。
 */
final class EditorShapeRegistry
{
    /** @var array<string, array{fields: array<int,string>, success: callable|null, fail: callable|null, config: callable|null, scope: string|null}> */
    private array $shapes = [];

    /**
     * @param  array{fields?: array<int,string>, success?: callable, fail?: callable, config?: callable, scope?: string}  $spec
     *        `fields` = 上传表单字段名候选（按优先级探测）；`success` / `fail` = 响应体闭包；`config` = `GET ?action=config` 的响应体闭包；`scope` = 上传范围，缺省 `image`
     */
    public function register(string $name, array $spec): void
    {
        $this->shapes[$name] = [
            'fields' => array_values((array) ($spec['fields'] ?? ['file'])),
            'success' => $spec['success'] ?? null,
            'fail' => $spec['fail'] ?? null,
            'config' => $spec['config'] ?? null,
            'scope' => isset($spec['scope']) ? (string) $spec['scope'] : null,
        ];
    }

    public function get(string $name): ?array
    {
        return $this->shapes[$name] ?? null;
    }

    /** 框架自带的通用形状 —— addon 没注册自己的形状时兜底（框架 DTO + 统一信封）。 */
    public function registerGeneric(): void
    {
        $this->register('generic', [
            'fields' => ['file'],
            'success' => fn (Attachment $a) => app(AttachmentService::class)->toDto($a),
            'fail' => fn (string $m) => ['code' => 4001, 'message' => $m, 'data' => null],
        ]);
    }
}
