<?php

/** 框架**api**文案包（en）—— **恒等包**：值 = 英文原文，兼作「key 登记表」。⚠️ **叶子名是语义 key**（不是英文原文）→ 改英文文案不会丢译文。 */
return [
    'user' => [
        'enter_sms_verification_code' => 'Enter the SMS verification code',
        'failed_verify_verification_code_msg' => 'Failed to verify the verification code: :msg',
        'signed' => 'Not signed in',
    ],
    'auth' => [
        '6_32_characters_include_letters_digits' => '6-32 characters, must include letters and digits',
        'failed_send_verification_email_msg' => 'Failed to send the verification email: :msg',
        'logged' => 'Logged in',
        'reset_password_first' => 'Please reset your password first',
        'signed_out' => 'Signed out',
        'verification_successful' => 'Verification successful',
    ],
    'common' => [
        'signed_token_expired' => 'Not signed in or the token has expired',
        'token_missing_required_permissions' => 'The token is missing the required permissions: :permissions',
    ],
];
