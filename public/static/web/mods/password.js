/*!
 * password.js — 忘记 / 重置密码（/password/forgot, /password/reset?token=…）模块 JS。⚠️ web 端表单统一由 Web.form.autoBind() 接管（Parsley + 异步提交 + 422 渲染 + 成功 reload）—— 本文件不再手动调用 Web.form.beforeSubmit，避免重复拦截导致行为混乱。
 * ⚠️ 页签切换 + 「获取验证码」绑定已搬进 /static/web/lib/auth-ui.js，与 auth.js 共用同一份实现 —— 接管版找回密码页此前没绑页签切换（两个 tab 同时显示）且两个「获取验证码」按钮都缺 data-email-target → 点了必然弹「请输入有效的邮箱地址」。
 */

import { bindTabSwitching } from "../lib/auth-ui.js";

export default {
    /**
 * /password/forgot —— Tab 切换 + 获取验证码。
 * 邮箱 tab → POST web.password.reset.email · 手机 tab → POST web.password.reset.sms（都是「凭证 + 验证码 + 新密码」，一页重置）
 */
    forgot() {
        bindTabSwitching();
        window.Web.sendCode.bind();
    },

    /** /password/reset?token=… —— 表单由 autoBind 接管，无需在此拦截 submit。 */
    reset() {
    },
};
