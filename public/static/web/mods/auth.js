/*!
 * auth.js — 登录 / 注册页（/login, /register）模块 JS；表单提交由 web.form.autoBind() 统一接管（Parsley 校验 + fetch + 422 渲染），页签交互由本模块处理。
 * ⚠️ Tab 切换时给「非激活 panel」字段加 data-parsley-excluded="true"，避免隐藏 tab 的 required 字段被校验；页签切换 +「获取验证码」绑定已抽到 `/static/web/lib/auth-ui.js`（与 password.js 共用一份）。
 */

import { bindTabSwitching } from "../lib/auth-ui.js";

export default {
    /** ⚠️ 每个 bind* 都是「标记驱动 + 无元素即 no-op」→ 框架版与接管版共用同一份调用，不用按版本分支 */
    login() {
        bindTabSwitching();
        bindDialogs();
        window.Web.sendCode.bind();
    },

    /** /register —— 同上 */
    register() {
        bindTabSwitching();
        bindDialogs();
        window.Web.sendCode.bind();
    },
};

/* 原生 <dialog> 弹窗（服务条款 / 隐私政策）：[data-dialog-open] → showModal()；[data-dialog-close] / 点遮罩 / Esc → close() */
function bindDialogs() {
    document.querySelectorAll("[data-dialog-open]").forEach(function (el) {
        var dlg = document.getElementById(el.getAttribute("data-dialog-open"));
        if (!dlg) return;
        el.addEventListener("click", function (e) {
            e.preventDefault();
            if (typeof dlg.showModal === "function") dlg.showModal();
        });
    });

    document.querySelectorAll("dialog[id]").forEach(function (dlg) {
        dlg.querySelectorAll("[data-dialog-close]").forEach(function (btn) {
            btn.addEventListener("click", function () {
                dlg.close();
            });
        });
        // 点击 dialog 自身（即遮罩区域）关闭 —— dialog 内容在内层 flex 容器里
        dlg.addEventListener("click", function (e) {
            if (e.target === dlg) dlg.close();
        });
    });
}
