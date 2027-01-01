/*!
 * profile.js — 个人资料页（admin）的 JS。
 * 1. **头像悬停显示「编辑」，点击即上传**（用框架的 `Admin.libs.upload` 走通用上传端点 POST /admin/upload，scope=avatar → 只收图片、≤2MB）；⚠️ 上传**不落库** —— 返回的路径暂存到隐藏字段 `#f-avatar-value`，点「保存」才随资料表单一起提交。2. **右侧「操作日志」表格**（Tabulator + 远程分页，数据源 `GET /admin/profile/logs?format=json`；不传增删改端点 → 不渲染操作列）；动作 / 资源列的语义化文字由后端翻译后随行下发，本文件不自带码表。
 */

export default {
    /** action = 'index' —— 个人资料页。 */
    index() {
        bindAvatarUpload();
        bindLogsTable();
    },
};

/**
 * 头像点击 → 弹文件选择器 → 上传到**通用上传端点** → 路径暂存到隐藏字段。
 * ⚠️ 用框架自己的上传库（`Admin.libs.upload`）而不是手写 fetch —— 参数由视图按 [x-form.upload] 的口径下发；mod JS 与框架 lib 不在同一套模块图 → 只能取框架注入的 `Admin.libs.*`。
 */
function bindAvatarUpload() {
    const trigger = document.getElementById("f-avatar-trigger");
    const valueInput = document.getElementById("f-avatar-value");
    if (!trigger || !valueInput) return;

    let opts = {};
    try {
        opts = JSON.parse(trigger.dataset.avatarUploadOpts || "{}");
    } catch (_) {
        return;
    }
    if (!opts.endpoint) return;

    const createUploader = window.Admin?.libs?.upload?.createUploader;
    if (!createUploader) return;

    const uploader = createUploader(opts);

    const msg = document.getElementById("f-avatar-msg");

    trigger.addEventListener("click", () => {
        uploader.pickAndUpload({
            endpoint: opts.endpoint,
            onSuccess: ({ data }) => {
                // ⚠️ 存的值 = `display_path`（裸 path，与上传控件 value-type=url 提交的形态一致）；
                //    预览地址用端点**已解析好的** `preview_url`（云存储 → CDN；本地 → /storage/…）—— 客户端不知道站点用云盘还是本地盘，别自己拼。
                const path = data?.display_path || "";
                const src = data?.preview_url || data?.url || "";
                if (!path || !src) {
                    setMsg(msg, "头像上传失败", "text-rose-600");
                    return;
                }
                valueInput.value = path;
                showPreview(src);
            },
            onError: (e) => {
                setMsg(msg, e?.message || "头像上传失败", "text-rose-600");
            },
        });
    });
}

/** 换掉预览图（首字占位 → 真图）；src = 端点已解析好的可显示地址。 */
function showPreview(src) {
    const preview = document.getElementById("f-avatar-preview");
    if (!preview) return;

    if (preview.tagName === "IMG") {
        preview.src = src;
        return;
    }
    const img = document.createElement("img");
    img.id = "f-avatar-preview";
    img.src = src;
    img.alt = "";
    img.className = "size-24 object-cover";
    preview.replaceWith(img);
}

/**
 * 右侧「操作日志」表格（Tabulator + 远程分页）。
 * ⚠️ 不传 add_url / edit_url / del_url → crud-table wrapper **不渲染操作列**；页面上没有搜索挂载点 → wrapper 静默跳过搜索条（本表只有 5 列，不搜索）。
 */
function bindLogsTable() {
    const container = document.getElementById("la-table");
    if (!container) return;
    if (!window.Admin?.crudTable?.api?.init) return;

    window.Admin.crudTable.api.init({
        table: "#la-table",
        index_url: "/admin/profile/logs",
        pageSize: 10,
        /* ⚠️ 面板窄 → 页码按钮只显示 3 个（默认 5 个会把分页条挤到第二行）。 */
        paginationButtonCount: 3,
        columns: [
            {
                title: "时间",
                field: "created_at",
                minWidth: 160,
                width: 170,
                formatter: (cell) => {
                    const v = Number(cell.getValue());
                    if (!v) return '';
                    const d = new Date(v * 1000);
                    const p = (n) => String(n).padStart(2, "0");
                    return (
                        `<span class="font-mono text-xs text-muted">` +
                        `${d.getFullYear()}-${p(d.getMonth() + 1)}-${p(d.getDate())} ` +
                        `${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}</span>`
                    );
                },
            },

            {
                title: "动作",
                field: "action",
                minWidth: 110,
                width: 120,
                formatter: (cell) => {
                    const row = cell.getRow().getData();
                    // 语义化文字优先（后端按当前 locale 翻译）；没登记的码回落到机器码
                    const v = row.action_label || cell.getValue();
                    if (!v) return '';
                    return (
                        `<span class="inline-flex items-center rounded text-xs font-medium ` +
                        `bg-surface-2 px-2 py-1 text-fg" title="${esc(cell.getValue())}">${esc(v)}</span>`
                    );
                },
            },

            {
                title: "资源",
                field: "resource",
                minWidth: 110,
                width: 120,
                formatter: (cell) => {
                    const row = cell.getRow().getData();
                    const v = row.resource_label || cell.getValue();
                    if (!v) return '';
                    return (
                        `<span class="inline-flex items-center rounded border border-line ` +
                        `bg-surface-2 px-2 py-1 text-xs text-fg" title="${esc(cell.getValue())}">${esc(v)}</span>`
                    );
                },
            },

            {
                title: "目标",
                field: "target_label",
                minWidth: 140,
                widthGrow: 2,
                formatter: (cell) => {
                    const v = cell.getValue();
                    if (!v) return '';
                    return `<span class="block truncate text-sm text-fg" title="${esc(v)}">${esc(v)}</span>`;
                },
            },

            {
                title: "结果",
                field: "status",
                width: 90,
                minWidth: 90,
                hozAlign: "center",
                formatter: (cell) => {
                    const ok = Number(cell.getValue()) === 1;
                    return ok
                        ? '<span class="inline-flex items-center gap-1 rounded-full border border-emerald-200 dark:border-emerald-500/30 ' +
                              'bg-emerald-50 dark:bg-emerald-500/10 px-2 py-1 text-xs font-medium text-emerald-700 dark:text-emerald-300">成功</span>'
                        : '<span class="inline-flex items-center gap-1 rounded-full border border-rose-200 dark:border-rose-500/30 ' +
                              'bg-rose-50 dark:bg-rose-500/10 px-2 py-1 text-xs font-medium text-rose-700 dark:text-rose-300">失败</span>';
                },
            },
        ],
    });
}

/** HTML 转义（表格 formatter 里的 user 数据需防 XSS 注入）。 */
function esc(s) {
    return window.Admin?.util?.escapeHtml?.(String(s ?? "")) ?? String(s ?? "");
}

/** 写一行提示（字号已在 HTML 上，这里只切文案与颜色）。 */
function setMsg(el, text, colorClass) {
    if (!el) return;
    el.textContent = text;
    el.className = `text-center text-xs ${colorClass}`;
}
