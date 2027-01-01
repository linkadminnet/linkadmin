/*!
 * mods/addon/config.js — 插件配置编辑页 admin mod；框架「插件管理 → 配置」与插件自带配置页共用（插件名分别走 query / 路由参数）。
 * ⚠️ 插件名不拼进 path（{name} 与字面量路径撞名 → 静默 404）· 字段级按钮只能 `<button type="button">`（套 form = 嵌套 form → 浏览器丢掉内层 → 点了没反应）· 上传已归 `<x-form.upload>`（certfile 值 = 内容，其余 = URL）。
 */

/**
 * 字段级按钮（config.php 字段声明 `'button' => [...]`）—— copy = 复制同名字段值，post = POST 一个 URL。
 * ⚠️ 只能 `<button type="button">`：字段在分组 form 内，套 form = 嵌套 form → 浏览器丢掉内层 → 点了没反应；动作一律走事件委托。
 */
const bindFieldButtons = () => {
    document.addEventListener("click", async (e) => {
        const btn = e.target.closest("[data-config-action]");
        if (!btn) return;

        const action = btn.dataset.configAction || "";

        if (action === "copy") {
            const name = btn.dataset.configCopy || "";
            const el = name
                ? document.querySelector(`input[name="${CSS.escape(name)}"], textarea[name="${CSS.escape(name)}"]`)
                : null;

            if (!el) {
                window.Admin?.notify?.error("找不到要复制的字段。");
                return;
            }

            const ok = await window.Admin.copy(el.value ?? "");
            if (ok) window.Admin?.notify?.success("已复制到剪贴板。");
            else window.Admin?.notify?.error("复制失败，请手动选中复制。");

            return;
        }

        if (action === "post") {
            const url = btn.dataset.configUrl || "";
            if (!url) {
                window.Admin?.notify?.error("按钮没有配置 url。");
                return;
            }

            // ⚠️ 二次确认走 `Admin.confirm`，别用原生 confirm（原生 confirm 阻塞整个渲染进程 → 页面卡住 / e2e 的 CDP 命令不返回）。
            if (btn.dataset.configConfirm) {
                const ok = await window.Admin.confirm(btn.dataset.configConfirm, {
                    danger: true,
                    title: btn.dataset.configConfirmTitle || undefined,
                });
                if (!ok) return;
            }

            btn.disabled = true;

            try {
                const r = await window.Admin.api.post(url, {});
                if (r?.ok) {
                    window.Admin?.notify?.success(btn.dataset.configNotify || r.message || "操作成功");
                    // ⚠️ 整页刷新 —— 配置值是服务端渲染的，不刷新看不到新值。
                    window.location.reload();
                } else {
                    window.Admin?.notify?.error(r?.message || "操作失败");
                    btn.disabled = false;
                }
            } catch (err) {
                window.Admin?.notify?.error(err?.message || "操作失败");
                btn.disabled = false;
            }
        }
    });
};

/**
 * 表单级二次确认 —— 带 `data-config-confirm` 的表单提交前先弹确认。
 * ⚠️ 必须挂「捕获阶段」：data-form 的 submit 监听器绑在 form 元素上（冒泡阶段），冒泡阶段才拦 AJAX 已发出；内联 `onsubmit="return confirm(...)"` 只 preventDefault，挡不住。
 */
const bindFormConfirm = () => {
    document.addEventListener(
        "submit",
        async (e) => {
            const form = e.target?.closest?.("form[data-config-confirm]");
            if (!form) return;

            const text = form.dataset.configConfirm;
            if (!text) return;

            e.preventDefault();
            e.stopPropagation();

            const ok = await window.Admin.confirm(text, {
                danger: true,
                title: form.dataset.configConfirmTitle || undefined,
            });
            if (!ok) return;

            // ⚠️ 去掉标记再提交 —— 否则这一次提交又被自己拦住（死循环）。
            form.removeAttribute("data-config-confirm");
            form.requestSubmit();
        },
        true
    );
};

export default {
    /** action = 'config'（schema / flat 模式同一入口） */
    config() {
        bindFieldButtons();
        bindFormConfirm();
    },

    /** 老入口名（兼容 layout 的 action=index 探测） */
    index() {
        this.config();
    },

    // 暴露内部函数供调试
    bindFieldButtons,
    bindFormConfirm,
};
