<?php

/* ⚠️ 中文包 `lang/zh_CN/validation.php` **必须完整**（框架只带 en，没有 zh_CN）。 */

return [

    /* 规则名 → 规则名下的具体场景（required / min / different …）。 */
    'custom' => [
        'password' => [
            'different' => 'The new password must be different from the current one.',
            'min' => 'The password must be at least :min characters.',
        ],
        'current_password' => [
            'required' => 'Please enter your current password.',
        ],
        'invite_code' => [
            'required' => 'Please enter the invite code.',
        ],
    ],

    /* 校验失败时用来替换 `:attribute` 占位符 —— 不写就显示字段原始名（account / nickname …）。 */

    'attributes' => [
        'account' => 'Account',
        'action' => 'Action',
        'avatar' => 'Avatar',
        'avatar_url' => 'Avatar',
        'category_id' => 'Category',
        'code' => 'Verification code',
        'confirm_password' => 'Password confirmation',
        'content' => 'Content',
        'current_password' => 'Current password',
        'email' => 'Email',
        'file' => 'File',
        'from' => 'Start time',
        'groups' => 'Role groups',
        'guard_name' => 'Permission group',
        'id' => 'ID',
        'id_no' => 'ID number',
        'length' => 'Length',
        'level' => 'Level',
        'license_url' => 'ID document photo',
        'login' => 'Account',
        'login_count_daily' => 'Daily login count',
        'login_count_hourly' => 'Hourly login count',
        'login_count_total' => 'Total login count',
        'mobile' => 'Phone number',
        'name' => 'Name',
        'new_password' => 'New password',
        'nickname' => 'Nickname',
        'page' => 'Page',
        'password' => 'Password',
        'password_confirmation' => 'Password confirmation',
        'per_page' => 'Items per page',
        'phone' => 'Phone number',
        'q' => 'Keyword',
        'real_name' => 'Full name',
        'resource' => 'Resource',
        'scene' => 'Scene',
        'search' => 'Search keyword',
        'size' => 'Size',
        'sms_code' => 'SMS verification code',
        'status' => 'Status',
        'tags' => 'Tags',
        'template' => 'Template',
        'title' => 'Title',
        'to' => 'End time',
        'type' => 'Type',
        'upload_token' => 'Upload token',
        'user_id' => 'User',
        'username' => 'Username',
        'values' => 'Values',
    ],

];
