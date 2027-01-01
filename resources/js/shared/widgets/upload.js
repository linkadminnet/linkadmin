/*!
 * upload.js — 统一文件上传（LinkAdmin 自研风格：文本框 + 预览 + 单/多文件）
 * ⚠️ url / text 的值输入框带 `data-upload-input` → 可手填 / 可改，改完**失焦（change）**→ 预览按新值重绘（applyValueInput）。
 */

import { __ } from "../core/i18n.js";
import { uploadDirect, DirectUnavailableError } from "./upload-direct.js";
import { uploadChunk } from "./upload-chunk.js";
import { uploadOnce, PARAM_NAME } from "./upload-core.js";

/**
 * 上传一个文件 → data 段（直传 → 分片 → 一次性中转）。
 * ⚠️ 三条通道的优先级固定：直传可用就用直传（服务端说「这次不该走直传」才回落）；文件比分片大才分片 —— 小文件走一次性请求更快（少两次往返）。
 */
async function sendUpload(file, { endpoint = "/upload", direct, chunk, scope, policy, accept, params, onProgress }) {
    if (direct) {
        try {
            return await uploadDirect(file, direct, { scope, policy, accept, params, onProgress });
        } catch (e) {
            if (!(e instanceof DirectUnavailableError)) throw e;
        }
    }
    if (chunk && file.size > chunk.chunk_size) {
        return await uploadChunk(file, chunk, { scope, policy, accept, params, onProgress });
    }
    return uploadOnce(endpoint, file, { scope, policy, params, onProgress });
}

/**
 * 裸 path → **站点相对**的 web 地址（`/storage/uploads/…`）—— url 模式的预览兜底用。
 * ⚠️ 业务字段存的是**裸 path**，`local/` 前缀段（「强制走本地」标记）渲染时要剥掉；云端对象不在本站 web 根下 → 由服务端预解析（opts.previews），这里只是兜底。
 */
function webUrlFromPath(p) {
    const s = String(p || "");
    if (!s) return "";
    if (/^https?:\/\//i.test(s)) return s;
    if (s.charAt(0) === "/") return "";
    // 裸 path（磁盘相对）→ 剥掉「强制留在本地」标记段 → 补 web 前缀
    return "/storage/" + s.replace(/^local\//, "").replace(/^\/+/, "");
}

/** 按扩展名猜是不是图片（url 模式没有 MIME 可用时用）。 */
function looksLikeImage(name) {
    return /\.(jpe?g|png|gif|webp|bmp|ico|avif)$/i.test(String(name || ""));
}

/**
 * 一个条目的**规范值** —— 存进业务字段 / 显示在输入框里的那个字符串。
 * ⚠️ **只有一个来源**（`display_path`）：本地盘的 `url` 是**绝对 URL** 而 `display_path` 是**站点相对路径** → 取 `url` 会让同一个文件存进库的值不一致。
 */
function canonicalValue(item) {
    if (!item) return "";
    if (item.display_path) return String(item.display_path);
    return item.url ? String(item.url) : "";
}

function basename(p) {
    const s = String(p || "");
    const i = s.lastIndexOf("/");
    return i >= 0 ? s.slice(i + 1) : s;
}


function humanSize(bytes) {
    const n = Number(bytes) || 0;
    if (n < 1024) return n + " B";
    if (n < 1048576) return (n / 1024).toFixed(1) + " KB";
    if (n < 1073741824) return (n / 1048576).toFixed(1) + " MB";
    return (n / 1073741824).toFixed(2) + " GB";
}

/** accept 匹配（支持 `.ext` / `image/*` / `image/png` / `*`）。 */
function typeAccepted(file, accept) {
    const rules = String(accept || "")
        .split(",")
        .map((s) => s.trim().toLowerCase())
        .filter(Boolean);
    if (!rules.length || rules.includes("*") || rules.includes("*/*")) return true;

    const mime = (file.type || "").toLowerCase();
    const name = (file.name || "").toLowerCase();
    const dot = name.lastIndexOf(".");
    const ext = dot >= 0 ? name.slice(dot) : "";

    return rules.some((r) => {
        if (r === mime) return true;
        if (r.endsWith("/*")) return mime.startsWith(r.slice(0, -1));
        if (r.startsWith(".")) return ext === r;
        return false;
    });
}

/**
 * accept → 附件库列表端点的**过滤参数**。
 * ⚠️ 过滤放在**服务端**（/admin/upload/list 的 ext / mime / scope 参数）→ 分页总数与过滤结果一致。
 */
function acceptFilters(accept) {
    const rules = String(accept || "")
        .split(",")
        .map((s) => s.trim().toLowerCase())
        .filter(Boolean);
    if (!rules.length || rules.includes("*") || rules.includes("*/*")) return {};

    const exts = [];
    const mimes = [];
    rules.forEach((r) => {
        if (r.startsWith(".")) {
            exts.push(r.slice(1));
        } else if (r.endsWith("/*")) {
            // `image/*` → `image/`（服务端的 mime 过滤按「以 / 结尾 = 前缀匹配」处理）
            mimes.push(r.slice(0, -1));
        } else if (r.includes("/")) {
            mimes.push(r);
        }
    });

    const out = {};
    if (exts.length) out.ext = exts.join(",");
    if (mimes.length) out.mime = mimes.join(",");

    return out;
}

function el(tag, className, text) {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text !== undefined && text !== null) node.textContent = String(text);
    return node;
}

/** 文件类型图标（内联 SVG —— 后台壳不加载图标字体，用 `ti ti-*` 会渲染成空白）。 */
function fileIconSvg() {
    const svg = document.createElementNS("http://www.w3.org/2000/svg", "svg");
    svg.setAttribute("viewBox", "0 0 24 24");
    svg.setAttribute("fill", "none");
    svg.setAttribute("stroke", "currentColor");
    svg.setAttribute("stroke-width", "1.5");
    svg.setAttribute("class", "size-6");
    const p = document.createElementNS("http://www.w3.org/2000/svg", "path");
    p.setAttribute("stroke-linecap", "round");
    p.setAttribute("stroke-linejoin", "round");
    p.setAttribute(
        "d",
        "M19.5 14.25v-2.625a3.375 3.375 0 0 0-3.375-3.375h-1.5A1.125 1.125 0 0 1 13.5 7.125v-1.5a3.375 3.375 0 0 0-3.375-3.375H8.25m2.25 0H5.625c-.621 0-1.125.504-1.125 1.125v17.25c0 .621.504 1.125 1.125 1.125h12.75c.621 0 1.125-.504 1.125-1.125V11.25a9 9 0 0 0-9-9Z"
    );
    svg.appendChild(p);
    return svg;
}

function bindUpload(root) {
    if (!root || root.dataset.uploadBound === "1") return;
    root.dataset.uploadBound = "1";

    let opts = {};
    try {
        opts = JSON.parse(root.getAttribute("data-upload-opts") || "{}");
    } catch (_) {
        /* 用默认值 */
    }

    const endpoint = opts.endpoint || "/upload";
    const scope = opts.scope || "default";
    // ⚠️ 落盘标志令牌（local / private）—— 服务端加密生成，客户端改不了
    const policy = opts.policy || "";
    const valueType = ["id", "url", "text"].includes(opts.valueType) ? opts.valueType : "id";
    // ⚠️ 默认取 display_path（规范值：公开本地 = web 相对路径 / 公开云 = 完整 URL / 私有本地 = /storage/ 存储路径 / 私有云 = object key），不是 url —— 完整 URL 带 host，换域名 / 走 CDN 就失效
    const responseField = opts.responseField || "display_path";
    const multiple = opts.multiple === true;
    const maxFiles = Number(opts.maxFiles) || (multiple ? 10 : 1);
    const maxSize = Number(opts.maxSize) || 10 * 1024 * 1024;
    const accept = opts.accept || "";
    const listUrl = opts.listUrl || "";
    // ⚠️ 直传端点（服务端渲染时给了才走直传）；服务端说「这次不该走直传」→ 回落中转
    const direct = opts.direct && opts.direct.params ? opts.direct : null;
    // ⚠️ 分片端点（config/upload.php 的 chunk.enabled 开着才有）—— 文件比分片大时才走
    const chunk = opts.chunk && opts.chunk.init ? opts.chunk : null;
    // ⚠️ 前端缩放 / 压缩参数（随文件一起发给服务端 → 落进 sys_attachment.params）
    const params = opts.params && typeof opts.params === "object" ? opts.params : {};

    /** 上传一个文件 → data 段（直传 → 分片 → 一次性中转）。 */
    const send = (file, onProgress) =>
        sendUpload(file, { endpoint, direct, chunk, scope, policy, accept, params, onProgress });

    const displayEl = root.querySelector("[data-upload-display]");
    const valueEl = root.querySelector("[data-upload-value]");
    const textEl = root.querySelector("[data-upload-text]");
    // ★ 值输入框（url 模式的文本框 / text 模式的文本域）—— 用户可改，change 后预览跟着变；readonly=true 时输入框是只读的（组件的 readonly 参数）→ 改不动，也不用重绘预览
    const inputEl = root.querySelector("[data-upload-input]");
    const readonly = opts.readonly === true;
    // 能否按路径反查附件（id 语义改路径用）—— 没有附件库（web 端）就改不了
    const resolvable = opts.resolvable === true && !!listUrl;
    const fileEl = root.querySelector("[data-upload-file]");
    const listEl = root.querySelector("[data-upload-list]");
    const errEl = root.querySelector("[data-upload-error]");
    const pickBtn = root.querySelector("[data-upload-pick]");
    const clearBtn = root.querySelector("[data-upload-clear]");
    const pickerBtn = root.querySelector("[data-upload-picker]");

    /**
     * 当前已选文件（统一模型）：id → { id, name, size, mime, is_image, preview_url, download_url, is_private }；
     *   url → { id: null, url, name, is_image, preview_url }；text → 单条 { name, size, content }
     */
    let items = [];

    // ★ 控件自己同步值时派发的 change → 别当成「用户改了输入框」回灌（防重入）
    let syncing = false;

    if (valueType === "id") {
        items = (Array.isArray(opts.items) ? opts.items : []).filter(Boolean);
    } else if (valueType === "url") {
        // 值 = 存储路径（裸 path）→ 预览要换成能显示的地址；★ 优先用服务端解析好的 previews —— 客户端不知道站点用云盘还是本地盘（同一个裸 path，云端是 CDN 地址、本地是 /storage/…）
        const previews = opts.previews || {};
        items = (Array.isArray(opts.values) ? opts.values : []).filter(Boolean).map((v) => ({
            id: null,
            url: String(v),
            name: basename(v),
            is_image: looksLikeImage(v),
            preview_url: previews[String(v)] || webUrlFromPath(String(v)),
            size: 0,
        }));
    }

    function showError(msg) {
        /* ★ errorToast —— 错误走通用的右上角 toast，不写在按钮底下：用在「附件管理」这类不在表单里的上传位（工具栏上的按钮没有上下文，按钮下面那条红字看着像坏了）；表单里的上传仍走行内提示（贴着字段看更清楚）。
 *   ⚠️ toast 挂到 window 上（admin → window.Admin / web → window.Web）—— 本文件是 shared/，不能 import 两端各自的 core。 */
        if (opts.errorToast && msg) {
            const notify = window.Admin?.notify || window.Web?.notify;
            if (notify && typeof notify.error === "function") {
                notify.error(msg);
                return;
            }
            /* 没有 notify（端没挂上）→ 回落行内提示，别把错误吞掉 */
        }
        if (!errEl) return;
        errEl.textContent = msg || "";
        errEl.classList.toggle("hidden", !msg);
    }

    function clearError() {
        showError("");
    }

    function revokeLocal(item) {
        if (item && item._localUrl) {
            URL.revokeObjectURL(item._localUrl);
            item._localUrl = null;
        }
    }

    /** id 模式：隐藏字段 = 已上传成功的附件 id（逗号分隔）。 */
    function syncIdValue() {
        if (!valueEl) return;
        valueEl.value = items
            .filter((i) => i.id)
            .map((i) => i.id)
            .join(",");
        valueEl.dispatchEvent(new Event("change", { bubbles: true }));
    }

    /** url 模式：文本框（**它本身就是字段**）= 文件路径列表。 */
    function syncUrlValue() {
        if (!displayEl) return;
        // ⚠️ 这里派发的 change 会被下面的「值输入框 change 监听」收到 → 必须防重入
        syncing = true;
        // ★ 取规范值（display_path）而不是 i.url —— 两者对本地盘不一样（url 带 host 的绝对地址，display_path 是站点相对路径）→ 必须一致
        displayEl.value = items
            .map((i) => canonicalValue(i))
            .filter(Boolean)
            .join(",");
        displayEl.dispatchEvent(new Event("change", { bubbles: true }));
        syncing = false;
    }

    /** id 模式：只读文本框显示**路径**（不是文件名 —— 文件名不含位置，复制出去没用）。 */
    function syncDisplay() {
        if (valueType !== "id" || !displayEl) return;
        displayEl.value = items.map((i) => i.display_path || i.name || "#" + i.id).join(", ");
    }

    function sync() {
        if (valueType === "id") {
            syncIdValue();
            syncDisplay();
        } else if (valueType === "url") {
            syncUrlValue();
        }
    }

    /**
     * id 语义：文本框改的是**路径**，提交的是**附件 id** → 先按路径反查附件。
     * - 查不到 → 报错 + **把文本框还原**（原提交值不变，绝不静默提交错值）
     */
    async function applyIdInput(raw) {
        const paths = String(raw || "")
            .split(/,\s*/)
            .map((s) => s.trim())
            .filter(Boolean);

        if (!paths.length) {
            items.forEach(revokeLocal);
            items = [];
            clearError();
            renderList();
            return;
        }

        try {
            const resolved = [];
            for (const p of paths) {
                resolved.push(await resolveAttachment(p));
            }
            items = resolved;
            clearError();
            renderList();
        } catch (e) {
            showError(e.message || __("common.ui.failed_resolve_attachment"));
            syncDisplay(); // 文本框还原成当前提交值的路径
        }
    }

    /**
 * 按路径在附件库里反查附件（复用附件库列表端点 listUrl）—— ⚠️ 用文件名做关键词搜（端点是 LIKE 匹配）→ 再用 display_path / path 精确比对，否则同名文件（都是 001.png）会选错。
 * ⚠️ 同名文件可能跨多页（服务端每页封顶 100）→ 逐页翻到命中或最后一页，只取第一页会误报「附件库里没有」。
 */
    async function resolveAttachment(path) {
        const url =
            listUrl +
            (listUrl.indexOf("?") >= 0 ? "&" : "?") +
            "q=" + encodeURIComponent(basename(path)) +
            "&size=100";

        let hit = null;
        for (let page = 1, lastPage = 1; !hit && page <= lastPage; page++) {
            const res = await fetch(url + "&page=" + page, {
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
                credentials: "same-origin",
            });
            const json = await res.json();
            // ⚠️ 统一信封：载荷在 json.data 里（附件库列表 = {items:[...]}，按 id 取 = 数组）
            const payload = (json && json.data) || {};
            hit = (payload.items || []).find(
                (it) => (it.display_path || "") === path || (it.path || "") === path || (it.url || "") === path
            );
            lastPage = Math.max(1, Number(payload.last_page) || 1);
        }

        if (!hit) {
            throw new Error(
                __("common.ui.text_attachment_library", path)
            );
        }

        return hit;
    }

    /**
     * 值输入框被改（change 事件）→ 按新值重建 items → **预览同步**。
     * ★ 为什么只在 **change** 时重建（不跟 input 事件）：边打字边重建会让预览跟着半截路径来回闪（认不出是图片 → 缩略图跳）。
     * @param {string} raw 输入框当前的值
     */
    function applyValueInput(raw) {
        if (valueType === "url") {
            const paths = String(raw || "")
                .split(/[,\n]/)
                .map((s) => s.trim())
                .filter(Boolean);

            // 复用「已上传成功」的条目（保留 id / 私有下载链接等元信息），按路径匹配
            items = paths.map((p) => {
                const exist = items.find((i) => i.url === p || i.display_path === p);
                if (exist) return exist;
                return {
                    id: null,
                    url: p,
                    name: basename(p),
                    is_image: looksLikeImage(p),
                    preview_url: webUrlFromPath(p),
                    size: 0,
                    is_manual: true,
                };
            });
        } else if (valueType === "text") {
            const content = String(raw || "");
            items = content.trim()
                ? [
                      {
                          id: null,
                          url: "",
                          name: __("common.ui.text_content"),
                          content,
                          size: 0,
                          is_image: false,
                          preview_url: "",
                          is_manual: true,
                      },
                  ]
                : [];
        } else {
            // id 语义不走这里 —— 改的是路径，要先反查附件（见 applyIdInput）
            return;
        }
        renderList();
    }

    /** 从响应里取「值」——id 取 id，其余按 responseField 取（默认 display_path）。 */
    function valueOf(data) {
        if (valueType === "id") return String(data.id ?? "");
        const v = data[responseField];
        if (v != null && v !== "") return String(v);
        return data.display_path != null ? String(data.display_path) : "";
    }

    function buildCard(item) {
        const card = el("div", "la-upload-card relative overflow-hidden rounded-md border border-line bg-surface");

        const box = el(
            "div",
            "la-upload-thumb flex h-24 items-center justify-center overflow-hidden bg-surface-2 text-faint"
        );
        // ★ 优先用**缩略图**（thumb_url）—— 原图动辄几百 KB，撑一个 96px 的格子纯浪费
        const imgUrl = item.is_image ? item.thumb_url || item.preview_url || item.url : "";
        if (imgUrl) {
            const img = document.createElement("img");
            img.src = imgUrl;
            img.alt = item.name || "";
            img.loading = "lazy";
            img.className = "size-full object-cover";
            // 缩略图取不到 → 先回落原图，再失败才显示文件图标
            let fellBack = false;
            img.addEventListener("error", () => {
                if (!fellBack && item.preview_url && item.preview_url !== item.thumb_url) {
                    fellBack = true;
                    img.src = item.preview_url;
                    return;
                }
                img.remove();
                box.appendChild(fileIconSvg());
            });
            box.appendChild(img);
        } else {
            box.appendChild(fileIconSvg());
        }
        card.appendChild(box);

        /*
         * 图片**不显示**「文件名 + 地址/大小」那一行 —— 预览卡只留缩略图（+ 删除按钮），地址与名称由输入框承载。
         * ⚠️ 上传中（pending）必须显示进度 —— 进度文字也放 meta 里，所以 pending 一律渲染。
         */
        if (!item.is_image || item.pending) {
            const meta = el("div", "px-2 py-1.5");
            meta.appendChild(el("p", "truncate text-xs font-medium text-fg", item.name || ""));
            const sub = el("p", "truncate text-[11px] text-faint");
            sub.textContent = item.pending
                ? __("common.ui.uploading_count", item.progress || 0)
                : item.content !== undefined
                  ? __("common.ui.count_characters", (item.content || "").length)
                  : item.size
                    ? humanSize(item.size)
                    : item.url || "";
            // ★ 进度 tick 只改这个文本节点（updateProgress），不重建整张卡
            item._progressEl = item.pending ? sub : null;
            meta.appendChild(sub);
            card.appendChild(meta);
        }

        if (item.is_private && item.download_url) {
            const link = document.createElement("a");
            link.href = item.download_url;
            link.target = "_blank";
            link.rel = "noopener";
            link.className =
                "absolute right-1.5 top-1.5 rounded bg-white/90 px-1.5 py-0.5 text-[11px] text-muted shadow hover:text-primary";
            link.textContent = __("common.ui.download");
            card.appendChild(link);
        }

        const del = el(
            "button",
            "absolute bottom-1.5 right-1.5 inline-flex size-6 items-center justify-center rounded border border-line bg-surface text-faint shadow hover:border-rose-300 dark:hover:border-rose-500/30 hover:text-rose-600"
        );
        del.type = "button";
        del.title = __("common.ui.remove");
        del.textContent = "×";
        del.addEventListener("click", (e) => {
            e.preventDefault();
            revokeLocal(item);
            items = items.filter((i) => i !== item);
            if (valueType === "text" && textEl) textEl.value = "";
            clearError();
            renderList();
        });
        card.appendChild(del);

        return card;
    }

    /** 条目集合变了（新增 / 完成 / 删除 / 重置）才整块重建 + 同步值。 */
    function renderList() {
        sync();
        if (!listEl) return;
        listEl.innerHTML = "";
        items.forEach((item) => listEl.appendChild(buildCard(item)));
    }

    /**
     * 进度 tick：只改那一张卡的进度文案。
     * ⚠️ 不重建卡片（会把所有 `<img>` 重载一遍 → 缩略图闪）、不派发 change（值只在条目完成 / 删除 / 重置时才变）。
     */
    function updateProgress(item) {
        const sub = item?._progressEl;
        if (!sub) return;
        sub.textContent = __("common.ui.uploading_count", item.progress || 0);
    }

    async function handleFiles(fileList) {
        const files = Array.prototype.slice.call(fileList || []);
        if (!files.length) return;

        // 单文件模式**总是替换**（上游 singleton 语义）；多文件受 maxFiles 限制
        const room = multiple ? maxFiles - items.length : 1;
        if (room <= 0) {
            showError(__("common.ui.upload_up_count_files", maxFiles));
            return;
        }

        const list = files.slice(0, room);
        let done = 0;
        let failed = 0;
        for (const f of list) {
            if (f.size > maxSize) {
                showError(__("common.ui.text_exceeds_text_size_limit", f.name, humanSize(maxSize)));
                return;
            }
            if (accept && !typeAccepted(f, accept)) {
                showError(
                    __("common.ui.text_type_accepted_requires_text", f.name, accept)
                );
                return;
            }
        }

        clearError();

        for (const f of list) {
            const isImage = String(f.type || "").indexOf("image/") === 0;
            const localUrl = isImage ? URL.createObjectURL(f) : null;
            const pending = {
                id: null,
                url: "",
                name: f.name,
                size: f.size,
                mime: f.type,
                is_image: isImage,
                preview_url: localUrl || "",
                is_private: false,
                pending: true,
                progress: 0,
                _localUrl: localUrl,
            };

            if (!multiple) {
                items.forEach(revokeLocal);
                items = [];
            }
            items.push(pending);
            renderList();

            try {
                const data = await send(f, (p) => {
                    pending.progress = p;
                    updateProgress(pending);
                });
                revokeLocal(pending);

                const value = valueOf(data);
                Object.assign(pending, data, {
                    pending: false,
                    progress: 100,
                    url: valueType === "id" ? data.url || "" : value,
                    value,
                    _localUrl: null,
                    _progressEl: null,
                });

                // text 模式：把取到的文本写进文本域（它是字段本身）
                if (valueType === "text" && textEl) {
                    textEl.value = value;
                    textEl.dispatchEvent(new Event("change", { bubbles: true }));
                }

                renderList();

                done++;
            } catch (e) {
                failed++;
                revokeLocal(pending);
                items = items.filter((i) => i !== pending);
                renderList();
                showError(e.message || __("common.ui.upload_failed"));
            }
        }

        /* ★ 整批结束 —— 「一次选多个文件」传完最后一个才派发。
         * ⚠️ 页面若在第一个文件传完后就刷新（location.reload()），后面几个文件的请求会被打断 → 传丢。 */
        document.dispatchEvent(
            new CustomEvent("upload:all-done", {
                detail: { done, failed, count: list.length },
            })
        );
    }

    // ── 事件绑定 ──

    // 外部重置：root.dispatchEvent(new CustomEvent('la-upload:reset')) → 清空已选
    root.addEventListener("la-upload:reset", () => {
        items.forEach(revokeLocal);
        items = [];
        if (textEl) textEl.value = "";
        clearError();
        renderList();
    });

    if (pickBtn && fileEl) {
        pickBtn.addEventListener("click", (e) => {
            e.preventDefault();
            fileEl.click();
        });
    }
    if (fileEl) {
        fileEl.addEventListener("change", () => {
            handleFiles(fileEl.files);
            fileEl.value = "";
        });
    }
    if (clearBtn) {
        clearBtn.addEventListener("click", (e) => {
            e.preventDefault();
            items.forEach(revokeLocal);
            items = [];
            if (textEl) textEl.value = "";
            clearError();
            renderList();
        });
    }

    // ★ 值输入框被改 → 预览跟着变（上传前手填路径 / 上传后改路径 / 改文本内容）；只在 change（失焦 / 回车）触发，不跟 input —— 边打字边重建会让预览闪
    if (inputEl) {
        inputEl.addEventListener("change", () => {
            if (syncing) return; // 控件自己同步值时派发的 change → 不回灌
            if (readonly) return; // 只读输入框 → 用户改不了，也不重绘预览
            if (valueType === "id") {
                applyIdInput(inputEl.value); // 改的是路径 → 先反查附件（异步）
                return;
            }
            applyValueInput(inputEl.value);
        });
    }

    // 拖拽上传（上游行为：拖到控件上即传）
    root.addEventListener("dragover", (e) => {
        e.preventDefault();
        root.classList.add("is-dragover");
    });
    root.addEventListener("dragleave", (e) => {
        if (!root.contains(e.relatedTarget)) root.classList.remove("is-dragover");
    });
    root.addEventListener("drop", (e) => {
        e.preventDefault();
        root.classList.remove("is-dragover");
        if (e.dataTransfer && e.dataTransfer.files) handleFiles(e.dataTransfer.files);
    });

    // 粘贴上传（剪贴板里的图片文件）
    if (displayEl) {
        displayEl.addEventListener("paste", (e) => {
            const dt = e.clipboardData || e.originalEvent?.clipboardData;
            if (!dt || !dt.files || !dt.files.length) return;
            e.preventDefault();
            handleFiles(dt.files);
        });
    }

    // ── 附件管理选择器 ──
    if (pickerBtn && listUrl && valueType !== "text") {
        bindPicker(root, pickerBtn, {
            listUrl,
            multiple,
            accept,
            scope,
            onConfirm: (chosen) => {
                if (!chosen.length) return;
                if (!multiple) {
                    items.forEach(revokeLocal);
                    items = [];
                }
                chosen.forEach((it) => {
                    // ★ url 模式：条目的值统一成规范值 —— 与「直接上传」存进数据库的必须是同一个字符串（否则本地盘会一个存相对路径、一个存绝对 URL）
                    if (valueType === "url") {
                        const v = canonicalValue(it);
                        items.push(Object.assign({}, it, { url: v, value: v }));
                        return;
                    }
                    items.push(it);
                });
                clearError();
                renderList();
            },
        });
    }

    renderList();
}

/** 页面级共享的附件选择器状态（一个 document 只建一份；浮层整页只有一份）。 */
let sharedPickerState = null;

/**
 * 附件管理选择器（浮层）：搜索 + 网格多选 + 分页。
 * ⚠️ 浮层由 x-form.upload 用 @pushOnce('body_end') 整页只输出一份（且不在任何 <form> 里）→ 监听器只绑一次；谁的「选择」按钮打开它，就带谁的 listUrl / multiple / accept / scope / onConfirm。
 * @param {HTMLElement} root     上传控件根节点（只用来取它所在的 document）
 * @param {HTMLElement} trigger  「选择」按钮
 * @param {Object} opts          { listUrl, multiple, accept, scope, onConfirm } —— 点击时才带进浮层
 */
function bindPicker(root, trigger, opts) {
    trigger.addEventListener("click", (e) => {
        e.preventDefault();
        const picker = sharedPicker(root);
        if (!picker) {
            console.error("[upload.js] 找不到共享的附件选择器浮层 [data-upload-picker-modal]（页面布局缺 @stack('body_end')？）");
            return;
        }
        picker.open(opts);
    });
}

/** 取（首次调用时建）页面级共享浮层；页面没有浮层 → null。 */
function sharedPicker(root) {
    const doc = root.ownerDocument || document;
    const modal = doc.querySelector("[data-upload-picker-modal]");
    if (!modal) return null;
    if (sharedPickerState && sharedPickerState.modal === modal) return sharedPickerState;

    const grid = modal.querySelector("[data-picker-grid]");
    const loading = modal.querySelector("[data-picker-loading]");
    const empty = modal.querySelector("[data-picker-empty]");
    const searchEl = modal.querySelector("[data-picker-q]");
    const totalEl = modal.querySelector("[data-picker-total]");
    const pageEl = modal.querySelector("[data-picker-page]");
    const prevBtn = modal.querySelector("[data-picker-prev]");
    const nextBtn = modal.querySelector("[data-picker-next]");
    const okBtn = modal.querySelector("[data-picker-ok]");
    const cancelBtns = modal.querySelectorAll("[data-picker-cancel]");

    let page = 1;
    let lastPage = 1;
    let selected = [];
    let reqSeq = 0;      // 边打字边搜时，迟到的旧响应不能盖掉新结果
    let timer = null;
    let composing = false;   // 中文输入法组字中 → 不触发搜索
    let current = null;      // 当前打开它的那个实例的参数（同一时刻只会有一个）
    // ★ 只列**满足当前上传限制**的格式：accept（前端限制）+ scope（服务端白名单）→ 都交给服务端过滤
    let filters = {};

    function close() {
        modal.classList.add("hidden");
        modal.classList.remove("flex");
    }

    function open(opts) {
        current = opts || {};
        filters = acceptFilters(current.accept);
        modal.classList.remove("hidden");
        modal.classList.add("flex");
        selected = [];
        page = 1;
        // ⚠️ 上一个实例留下的防抖定时器必须清掉 —— 否则它会拿新实例的参数把页码重置回 1
        clearTimeout(timer);
        if (searchEl) searchEl.value = "";
        search();
    }

    async function search() {
        const mine = ++reqSeq;
        if (loading) loading.classList.remove("hidden");
        if (empty) empty.classList.add("hidden");
        try {
            const params = [
                "q=" + encodeURIComponent(searchEl ? searchEl.value.trim() : ""),
                "page=" + page,
                "scope=" + encodeURIComponent(current.scope || "default"),
            ];
            if (filters.ext) params.push("ext=" + encodeURIComponent(filters.ext));
            if (filters.mime) params.push("mime=" + encodeURIComponent(filters.mime));
            const listUrl = current.listUrl || "";
            const url = listUrl + (listUrl.indexOf("?") >= 0 ? "&" : "?") + params.join("&");
            const res = await fetch(url, {
                headers: { Accept: "application/json", "X-Requested-With": "XMLHttpRequest" },
                credentials: "same-origin",
            });
            const json = await res.json();
            if (mine !== reqSeq) return;
            // ⚠️ 统一信封：载荷在 json.data 里
            const payload = (json && json.data) || {};
            const data = (payload.items || []);
            page = payload.current_page || 1;
            lastPage = payload.last_page || 1;
            if (totalEl) totalEl.textContent = __("common.ui.count_files_total", payload.total || 0);
            if (pageEl) pageEl.textContent = page + " / " + lastPage;
            if (prevBtn) prevBtn.disabled = page <= 1;
            if (nextBtn) nextBtn.disabled = page >= lastPage;
            renderGrid(data);
        } catch (e) {
            if (mine === reqSeq) renderGrid([]);
        } finally {
            if (mine === reqSeq && loading) loading.classList.add("hidden");
        }
    }

    /** 卡片按 id 登记 —— 单选切换时要**就地**取消上一张卡的选中态。 */
    const cards = new Map();

    /** 把一张卡的外观同步成「在不在 selected 里」—— 纯 class 切换，不动 DOM 结构（图片不会重新加载）。 */
    function syncCard(card, check, item) {
        const on = selected.some((s) => s.id === item.id);
        // ⚠️ hidden / inline-flex **二选一**：产物里 `.inline-flex` 排在 `.hidden` 后面，只删 hidden 会让每张卡都显示对勾
        check.classList.toggle("inline-flex", on);
        check.classList.toggle("hidden", !on);
        card.classList.toggle("border-primary", on);
        card.classList.toggle("ring-2", on);
        card.classList.toggle("ring-primary/30", on);
    }

    function renderGrid(data) {
        if (!grid) return;
        grid.innerHTML = "";
        cards.clear();
        if (okBtn) okBtn.disabled = !selected.length;
        if (!data.length) {
            if (empty) empty.classList.remove("hidden");
            return;
        }
        if (empty) empty.classList.add("hidden");

        data.forEach((item) => {
            const card = el(
                "div",
                "la-picker-card relative overflow-hidden rounded-md border border-line bg-surface-2 cursor-pointer"
            );
            // ★ 优先用缩略图（thumb_url）—— 附件库里多为几百 KB 的原图
            const imgSrc = item.thumb_url || item.preview_url;
            if (item.is_image && imgSrc) {
                const img = document.createElement("img");
                img.src = imgSrc;
                img.alt = item.name || "";
                img.loading = "lazy";
                img.className = "aspect-square w-full object-cover";
                // 缩略图取不到（云盘 / GD 不可用 / 私有文件）→ 回落原图，再失败就显示文件图标
                img.addEventListener("error", () => {
                    if (item.preview_url && img.src !== item.preview_url) {
                        img.src = item.preview_url;
                        return;
                    }
                    img.remove();
                    const ph = el("div", "flex aspect-square w-full items-center justify-center text-faint");
                    ph.appendChild(fileIconSvg());
                    card.insertBefore(ph, card.firstChild);
                });
                card.appendChild(img);
            } else {
                const ph = el("div", "flex aspect-square w-full items-center justify-center text-faint");
                ph.appendChild(fileIconSvg());
                card.appendChild(ph);
            }

            const bar = el(
                "div",
                "absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/70 to-transparent px-2 py-1"
            );
            bar.appendChild(el("p", "truncate text-[11px] text-white", item.name || ""));
            card.appendChild(bar);

            const check = el(
                "span",
                "absolute right-1.5 top-1.5 size-4 items-center justify-center rounded-full bg-primary text-[10px] text-white"
            );
            check.textContent = "✓";
            card.appendChild(check);
            syncCard(card, check, item);
            cards.set(item.id, () => syncCard(card, check, item));

            // ⚠️ 点卡片**只改这一张**的外观 —— 整格重绘（renderGrid）会把所有 <img> 重建一遍 → 缩略图全部重新加载闪一下。
            card.addEventListener("click", () => {
                const idx = selected.findIndex((s) => s.id === item.id);
                if (idx >= 0) {
                    selected.splice(idx, 1);
                } else {
                    if (!current.multiple) {
                        // 单选：先清空 selected，再让上一张卡就地取消勾选（顺序反了它会算成「仍选中」）
                        const prev = selected.slice();
                        selected = [];
                        for (const one of prev) cards.get(one.id)?.();
                    }
                    selected.push(item);
                }
                syncCard(card, check, item);
                if (okBtn) okBtn.disabled = !selected.length;
            });

            grid.appendChild(card);
        });
    }

    cancelBtns.forEach((b) =>
        b.addEventListener("click", (e) => {
            e.preventDefault();
            close();
        })
    );
    if (okBtn) {
        okBtn.addEventListener("click", (e) => {
            e.preventDefault();
            if (!selected.length) return;
            current.onConfirm(selected.slice());
            close();
        });
    }
    if (searchEl) {
        // 输入即搜（防抖 300ms）；回车立即搜
        const run = () => {
            clearTimeout(timer);
            page = 1;
            search();
        };
        searchEl.addEventListener("compositionstart", () => { composing = true; });
        searchEl.addEventListener("compositionend", () => { composing = false; run(); });
        searchEl.addEventListener("input", () => {
            if (composing) return;
            clearTimeout(timer);
            timer = setTimeout(run, 300);
        });
        searchEl.addEventListener("keydown", (e) => {
            if (e.key === "Enter") {
                e.preventDefault();
                run();
            }
        });
    }
    if (prevBtn)
        prevBtn.addEventListener("click", () => {
            if (page > 1) {
                page--;
                search();
            }
        });
    if (nextBtn)
        nextBtn.addEventListener("click", () => {
            if (page < lastPage) {
                page++;
                search();
            }
        });

    sharedPickerState = { modal, open };
    return sharedPickerState;
}


function autoScanDeclarative() {
    if (typeof document === "undefined") return;

    const SELECTOR = "[data-upload]:not([data-upload-bound])";

    /** 绑一个（已绑的由 bindUpload 里的 uploadBound 早退）。 */
    const init = (rootEl) => {
        try {
            bindUpload(rootEl);
        } catch (e) {
            console.error("[upload.js]", e);
        }
    };

    const scan = () => {
        document.querySelectorAll(SELECTOR).forEach(init);
    };

    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", scan);
    } else {
        scan();
    }

    if (typeof MutationObserver !== "undefined") {
        /* ⚠️ 只扫**新增的子树** —— 原先「任意 DOM 变更 → 全文档 querySelectorAll」会被自己的渲染 /
           select portal / Tabulator 建表反复触发（上传进行中每个 progress tick 还额外触发两次）。 */
        const mo = new MutationObserver((mutations) => {
            for (const m of mutations) {
                for (const n of m.addedNodes) {
                    if (n.nodeType !== 1) continue;
                    if (n.matches?.(SELECTOR)) init(n);
                    else n.querySelectorAll?.(SELECTOR).forEach(init);
                }
            }
        });
        mo.observe(document.documentElement, { childList: true, subtree: true });
    }
}


export function createUploader(opts = {}) {
    const cfg = {
        paramName: opts.paramName || opts.fieldName || PARAM_NAME,
        accept: opts.accept || "*/*",
        maxSize: opts.maxSize || 5 * 1024 * 1024,
        multiple: opts.multiple ?? false,
        maxFiles: opts.maxFiles ?? 10,
        scope: opts.scope || "default",
        // 落盘标志令牌（local / private）—— 由服务端渲染时加密生成并传入
        policy: opts.policy || "",
        // 直传端点（`{params, complete, abort}`）—— 服务端渲染时按「站点是否开了直传」给出
        direct: opts.direct && opts.direct.params ? opts.direct : null,
        // 分片端点（`{init, part, complete, abort, chunk_size}`）—— 服务端渲染时按「站点是否开了分片」给出
        chunk: opts.chunk && opts.chunk.init ? opts.chunk : null,
        // 前端缩放 / 压缩参数（随文件一起发给服务端 → 落进 sys_attachment.params）
        params: opts.params && typeof opts.params === "object" ? opts.params : {},
    };

    /** 上传一个文件 → data 段（直传 → 分片 → 一次性中转）。 */
    const send = (file, callers) =>
        sendUpload(file, {
            endpoint: callers.endpoint || "/upload",
            direct: cfg.direct,
            chunk: cfg.chunk,
            scope: cfg.scope,
            policy: cfg.policy,
            accept: cfg.accept,
            params: cfg.params,
            onProgress: (p) => callers.onProgress && callers.onProgress(p, file),
        });

    /**
     * 弹文件选择 → 上传 → 回调（无 DOM 残留）。
     * ⚠️ paramName 固定为 'file'（服务端约定）—— 传别的名字服务端收不到。
     */
    function pickAndUpload(callers = {}) {
        const input = document.createElement("input");
        input.type = "file";
        input.style.cssText = "position:fixed;left:-9999px;top:0;width:1px;height:1px;opacity:0;";
        if (cfg.multiple) input.multiple = true;
        if (cfg.accept && cfg.accept !== "*/*") input.accept = cfg.accept;
        document.body.appendChild(input);

        const cleanup = () => {
            if (document.body.contains(input)) document.body.removeChild(input);
        };

        input.addEventListener("change", () => {
            const file = input.files && input.files[0];
            if (!file) {
                cleanup();
                return;
            }
            if (file.size > cfg.maxSize) {
                cleanup();
                callers.onError &&
                    callers.onError(
                        new Error(
                            __("common.ui.file_exceeds_text_size_limit", humanSize(cfg.maxSize))
                        ),
                        file
                    );
                return;
            }
            send(file, callers)
                .then((data) => {
                    cleanup();
                    callers.onSuccess && callers.onSuccess({ ok: true, data, file });
                })
                .catch((e) => {
                    cleanup();
                    callers.onError && callers.onError(e, file);
                });
        });

        input.click();
    }

    return { config: cfg, pickAndUpload };
}


autoScanDeclarative();

/**
 * 组件 API（默认导出）—— 组件**不挂 window**：mod 由框架 import(绝对URL) 动态加载（另一套模块图，import 不到框架 lib）⇒ 统一由 Admin.libs.* / Web.libs.* 注入。
 */
export const upload = {
    createUploader,
};

export default upload;
