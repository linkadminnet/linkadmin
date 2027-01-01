/*!
 * floating.js — 工具栏浮层（下列拉）挂到 body + fixed 定位
 * ⚠️ 不能就地 absolute（.la-panel 是 overflow:hidden → 浮层超出面板被裁掉）；fixed 的例外：祖先有 transform / filter / will-change 时以祖先为含块，那种页面退回 absolute。
 */

const MIN_MARGIN = 8; /* 贴边时留的余量（px） */

/**
 * 把浮层挂到 body 并按锚点定位。
 *
 * @param {HTMLElement} panel   浮层元素（会被 move 到 body 下）
 * @param {HTMLElement} anchor  锚点（触发按钮）
 * @param {object} [opts]       { align: 'right' | 'left', gap: 4 }
 * @returns {{ place: Function, detach: Function }}
 */
export function attachFloating(panel, anchor, opts = {}) {
    const align = opts.align || "right";
    const gap = opts.gap ?? 4;

    if (panel.parentNode !== document.body) document.body.appendChild(panel);

    /** 按锚点重算位置（滚动 / 缩放后要重算）。 */
    const place = () => {
        if (!anchor || !anchor.isConnected) return;
        const r = anchor.getBoundingClientRect();
        /* 视口再矮也得留得下一点内容 */
        panel.style.maxHeight = `${Math.max(120, window.innerHeight - MIN_MARGIN * 2)}px`;

        const w = panel.offsetWidth || 0;
        const h = panel.offsetHeight || 0;

        let left = align === "right" ? r.right - w : r.left;
        /* 别顶出视口 */
        left = Math.max(MIN_MARGIN, Math.min(left, window.innerWidth - w - MIN_MARGIN));

        const below = r.bottom + gap;
        const above = r.top - gap - h;
        /* 下方放不下、且上方更宽裕 → 翻到锚点上方 */
        const top = below + h <= window.innerHeight - MIN_MARGIN || above >= below ? below : above;

        panel.style.left = `${Math.round(left)}px`;
        panel.style.top = `${Math.round(top)}px`;
    };

    /* 滚动用捕获阶段 —— 祖先容器滚动也要跟着走 */
    const onViewport = () => place();
    window.addEventListener("resize", onViewport);
    window.addEventListener("scroll", onViewport, true);

    return {
        place,
        detach() {
            window.removeEventListener("resize", onViewport);
            window.removeEventListener("scroll", onViewport, true);
        },
    };
}

export default { attachFloating };
