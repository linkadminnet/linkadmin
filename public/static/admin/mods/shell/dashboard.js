/*!
 * dashboard.js —— 后台仪表盘（框架域）。待办条目让父壳开新标签（pat:open 协议），而不是把 iframe 内容替换掉 —— 仪表盘在壳里是一个 Tab 页，普通链接会把它顶掉，用户就找不到回来的入口。
 * 图表（注册用户数折线图 + 两块饼图）走 Chart.js：数据在页面级配置里（window.__config.dashboard），7 天 / 30 天两个区间一次性下发 → 切换在前端做。⚠️ 画图走 Admin.libs.chart —— 静态 mod 与框架 lib 不在同一套模块图 → 只能经 Admin 取。
 */

const CFG = () => (window.__config && window.__config.dashboard) || null;

export default {
    /** action = 'index' —— 仪表盘。 */
    index(Admin) {
        bindTabLinks(Admin);
        initCharts(Admin);
    },
};

/**
 * iframe 里的 [data-tab-open] → 父壳开新标签。
 * ⚠️ 壳自己的委托跑在父文档里，iframe 里的点击事件不会冒泡过去 → 必须由本页自己发 pat:open 消息；不在壳里（独立打开仪表盘）→ 交回默认导航，不要拦截。
 */
function bindTabLinks(Admin) {
    document.addEventListener("click", (e) => {
        const el = e.target.closest?.("[data-tab-open]");
        if (!el) return;

        const href = el.getAttribute("data-tab-open") || el.getAttribute("href") || "";
        if (!href || href === "#") return;
        if (!window.parent || window.parent === window) return;

        e.preventDefault();

        const title = el.getAttribute("data-tab-title") || (el.textContent || "").trim();
        Admin.parent.open(href, title);
    });
}

/**
 * 画图：注册用户数折线图 + 两块饼图。
 * ⚠️ Chart.js 是全局 UMD —— 没加载到 / 封装不在 → 直接跳过（页面其余部分照常显示，不报错）。
 */
function initCharts(Admin) {
    const cfg = CFG();
    const chart = Admin?.libs?.chart;
    if (!cfg || !chart) return;

    const el = document.querySelector("#la-dash-chart");
    const series = cfg.chart || {};
    const days = Number(el?.dataset.days || 7);
    const current = series[days] || series[Object.keys(series)[0]];

    if (el && current) {
        chart.line(el, { labels: current.labels, data: current.counts });

        // 区间切换 → 换序列（不重画，两个区间已一次性下发）
        bindChartRange((n) => {
            const item = series[n];
            if (!item) return;
            chart.line(el, { labels: item.labels, data: item.counts });
            const desc = document.querySelector("#la-dash-chart-desc");
            if (desc) desc.textContent = item.desc;
        });
    }

    // ⚠️ colors 是**色相名**（服务端给名字）→ 封装按当前亮/暗模式取对应 hex。
    Object.entries(cfg.pies || {}).forEach(([key, pie]) => {
        const node = document.querySelector(`#la-dash-pie-${key}`);
        if (!node || !pie) return;

        chart.pie(node, { labels: pie.labels, data: pie.values, colors: pie.colors });
    });
}

/**
 * 天数切换（7 天 / 30 天）—— 前端换序列（两个区间已一次性下发）。
 * ⚠️ 按钮的「选中态」初始由服务端渲染；切换后由 JS 改（同一口径：选中 = 主色底）。
 */
function bindChartRange(onChange) {
    document.addEventListener("click", (e) => {
        const btn = e.target.closest?.("[data-chart-days]");
        if (!btn) return;

        const days = Number(btn.getAttribute("data-chart-days"));
        if (!days) return;

        e.preventDefault();

        document.querySelectorAll("[data-chart-days]").forEach((b) => {
            const on = b === btn;
            b.classList.toggle("bg-primary", on);
            b.classList.toggle("text-white", on);
            b.classList.toggle("text-muted", !on);
            // ⚠️ hover 的字色也得跟着换：选中的按钮是白字，挂着 hover:text-fg 会让白字在 hover 时变暗
            b.classList.toggle("hover:text-fg", !on);
        });

        onChange?.(days);
    });
}
