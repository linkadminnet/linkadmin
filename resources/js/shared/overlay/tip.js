/*!
 * tip.js — 「问号提示」浮层（声明式：<span data-tip="文案">…</span>，见 [x-form.tip]）
 * ⚠️ 必须 JS 定位：表单常跑在弹窗 iframe 里，绝对定位会被 iframe 视口裁掉 → 浮层挂 body 用 fixed 在视口内夹紧，下方放不下就翻到上方
 */
const GAP = 8; // 触发元素与浮层的间距
const EDGE = 8; // 浮层与视口边缘的最小间距
const TRIGGER = "[data-tip]";

let tipEl = null;
let current = null;

function ensureTip() {
    if (tipEl && document.body.contains(tipEl)) return tipEl;
    tipEl = document.createElement("div");
    tipEl.setAttribute("role", "tooltip");
    tipEl.className =
        "pointer-events-none fixed z-[100] max-w-72 rounded bg-slate-900 px-3 py-2 text-xs font-normal leading-relaxed text-white shadow-lg";
    tipEl.style.display = "none";
    document.body.appendChild(tipEl);
    return tipEl;
}

function place(trigger) {
    const el = ensureTip();
    const r = trigger.getBoundingClientRect();
    const w = el.offsetWidth;
    const h = el.offsetHeight;

    let top = r.bottom + GAP;
    if (top + h > window.innerHeight - EDGE && r.top - GAP - h >= EDGE) {
        top = r.top - GAP - h; // 下方放不下 → 翻到上方
    }
    const left = Math.min(
        Math.max(r.left + r.width / 2 - w / 2, EDGE),
        Math.max(EDGE, window.innerWidth - w - EDGE)
    );

    el.style.left = `${Math.round(left)}px`;
    el.style.top = `${Math.round(top)}px`;
}

function show(trigger) {
    const text = trigger.getAttribute("data-tip");
    if (!text) return;
    const el = ensureTip();
    el.textContent = text;
    el.style.display = "block";
    current = trigger;
    place(trigger);
}

function hide() {
    if (tipEl) tipEl.style.display = "none";
    current = null;
}

function bind() {
    if (typeof document === "undefined") return;

    /* mouseover / mouseout 会随子元素进出重复触发 —— 用 relatedTarget 判「真的离开了触发元素」。 */
    document.addEventListener("mouseover", (e) => {
        const t = e.target instanceof Element ? e.target.closest(TRIGGER) : null;
        if (t && t !== current) show(t);
    });
    document.addEventListener("mouseout", (e) => {
        if (!current) return;
        const to = e.relatedTarget;
        if (to instanceof Node && current.contains(to)) return;
        if (e.target instanceof Node && current.contains(e.target)) hide();
    });
    document.addEventListener("focusin", (e) => {
        const t = e.target instanceof Element ? e.target.closest(TRIGGER) : null;
        if (t) show(t);
    });
    document.addEventListener("focusout", (e) => {
        if (current && e.target instanceof Node && current.contains(e.target)) hide();
    });
    document.addEventListener("keydown", (e) => {
        if (e.key === "Escape" && current) hide();
    });
    /* 滚动 / 缩放后位置就错了 —— 直接收起。 */
    window.addEventListener("scroll", hide, true);
    window.addEventListener("resize", hide);
}

bind();

