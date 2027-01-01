/*!
 * mods/system/operation-log.js — 操作日志模块的 admin 端 JS。⚠️ 没有 add / edit 按钮（日志不可编造）；删除是有的 —— 行内删除与批量删除共用 POST /admin/log/delete 与同一条规则 admin.log.delete（批量只是把载荷换成 {ids:[...]}）。⚠️ 服务端 OpenSpout CSV/XLSX 导出已下线，改用 Tabulator 客户端导出（仅当前页已加载的数据）。
 * 动作 / 资源列展示语义化文字（机器码由后端翻译后随行下发，本文件不再自带码表）；时间列按 datetime 渲染；关键词搜索按类型收窄（值走 ?type=<列名>，后端只搜那一列）。
 */

const esc = (s) => window.Admin?.util?.escapeHtml?.(String(s ?? "")) ?? String(s ?? "");


/**
 * 动作码 → 配色 + Tabler 图标（图标只能用框架固定清单里的）。
 * ⚠️ 这里只管呈现（颜色 / 图标），不管文案 —— 文案由后端按当前 locale 翻译后随行下发（action_label）。
 */
const ACTION_ICONS = {
    create: ["amber", "ti-plus"],
    update: ["sky", "ti-edit"],
    destroy: ["rose", "ti-trash"],
    delete: ["rose", "ti-trash"],
    bulk_destroy: ["rose", "ti-trash"],
    change_password: ["sky", "ti-key"],
    update_profile: ["sky", "ti-user"],
    enable: ["emerald", "ti-circle-check"],
    disable: ["slate", "ti-lock"],
    send: ["emerald", "ti-mail"],
    install: ["emerald", "ti-download"],
    uninstall: ["rose", "ti-trash"],
    upgrade: ["amber", "ti-refresh"],
    login: ["emerald", "ti-login"],
    logout: ["slate", "ti-logout"],
    sort: ["sky", "ti-list"],
};

/**
 * 关键词类型下拉的候选项：值 = 要搜的列名（后端 OperationLogController::SEARCH_COLUMNS）。
 * ⚠️ 加减类型要两边一起改，否则选了类型后端不认 → 退化成全列模糊搜。
 */
const SEARCH_TYPES = {
    account_name: "操作用户",
    account_email: "邮箱",
    target_label: "目标",
    path: "路径",
    ip: "IP",
    action: "动作",
    resource: "资源",
};

/**
 * 动作徽章：语义化文字 + 图标。
 * @param {string} action 机器码（create / destroy…）
 * @param {string} label  后端翻译好的语义化文字（未知码为空 → 回落到机器码）
 */
function actionChip(action, label) {
    if (!action) {
        return '';
    }
    const [color, icon] = ACTION_ICONS[action] ?? ["slate", "ti-help-circle"];
    const cls =
        {
            amber: "bg-amber-50 dark:bg-amber-500/10 text-amber-700 dark:text-amber-300 border-amber-200 dark:border-amber-500/30",
            sky: "bg-sky-50 dark:bg-sky-500/10 text-sky-700 dark:text-sky-300 border-sky-200 dark:border-sky-500/30",
            rose: "bg-rose-50 dark:bg-rose-500/10 text-rose-700 dark:text-rose-300 border-rose-200 dark:border-rose-500/30",
            emerald: "bg-emerald-50 dark:bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-500/30",
        }[color] || "bg-surface-2 text-muted border-line";

    return (
        `<span class="inline-flex items-center gap-1 px-2 py-1 rounded text-xs font-medium border ${cls}" title="${esc(action)}">` +
        `<i class="ti ${icon} text-[11px]"></i>` +
        `${esc(label || action)}</span>`
    );
}

/**
 * 时间列 —— created_at 是 datetime NULL（框架表口径，插件表才是 int unix 秒）。
 * ⚠️ 模型序列化后是「Y-m-d H:i:s」字符串（SerializesDateTimes），之前这里按数字解析 → NaN → 整列显示占位符「—」（静默失败）；旧数据 / 别的口径仍可能是 int unix 秒 → 两种都认。
 */
function timeCell(cell) {
    const raw = cell.getValue();
    let d = null;
    if (typeof raw === "number") {
        d = new Date(raw * 1000);
    } else if (typeof raw === "string" && raw.trim() !== "") {
        // Safari 不认 "2026-11-27 19:47:54" 这种带横杠的写法 → 换成斜杠
        d = new Date(raw.trim().replace(/-/g, "/"));
    }
    if (!d || Number.isNaN(d.getTime())) return "";
    const p = (x) => String(x).padStart(2, "0");
    const day = `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())}`;
    const clock = `${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}`;
    return (
        '<div class="leading-tight">' +
        `<div class="text-sm text-fg font-mono">${day}</div>` +
        `<div class="text-xs text-faint font-mono">${clock}</div></div>`
    );
}

export default {
    index() {
        window.Admin.crudTable.api.init({
            table: "#la-table",
            // ⚠ 路由是 `/admin/log`（build_crud_route('log', …)）—— 原来写成 `/admin/logs` → 404 → 表格恒空
            index_url: "/admin/log?format=json",
            // 删除端点 —— 单条 `{id}` 与批量 `{ids}` 同一条（框架 CrudController 的既有口径）
            del_url: "/admin/log/delete",
            // 关键词 placeholder：不再按「参与搜索的列」拼一长串 —— 统一一句「输入信息模糊查询」
            search: { keywordClass: "w-64", placeholder: window.__("admin.ui.enter_text_fuzzy_search") },
            // 不传 add_url / edit_url → wrapper 不渲染新增 / 编辑按钮（只有删除）
            // ★ 导出按钮：表配置驱动（视图里不再手写按钮）
            export: { filePrefix: "operation-logs" },
            columns: [
                // 关键词「类型」下拉 —— 隐藏列声明 searchList：只要筛选下拉、不要这一列。
                // ⚠️ `searchListAdjacent: true` → 渲染进**关键词那一组**、排在输入框前面，不单独成组；`searchListAllowAll: false` → **没有「全部」项**，默认第一项（= 每次都只搜一列，走索引）；`visible:false` 让它不参与关键词模糊搜。
                {
                    title: "类型",
                    field: "type",
                    visible: false,
                    operate: false,
                    download: false,
                    searchList: SEARCH_TYPES,
                    searchListAdjacent: true,
                    searchListAllowAll: false,
                },

                {
                    title: "ID",
                    field: "id",
                    width: 70,
                    minWidth: 60,
                    hozAlign: "right",
                    cssClass: "text-faint font-mono",
                    operate: false,
                    download: false,
                },

                // 首字母圆形 + 用户名 + 邮箱（次要文本）
                // ⚠️ 容器必须用行内级盒子（不是块级）：后台表格单元格默认全站居中，而居中只对行内级盒子生效 → 块级会占满整格，与居中的表头对不上。容器限宽：名字过长时不撑破格子，靠子项的最小宽度归零来截断。
                {
                    title: "操作用户",
                    field: "account_name",
                    minWidth: 180,
                    widthGrow: 2,
                    search: "like",
                    formatter: (cell) => {
                        const row = cell.getRow().getData();
                        const name = row.account_name || "";
                        const email = row.account_email || "";
                        const initial = name === "" ? "?" : name.slice(0, 1).toUpperCase();
                        const emailHtml = email
                            ? `<span class="block text-xs text-faint truncate">${esc(email)}</span>`
                            : "";
                        return (
                            '<div class="inline-flex max-w-full items-center gap-2">' +
                            `<span class="inline-flex items-center justify-center size-7 shrink-0 rounded-full bg-gradient-to-br from-blue-500 to-indigo-600 text-white text-xs font-semibold">${esc(initial)}</span>` +
                            '<div class="min-w-0 text-left">' +
                            `<div class="text-sm font-medium text-fg truncate">${esc(name || "—")}</div>` +
                            `${emailHtml}</div></div>`
                        );
                    },
                },

                {
                    title: "动作",
                    field: "action",
                    width: 120,
                    minWidth: 110,
                    search: "like",
                    formatter: (cell) => {
                        const row = cell.getRow().getData();
                        return actionChip(cell.getValue(), row.action_label);
                    },
                    // ★ 导出值：机器码（create）→ 语义文案（新建）
                    exportValue: (row, value) => row.action_label || value,
                },

                {
                    title: "资源",
                    field: "resource",
                    width: 110,
                    minWidth: 100,
                    search: "like",
                    formatter: (cell) => {
                        const row = cell.getRow().getData();
                        // 语义化文字优先；后端没登记的码回落到机器码（别显示空白）
                        const v = row.resource_label || cell.getValue();
                        if (!v) return "";
                        return `<span class="inline-flex items-center px-2 py-1 rounded text-xs bg-surface-2 text-fg border border-line" title="${esc(cell.getValue())}">${esc(v)}</span>`;
                    },
                    // ★ 导出值：机器码（users）→ 语义文案（用户）
                    exportValue: (row, value) => row.resource_label || value,
                },

                {
                    title: "目标",
                    field: "target_label",
                    minWidth: 140,
                    widthGrow: 1,
                    search: "like",
                    formatter: (cell) => {
                        const v = cell.getValue();
                        if (!v) return "";
                        return `<span class="text-sm text-fg truncate inline-block max-w-full" title="${esc(v)}">${esc(v)}</span>`;
                    },
                },

                {
                    title: "结果",
                    field: "status",
                    width: 90,
                    minWidth: 80,
                    hozAlign: "center",
                    formatter: (cell) => {
                        const ok = Number(cell.getValue()) === 1;
                        return ok
                            ? '<span class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-emerald-50 dark:bg-emerald-500/10 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-500/30">' +
                                  '<svg class="size-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><polyline points="20 6 9 17 4 12"/></svg>成功</span>'
                            : '<span class="inline-flex items-center gap-1 px-2 py-1 rounded-full text-xs font-medium bg-rose-50 dark:bg-rose-500/10 text-rose-700 dark:text-rose-300 border border-rose-200 dark:border-rose-500/30">' +
                                  '<svg class="size-3" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"><line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/></svg>失败</span>';
                    },
                    // ★ 导出值：1 / 0 → 「成功 / 失败」
                    exportValue: (row, value) => (Number(value) === 1 ? "成功" : "失败"),
                },

                {
                    title: "IP",
                    field: "ip",
                    width: 130,
                    minWidth: 120,
                    search: "like",
                    formatter: (cell) => {
                        const v = cell.getValue();
                        if (!v) return "";
                        return (
                            `<span class="inline-flex items-center gap-1 px-2 py-1 rounded text-xs bg-surface-2 text-fg font-mono border border-line">` +
                            '<svg class="size-3 text-faint" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="2" width="20" height="8" rx="2"/><rect x="2" y="14" width="20" height="8" rx="2"/><line x1="6" y1="6" x2="6.01" y2="6"/><line x1="6" y1="18" x2="6.01" y2="18"/></svg>' +
                            `${esc(v)}</span>`
                        );
                    },
                },

                {
                    title: "路径",
                    field: "path",
                    minWidth: 200,
                    widthGrow: 2,
                    search: "like",
                    formatter: (cell) => {
                        const v = cell.getValue();
                        if (!v) return "";
                        return `<code class="inline-block max-w-full px-2 py-1 rounded text-xs bg-slate-900 text-slate-100 font-mono border border-slate-700 truncate align-middle" title="${esc(v)}">${esc(v)}</code>`;
                    },
                },

                // 拆成「日期 + 时间」两行，第二行小字号
                { title: "时间", field: "created_at", width: 140, minWidth: 130, operate: false, formatter: timeCell },

                // 操作列 —— 只有删除；权限按 `admin.log.delete` 判（没有这条规则的角色看不到按钮）。
                {
                    title: "操作",
                    field: "_actions",
                    width: 58,
                    minWidth: 58,
                    hozAlign: "right",
                    frozen: true,
                    buttons: [
                        {
                            name: "del",
                            title: "删除",
                            icon: "ti ti-trash",
                            variant: "danger",
                            confirm: "确定删除这条操作日志？此操作不可撤销。",
                        },
                    ],
                },
            ],
        });
    },
};
