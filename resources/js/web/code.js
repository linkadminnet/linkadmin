/*!
 * code.js —— 验证码发送（短信 / 邮箱）的唯一实现；挂在 window.Web.sendCode（web/core.js 引入），三个消费方共用同一份。
 */

import { csrfHeaders } from "../shared/core/csrf.js";
import { __ } from "../shared/core/i18n.js";

/** 邮箱场景 → 发码端点（框架路由）。 */
const EMAIL_URLS = {
    register: "/register/email-code/send",
    reset: "/password/code/send",
    bind: "/user/email/code/send",
};

/** 短信发码端点（框架 web 路由，公开 + 限流）。
 *  ⚠️ 不用 api 域的 /api/sms/send —— api 端可被 API_ENABLED=0 整个关掉，web 端不能强依赖 api 端。 */
const SMS_URL = "/sms/send";

/** 提示 —— 有 window.Web.notify 就用 toast，否则退回 alert。 */
function notify(type, msg) {
    const n = window.Web && window.Web.notify;
    if (n && typeof n[type] === "function") {
        n[type](msg);
    } else if (type === "error") {
        window.alert(msg);
    }
}

/** 60 秒倒计时（结束后恢复按钮原文字）。 */
function countdown(btn, originText, seconds) {
    let left = seconds;
    btn.disabled = true;
    btn.textContent = __("web.ui.retry_count_seconds", left);

    const timer = setInterval(() => {
        left -= 1;
        if (left <= 0) {
            clearInterval(timer);
            btn.textContent = originText;
            btn.disabled = false;
            return;
        }
        btn.textContent = __("web.ui.retry_count_seconds", left);
    }, 1000);
}

/** 发一次验证码。btn 上带 data-sendcode-* 系列标记。 */
export function sendCode(btn) {
    const kind = btn.getAttribute("data-sendcode");
    const scene = btn.getAttribute("data-sendcode-scene") || "";
    const input = document.getElementById(btn.getAttribute("data-sendcode-target"));
    if (!input) {
        return;
    }

    const value = (input.value || "").trim();
    let url;
    let body;

    if (kind === "sms") {
        const phone = value.replace(/\s+/g, "");
        if (!/^(1\d{10}|\+\d{8,15})$/.test(phone)) {
            notify("error", __("web.ui.enter_valid_mobile_number"));
            input.focus();
            return;
        }
        url = btn.getAttribute("data-sendcode-url") || SMS_URL;
        body = "phone=" + encodeURIComponent(phone) + "&template=" + encodeURIComponent(scene || "default");
    } else {
        if (!/^\S+@\S+\.\S+$/.test(value)) {
            notify("error", __("web.ui.enter_valid_email_address"));
            input.focus();
            return;
        }
        url = btn.getAttribute("data-sendcode-url") || EMAIL_URLS[scene] || EMAIL_URLS.reset;
        body = "email=" + encodeURIComponent(value);
    }

    const originText = btn.textContent;
    btn.disabled = true;
    btn.textContent = __("web.ui.sending");

    fetch(url, {
        method: "POST",
        credentials: "same-origin",
        headers: {
            "Content-Type": "application/x-www-form-urlencoded; charset=UTF-8",
            Accept: "application/json",
            "X-Requested-With": "XMLHttpRequest",
            ...csrfHeaders(),
        },
        body: body,
    })
        .then((r) => r.json().catch(() => ({ code: 1, message: __("common.ui.unexpected_response_format") })))
        .then((j) => {
            if (!j || j.code !== 0) {
                notify(
                    "error",
                    __("web.ui.failed_send") + ": " + ((j && j.message) || __("web.ui.unknown_error"))
                );
                btn.textContent = originText;
                btn.disabled = false;
                return;
            }

            notify("success", (j && j.message) || __("web.ui.verification_code_sent"));
            countdown(btn, originText, 60);
        })
        .catch((e) => {
            notify("error", __("common.ui.network_error") + ": " + e.message);
            btn.textContent = originText;
            btn.disabled = false;
        });
}

/**
 * 绑定页面上所有 [data-sendcode] 按钮。
 * 幂等：同一个按钮重复 bind 不会重复绑定（双绑 = 一次点击发两条短信）。
 */
export function bindSendCodeButtons(root) {
    const scope = root || document;
    scope.querySelectorAll("[data-sendcode]").forEach((btn) => {
        if (btn.getAttribute("data-sendcode-bound") === "1") {
            return;
        }
        btn.setAttribute("data-sendcode-bound", "1");
        btn.addEventListener("click", (e) => {
            e.preventDefault();
            if (btn.disabled) {
                return;
            }
            sendCode(btn);
        });
    });
}
