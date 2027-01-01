/*!
 * admin/crud/row-actions.js · 通用 btn-ajax/btn-dialog 声明式 facade
 * ★ 事件委托:document 挂一次 click → Tabulator 重渲染后的按钮自动获得新行为。
 */

import { __ } from "../../shared/core/i18n.js";
import { escapeHtml } from "../../shared/core/util.js";

const rowActions = {
    /**
     * ajax：confirm(可选)→ POST → notify → reload 当前页表格。
     * ⚠️ 统一信封：{code,message,data} —— code=0 即成功。
     */
    async ajax(btn) {
        const id = btn.dataset.rowId;
        const url = btn.dataset.rowUrl;
        if (!url) {
            window.Admin?.notify?.error(__("admin.ui.btn_ajax_missing_data_row_url"));
            return;
        }

        if (btn.dataset.rowConfirm) {
            // 可选 confirm（读 data-row-state 切 set/cancel 文案）
            const cfg = buildConfirmCfg(btn, id);
            const ok = await openConfirmModal(cfg);
            if (!ok) return;
        }

        const payload = { id }; // POST payload —— 基础 {id} + 可选 data-row-payload JSON 合并
        if (btn.dataset.rowPayload) {
            try {
                Object.assign(payload, JSON.parse(btn.dataset.rowPayload));
            } catch (_) {
                /* ignore */
            }
        }

        const r = await window.Admin.api.post(url, payload); 
        if (r?.ok) {
            window.Admin.notify.success(btn.dataset.rowSuccess || r.message || __("admin.ui.operation_succeeded"));
            window.Admin.crudTable?.api?.reload?.(false); // 刷新当前页表格（避开 findTable 拿到旧 instance）
        } else {
            window.Admin.notify.error(
                btn.dataset.rowError || r.message || r.data || __("common.ui.operation_failed")
            );
        }
    },
};

/** 富确认弹窗(Admin.modal.open 驱动)—— cfg:{title,icon,iconColor,body,confirmText,confirmClass};
 *  返回 Promise<boolean>;ESC/遮罩点击 = 取消 */
function openConfirmModal(cfg) {
    return new Promise((resolve) => {
        const handle = window.Admin.modal.open({
            title: cfg.title,
            size: "sm", // sm 弹窗默认 24rem
            maximizable: false, // ★ 确认弹窗不要放大/最小化按钮(对齐 linkui 静态稿)
            html: `
                <div class="flex items-start gap-3 px-1 py-2">
                    <i class="${cfg.icon} text-2xl mt-0.5 ${cfg.iconColor}"></i>
                    <div class="flex-1 text-sm leading-relaxed text-fg">${cfg.body}</div>
                </div>`,
        });
        const card = handle.el.querySelector("[data-modal-card]"); // 自定义 footer
        const footer = document.createElement("div");
        footer.className = "flex justify-end gap-2 border-t border-line px-5 py-3.5";
        footer.innerHTML = `
            <button type="button" data-row-confirm-cancel class="la-btn-default h-9 px-4 text-sm">${__("common.ui.cancel")}</button>
            <button type="button" data-row-confirm-ok class="${cfg.confirmClass} h-9 px-4 text-sm">
                <i class="${cfg.icon} align-middle"></i>${cfg.confirmText}
            </button>`;
        card.appendChild(footer);
        footer.querySelector("[data-row-confirm-cancel]")?.addEventListener("click", () => {
            handle.close("cancel");
            resolve(false);
        });
        footer.querySelector("[data-row-confirm-ok]")?.addEventListener("click", () => {
            handle.close("success");
            resolve(true);
        });
        const origClose = handle.close; // ESC/遮罩关闭 = 取消（默认 close 也会触发 onClose 回调）
        handle.close = (result) => {
            if (result !== "success") resolve(false);
            origClose(result);
        };
    });
}

/** 按 data-row-confirm（正文）/ data-row-state 构建确认弹窗 cfg */
function buildConfirmCfg(btn, id) {
    const state = btn.dataset.rowState || "set";
    const name = btn.dataset.rowName || "#" + id;
    // ⚠️ 翻译串里不放 HTML —— key 必须是纯文案：带 <strong> / class="…" 的 key 会被 i18n-lint 的正则截断（遇到引号就断）→ 校验失真、字典对不上。排版由这里在运行期拼。
    //
    // ⚠️⚠️ name 必须在这里转义（安全审计 P0-1）：dataset.rowName 的值来自 data-row-name="…" 属性 —— 浏览器解析 HTML 时就把属性里的实体解码了（&lt; → <）⇒ 生产者侧转义在这里已被完全撤销 ⇒ 拿到的就是原始标记。
    //    而本函数的结果最终进 Admin.modal.open({html}) → modal.js 的 body.innerHTML = html ⇒ 不转义就是后台存储型 XSS。
    //    ⇒ 转义点必须落在消费方（这里），不能指望生产方。
    const strong = (s) => `<strong>${escapeHtml(s)}</strong>`;
    const hint = (cls, text) => `<br><span class="${cls}">${text}</span>`;
    const HINT_CLS = "text-xs text-muted mt-1 block";

    // ⚠️ data-row-confirm 的契约是正文（"1" / "true" 只是「要弹确认」的开关）。
    //    有真文案、或没声明 data-row-state → 走通用确认；只有「开关 + state」才套「默认活动」那套文案。
    const raw = (btn.dataset.rowConfirm || "").trim();
    const custom = raw !== "" && raw !== "1" && raw.toLowerCase() !== "true";
    if (custom || !btn.dataset.rowState) {
        return {
            title: btn.dataset.rowConfirmTitle || __("common.ui.confirm"),
            icon: "ti ti-alert-circle",
            iconColor: "text-amber-500",
            body: custom ? escapeHtml(raw) : __("admin.ui.confirm_generic_body", strong(name)),
            confirmText: __("common.ui.confirm"),
            confirmClass: "la-btn-primary",
        };
    }

    if (state === "cancel") {
        return {
            title: btn.dataset.rowConfirmTitle || __("admin.ui.cancel_default"),
            icon: "ti ti-star-off",
            iconColor: "text-muted",
            body:
                __("admin.ui.confirm_cancelling_default_status", strong(name)) + hint(HINT_CLS, __("admin.ui.no_default_activity_afterwards")),
            confirmText: __("admin.ui.confirm_cancel"),
            confirmClass: "la-btn-default",
        };
    }
    return {
        title: btn.dataset.rowConfirmTitle || __("admin.ui.set_default"),
        icon: "ti ti-star",
        iconColor: "text-amber-500",
        body:
            __("admin.ui.confirm_setting_text_default_activity", strong(name)) +
            hint(
                HINT_CLS,
                __("admin.ui.only_one_default_activity_others")
            ),
        confirmText: __("admin.ui.set_default"),
        confirmClass: "la-btn-primary",
    };
}

/** 全局事件委托:只挂一次(document click,匹配 [data-row-action] 才走 handler) */
function installDelegation() {
    if (window.__rowActionDelegated) return;
    window.__rowActionDelegated = true;
    document.addEventListener("click", async (e) => {
        const btn = e.target.closest("[data-row-action]");
        if (!btn) return;
        e.preventDefault();
        e.stopPropagation();
        const action = btn.dataset.rowAction;
        const handler = window.Admin?.rowActions?.[action];
        if (handler) {
            try {
                await handler(btn);
            } catch (err) {
                console.error("[rowAction]", action, err);
            }
        }
    });
}

installDelegation();

/** 对外 API:默认导出 rowActions 对象(mod 端用 Object.assign 扩展) */
export { rowActions };
export default rowActions;
