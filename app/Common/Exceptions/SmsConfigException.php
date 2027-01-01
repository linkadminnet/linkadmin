<?php

namespace App\Common\Exceptions;

/** 配置 / 参数错误：active provider 未配、手机号格式错、模板未注册。 */
class SmsConfigException extends SmsException
{
    /** 配置 / 参数错 → API 码 6003。 */
    public const DEFAULT_API_CODE = 6003;
}
