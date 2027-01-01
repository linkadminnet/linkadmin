<?php

namespace App\Common\Services\Attachment;

use App\Common\Contracts\CloudStorageDirectUpload;
use App\Common\Drivers\Addon\EngineContract;
use App\Common\Exceptions\DirectUploadException;
use App\Common\Exceptions\UploadException;
use App\Common\Models\Attachment;
use App\Common\Services\Locale\LocaleService;
use App\Common\Support\Storage\StorageDiskService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * 浏览器直传（文件从浏览器直接进云存储，不经过本站）的框架侧流程。三步：① `params` 校验 + 签名（发一张加密票据）→ ② 浏览器 PUT/POST 到云端 → ③ `complete` 凭票据落库；⚠️ **票据是唯一凭据**（key / 可见性 / 上限 / 归属全在里面，客户端改不了）；校验规则与中转**同一套**，落库前用 `stat()` 复核云端真实体积。
 */
class DirectUploadService
{
    /** 校验不通过（类型 / 大小 / 票据）—— 与中转端点同一个码。 */
    public const CODE_REJECTED = 4001;

    /** 未知 scope —— 与中转端点同一个码。 */
    public const CODE_SCOPE = 4002;

    /** 这次上传不该走直传（强制本地 / 内部档 / 插件没开直传）→ 前端回落服务端中转。 */
    public const CODE_UNAVAILABLE = 4005;

    /** 云存储侧报错（签名 / 合并 / 复核）。 */
    public const CODE_CLOUD = 4006;

    /** 票据有效期（秒）。 */
    private const TICKET_TTL = 3600;

    /** 分片签名的有效期（秒）—— 厂商对签名里的时间戳有 15 分钟偏差上限。 */
    public const PART_TTL = 900;

    /** 当前站点的直传实现（没装存储插件 / 插件没开直传 / 插件没实现契约 → null）。 */
    public function provider(): ?CloudStorageDirectUpload
    {
        $addon = StorageDiskService::activeStorageAddon();
        if ($addon === '') {
            return null;
        }

        $impl = EngineContract::resolveFor(CloudStorageDirectUpload::class, $addon);

        return ($impl instanceof CloudStorageDirectUpload && $impl->enabled()) ? $impl : null;
    }

    /**
     * 上传组件用：当前端能不能直传 + 三个端点地址（不能 → null，组件照常走中转）。
     *
     * @return array{params: string, complete: string, abort: string}|null
     */
    public function clientConfig(): ?array
    {
        if ($this->provider() === null) {
            return null;
        }

        $area = app(LocaleService::class)->areaFor(request());
        $prefix = match ($area) {
            LocaleService::AREA_ADMIN => 'admin.upload.direct.',
            LocaleService::AREA_WEB => 'web.upload.direct.',
            default => '',
        };

        if ($prefix === '' || ! Route::has($prefix.'params')) {
            return null;
        }

        return [
            'params' => route($prefix.'params'),
            'complete' => route($prefix.'complete'),
            'abort' => route($prefix.'abort'),
        ];
    }

    /**
     * ① 校验 + 签名。带 `ticket` = 给进行中的分片上传**续签**（分片签名 15 分钟就过期）。
     *
     * @param  array{ticket?: string, scope?: string, policy?: string|null, accept?: string, max_kb?: int|string|null,
     *              filename?: string, size?: int|string, mime?: string}  $input
     * @return array<string, mixed> 浏览器直传要用的全部参数
     *
     * @throws DirectUploadException
     */
    public function params(array $input, string $guard, ?int $userId): array
    {
        if (($input['ticket'] ?? '') !== '') {
            return $this->refreshParts((string) $input['ticket'], $guard, $userId);
        }

        $scope = trim((string) ($input['scope'] ?? 'default')) ?: 'default';
        $policy = UploadService::policy($scope);
        if ($policy === null) {
            throw new DirectUploadException(__('common.attachment.unknown_upload_scope_scope', ['scope' => $scope]), self::CODE_SCOPE);
        }

        try {
            $narrow = UploadService::narrowByAccept((string) ($input['accept'] ?? ''), $policy);
            $flags = UploadService::policyFlags($input['policy'] ?? null);
        } catch (UploadException $e) {
            throw new DirectUploadException($e->getMessage(), self::CODE_REJECTED);
        }

        // ⚠️ 强制本地 / 内部档**永不上云** → 没有直传这回事
        if ($flags['local'] || $flags['internal']) {
            throw new DirectUploadException(__('common.attachment.upload_stays_local_disk'), self::CODE_UNAVAILABLE);
        }

        $overrides = array_merge($policy, $narrow, $flags);
        $maxSize = $this->maxSize($overrides, $input['max_kb'] ?? null);

        $name = $this->sanitizeName((string) ($input['filename'] ?? ''));
        $size = (int) ($input['size'] ?? 0);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mime = $this->resolveMime($ext);

        try {
            app(UploadService::class)->validateMetadata($ext, $mime, $size, $overrides);
        } catch (UploadException $e) {
            throw new DirectUploadException($e->getMessage(), self::CODE_REJECTED);
        }

        $provider = $this->provider();
        if ($provider === null) {
            throw new DirectUploadException(__('common.attachment.direct_upload_enabled_site'), self::CODE_UNAVAILABLE);
        }

        $visibility = $flags['private'] ? 'private' : 'public';
        // ⚠️ key 由**框架**按插件的布局规则算（`CloudStorageLayout`）→ 与中转落云的 key 同形
        $safeExt = preg_match('/^[a-z0-9]{1,8}$/', $ext) === 1 ? $ext : 'bin';
        $key = StorageDiskService::objectKeyFor(date('Y/m').'/'.Str::uuid()->toString().'.'.$safeExt, $flags['private']);

        $ticket = [
            'key' => $key,
            'mode' => 'post',
            'upload_id' => null,
            'name' => $name,
            'mime' => $mime,
            'size' => $size,
            'max_size' => $maxSize,
            'visibility' => $visibility,
            'scope' => $scope,
            'disk' => StorageDiskService::activeStorageAddon(),
            'guard' => $guard,
            'uid' => $userId,
            'exp' => time() + self::TICKET_TTL,
        ];

        if ($size <= $provider->postMaxSize()) {
            $signed = $this->callCloud(fn () => $provider->signPost($key, $maxSize, $visibility, $mime));
            $out = [
                'mode' => 'post',
                'key' => $key,
                'host' => (string) $signed['host'],
                'fields' => (array) $signed['fields'],
            ];
        } else {
            if ($size > $provider->multipartMaxSize()) {
                // ⚠️ **回「不可用」而不是「超限」** —— 直传装不下这个文件时，浏览器应该**回落服务端中转**（中转没有插件的天花板）。
                throw new DirectUploadException(
                    __('common.attachment.file_large_direct_upload'),
                    self::CODE_UNAVAILABLE,
                );
            }
            $chunk = max(1, $provider->chunkSize());
            $partCount = (int) ceil($size / $chunk);
            $uploadId = $this->callCloud(fn () => $provider->initMultipart($key, $visibility, $mime));
            $ticket['mode'] = 'multipart';
            $ticket['upload_id'] = $uploadId;
            $out = [
                'mode' => 'multipart',
                'key' => $key,
                'upload_id' => $uploadId,
                'chunk_size' => $chunk,
                'parts' => $this->callCloud(fn () => $provider->signParts($key, $uploadId, $partCount)),
                'parts_expire_at' => time() + self::PART_TTL,
            ];
        }

        return $out + ['ticket' => $this->seal($ticket), 'expires_at' => $ticket['exp']];
    }

    /**
     * ③ 凭票据落库（分片模式先合并），并用云端**真实**体积复核。
     *
     * @param  array{ticket: string, parts?: array<int, array{number: int|string, etag: string}>}  $input
     *
     * @throws DirectUploadException
     */
    public function complete(array $input, string $guard, ?int $userId): Attachment
    {
        $ticket = $this->open((string) $input['ticket'], $guard, $userId);
        $provider = $this->provider();

        if ($ticket['mode'] === 'multipart') {
            // ⚠️ 分片清单先在框架侧校验完，再调云端（否则校验异常会被当成「云存储报错」）
            $parts = $this->normalizeParts($input['parts'] ?? [], $ticket);
            $this->callCloud(fn () => $provider->completeMultipart($ticket['key'], (string) $ticket['upload_id'], $parts, (string) $ticket['mime']));
        }

        $stat = $this->callCloud(fn () => $provider->stat($ticket['key']));
        $size = (int) ($stat['size'] ?? 0);

        // ⚠️ 客户端申报的体积不可信（分片模式云端不校验）→ 超限就删对象 + 拒
        if ($size <= 0 || $size > (int) $ticket['max_size']) {
            try {
                $provider->delete($ticket['key']);
            } catch (\Throwable $e) {
                Log::warning('[direct-upload] 清理超限对象失败', ['key' => $ticket['key'], 'error' => $e->getMessage()]);
            }
            throw new DirectUploadException(
                __('common.attachment.file_exceeds_size_limit', ['size' => $this->humanSize((int) $ticket['max_size'])]),
                self::CODE_REJECTED,
            );
        }

        return Attachment::create([
            'owner_type' => null,
            'owner_id' => null,
            'field' => null,
            'disk' => $ticket['disk'],
            'path' => $ticket['key'],
            'visibility' => $ticket['visibility'],
            'original_name' => $ticket['name'],
            'size' => $size,
            'mime' => (string) ($stat['mime'] ?? '') !== '' ? (string) $stat['mime'] : (string) $ticket['mime'],
            // ⚠️ 直传的文件**没经过本站** → 拿不到字节流，算不出 sha256 → hash 留空（别拿 ETag 冒充）
            'hash' => null,
            // ⚠️ 前端缩放 / 压缩参数（客户端在 complete 请求里带过来）
            'params' => UploadService::normalizeParams($input['params'] ?? null),
            'created_guard' => $guard,
            'created_by' => $userId,
        ]);
    }

    /**
     * 放弃上传（清掉云端残留分片）。票据过期也放行 —— 否则永远没机会清理。
     *
     * @param  array{ticket: string}  $input
     *
     * @throws DirectUploadException
     */
    public function abort(array $input, string $guard, ?int $userId): void
    {
        $ticket = $this->open((string) $input['ticket'], $guard, $userId, allowExpired: true);

        if ($ticket['mode'] === 'multipart') {
            $provider = $this->provider();
            $this->callCloud(fn () => $provider->abortMultipart($ticket['key'], (string) $ticket['upload_id']));
        }
    }

    /** 续签：分片签名过期后，用同一张票据换一批新的分片签名。 */
    private function refreshParts(string $ticket, string $guard, ?int $userId): array
    {
        $t = $this->open($ticket, $guard, $userId);
        if ($t['mode'] !== 'multipart') {
            throw new DirectUploadException(__('common.attachment.upload_ticket_invalid'), self::CODE_REJECTED);
        }

        $provider = $this->provider();
        $chunk = max(1, $provider->chunkSize());
        $partCount = max(1, (int) ceil(((int) $t['size']) / $chunk));

        return [
            'mode' => 'multipart',
            'key' => $t['key'],
            'upload_id' => $t['upload_id'],
            'chunk_size' => $chunk,
            'parts' => $this->callCloud(fn () => $provider->signParts($t['key'], (string) $t['upload_id'], $partCount)),
            'parts_expire_at' => time() + self::PART_TTL,
            'ticket' => $ticket,
            'expires_at' => $t['exp'],
        ];
    }

    /** 票据 → 明文载荷（校验有效期 / 归属 / 站点当前存储插件）。 */
    private function open(string $ticket, string $guard, ?int $userId, bool $allowExpired = false): array
    {
        try {
            $data = json_decode(Crypt::decryptString($ticket), true);
        } catch (\Throwable $e) {
            $data = null;
        }

        if (! is_array($data) || ! isset($data['key'], $data['mode'], $data['disk'], $data['max_size'])) {
            throw new DirectUploadException(__('common.attachment.upload_ticket_invalid'), self::CODE_REJECTED);
        }
        if (! $allowExpired && (int) ($data['exp'] ?? 0) < time()) {
            throw new DirectUploadException(__('common.attachment.upload_ticket_expired'), self::CODE_REJECTED);
        }
        if (($data['guard'] ?? null) !== $guard || ($data['uid'] ?? null) !== $userId) {
            throw new DirectUploadException(__('common.attachment.upload_ticket_other_account'), self::CODE_REJECTED);
        }
        if (($data['disk'] ?? '') !== StorageDiskService::activeStorageAddon() || $this->provider() === null) {
            throw new DirectUploadException(__('common.attachment.direct_upload_enabled_site'), self::CODE_UNAVAILABLE);
        }

        return $data;
    }

    private function seal(array $ticket): string
    {
        return Crypt::encryptString((string) json_encode($ticket, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * 分片清单归一化 + 连续性校验（1..N，缺一片云端就合不上）。
     *
     * @param  array<int, array{number: int|string, etag: string}>  $parts
     * @return array<int, array{number: int, etag: string}>
     */
    private function normalizeParts(array $parts, array $ticket): array
    {
        $chunk = max(1, $this->provider()->chunkSize());
        $expected = max(1, (int) ceil(((int) $ticket['size']) / $chunk));

        $numbers = array_map(fn ($p) => (int) ($p['number'] ?? 0), $parts);
        sort($numbers);

        if (count($parts) !== $expected || $numbers !== range(1, $expected)) {
            throw new DirectUploadException(__('common.attachment.uploaded_parts_incomplete'), self::CODE_REJECTED);
        }

        return array_map(fn ($p) => [
            'number' => (int) $p['number'],
            'etag' => trim((string) $p['etag'], '"'),
        ], $parts);
    }

    /** 本次上传的体积上限：scope / 全局配置优先，`max_kb`（客户端给的）只能收紧。 */
    private function maxSize(array $overrides, mixed $maxKb): int
    {
        $max = isset($overrides['max_file_size'])
            ? (int) $overrides['max_file_size']
            : (int) config('upload.max_file_size', 10 * 1024 * 1024);

        if ($maxKb !== null && (int) $maxKb > 0) {
            $max = min($max, (int) $maxKb * 1024);
        }

        return $max;
    }

    /**
     * 本次上传的 MIME —— **按后缀推**，完全不采信客户端申报的值。⚠️ 直传时服务器**看不到文件内容** → 客户端申报的 MIME 是自说自话；落库 / 对象元数据都用后缀推出来的这个（白名单也按它判）。
     */
    private function resolveMime(string $ext): string
    {
        return UploadService::mimeForExtension($ext);
    }

    /** 清理客户端文件名（只留 basename + 去掉控制字符 + 截断 200 字符）。 */
    private function sanitizeName(string $name): string
    {
        $base = basename(str_replace('\\', '/', trim($name)));
        $base = preg_replace('/[\x00-\x1F\x7F]/u', '', $base) ?? '';

        return mb_substr($base, 0, 200);
    }

    /** 调云存储插件 —— 失败只给通用文案，细节进日志（不把厂商报错原样吐给用户）。 */
    private function callCloud(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (\Throwable $e) {
            Log::error('[direct-upload] 云存储调用失败', ['error' => $e->getMessage()]);

            throw new DirectUploadException(__('common.attachment.cloud_storage_rejected_upload'), self::CODE_CLOUD);
        }
    }

    private function humanSize(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.'B';
        }
        if ($bytes < 1048576) {
            return round($bytes / 1024, 1).'KB';
        }
        if ($bytes < 1073741824) {
            return round($bytes / 1048576, 1).'MB';
        }

        return round($bytes / 1073741824, 1).'GB';
    }
}
