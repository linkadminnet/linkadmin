<?php

namespace App\Common\Exceptions;

/**
 * 邮件投递失败 → API 码 6105（通道配了但发不出去：连不上 / 认证失败 / 模板缺失 …）。
 * ⚠️ 与 {@see MailConfigException} 分开：一个「没配」，一个「配了但失败」——排查方向不同。
 */
class MailDeliveryException extends MailException
{
    /** 邮件投递失败 → API 码 6105。 */
    public const DEFAULT_API_CODE = 6105;
}
