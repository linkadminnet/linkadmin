<?php

/** 框架**api**文案包（zh_CN）—— 嵌套形态：`模块 => 叶子 => 译文`。⚠️ **叶子名是语义 key**（不是英文原文）→ 改英文文案不会丢译文。 */
return [
    'user' => [
        'enter_sms_verification_code' => '请输入短信验证码',
        'failed_verify_verification_code_msg' => '验证码校验失败: :msg',
        'signed' => '未登录',
    ],
    'auth' => [
        '6_32_characters_include_letters_digits' => '6-32 位，且必须包含字母和数字',
        'failed_send_verification_email_msg' => '验证码邮件发送失败: :msg',
        'logged' => '登录成功',
        'reset_password_first' => '请先重置密码',
        'signed_out' => '已退出',
        'verification_successful' => '验证成功',
    ],
    'common' => [
        'signed_token_expired' => '未登录或 token 失效',
        'token_missing_required_permissions' => 'token 缺少所需权限：:permissions',
    ],
];
