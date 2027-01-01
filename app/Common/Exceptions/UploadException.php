<?php

namespace App\Common\Exceptions;

use RuntimeException;

/** 上传过程中的业务异常（mime / 后缀 / 大小 / 写盘失败）—— 控制器捕获后转 JSON 返回前端，避免冒泡成 500。 */
class UploadException extends RuntimeException {}
