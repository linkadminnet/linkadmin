/*!
 * dialog.js — confirm / loading 全屏遮罩
 * 用法：if (await confirm('确定删除？')) {...}；const t = loading.show('保存中...'); finally loading.hide(t)
 */
import { __ } from "../core/i18n.js";
import { escapeHtml, uid } from "../core/util.js";

/**
 * 弹窗骨架（卡片 + 标题 + 正文 + 按钮行）—— confirm / confirmChoice 只差按钮 HTML。
 * ⚠️ 必须有 id —— preline 的遮罩按 `#<id>-backdrop` 找，没 id 会在 body 里留下清不掉的遮罩。
 */
function buildDialog(id, title, msg, cancelText, buttonsHtml) {
    const el = document.createElement("div");
    el.id = id;
    el.className = "hs-overlay hidden fixed inset-0 z-[80] flex items-center justify-center p-4";
    el.innerHTML = `
        <div data-dialog-card class="w-full max-w-md rounded-md bg-surface shadow-card-lg" style="margin: 1.5rem auto;">
            <div class="border-b border-line px-5 py-2.5">
                <h3 class="text-sm font-bold text-fg">${escapeHtml(title)}</h3>
            </div>
            <div class="px-5 py-4">
                <p class="whitespace-pre-line text-sm leading-relaxed text-fg">${escapeHtml(String(msg ?? ""))}</p>
            </div>
            <div class="flex flex-wrap justify-end gap-2 border-t border-line px-5 py-3.5">
                <button type="button" data-dialog-cancel class="la-btn-default whitespace-nowrap shrink-0">${escapeHtml(cancelText)}</button>
                ${buttonsHtml}
            </div>
        </div>`;
    document.body.appendChild(el);

    return el;
}

/**
 * 跑一个弹窗 → Promise<结果>。两个确认弹窗共用：HSOverlay 实例、ESC / 遮罩 / close 收尾、焦点落点。
 * @param {HTMLElement} el
 * @param {{cancelValue: any, focusSelector: string, bindChoices?: (el: HTMLElement, finish: (v: any) => void) => void}} o
 *        cancelValue = 取消 / ESC / 点遮罩的返回值；bindChoices = 给真选项按钮挂点击
 */
function runDialog(el, { cancelValue, focusSelector, bindChoices }) {
    return new Promise((resolve) => {
        const instance = new window.HSOverlay(el, { hiddenClass: "hidden", isClosePrev: false });
        let settled = false;

        const onKey = (e) => {
            if (e.key === "Escape") {
                e.preventDefault();
                e.stopPropagation();
                finish(cancelValue);
            }
        };

        const cleanup = () => {
            document.removeEventListener("keydown", onKey, true);
            el.remove();
            /* 兜底：preline 的 close 没跑到「销毁遮罩 / 还原 body 滚动」那一步就被摘掉的话，这里补上。 */
            document.getElementById(`${el.id}-backdrop`)?.remove();
        };

        const finish = (result) => {
            if (settled) return;
            settled = true;
            document.removeEventListener("keydown", onKey, true);
            resolve(result);
            instance.close();
            /* 正常路径：preline 关完会派发 close → 那里摘元素；这里只是「close 事件迟迟不来」的保险。 */
            setTimeout(cleanup, 600);
        };

        /* 点遮罩 / preline 自己关掉的 → 一律当「取消」；自己点确定 / 取消的已 settled，这里只负责收尾。 */
        el.addEventListener("close", () => {
            finish(cancelValue);
            setTimeout(cleanup, 250);
        });

        el.querySelector("[data-dialog-cancel]")?.addEventListener("click", () => finish(cancelValue));
        bindChoices?.(el, finish);

        document.addEventListener("keydown", onKey, true);
        instance.open();
        /* 焦点落在第一个真选项上 → 回车即执行 */
        setTimeout(() => el.querySelector(focusSelector)?.focus({ preventScroll: true }), 80);
    });
}

/**
 * Promise 化的确认弹窗 —— preline HSOverlay（居中卡片 + 遮罩）；⚠️ preline 没加载（window.HSOverlay 不存在）时退回原生 window.confirm，调用方不用判空。
 * @param {string} msg  正文
 * @param {{title?: string, confirmText?: string, cancelText?: string, danger?: boolean}} [opts]
 *        danger=true → 确认按钮用危险色、标题默认「确认删除」
 * @returns {Promise<boolean>} 确定 = true；取消 / ESC / 点遮罩 = false
 */
export function confirm(msg, opts = {}) {
    /* 兼容老调用方把选项当第一个参数传：confirm({ title, text, type })。 */
    if (msg && typeof msg === "object") {
        opts = { ...msg, ...opts };
        msg = opts.text ?? opts.message ?? "";
    }

    const HSOverlay = window.HSOverlay;
    if (!HSOverlay) return Promise.resolve(window.confirm(String(msg)));

    const title = opts.title || (opts.danger ? __("common.ui.confirm_deletion") : __("common.ui.confirm"));
    const el = buildDialog(
        `la-confirm-${uid()}`,
        title,
        msg,
        opts.cancelText || __("common.ui.cancel"),
        `<button type="button" data-dialog-ok class="${
            opts.danger ? "la-btn-danger" : "la-btn-primary"
        } whitespace-nowrap shrink-0">${escapeHtml(opts.confirmText || __("common.ui.confirm"))}</button>`
    );

    return runDialog(el, {
        cancelValue: false,
        focusSelector: "[data-dialog-ok]",
        bindChoices: (dialogEl, finish) => {
            dialogEl.querySelector("[data-dialog-ok]")?.addEventListener("click", () => finish(true));
        },
    });
}

/**
 * 多选一确认弹窗 —— 按钮由调用方给（每个按钮一个返回值）；⚠️ 只有一个「真选项」时用 {@link confirm}，两个以上（比如「只处理本页 / 处理全部匹配行」）用这个。
 * @param {string} msg 正文
 * @param {Array<{value:string,text:string,variant?:string}>} choices 按钮（value = 返回值）
 * @param {{title?: string, cancelText?: string, danger?: boolean}} [opts]
 * @returns {Promise<string|null>} 选中的 value；取消 / ESC / 点遮罩 = null
 * ⚠️ 按钮不许折行（按钮本身不换行 + 按钮行允许换行）—— 卡片只有 28rem 宽，三个按钮一挤，中文就会被挤成两行。
 */
export function confirmChoice(msg, choices, opts = {}) {
    const list = Array.isArray(choices) ? choices.filter((c) => c && c.value) : [];
    if (list.length === 0) return Promise.resolve(null);

    const HSOverlay = window.HSOverlay;
    if (!HSOverlay) {
        /* 没有 preline → 退化成「第一个选项 = 确认」 */
        return Promise.resolve(window.confirm(String(msg)) ? list[0].value : null);
    }

    const buttons = list
        .map(
            (c) =>
                `<button type="button" data-dialog-choice="${escapeHtml(c.value)}" class="${
                    c.variant === "danger"
                        ? "la-btn-danger"
                        : c.variant === "default"
                          ? "la-btn-default"
                          : "la-btn-primary"
                } whitespace-nowrap shrink-0">${escapeHtml(c.text)}</button>`
        )
        .join("");

    const el = buildDialog(
        `la-confirm-${uid()}`,
        opts.title || __("common.ui.confirm"),
        msg,
        opts.cancelText || __("common.ui.cancel"),
        buttons
    );

    return runDialog(el, {
        cancelValue: null,
        focusSelector: "[data-dialog-choice]",
        bindChoices: (dialogEl, finish) => {
            dialogEl.querySelectorAll("[data-dialog-choice]").forEach((btn) => {
                btn.addEventListener("click", () => finish(btn.getAttribute("data-dialog-choice")));
            });
        },
    });
}

let counter = 0;
let rootEl = null;

function ensureRoot() {
    if (rootEl && document.body.contains(rootEl)) return rootEl;
    rootEl = document.createElement("div");
    rootEl.id = "linkadmin-loading-root";
    rootEl.className = "fixed inset-0 z-[200] hidden items-center justify-center bg-slate-900/30 backdrop-blur-sm";
    rootEl.innerHTML = `
        <div class="rounded-md bg-surface px-6 py-4 shadow-lg flex items-center gap-3 text-sm text-fg">
            <span class="inline-block size-5 animate-spin rounded-full border-2 border-primary border-t-transparent"></span>
            <span id="linkadmin-loading-text"></span>
        </div>
    `;
    document.body.appendChild(rootEl);
    return rootEl;
}

export const loading = {
    show(text = __("common.ui.loading")) {
        counter++;
        const root = ensureRoot();
        const textEl = root.querySelector("#linkadmin-loading-text");
        if (textEl) textEl.textContent = text;
        root.classList.remove("hidden");
        root.classList.add("flex");
        return counter;
    },
    hide(token) {
        counter = Math.max(0, counter - 1);
        if (counter > 0) return;
        if (rootEl) {
            rootEl.classList.add("hidden");
            rootEl.classList.remove("flex");
        }
    },
};
