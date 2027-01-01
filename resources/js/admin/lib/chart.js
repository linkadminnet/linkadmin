/*!
 * admin/lib/chart.js —— Chart.js 封装（Preline 风格 · 亮/暗两套配色）。⚠️ Chart.js 本体是 UMD 全局（window.Chart），页面用同步 script 引入；没引到 → 本模块的 render 一律静默跳过（不报错）；静态 mod 与框架 lib 不在同一套模块图 → mod 只能通过 Admin.libs.chart 用到这里。
 * 配色口径：分类色固定顺序（emerald → purple → amber → blue → rose → sky），绝不循环生成新色，相邻两色都跑过 CVD 校验；灰阶只给「无分类」语义位，不进分类色序；单序列折线图用主题主色（读 CSS 变量 --primary）。
 */

/** 色相 → 亮/暗两档 hex（同一色相，暗色挑落在暗色带内的档位）。 */
const HUES = {
    emerald: { light: "#10b981", dark: "#10b981" },
    purple: { light: "#8b5cf6", dark: "#8b5cf6" },
    amber: { light: "#f59e0b", dark: "#d97706" },
    blue: { light: "#3b82f6", dark: "#3b82f6" },
    rose: { light: "#f43f5e", dark: "#f43f5e" },
    sky: { light: "#0ea5e9", dark: "#0ea5e9" },
    // 灰阶（上下文色）：未分组 / 保密 = slate；合并出来的「其他」= slate-dark（两灰之间 ΔE 15.6，可分）
    slate: { light: "#94a3b8", dark: "#cbd5e1" },
    "slate-dark": { light: "#64748b", dark: "#94a3b8" },
};

/** 分类色的固定顺序（调色盘的第一槽永远是 emerald）。 */
const CATEGORICAL = ["emerald", "purple", "amber", "blue", "rose", "sky"];

/**
 * 画布用的中性色（surface / grid / 文字）。
 * ⚠️ 与 admin.css 的 token 同值 —— canvas 不认 color-mix()，只能写死 hex。
 */
const INK = {
    light: { surface: "#ffffff", grid: "#e1e5eb", fg: "#0f172a", muted: "#64748b", faint: "#94a3b8" },
    dark: { surface: "#0c121a", grid: "#2d333d", fg: "#e1e5eb", muted: "#94a3b8", faint: "#64748b" },
};

/** 已画的图（canvas → 规格）—— 换肤时按这张表重画。 */
const registry = new Map();

let watcher = null;
let themeSig = "";

export function isDark() {
    return document.documentElement.classList.contains("dark");
}

export function ink() {
    return isDark() ? INK.dark : INK.light;
}

/** 色相名 → 当前模式的 hex（不是色相名就原样返回 —— 允许直接传 hex）。 */
export function hue(name) {
    if (!name) return "";
    const entry = HUES[name];
    if (!entry) return name;
    return isDark() ? entry.dark : entry.light;
}

/** 分类色数组（固定顺序）。 */
export function palette() {
    return CATEGORICAL.map(hue);
}

/** rgba 记忆表：`color|alpha` → 结果（每次建图 / resize / 换肤重画都要重新解析一遍颜色）。 */
const rgbaCache = new Map();

/**
 * 任意 CSS 颜色 → rgba（带 alpha）。
 * ⚠️ 借 1×1 canvas 解析 —— canvas 认 hex / rgb / oklch，但不认 color-mix()；记忆化的 key 是已解析的具体颜色串（不是 var(--x) 这类上下文相关写法）→ 换肤后 key 变、不会拿到旧值。
 */
export function rgba(color, alpha = 1) {
    if (!color) return color;
    const key = `${color}|${alpha}`;
    const hit = rgbaCache.get(key);
    if (hit) return hit;
    const c = document.createElement("canvas");
    c.width = c.height = 1;
    const ctx = c.getContext("2d");
    ctx.fillStyle = "#000000";
    ctx.fillStyle = color;
    ctx.fillRect(0, 0, 1, 1);
    const d = ctx.getImageData(0, 0, 1, 1).data;
    const out = `rgba(${d[0]}, ${d[1]}, ${d[2]}, ${alpha})`;
    rgbaCache.set(key, out);
    return out;
}

/** 主题主色（读 CSS 变量 --primary）—— 跟着「外观设置」里的色板走；读不到就回落蓝色。 */
export function primary(fallback = HUES.blue.light) {
    const raw = getComputedStyle(document.documentElement).getPropertyValue("--primary").trim();
    return raw ? raw : fallback;
}

/** 容器里的 canvas（没有就建一个）。 */
function canvasOf(el) {
    let c = el.querySelector("canvas");
    if (!c) {
        c = document.createElement("canvas");
        el.appendChild(c);
    }
    return c;
}

/** 折线/面积图：单序列，时间轴。 */
export function line(el, opts = {}) {
    return draw(el, { type: "line", ...opts });
}

/** 饼图：分类占比（实心 · 图例在底部，扇区之间留 2px 底色缝）。 */
export function pie(el, opts = {}) {
    return draw(el, { type: "pie", ...opts });
}

/** 销毁某个容器里的图。 */
export function destroy(el) {
    const Chart = window.Chart;
    if (!el || typeof Chart !== "function") return;
    const canvas = el.querySelector("canvas");
    if (!canvas) return;
    Chart.getChart?.(canvas)?.destroy();
    registry.delete(canvas);
}

/** 换肤后重画全部（暗色 / 色板变了都要重画 —— 颜色是画进 canvas 的）。 */
export function redrawAll() {
    registry.forEach((spec, canvas) => {
        if (!canvas.isConnected) {
            registry.delete(canvas);
            return;
        }
        draw(canvas.parentElement, spec);
    });
}

function draw(el, spec) {
    const Chart = window.Chart;
    if (!el || typeof Chart !== "function") return null;

    const canvas = canvasOf(el);
    Chart.getChart?.(canvas)?.destroy();

    const chart = new Chart(canvas.getContext("2d"), config(spec, ink()));
    registry.set(canvas, spec);
    watchTheme();
    return chart;
}

function config(spec, i) {
    return spec.type === "pie" ? pieConfig(spec, i) : lineConfig(spec, i);
}

function lineConfig(spec, i) {
    const stroke = spec.color || primary();
    return {
        type: "line",
        data: {
            labels: spec.labels || [],
            datasets: [
                {
                    label: spec.label || "",
                    data: spec.data || [],
                    borderColor: stroke,
                    borderWidth: 2,
                    tension: 0.35,
                    fill: true,
                    backgroundColor: (ctx) => areaGradient(ctx, stroke),
                    pointRadius: 0,
                    pointHoverRadius: 4,
                    pointHoverBorderWidth: 2,
                    pointHoverBorderColor: i.surface,
                    pointHoverBackgroundColor: stroke,
                },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            // ⚠️ 动画关掉：headless 截图不跑 rAF → 动画中的折线整条不可见（看着像没数据）。
            animation: false,
            interaction: { mode: "index", intersect: false },
            plugins: {
                legend: { display: false },
                tooltip: tooltipConfig(i),
            },
            scales: {
                x: {
                    grid: { color: i.grid, drawTicks: false, lineWidth: 1 },
                    border: { display: false },
                    ticks: {
                        color: i.muted,
                        font: { size: 11 },
                        maxRotation: 0,
                        autoSkip: true,
                        autoSkipPadding: 8,
                    },
                },
                y: {
                    beginAtZero: true,
                    grid: { display: false },
                    border: { display: false },
                    ticks: { color: i.muted, font: { size: 11 }, precision: 0, maxTicksLimit: 5 },
                },
            },
        },
        plugins: [bgGridPlugin(i.grid), crosshairPlugin(i.grid)],
    };
}

function pieConfig(spec, i) {
    const colors = (spec.colors && spec.colors.length ? spec.colors : palette()).map((c) => hue(c));
    return {
        type: "pie",
        data: {
            labels: spec.labels || [],
            datasets: [
                {
                    data: spec.data || [],
                    backgroundColor: colors,
                    // 2px 底色缝：相邻扇区靠「底色」分开，而不是描一圈边
                    borderColor: i.surface,
                    borderWidth: 2,
                    hoverOffset: 2,
                },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            animation: false,
            plugins: {
                legend: {
                    position: "bottom",
                    labels: {
                        color: i.muted,
                        usePointStyle: true,
                        pointStyle: "circle",
                        boxWidth: 6,
                        boxHeight: 6,
                        padding: 12,
                        font: { size: 11 },
                    },
                },
                tooltip: {
                    ...tooltipConfig(i),
                    callbacks: {
                        label: (ctx) => {
                            const values = (ctx.dataset.data || []).map((v) => Number(v) || 0);
                            const total = values.reduce((a, b) => a + b, 0);
                            const v = Number(ctx.parsed) || 0;
                            const pct = total ? ((v / total) * 100).toFixed(1) : "0.0";
                            return `${ctx.label}: ${v} (${pct}%)`;
                        },
                    },
                },
            },
        },
    };
}

/** 面积渐变（主色 ~18% → 2% 的淡洗，不是实心块）。 */
function areaGradient(ctx, color) {
    const chart = ctx.chart;
    const area = chart.chartArea;
    if (!area) return rgba(color, 0.16);
    const g = chart.ctx.createLinearGradient(0, area.top, 0, area.bottom);
    g.addColorStop(0, rgba(color, 0.18));
    g.addColorStop(1, rgba(color, 0.02));
    return g;
}

/** 提示框：值重、名轻（标题走弱化色，正文加粗）。 */
function tooltipConfig(i) {
    return {
        backgroundColor: i.surface,
        titleColor: i.muted,
        bodyColor: i.fg,
        borderColor: i.grid,
        borderWidth: 1,
        cornerRadius: 6,
        padding: 10,
        titleFont: { size: 11, weight: "400" },
        bodyFont: { size: 13, weight: "600" },
        boxWidth: 8,
        boxHeight: 8,
        boxPadding: 4,
        usePointStyle: true,
        displayColors: true,
    };
}

/**
 * 背景网格的**横向线**：绘图区等分，**上下边界也画**（画在数据之下）。
 * ⚠️ 不用 y 轴自带网格 —— 它的条数跟着数据范围变（0~1 的数据只剩 2 条）。
 */
function bgGridPlugin(color, divisions = 4) {
    return {
        id: "la-bg-grid",
        beforeDatasetsDraw(chart) {
            const area = chart.chartArea;
            if (!area) return;
            const ctx = chart.ctx;
            const step = (area.bottom - area.top) / divisions;
            ctx.save();
            ctx.beginPath();
            ctx.strokeStyle = color;
            ctx.lineWidth = 1;
            for (let i = 0; i <= divisions; i++) {
                const y = Math.round(area.top + step * i) + 0.5;
                ctx.moveTo(area.left, y);
                ctx.lineTo(area.right, y);
            }
            ctx.stroke();
            ctx.restore();
        },
    };
}

/** 十字准星：竖线跟着指针吸到最近的那个数据点。 */
function crosshairPlugin(color) {
    return {
        id: "la-crosshair",
        afterDatasetsDraw(chart) {
            const active = chart.tooltip?.getActiveElements?.() || [];
            if (!active.length) return;
            const x = active[0].element.x;
            const { top, bottom } = chart.chartArea;
            const ctx = chart.ctx;
            ctx.save();
            ctx.beginPath();
            ctx.moveTo(x, top);
            ctx.lineTo(x, bottom);
            ctx.lineWidth = 1;
            ctx.strokeStyle = color;
            ctx.stroke();
            ctx.restore();
        },
    };
}

/**
 * 盯住 <html> 的 class / data-theme —— 换肤（暗色 / 色板）后颜色是画进 canvas 的，必须重画。只在第一次画图时挂一次。
 */
function watchTheme() {
    if (watcher || typeof MutationObserver === "undefined") return;
    themeSig = signature();
    watcher = new MutationObserver(() => {
        const sig = signature();
        if (sig === themeSig) return;
        themeSig = sig;
        redrawAll();
    });
    watcher.observe(document.documentElement, { attributes: true, attributeFilter: ["class", "data-theme"] });
}

function signature() {
    return `${isDark() ? "dark" : "light"}|${document.documentElement.dataset.theme || ""}`;
}

export default { line, pie, destroy, redrawAll, palette, hue, ink, primary, rgba, isDark };
