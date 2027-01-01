<?php

namespace App\Common\Services\Attachment;

use App\Common\Contracts\CloudStorageDownload;
use App\Common\Contracts\CloudStorageProvider;
use App\Common\Drivers\Addon\EngineContract;
use App\Common\Models\Attachment;
use App\Common\Support\Storage\StorageDiskService;
use Illuminate\Support\Facades\Log;

/**
 * 附件的「**可下载地址**」解析 —— 统一走这里。
 * ⚠️ **本地私有盘走框架自己的签名直链**（`/media/file?…&sig=…`）—— 不靠登录态，靠 URL 上的 HMAC 签名 + 有效期（见 {@see PrivateFileLinkService}）。
 */
class AttachmentUrlService
{
    /** 签名直链的默认有效期（秒）—— 与云端签名同口径。 */
    public const DEFAULT_TTL = 300;

    /**
     * 解析成「客户端可以直接 GET 的 URL」。
     * ⚠️ 云端直链默认不带 `Content-Disposition` ⇒ 文件名靠 `response-content-disposition` 追加（见 appendDisposition()）。
     *
     * @param  Attachment  $att  附件
     * @param  string|null  $filename  建议的文件名（如 `yunstep-1.0.0.zip`）
     * @param  int  $ttl  签名有效期（秒）
     *
     * @throws \RuntimeException 本地私有盘没有可对外地址 / 存储插件没提供签名能力
     */
    public function resolve(Attachment $att, ?string $filename = null, int $ttl = self::DEFAULT_TTL): string
    {
        $disk = (string) $att->disk;
        $name = $this->safeFilename($filename) ?: $this->safeFilename($att->original_name);

        // ⚠️ **内部档永远不给地址** —— 只有程序能读（`StorageResourceService::internalPath()`）
        if ($att->isInternal()) {
            throw new \RuntimeException(__('common.attachment.storage_internal_no_download_url'));
        }

        // ---- 云盘（磁盘标识 = 存储插件名）----
        if (StorageDiskService::isCloudDisk($disk)) {
            // ⚠️ **一律加签**（不管对象本身是不是 public）—— 签名只证明「谁在什么时间被授权」，与对象 ACL 无关；**按磁盘精确取 provider** —— 取「胜出者」会拿到别家厂商的签名规则 → 链接直接 403。
            $provider = $this->cloudProvider($disk);
            if (! $provider instanceof CloudStorageProvider) {
                throw new \RuntimeException(__('common.attachment.storage_no_signed_url'));
            }

            // ① 插件实现了「带文件名」契约 → 用它的（**各家签名规则不同，框架不猜**）
            if ($name !== '') {
                $namer = $this->downloadProvider($disk);
                if ($namer instanceof CloudStorageDownload) {
                    try {
                        return $namer->signedUrlWithName((string) $att->path, $ttl, $name);
                    } catch (\Throwable $e) {
                        Log::warning('[attachment-url] 带文件名的签名失败，回落普通签名', [
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            }

            $url = $provider->signedUrl((string) $att->path, $ttl);

            // ② 回落：追加**未签名**的 `response-content-disposition`（COS / S3 / 七牛认这个参数；OSS 忽略它 ⇒ 只是文件名不生效）
            return $name !== '' ? $this->appendDisposition($url, $name) : $url;
        }

        // ---- 本地盘 ----
        if (! StorageDiskService::isLocalDisk($disk)) {
            throw new \RuntimeException(__('common.attachment.file_disk_available_disk', ['disk' => $disk]));
        }

        // ⚠️ **本地私有盘**（`serve=false`）→ 框架自带的**签名直链**（`/media/file?…&sig=…`）→ 外部系统可凭链接取文件。
        if (! $this->isPublicLocalDisk($disk)) {
            $url = app(PrivateFileLinkService::class)->url((string) $att->path, $name, $ttl);
            if ($url === null) {
                throw new \RuntimeException(__(
                    'common.attachment.storage_private_disk_no_public_url',
                    ['disk' => $disk]
                ));
            }

            return $url;
        }

        // 本地 public 盘 → 公开 URL（本来就是公开的，不需要签）
        $url = StorageDiskService::url($disk, (string) $att->path);
        if ($url === null || $url === '') {
            throw new \RuntimeException(__('common.attachment.file_disk_available_disk', ['disk' => $disk]));
        }

        return $url;
    }

    /**
     * 在直链上追加 `response-content-disposition`（**未签名**）。
     * ⚠️ COS / S3 的 `response-*` 参数**不参与签名** ⇒ 追加即可让浏览器按指定文件名保存。
     */
    private function appendDisposition(string $url, string $filename): string
    {
        $value = 'attachment; filename="'.str_replace('"', '', $filename).'"';
        $sep = str_contains($url, '?') ? '&' : '?';

        return $url.$sep.'response-content-disposition='.rawurlencode($value);
    }

    /**
     * 文件名清洗 —— 只留下**能安全放进响应头 / URL** 的字符。
     * ⚠️ 去掉路径分隔符、控制字符、引号（防响应头注入 / 破坏 Content-Disposition）。
     */
    public function safeFilename(?string $name): string
    {
        $name = str_replace('\\', '/', (string) $name);
        $name = basename(trim($name));
        // ⚠️ 反斜杠在**单引号** PHP 字面量里要写 `\\\\`（正则里才是 `\\`）—— 少写一个 → 正则**不闭合** → preg 返 null → 文件名变空串。
        $name = preg_replace('~[\x00-\x1F\x7F"\\\\/]~u', '', $name) ?? '';
        $name = trim($name);

        return $name === '' ? '' : mb_substr($name, 0, 120);
    }

    /**
     * 给一个**云端对象地址**签一条带时效的授权直链。
     * ⚠️ **只认「当前存储插件自己的公有基址」下的地址** —— 外部地址签不了。
     *
     * @param  string  $url  云端对象地址
     * @param  int  $ttl  有效期（秒）
     */
    public function signedUrlForStorageUrl(string $url, int $ttl = self::DEFAULT_TTL): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $cloudAddon = StorageDiskService::activeStorageAddon();
        if ($cloudAddon === '') {
            return null;
        }

        $base = StorageDiskService::cloudBaseUrl($cloudAddon);
        if ($base === '' || ! str_starts_with($url, rtrim($base, '/').'/')) {
            return null;
        }

        $key = ltrim(substr($url, strlen(rtrim($base, '/'))), '/');

        $provider = $this->cloudProvider($cloudAddon);
        if (! $provider instanceof CloudStorageProvider) {
            return null;
        }

        return $provider->signedUrl($key, $ttl);
    }

    /** 本地盘是不是**公开**的 → 以 `visibility` 为准（`serve` 只管「要不要注册路由」，与公开性无关）。 */
    private function isPublicLocalDisk(string $disk): bool
    {
        // ⚠️ **不能拿 `serve` 判公开性** —— public 盘 serve=false（公开附件靠 `public/storage` 软链出图），按 serve 判会把**公开附件误判成私有** → resolve() 抛错。
        return (string) config('filesystems.disks.'.$disk.'.visibility') === 'public';
    }

    /**
     * 某个存储插件的「**带文件名**」实现（{@see CloudStorageDownload}）—— 没有 → null。
     * ⚠️ 走引擎的 AddonService 注册表：框架**不反向依赖插件类**；**按磁盘（= 插件名）精确取** —— 取「胜出者」会拿到别家厂商的签名规则。
     */
    private function downloadProvider(string $disk): ?CloudStorageDownload
    {
        return EngineContract::resolveFor(CloudStorageDownload::class, $disk);
    }

    /** 某个存储插件的签名下载实现（{@see CloudStorageProvider}）—— 没有 → null。 */
    private function cloudProvider(string $disk): ?CloudStorageProvider
    {
        return EngineContract::resolveFor(CloudStorageProvider::class, $disk);
    }
}
