<?php

return [
    /*
     * view 接管 hook：任何 addon 都能 set 下列 key 接管 framework view —— 接管 = framework 完全不知道 addon 存在。
     * 例：config(['web.auth.login.view_path' => 'addons-<name>::web.auth.login'])
     */
    'auth' => [
        'login' => ['view_path' => 'web::auth.login'],
        'register' => [
            'view_path' => 'web::auth.register',
            // 注册是否强制校验验证码（邮箱 code / 手机 sms_code，二选一）；框架最简注册页没有验证码字段 → 默认 false，业务注册页有验证码字段 → 由 addon 置 true
            'require_code' => false,
            // ① 本站是否启用「注册协议」—— 注册页**展示**勾选框
            //    （默认 false：站点还没配自己的协议内容时，别让访客白勾一个空框）
            'show_agreement' => false,
            // ② 启用后，服务端**强制校验** agree（默认 true：展示了就必须在服务端也兜一道，防绕过）
            // ⚠️ **生效口径 = ① && ②** —— 只有「页面真的展示了勾选框」才校验；
            //    否则「页面没有勾选框却要求 agree」→ 注册全被拦（接管了注册页的插件最容易踩）。
            'require_agreement' => true,
        ],

        'password' => [
            'forgot' => ['view_path' => 'web::password.forgot'],
            'reset' => ['view_path' => 'web::password.reset'],
        ],
    ],

    /*
    | 用户中心 view / controller 接管 hook。
    | ⚠️ `nav_item` 只影响 nav 下拉里是否显示该项，页面和路由照常可用。
     */
    'user' => [
        /*
        | controller 接管 hook —— addon 想整页接管用户中心 / 账户设置。
        | ⚠️ 接管时方法名必须一致（index / settings）。
         */
        'index' => ['view_path' => 'web::user.index', 'controller_class' => null],
        'settings' => [
            'nav_item' => true,
            'view_path' => 'web::user.settings',
            'controller_class' => null,
        ],

        /*
        | `profile` / `password` —— 只保留 controller 接管钩子（写端点）：`updateProfile` / `updatePassword`。
         */
        'profile' => ['controller_class' => null],
        'password' => ['controller_class' => null],

        /*
        | `email` / `mobile` —— 换绑邮箱 / 换绑手机的接管 controller（方法名 `updateEmail` / `updateMobile`）。
         */
        'email' => ['controller_class' => null],
        'mobile' => ['controller_class' => null],
    ],

    // 首页 controller hook — WelcomeController 读 `controller_class` 探测是否被 addon 接管。
    'home' => [
        'controller_class' => null,
    ],
];
