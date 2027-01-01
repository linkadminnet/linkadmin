/*!
 * auth-ui.js —— 认证页（登录 / 注册 / 找回密码）共用的交互绑定，一份实现三个页面共用。⚠️ 抽出来的原因：这三个页面的「获取验证码」按钮此前各写一份（注册页那份根本没绑 → 点了没反应），三份实现必然漂移。
 * 【页签切换】标记驱动（无标记即 no-op）：[data-auth-tab="#<panel-id>"] = 页签按钮、[data-auth-panel="<key>"] = 面板（id = auth-tab-<key>），切换时给非激活面板的字段加 data-parsley-excluded + disabled → Parsley 跳过隐藏面板的必填校验，隐藏字段不参与提交。【获取验证码」的标记与默认端点见框架的 code.js（挂在 window.Web.sendCode）。
 */

export function bindTabSwitching() {
    var tabs = document.querySelectorAll("[data-auth-tab]");
    var panels = document.querySelectorAll("[data-auth-panel]");
    if (!tabs.length) return;

    function toggleExcluded(panel, excluded) {
        panel
            .querySelectorAll("input:not([type=hidden]):not([type=submit]):not([type=button]), textarea, select")
            .forEach(function (el) {
                if (excluded) {
                    el.setAttribute("data-parsley-excluded", "true");
                    // 同时 disabled，让 form submit 不会带这些字段到 server
                    el.disabled = true;
                } else {
                    el.removeAttribute("data-parsley-excluded");
                    el.disabled = false;
                }
            });
    }

    function activate(targetSelector) {
        tabs.forEach(function (b) {
            var sel = b.getAttribute("data-auth-tab") === targetSelector;
            if (sel) {
                b.classList.add("active");
                b.style.background = "#fff";
                b.style.color = "#0f172a";
                b.style.boxShadow = "0 1px 2px rgba(15, 23, 42, .06)";
            } else {
                b.classList.remove("active");
                b.style.background = "";
                b.style.color = "";
                b.style.boxShadow = "";
            }
        });
        panels.forEach(function (p) {
            var pname = p.getAttribute("data-auth-panel");
            var isActive = targetSelector === "#auth-tab-" + pname;
            if (isActive) p.classList.remove("hidden");
            else p.classList.add("hidden");
            toggleExcluded(p, !isActive);
        });
    }

    tabs.forEach(function (b) {
        b.addEventListener("click", function () {
            activate(b.getAttribute("data-auth-tab"));
        });
    });

    /* 初始激活的页签：优先用**标记里已经带 active 的那个**（服务端可指定）；都没有才用第一个。 */
    var initial = null;
    tabs.forEach(function (b) {
        if (!initial && b.classList.contains("active")) initial = b;
    });
    if (!initial) initial = tabs[0];
    if (initial) activate(initial.getAttribute("data-auth-tab"));
}

/* 「获取验证码」按钮 —— 发码 + 60s 倒计时。⚠️ 实现已抽到框架的 code.js（挂在 window.Web.sendCode），本文件不再导出 bindSendCodeButtons（调用方直接用 Web.sendCode.bind()）。 */
