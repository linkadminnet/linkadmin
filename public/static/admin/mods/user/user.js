/*!
 * mods/user/user.js — User 模块的 admin 端 JS。声明式 facade：渲染 = columns 直接调 Admin.formatter.*，自定义列用内联 formatter(cell => html)；搜索 = 字段元数据 search:'like' / operate:false，搜索字段由 wrapper 推断，mod 不用手写 search.fields；buttons:name='edit'/'del' → wrapper 查 routes 自动 + bind click；工具栏 = view 写 HTML(data-crud-action="add|refresh")，wrapper 接管。
 * 列字段语义（与 article.js 同构）：`search` = 关键词搜参与与否 + 类型（'like' | '=' | false）· `operate: false` = 不参与 kw 模糊搜 · `visible: false` = Tabulator 原生，整列隐藏 · `download` = Tabulator 原生，导出时是否包含该列(false=排除) · `frozen` = Tabulator 原生，固定列（操作栏常用）。特殊列：`group` = 后端合成字段（jsonList 注入）—— 用户挂的**用户组**（一个用户一个组），显示为多枚蓝色 pill，operate:false(避免组名被拆词搜)，searchList → ?roles=<角色 id>；`is_admin` = 后端合成字段（jsonList 注入）—— bool，显示为绿色 ✓ 或灰色 —，operate:false。行内编辑暂未启用：新范式只有 POST /admin/user/update/{id}，没有 PATCH 单字段端点；完整编辑走「操作 → 编辑」弹 modal 走完整表单。
 */

// HTML 转义：与 crud-table.js 同款(formatter 内的 user 数据需防 XSS 注入)· escapeHtml 由 core.js 注入,fallback 到 String() 避免崩
const esc = (s) => window.Admin?.util?.escapeHtml?.(String(s ?? "")) ?? String(s ?? "");

/**
 * 用户组胶囊。
 * ⚠️ 用户挂的是**用户组**（一个用户一个组）→ 只有一枚胶囊。
 */
const groupPill = (group) => {
    if (!group) return '';
    const name = typeof group === "string" ? group : group.name || group.alias;
    return `<span class="inline-flex items-center rounded bg-primary-soft px-2 py-0.5 text-xs text-primary">${esc(name)}</span>`;
};

/**
 * 用户组筛选下拉的候选项（列表要能按「用户组」筛选）。
 * ⚠️ 组 id 是**数据**不是代码 → 不能写死 → 运行时拉 `/admin/user_group?format=json`；拉不到（无查看权限 / 网络失败）→ 返回空数组 → crud-table 不渲染这个下拉。
 */
let groupOptionsPromise = null;

const loadGroupOptions = async () => {
    if (groupOptionsPromise) return groupOptionsPromise;
    groupOptionsPromise = (async () => {
        /* ⚠️ 用 [值, 标签] 数组而不是 { id: 标签 } 对象 —— 对象的整数样键名会被 JS 按数值排序 → 先后顺序就丢了。 */
        const out = [];
        try {
            const r = await fetch("/admin/user_group?format=json&per_page=100", {
                headers: { Accept: "application/json" },
            });
            const j = await r.json();
            // ⚠️ 统一信封：载荷在 data 里
            const payload = (j && j.data) || {};
            for (const g of payload.items || []) {
                out.push([String(g.id), g.title || g.name]);
            }
        } catch (e) {
            console.warn("[user.js] 用户组筛选候选项拉取失败", e);
        }
        return out;
    })();
    return groupOptionsPromise;
};

/**
 * 是不是**超级管理员** —— 不可编辑、不可删除（服务端也拦得住）。
 * ⚠️ 超管是**管理员体系**（`sys_admin`）里的账号；「用户管理」这一页管的是**前台用户** → 这里不再拦超管（服务端按管理员体系拦）。
 */

export default {
    index() {
        const F = window.Admin.formatter;

        window.Admin.crudTable.api.init({
            table: "#la-table",
            index_url: "/admin/user?format=json",
            add_url: "/admin/user/create",
            edit_url: "/admin/user/update?id={id}",
            del_url: "/admin/user/delete",
            // 搜索条走 wrapper 默认约定 .la-search-mount，view 上挖空 div 即可，不用重复声明。
            // keywordClass：关键词输入框的宽度 —— 要能把整条 placeholder 显示全。
            search: { keywordClass: "w-80" },
            // ★ 导出按钮：表配置驱动（视图里不再手写按钮）—— 不需要导出的列表页就不写这一行。
            export: { filePrefix: "users" },

            columns: [
                {
                    title: "ID",
                    field: "id",
                    width: 60,
                    minWidth: 60,
                    hozAlign: "right",
                    cssClass: "text-faint",
                    operate: false,
                },

                {
                    title: "头像",
                    field: "avatar_url",
                    width: 64,
                    minWidth: 64,
                    hozAlign: "center",
                    operate: false,
                    download: false,
                    // ：用户列表也要显示头像
                    // —— 有图显示图（地址 404 就让它 404，不拿默认头像顶替），没图显示昵称首字（白字蓝底，与后台顶栏同款）
                    formatter: (cell) => {
                        const row = cell.getData();
                        const url = cell.getValue();
                        const initial = esc(
                            String(row.nickname || row.username || "?")
                                .trim()
                                .charAt(0)
                        );
                        if (url) {
                            return `<img src="${esc(url)}" alt="" class="size-9 rounded-full object-cover border border-line">`;
                        }
                        // ⚠️ 不能用行内盒：单元格是 text-align:center + text-overflow:ellipsis，行内盒正好占满内容宽度（36px）时 Chrome 算出的滚动宽度会超出 → 头像后面多出「…」。
                        //    改成块级盒居中 → 行内布局不参与 → 不再溢出。
                        return `<span class="flex mx-auto size-9 items-center justify-center rounded-full bg-primary text-xs font-semibold text-white">${initial}</span>`;
                    },
                },

                // ⚠️ 用户名 / 昵称是**名称类长文本**，居中很难读 → 表头 + 内容都左对齐（同「角色 / 权限规则」列表）。
                { title: "用户名", field: "username", minWidth: 140, widthGrow: 2, search: "like", cssClass: "la-col-left" }, // 模糊搜 username

                { title: "昵称", field: "nickname", minWidth: 120, widthGrow: 2, search: "like", cssClass: "la-col-left" }, // 模糊搜 nickname

                {
                    title: "邮箱",
                    field: "email",
                    minWidth: 200,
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
                    search: "like", // 允许按手机搜
                    formatter: (cell) => {
                        const v = cell.getValue();
                        return v
                            ? `<span class="font-mono text-fg">${esc(v)}</span>`
                            : '';
                    },
                },

                {
                    title: "性别",
                    field: "gender",
                    width: 64,
                    minWidth: 64,
                    hozAlign: "center",
                    // 0 保密 / 1 男 / 2 女 —— searchList 按 col.field 发 ?gender=N
                    search: false, // 不参与关键词模糊搜（否则搜索框占位会写「按性别模糊搜」）
                    // ⚠️ 下拉窄一点（选项只有 3 个短词，默认的 8rem 太占地方）
                    searchListMinWidth: 80,
                    searchList: { 0: "保密", 1: "男", 2: "女" },
                    formatter: (cell) => {
                        const v = Number(cell.getValue());
                        if (v === 1 || v === 2) return esc(v === 1 ? "男" : "女");
                        return '';
                    },
                    // ★ 导出值：导出的是**纯文本**（不是 0/1/2）—— exportValue 声明导出这一列用什么值。
                    exportValue: (row, value) => ({ 0: "保密", 1: "男", 2: "女" })[Number(value)] ?? "",
                },

                // ⚠️ 用户挂的是**用户组**（一个用户一个组）—— 一列「用户组」+ 一个筛选下拉（searchList → ?groups=<组 id>）
                {
                    title: "用户组",
                    field: "group",
                    minWidth: 110,
                    widthGrow: 1,
                    operate: false, // 对象字段不参与 kw 搜
                    searchList: async () => await loadGroupOptions(),
                    formatter: (cell) => groupPill(cell.getValue()),
                    // ★ 导出值：值是对象 → 导出**组名**（不是 {"id":3,"alias":"vip"} 这样的 JSON 文本）
                    exportValue: (row) => row.group?.name || row.group?.alias || "",
                },

                {
                    title: "状态",
                    field: "status",
                    width: 90,
                    minWidth: 90,
                    hozAlign: "center",
                    // 用户列表还要显示状态，并支持修改 —— 「编辑」弹窗里有状态下拉；这里的 searchList 提供按状态筛选
                    // ⚠️ `search: false` → **状态不参与关键词模糊搜**（有独立下拉就够了，占位文案也不该提它）
                    search: false,
                    searchListMinWidth: 80,
                    searchList: { 1: "正常", 2: "屏蔽" },
                    formatter: (cell) => {
                        const v = Number(cell.getValue());
                        if (v === 1)
                            return '<span class="px-2 py-0.5 rounded text-xs bg-emerald-50 dark:bg-emerald-500/10 text-emerald-700 dark:text-emerald-300">正常</span>';
                        if (v === 2)
                            return '<span class="px-2 py-0.5 rounded text-xs bg-surface-2 text-muted">屏蔽</span>';
                        return '';
                    },
                    // ★ 导出值：界面上是徽章，导出要的是**纯文本**「正常 / 屏蔽」（不是 1 / 2）。
                    exportValue: (row, value) => (Number(value) === 1 ? "正常" : Number(value) === 2 ? "屏蔽" : ""),
                },

                {
                    title: "注册时间",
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
                        },
                        {
                            name: "del",
                            title: "删除",
                            icon: "ti ti-trash",
                            variant: "danger",
                            confirm: "确定删除该用户？此操作不可撤销。",
                        },
                    ],
                },
            ],
        });
    },
    // ：头像改走框架**常规图片上传**（<x-form.upload>：输入框 + 选择文件 + 清空 + 预览）
    // → 上传由 shared/widgets/upload.js 接管，头像路径随表单提交（UserForm 映射到 sys_user.avatar_url），
    //    这里不再需要自己绑头像上传。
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
