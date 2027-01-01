<?php

namespace App\Common\Exceptions;

/**
 * 邮件服务未配置 → API 码 6104。
 * ⚠️ 通道是 `log` / `array`（只写日志不投递）或 SMTP 关键项缺失时，绝不能回「重置链接已发送」——用户永远收不到邮件。
 */
class MailConfigException extends MailException
{
    public const DEFAULT_API_CODE = 6104;
}
