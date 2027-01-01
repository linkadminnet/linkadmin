<?php

namespace App\Common\Controllers\Media;

use App\Common\Services\Attachment\PrivateFileLinkService;
use App\Common\Support\Storage\StoragePath;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Storage;

/**
 * `GET /media/file?path=…&exp=…&sig=…&name=…` —— 本地私有文件的签名直链端点；不做登录鉴权，凭 URL 上的 HMAC 签名 + 有效期。
 * ⚠️ 只服务本地私有文件（`private/` 段）—— 内部档（`internal/`）不给地址。
 */
class PrivateFileController extends Controller
{
    public function __construct(private PrivateFileLinkService $links) {}

    public function __invoke(Request $request)
    {
        $path = (string) $request->query('path', '');
        $exp = (int) $request->query('exp', 0);
        $sig = (string) $request->query('sig', '');
        $name = (string) $request->query('name', '');

        abort_if($path === '' || $sig === '', 404);

        // ⚠️ 先验签、再看路径 —— 反了会让「内部档路径」在验签前就暴露存在性。
        abort_unless(
            $this->links->verify($path, $exp, $sig, $name),
            403,
            __('common.attachment.link_invalid_expired')
        );

        abort_unless($this->links->isPrivatePath($path), 404);

        $diskPath = StoragePath::diskPath($path);

        // ⚠️ 先确认文件在 → 否则 `download()` 抛异常 → 500（文件被手工删过 / 换了 checkout）
        abort_unless(is_file(Storage::disk('local')->path($diskPath)), 404);

        $response = Storage::disk('local')->download($diskPath, $name !== '' ? $name : basename($path));

        // ⚠️ 签名链接是「持有即有效」→ 不许中间层 / 浏览器缓存（`headers->set` 对两种响应都成立）。
        $response->headers->set('Cache-Control', 'private, no-store');

        return $response;
    }
}
