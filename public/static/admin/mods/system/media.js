/*!
 * mods/system/media.js — 附件管理模块的 admin 端 JS。附件管理列表 = 标准后台表格（Tabulator + crud-table 声明式封装）：列定义 / 单元格渲染全在本文件，view 只负责结构；数据走 `/admin/media?format=json`（远程分页；关键词 → ?q=，类型/上传端 → ?type= / ?guard=）；行内删除按钮走 crud-table 内置 del 动作（id 走 body）；上传成功后 reload 表格。
 * ⚠️ 列里的 class 是**运行时拼出来的字符串** → Tailwind 静态扫描看不见 → 改完必须 `npm run build` 并提交产物。
 */

/* HTML 转义（formatter 内附件名 / 路径需防 XSS） */
const esc = (s) => window.Admin?.util?.escapeHtml?.(String(s ?? "")) ?? String(s ?? "");


/** 「没有引用」时的占位 —— 只写「--」，不写「未引用」（那是在替用户下结论）。 */
const NO_REF = '<span class="text-faint">--</span>';

/** 附件管理分类 → 标签 / 配色（与 AttachmentService::typeOf() 的分类同口径） */
const TYPE_META = {
    image: ["图片", "bg-sky-50 dark:bg-sky-500/10 text-sky-700 dark:text-sky-300 border-sky-200 dark:border-sky-500/30"],
    doc: ["文档", "bg-amber-50 dark:bg-amber-500/10 text-amber-700 dark:text-amber-300 border-amber-200 dark:border-amber-500/30"],
    archive: ["压缩包", "bg-violet-50 dark:bg-violet-500/10 text-violet-700 dark:text-violet-300 border-violet-200 dark:border-violet-500/30"],
    file: ["其他", "bg-surface-2 text-muted border-line"],
};

/** 上传端 → 标签 */
const GUARD_LABEL = { admin: "后台", web: "前台" };

/** 时间戳（Y-m-d H:i:s）→ 日期 + 时间两行 */
function dateCell(raw) {
    const str = String(raw ?? "");
    const m = str.match(/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}:\d{2})/);
    if (!m) return `<span class="text-sm text-fg font-mono">${esc(str || "—")}</span>`;
    return (
        '<div class="leading-tight">' +
        `<div class="text-sm text-fg font-mono">${esc(m[1])}</div>` +
        `<div class="text-xs text-faint font-mono">${esc(m[2])}</div></div>`
    );
}

export default {
    /** action = 'index' —— 附件管理列表。 */
    index() {
        const tableEl = document.querySelector("#la-table");
        const canDelete = tableEl?.dataset.canDelete !== "0";
        /* ★ 下载按钮按 **`admin.media.download`** 规则显隐。
         *   ⚠️ 口径与后端一致：规则还没播种（存量库没跑迁移）→ fail-open **照常显示**；缺 `Admin.perm`（页面没注入权限上下文）→ 也照常显示。 */
        const canDownload = window.Admin?.perm?.can("admin.media.download") ?? true;

        window.Admin.crudTable.api.init({
            table: "#la-table",
            index_url: "/admin/media?format=json",
            del_url: "/admin/media/destroy",
            /* 关键词输入框的宽度 —— 要能把整条 placeholder（按 文件名 模糊搜索）显示全。 */
            search: { keywordClass: "w-40" },
            /* ★ 导出按钮：表配置驱动（视图里不再手写按钮） */
            export: { filePrefix: "media-library" },
            columns: [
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

                // 预览：合成字段（`_` 前缀 → 不进关键词搜索）
                {
                    title: "预览",
                    field: "_preview",
                    width: 76,
                    minWidth: 76,
                    hozAlign: "center",
                    headerSort: false,
                    operate: false,
                    download: false,
                    formatter: (cell) => {
                        const row = cell.getRow().getData();
                        /* ⚠️ **整块用行内级盒子包起来** —— 单元格是 `text-align:center`，而块级 flex 会占满整格 → 内容贴着左边（看着没居中）；行内级盒子才能被文字对齐推到中间。 */
                        const box = (inner) =>
                            '<span class="inline-flex size-9 items-center justify-center">' + inner + "</span>";

                        /* ★ 私有文件**没有公网 URL**（url 为空串）→ 走**鉴权缩略图端点**（/admin/media/thumb?id=&w= —— 后台登录态 + admin.media.index 权限）；缩略图取不到（云盘 / GD 不可用）→ onerror 回落文件图标。 */
                        const src = row.thumb_url || row.url;
                        if (row.is_image && src) {
                            return box(
                                `<img src="${esc(src)}" alt="" loading="lazy"` +
                                    ' class="size-9 rounded border border-line bg-surface-2 object-cover"' +
                                    " onerror=\"this.style.display='none';this.nextElementSibling.style.display='inline-flex';\">" +
                                    '<span class="hidden size-9 items-center justify-center rounded border' +
                                    ' border-line bg-surface-2 text-faint"><i class="ti ti-photo"></i></span>'
                            );
                        }
                        const icon = row.is_image ? "ti-photo" : "ti-file";
                        return box(
                            '<span class="inline-flex size-9 items-center justify-center rounded border' +
                                ' border-line bg-surface-2 text-faint">' +
                                `<i class="ti ${icon}"></i></span>`
                        );
                    },
                },

                {
                    title: "文件名",
                    field: "original_name",
                    minWidth: 220,
                    widthGrow: 3,
                    search: "like",
                    formatter: (cell) => {
                        const row = cell.getRow().getData();
                        const name = row.original_name || "—";
                        /* ⚠️ **只显示文件名** —— 路径另有一列/另查，别在文件名里塞路径。 */
                        return `<span class="truncate text-sm text-fg inline-block max-w-full" title="${esc(name)}">${esc(name)}</span>`;
                    },
                },

                // 类型：下拉筛选 → ?type=image|doc|archive（精确匹配，服务端按 MIME 判定）
                {
                    title: "类型",
                    field: "type",
                    width: 100,
                    minWidth: 84,
                    hozAlign: "center",
                    operate: false,
                    // ⚠️ 下拉窄一点（选项只有 3 个短词，默认的 8rem 太占地方）
                    searchListMinWidth: 88,
                    searchList: { image: "图片", doc: "文档", archive: "压缩包" },
                    formatter: (cell) => {
                        const v = cell.getValue();
                        const [label, cls] = TYPE_META[v] ?? ["其他", TYPE_META.file[1]];
                        return `<span class="inline-flex px-2 py-0.5 rounded text-xs border ${cls}">${esc(label)}</span>`;
                    },
                    // ★ 导出值：英文分类（image）→ 中文标签（图片）
                    exportValue: (row, value) => TYPE_META[value]?.[0] ?? value,
                },

                {
                    title: "大小",
                    field: "size",
                    width: 100,
                    minWidth: 84,
                    hozAlign: "right",
                    operate: false,
                    formatter: (cell) => {
                        const row = cell.getRow().getData();
                        return `<span class="text-sm text-fg font-mono">${esc(row.size_human)}</span>`;
                    },
                    // ★ 导出值：字节数 → 可读大小（1 MB）
                    exportValue: (row, value) => row.size_human || (value ?? ""),
                },

                // 上传端：下拉筛选 → ?guard=admin|web
                {
                    title: "上传端",
                    field: "guard",
                    width: 90,
                    minWidth: 80,
                    hozAlign: "center",
                    operate: false,
                    // ⚠️ 下拉窄一点（选项只有 2 个短词）
                    searchListMinWidth: 80,
                    searchList: { admin: "后台", web: "前台" },
                    formatter: (cell) => {
                        const v = cell.getValue();
                        if (!v) return "";
                        return `<span class="inline-flex px-2 py-0.5 rounded text-xs border border-line bg-surface-2 text-fg">${esc(GUARD_LABEL[v] ?? v)}</span>`;
                    },
                    // ★ 导出值：机器码（admin / web）→ 中文标签（后台 / 前台）
                    exportValue: (row, value) => GUARD_LABEL[value] ?? value,
                },

                {
                    title: "引用",
                    field: "owner_label",
                    width: 150,
                    minWidth: 120,
                    operate: false,
                    formatter: (cell) => {
                        const v = cell.getValue();
                        // ⚠️ 明确引用了就写出来；没有就只写「--」（不写「未引用」—— 那是替用户下结论）
                        if (!v) return NO_REF;
                        return `<span class="inline-flex px-2 py-0.5 rounded text-xs border border-line bg-surface-2 text-muted font-mono" title="${esc(v)}">${esc(v)}</span>`;
                    },
                },

                {
                    title: "上传时间",
                    field: "created_at",
                    width: 140,
                    minWidth: 130,
                    operate: false,
                    formatter: (cell) => dateCell(cell.getValue()),
                },

                {
                    title: "操作",
                    width: 86,
                    minWidth: 86,
                    headerSort: false,
                    hozAlign: "right",
                    frozen: true,
                    formatter: (cell) => {
                        const row = cell.getRow().getData();
                        /* ★ 没有下载权限 → **不渲染下载按钮** */
                        const dl = canDownload
                            ? `<a href="${esc(row.download_url)}" target="_blank" rel="noopener"` +
                              ' class="la-btn-default la-btn-sm la-btn-icon" title="下载">' +
                              '<i class="ti ti-download"></i></a>'
                            : "";
                        if (!canDelete) return `<div class="inline-flex items-center gap-1">${dl}</div>`;

                        return (
                            '<div class="inline-flex items-center gap-1">' +
                            dl +
                            '<button type="button"' +
                            ' class="la-btn-danger la-btn-sm la-btn-icon"' +
                            ` data-crud-action="del" data-crud-id="${esc(row.id)}"` +
                            ' data-crud-url="/admin/media/destroy"' +
                            ' data-crud-confirm="确定删除该文件？此操作会删除磁盘文件，且不可撤销。"' +
                            ' title="删除"><i class="ti ti-trash"></i></button>' +
                            "</div>"
                        );
                    },
                },
            ],
        });

        // 上传成功后**立即刷新当前页面**（upload.js 派发 upload:all-done —— 整批传完才发）
        // ⚠️ 控件**没有预览** → 传完看不到结果 → 必须立刻刷新页面（新文件可能在第 1 页，表格 reload 未必看得到）。
        // ⚠️ **不能用 upload:done**（那是每个文件派发一次）—— 第一个文件传完就刷新会把后面几个的请求打断 → 传丢；全部失败时不刷新 —— 让错误提示留在页面上。
        /* ⚠️ **只绑一次** —— boot 可能跑两遍，重复监听会连续刷两次。 */
        if (!window.__laMediaUploadBound) {
            window.__laMediaUploadBound = true;
            document.addEventListener("upload:all-done", (e) => {
                if ((e.detail?.done ?? 0) > 0) {
                    window.location.reload();
                }
            });
        }
    },
};
