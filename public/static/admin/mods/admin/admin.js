/*!
 * mods/admin/admin.js — 管理员模块的 admin 端 JS。
 * ⚠️ 管理员是独立账号体系（sys_admin，用户名登录）；角色挂 sys_admin_role_assign；列表只显示自己可见的角色所关联的管理员
 */

/* HTML 转义：与 crud-table.js 同款（formatter 内的数据需防 XSS 注入） */
const esc = (s) => window.Admin?.util?.escapeHtml?.(String(s ?? "")) ?? String(s ?? "");

const rolePills = (arr) => {
    const list = arr || [];
    if (!list.length) return '';
    return list
        .map((r) => {
            const name = typeof r === "string" ? r : r.title || r.name;
            return `<span class="mr-1 inline-flex items-center rounded bg-primary-soft px-2 py-0.5 text-xs text-primary">${esc(name)}</span>`;
        })
        .join("");
};

/**
 * 角色筛选下拉的候选项。
 * ⚠️ 角色 id 是数据不能写死 → 运行时拉 /admin/role/tree；拉不到（无权限 / 网络失败）→ 空数组 → crud-table 不渲染这个下拉
 */
let roleOptionsPromise = null;

const flattenRoleTree = (nodes, prefix, level, out) => {
    const list = nodes || [];
    list.forEach((n, i) => {
        const last = i === list.length - 1;
        const title = n.title || n.name;
        const label = level === 0 ? title : prefix + (last ? "└─ " : "├─ ") + title;
        out.push([String(n.id), label]);
        const kids = n._children || [];
        if (kids.length) {
            flattenRoleTree(kids, level === 0 ? "" : prefix + (last ? "   " : "│  "), level + 1, out);
        }
    });
    return out;
};

const loadRoleOptions = async () => {
    if (roleOptionsPromise) return roleOptionsPromise;
    roleOptionsPromise = (async () => {
        /* ⚠️ 用 [值, 标签] 数组而不是 { id: 标签 } 对象 —— 对象的整数样键名会被 JS 按数值排序 → 顺序丢失。 */
        const out = [];
        try {
            const r = await fetch("/admin/role/tree", { headers: { Accept: "application/json" } });
            const j = await r.json();
            // ⚠️ 统一信封：载荷在 data 里
            const payload = (j && j.data) || {};
            flattenRoleTree(payload.items || [], "", 0, out);
        } catch (e) {
            console.warn("[admin.js] 角色筛选候选项拉取失败", e);
        }
        return out;
    })();
    return roleOptionsPromise;
};

/**
 * 是不是全权管理员 —— 不可编辑、不可删除（服务端也拦得住）。
 * ⚠️ 判据只有一条：挂着授权 = * 的角色（服务端 Admin::isSuperAdmin() 给的 is_locked）
 */
const isSuperAdmin = (row) => !!row.is_locked;

export default {
    index() {
        const F = window.Admin.formatter;

        window.Admin.crudTable.api.init({
            table: "#la-table",
            index_url: "/admin/admin?format=json",
            add_url: "/admin/admin/create",
            edit_url: "/admin/admin/update?id={id}",
            del_url: "/admin/admin/delete",
            // 关键词输入框比默认宽一档 —— 要能把整条 placeholder 显示全
            search: { keywordClass: "w-96" },

            columns: [
                {
                    title: "ID",
                    field: "id",
                    width: 60,
                    minWidth: 60,
                    hozAlign: "right",
                    cssClass: "text-faint",
                    operate: false,
                    download: false,
                },

                {
                    title: "头像",
                    field: "avatar_url",
                    width: 64,
                    minWidth: 64,
                    hozAlign: "center",
                    operate: false,
                    download: false,
                    formatter: (cell) => {
                        const row = cell.getData();
                        // ⚠️ `avatar_url` 是裸 path → 用服务端解析好的地址（云存储 → CDN；本地 → /storage/…）
                        const url = row.avatar_display_url || "";
                        if (url) {
                            return `<img src="${esc(url)}" alt="" class="size-9 rounded-full object-cover border border-line">`;
                        }
                        const initial = String(row.nickname || row.username || "?")
                            .trim()
                            .charAt(0);
                        // ⚠️ 头像容器用块级盒居中 —— 行内盒在居中且溢出省略的单元格里会撑出多余宽度 → 头像后面多出「…」
                        return `<span class="flex mx-auto size-9 items-center justify-center rounded-full bg-primary text-xs font-semibold text-white">${esc(initial)}</span>`;
                    },
                },

                { title: "用户名", field: "username", minWidth: 140, widthGrow: 2, search: "like" },

                { title: "昵称", field: "nickname", minWidth: 120, widthGrow: 2, search: "like" },

                {
                    title: "邮箱",
                    field: "email",
                    minWidth: 180,
                    widthGrow: 2,
                    search: "like",
                    formatter: (cell) => {
                        const v = cell.getValue();
                        return v
                            ? `<span class="font-mono text-fg">${esc(v)}</span>`
                            : '';
                    },
                },

                {
                    title: "手机号",
                    field: "mobile",
                    minWidth: 130,
                    search: "like",
                    formatter: (cell) => {
                        const v = cell.getValue();
                        return v
                            ? `<span class="font-mono text-fg">${esc(v)}</span>`
                            : '';
                    },
                },

                // 角色：多枚胶囊 + 筛选下拉（searchList → ?roles=<角色 id>）
                {
                    title: "角色",
                    field: "roles",
                    minWidth: 150,
                    widthGrow: 1,
                    operate: false,
                    searchList: async () => await loadRoleOptions(),
                    formatter: (cell) => rolePills(cell.getValue()),
                },

                {
                    title: "状态",
                    field: "status",
                    width: 76,
                    minWidth: 76,
                    hozAlign: "center",
                    // ⚠️ 状态不参与关键词模糊搜（有独立下拉就够；占位文案提了就得真能搜，否则静默失效）。
                    search: false,
                    // 文案与表单下拉 / 批量菜单同源（Admin::statusList()）
                    searchList: { 1: "正常", 0: "禁用" },
                    formatter: (cell) => {
                        const v = Number(cell.getValue());
                        if (v === 1)
                            return '<span class="px-2 py-0.5 rounded text-xs bg-emerald-50 dark:bg-emerald-500/10 text-emerald-700 dark:text-emerald-300">正常</span>';
                        return '<span class="px-2 py-0.5 rounded text-xs bg-surface-2 text-muted">禁用</span>';
                    },
                },

                {
                    title: "创建时间",
                    field: "created_at",
                    minWidth: 180,
                    width: 180,
                    operate: false,
                    formatter: F.datetime("created_at"),
                },

                {
                    title: "操作",
                    // 2 个 24px 图标按钮（24×2 + 4×1 间距）+ 单元格内边距 28 + 余量 → 86px
                    width: 86,
                    minWidth: 86,
                    headerSort: false,
                    hozAlign: "right",
                    frozen: true,
                    buttons: [
                        {
                            name: "edit",
                            title: "编辑",
                            icon: "ti ti-pencil",
                            variant: "primary",
                            // ⚠️ 超级管理员账号不可编辑（服务端也拦得住）
                            visible: (row) => !isSuperAdmin(row),
                        },
                        {
                            name: "del",
                            title: "删除",
                            icon: "ti ti-trash",
                            variant: "danger",
                            confirm: "确定删除该管理员？此操作不可撤销。",
                            visible: (row) => !isSuperAdmin(row),
                        },
                    ],
                },
            ],
        });
    },
    create() {
        /* 头像由 <x-form.upload> 接管；新建密码必填，不再有临时口令块 */
    },
    update() {
        /* 头像由 <x-form.upload> 接管 */
    },
    destroy() {
        /* 列表的删除走 crud-table 自带流程 */
    },
};
