/*!
 * export.js — 后台列表页导出（**纯前端**，不依赖后端导出接口）
 * ⚠️ **导出范围 = 当前已加载的行**（Tabulator downloadRowRange 默认 'active'）：远程分页的列表页导出的是「当前页」，不是全量；要全量导出只能另开后端导出接口。
 */
import { createVendorLoader } from "../../shared/core/vendor-loader.js";
import { assetUrl } from "../../shared/core/url.js";
import { __ } from "../../shared/core/i18n.js";
import { escapeHtml, iconOnlyButton } from "../../shared/core/util.js";
import { attachFloating } from "./floating.js";


const pad2 = (n) => String(n).padStart(2, "0");


/** 支持的导出格式。key 即 Tabulator downloader / 本模块的格式名，ext 即文件扩展名。 */
const EXPORT_FORMATS = [
    { key: "xlsx", ext: "xlsx", label: "Excel(xlsx)" },
    { key: "xls", ext: "xls", label: "Excel(xls)" },
    { key: "csv", ext: "csv", label: "CSV" },
    { key: "json", ext: "json", label: "JSON" },
    { key: "html", ext: "html", label: "HTML" },
    { key: "pdf", ext: "pdf", label: "PDF" },
];



const SHEETJS_SRC = "/static/ext/xlsx/xlsx.core.min.js";
const loader = createVendorLoader("export.js", {});
let _sheetJsPromise = null;

/** 懒加载 SheetJS（core build：只有写能力，够用且体积小一半）。 */
function ensureSheetJs() {
    if (typeof window !== "undefined" && window.XLSX) return Promise.resolve(window.XLSX);
    if (_sheetJsPromise) return _sheetJsPromise;
    _sheetJsPromise = loader
        .ensureScript("XLSX", SHEETJS_SRC)
        .then(() => {
            if (!window.XLSX)
                throw new Error(
                    __("admin.ui.window_xlsx_unavailable_sheetjs_loaded")
                );
            return window.XLSX;
        })
        .catch((err) => {
            _sheetJsPromise = null;
            throw err;
        }); // 失败允许重试
    return _sheetJsPromise;
}

/** SheetJS 是否已就绪（用来决定要不要提示「正在准备组件」）。 */
const isSheetJsReady = () => !!(typeof window !== "undefined" && window.XLSX);


/** 时间戳段：20261118-112233（文件名里用）。 */
function fileStamp(d = new Date()) {
    return (
        `${d.getFullYear()}${pad2(d.getMonth() + 1)}${pad2(d.getDate())}` +
        `-${pad2(d.getHours())}${pad2(d.getMinutes())}${pad2(d.getSeconds())}`
    );
}

/**
 * 文件名 = `<前缀>-<时间戳>.<扩展名>`
 * ⚠️ 前缀可省 → 默认 export（不写 filePrefix 也能导）；⚠️ 时间戳总是带上 —— 连着导两次不会互相覆盖（扩展名跟所选格式走）。
 */
function buildFilename(prefix, ext) {
    const p = String(prefix || "").trim();
    return `${p || "export"}-${fileStamp()}.${ext}`;
}

/** 从 'roles.csv' 取出基名 'roles'（没有扩展名时原样返回）。 */
export function exportBaseName(filename) {
    if (!filename) return "";
    const m = String(filename).match(/^(.*)\.[A-Za-z0-9]+$/);
    return m ? m[1] : String(filename);
}

/**
 * 按钮上的**文件名前缀** —— `data-crud-export-file-prefix`（它就是前缀，原样用）。
 */
function exportPrefixOf(btn) {
    return String(btn.dataset.crudExportFilePrefix ?? "").trim();
}


/*
 * ⚠️ Tabulator 的导出清单取的是「列的原始值」（column.getFieldValue → row[field]），不是 formatter 渲染出来的 HTML → 要导「界面上看到的那个值」（状态 → 「正常」而不是 1）得显式声明 exportValue（列配置里三种：export:false 不进导出 / exportValue:"字段" 导另一个字段 / exportValue:fn 自定义）
 * ⚠️ exportValue 不挂列定义 —— Tabulator 会把「不认识的列选项」当错误打印（Invalid column definition option: exportValue）→ 改成按字段名收集，收集结果每张表一份，导出那一刻再取；⚠️ 对象 / 数组的值不会原样导出（downloader 一律 JSON.stringify）→ 框架兜底见 toPlainText，精确文案仍应显式声明 exportValue
 */

/**
 * 取某一列的导出值 —— 优先级：① 列自己声明的（表初始化时收集的）② 该列 formatter 自带的（formatter.exportValue）
 * ⚠️ formatter 是 Tabulator 认识的列选项 → 挂在它身上不会触发「非法列选项」警告。
 * @param {object} col        Tabulator 的列对象
 * @param {Object<string, Function|string>} [exportValues] 该表收集到的导出值（字段名 → 值）
 */
function resolveExportValue(col, exportValues) {
    const field = typeof col?.getField === "function" ? col.getField() : "";
    if (field && exportValues && exportValues[field] !== undefined) return exportValues[field];
    const fromFormatter = col?.definition?.formatter?.exportValue;
    return typeof fromFormatter === "function" ? fromFormatter : undefined;
}

/** 对象取值时优先挑的「名字」键（按序取第一个非空）—— 对象列的兜底口径。 */
const LABEL_KEYS = ["name", "title", "label", "text", "alias", "value"];

/** 对象 → 纯文本（挑名字键；挑不到给空串）。⚠️ 兜底口径 —— 精确文案仍应声明 exportValue。 */
function objectToText(obj) {
    for (const key of LABEL_KEYS) {
        const v = obj?.[key];
        if (v === null || v === undefined || v === "") continue;
        const s = toPlainText(v);
        if (s !== "") return s;
    }
    return "";
}

/** HTML → 纯文本（导出的值一律过这里）。 */
function toPlainText(value) {
    if (value === null || value === undefined) return "";
    /* 数组 → 逐项转纯文本后用「、」连接 */
    if (Array.isArray(value)) {
        return value
            .map((v) => toPlainText(v))
            .filter((v) => v !== "")
            .join("、");
    }
    /* 对象 → 挑名字键（不挑则空串）—— 绝不原样交回：downloader 会 JSON.stringify → 单元格里出 JSON 文本 */
    if (typeof value === "object") return objectToText(value);
    /* 非字符串（数字 / 布尔）原样交回 —— Tabulator 自己的 downloader 会格式化 */
    if (typeof value !== "string") return value;
    return value
        .replace(/<\/?[a-zA-Z][^>]*>/g, "") /* 去标签（只去像标签的，避免误伤 "a < b"） */
        .replace(/&nbsp;/g, " ")
        .replace(/&lt;/g, "<")
        .replace(/&gt;/g, ">")
        .replace(/&quot;/g, '"')
        .replace(/&#39;/g, "'")
        .replace(/&amp;/g, "&") /* &amp; 必须最后解（先解会把 &amp;lt; 变成 <） */
        .trim();
}

/** 取 'a.b' 路径的值。 */
function readPath(row, path) {
    return String(path)
        .split(".")
        .reduce((o, k) => (o == null ? o : o[k]), row);
}

/** 对象列没声明 exportValue → 兜底会猜名字键 → 每个字段只提醒一次（别刷屏）。 */
const _warnedObjectColumns = new Set();
function warnUndeclaredObjectColumn(field) {
    if (!field || _warnedObjectColumns.has(field)) return;
    _warnedObjectColumns.add(field);
    console.warn(
        `[export] 列「${field}」的值是对象/数组，已按纯文本兜底导出 —— 建议给该列声明 exportValue`
    );
}

/**
 * 下载那一刻临时接管列的取值 —— 下载完立刻还原。
 * ⚠️ 窗口要尽量短：列的取值同时也是单元格的初值，窗口里若发生重绘，表格会短暂显示成纯文本值。
 *
 * @param {object} t    Tabulator 实例
 * @param {Function} fn 要执行的动作（同步）
 * @param {Object<string, Function|string>} [exportValues] 该表收集到的导出值（字段名 → 值）
 */
function withExportValues(t, fn, exportValues) {
    const cols = t?.columnManager?.columns || [];
    const restores = [];
    for (const col of cols) {
        const exp = resolveExportValue(col, exportValues);
        const field = typeof col?.getField === "function" ? col.getField() : "";
        const orig = col.getFieldValue;
        if (typeof orig !== "function") continue;
        col.getFieldValue = function (row) {
            const raw = orig.call(this, row);
            try {
                if (typeof exp === "function") return toPlainText(exp(row, raw, this));
                if (typeof exp === "string") {
                    const v = readPath(row, exp);
                    return toPlainText(v === undefined || v === null ? raw : v);
                }
                /* 对象 / 数组且没声明 exportValue → 走纯文本兜底并提醒（否则单元格里是 JSON 文本） */
                if (raw !== null && typeof raw === "object") warnUndeclaredObjectColumn(field);
                return toPlainText(raw);
            } catch (err) {
                console.error("[export] exportValue 执行失败", err);
                return toPlainText(raw);
            }
        };
        restores.push(() => {
            col.getFieldValue = orig;
        });
    }
    try {
        return fn();
    } finally {
        restores.forEach((r) => r());
    }
}


/**
 * 导出一批不在当前表里的行（跨页的「全部匹配行」）。
 * ⚠️ Tabulator 的导出行范围只能取「表里已有的行」（rowLookup → findRow 找不到外来行）→ 这里另起一个离屏表（同一套列定义），导完即销毁 —— 界面上的表不受影响。
 *
 * @param {Array<object>} rows  行数据（普通对象）
 * @param {string} format xlsx | xls | csv | json | html | pdf
 * @param {object} [opts] { columns（列定义）, prefix, title, exportValues }
 * @returns {Promise<string>} 实际使用的文件名
 */
export async function exportRows(rows, format, opts = {}) {
    const Tabulator = window.Tabulator;
    if (!Tabulator) {
        throw new Error(__("admin.ui.current_table_support_export"));
    }

    const host = document.createElement("div");
    /* ⚠️ 必须挂在 body 上（有尺寸）—— 离屏但不能 display:none（Tabulator 要量宽高）。 */
    host.style.cssText = "position:fixed;left:-10000px;top:0;width:1280px;height:240px;opacity:0;pointer-events:none;";
    document.body.appendChild(host);

    let instance = null;
    try {
        instance = new Tabulator(host, {
            columns: opts.columns || [],
            data: Array.isArray(rows) ? rows : [],
            layout: "fitData",
            headerSort: false,
            // ⚠️ 离屏表只用来出文件 → 交互全关，避免白跑一堆渲染
            selectable: false,
            editable: false,
        });

        await new Promise((resolve) => instance.on("tableBuilt", resolve));

        return await exportTable({ instance }, format, opts);
    } finally {
        try {
            instance?.destroy();
        } catch (_) {
            /* ignore */
        }
        host.remove();
    }
}

/**
 * @param {object} table  crud-table 的 publicCtl（要能拿到 .instance = Tabulator 实例）
 * @param {string} format xlsx | xls | csv | json | html | pdf
 * @param {object} [opts] { prefix（文件名前缀，可省）, title, exportValues（该表收集到的导出值）, rowRange（'active' 默认 / 'selected'） }
 * @returns {Promise<string>} 实际使用的文件名
 */
export async function exportTable(table, format, opts = {}) {
    const t = table?.instance;
    if (!t || typeof t.download !== "function") {
        throw new Error(__("admin.ui.current_table_support_export"));
    }

    const spec = EXPORT_FORMATS.find((f) => f.key === format) || EXPORT_FORMATS[0];
    /* ⚠️ 文件名 = `<前缀>-<时间戳>.<扩展名>` —— 扩展名跟格式走，前缀可省（默认 export） */
    const filename = buildFilename(opts.prefix, spec.ext);
    /* ⚠️ 导出行范围 —— 'active'（默认，当前页）/ 'selected'（勾选的那些行）。
       Tabulator 的 `download(type, filename, options, rowRange)` 第 4 位就是行范围。 */
    const range = opts.rowRange || undefined;

    switch (spec.key) {
        case "csv":
            /* ⚠️ bom:true —— Tabulator 默认**不加** BOM → Excel 打开 UTF-8 的中文全是乱码。
               加了 BOM，Excel / WPS 才会按 UTF-8 解析。 */
            withExportValues(t, () => t.download("csv", filename, { bom: true }, range), opts.exportValues);
            break;

        case "xlsx":
            await prepareSheetJs();
            withExportValues(t, () => t.download("xlsx", filename, { sheetName: "Sheet1" }, range), opts.exportValues);
            break;

        case "xls":
            await prepareSheetJs();
            /*
             * bookType 'biff8' = Excel 97-2003 二进制（OLE2 复合文档）→ 同一份导出清单写成 .xls，不用另写一套导出逻辑。
             */
            withExportValues(
                t,
                () =>
                    t.download("xlsx", filename, {
                        sheetName: "Sheet1",
                        writeOptions: { bookType: "biff8", bookSST: true },
                    }, range),
                opts.exportValues
            );
            break;

        case "json":
            /* Tabulator 内置 json downloader：列名取列标题（titleDownload），没标题回退字段名；
               值是对象时原样序列化。零依赖。 */
            withExportValues(t, () => t.download("json", filename, {}, range), opts.exportValues);
            break;

        case "html":
            /*
 * Tabulator 内置 html downloader：把导出清单渲染成一张 HTML 表格。
 * ⚠️ 必须关掉 formatCells —— html 这一路走的是「表格渲染器」，它会用 formatter 重新渲染一遍单元格 → 单元格里是 HTML 片段，不是纯文本；关掉后它用导出清单里的值（= 我们的 exportValue 结果）→ 六种格式口径一致
 */
            withExportValues(
                t,
                () => {
                    /* ⚠️ `setOption` **不是** Tabulator 注册的表函数（只有类方法）→ 直接改 table.options */
                    const prev = t.options?.downloadConfig;
                    if (t.options) t.options.downloadConfig = { ...(prev || {}), formatCells: false };
                    try {
                        t.download("html", filename, {}, range);
                    } finally {
                        if (t.options) t.options.downloadConfig = prev || {};
                    }
                },
                opts.exportValues
            );
            break;

        case "pdf":
            await exportPdf(t, filename, opts);
            break;
    }

    return filename;
}

/** 首次用 Excel 格式时给个提示（437KB 的 SheetJS 首次要下载）。 */
async function prepareSheetJs() {
    if (isSheetJsReady()) return;
    window.Admin?.notify?.info?.(
        __("admin.ui.preparing_excel_component_only_first_time")
    );
    await ensureSheetJs();
}


const JSDPDF_SRC = "/static/ext/jspdf/jspdf.umd.min.js";
const AUTOTABLE_SRC = "/static/ext/jspdf/jspdf.plugin.autotable.min.js";
const CJK_FONT_SRC = "/static/font/NotoSansSC-subset.ttf";
const CJK_FONT_FILE = "NotoSansSC-subset.ttf"; /* jsPDF VFS 里的文件名 */
const CJK_FONT_NAME = "NotoSansSC"; /* jsPDF 字体族名 */

let _pdfDepsPromise = null;
let _cjkFontBinary = null;

/** 懒加载 jsPDF + jspdf-autotable（串行：autoTable 依赖 jsPDF 先就位）。 */
function ensurePdfDeps() {
    if (_pdfDepsPromise) return _pdfDepsPromise;
    _pdfDepsPromise = (async () => {
        await loader.ensureScript("jspdf", JSDPDF_SRC);
        /* ⚠️ globalKey 用一个不存在的名字 —— autoTable 插件不挂自己的全局，
           只是往 window.jspdf 上注册 API.autoTable；loader 自己的 state 缓存负责去重。 */
        await loader.ensureScript("__jspdfAutoTable", AUTOTABLE_SRC);
        const jsPDF = window.jspdf?.jsPDF;
        if (!jsPDF)
            throw new Error(
                __("admin.ui.window_jspdf_jspdf_unavailable_jspdf")
            );
        if (typeof jsPDF.API?.autoTable !== "function") {
            throw new Error(
                __("admin.ui.jspdf_autotable_registered_window_jspdf")
            );
        }
        return window.jspdf;
    })().catch((err) => {
        _pdfDepsPromise = null;
        throw err;
    }); // 失败允许重试
    return _pdfDepsPromise;
}

/** 懒加载中文字库 → **binary string**（每个字符 = 一个字节，jsPDF 的 VFS 认这个格式）。 */
async function ensureCjkFontBinary() {
    if (_cjkFontBinary) return _cjkFontBinary;
    const res = await fetch(assetUrl(CJK_FONT_SRC));
    if (!res.ok) throw new Error(__("admin.ui.chinese_font_loading_failed_http_count", res.status));
    const bytes = new Uint8Array(await res.arrayBuffer());
    /* ⚠️ 分块转字符串：2.2MB 一次性 apply 会爆调用栈 */
    let bin = "";
    const CHUNK = 0x8000;
    for (let i = 0; i < bytes.length; i += CHUNK) {
        bin += String.fromCharCode.apply(null, bytes.subarray(i, i + CHUNK));
    }
    _cjkFontBinary = bin;
    return bin;
}

/** 首次用 PDF 格式时给个提示（jsPDF 366KB + autoTable 39KB + 字库 2.2MB，首次要下载）。 */
async function preparePdfDeps() {
    if (window.jspdf?.jsPDF && _cjkFontBinary) return;
    window.Admin?.notify?.info?.(
        __("admin.ui.preparing_pdf_component_only_first_time")
    );
    const [, fontBin] = await Promise.all([ensurePdfDeps(), ensureCjkFontBinary()]);
    return fontBin;
}

/** 把中文字体挂进 jsPDF 文档（VFS → addFont）。 */
function attachCjkFont(doc, fontBin) {
    doc.addFileToVFS(CJK_FONT_FILE, fontBin);
    /* 第 4 个参数 'Identity-H' = Unicode 编码（jsPDF 的 encodingOptions 之一） */
    doc.addFont(CJK_FONT_FILE, CJK_FONT_NAME, "normal", "Identity-H");
    doc.setFont(CJK_FONT_NAME);
}

/** PDF 导出 —— 走 Tabulator 内置的 pdf downloader（真正的 .pdf 文件，不是打印预览）。 */
async function exportPdf(t, filename, opts = {}) {
    const fontBin = await preparePdfDeps();
    const title = opts.title || opts.prefix || "Export";
    const stamp = (() => {
        const d = new Date();
        return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())} ${pad2(d.getHours())}:${pad2(d.getMinutes())}`;
    })();

    withExportValues(
        t,
        () =>
            t.download("pdf", filename, {
            /* jsPDF 构造参数 —— 表格列多，横向 A4 */
            jsPDF: { unit: "pt", format: "a4", orientation: "landscape", compress: true },
            /* autoTable 配置（Tabulator 会把 head/body 注进来） */
            autoTable: (doc) => {
                attachCjkFont(doc, fontBin);
                return {
                    startY: 40,
                    margin: { left: 24, right: 24, top: 36, bottom: 28 },
                    styles: {
                        font: CJK_FONT_NAME /* ⚠️ 必须显式指定 —— autoTable 默认 helvetica */,
                        fontSize: 9,
                        cellPadding: 4,
                        lineColor: [203, 213, 225],
                        lineWidth: 0.5,
                        overflow: "linebreak" /* 长文本换行，不撑破页面 */,
                        halign: "left",
                        valign: "middle",
                    },
                    headStyles: { fillColor: [241, 245, 249], textColor: [15, 23, 42], fontStyle: "bold" },
                    alternateRowStyles: { fillColor: [248, 250, 252] },
                    /* 页眉 + 页脚 */
                    didDrawPage: (data) => {
                        const doc2 = data.doc;
                        const pageH = doc2.internal.pageSize.getHeight();
                        const pageW = doc2.internal.pageSize.getWidth();
                        doc2.setFont(CJK_FONT_NAME);
                        if (data.pageNumber === 1) {
                            doc2.setFontSize(12);
                            doc2.setTextColor(15, 23, 42);
                            doc2.text(`${title} · ${stamp}`, 24, 20);
                        }
                        doc2.setFontSize(8);
                        doc2.setTextColor(148, 163, 184);
                        doc2.text(`${data.pageNumber} / ${data.pageCount}`, pageW - 24, pageH - 14, {
                            align: "right",
                        });
                    },
                };
            },
            /* autoTable 画完之后 —— 只设文档属性（不能再改字体，那时已经画完了） */
            documentProcessing: (doc) => {
                try {
                    doc.setProperties({ title, subject: stamp, creator: "LinkAdmin" });
                } catch (_) {
                    /* ignore */
                }
            },
            }, opts.rowRange || undefined),
        opts.exportValues
    );
}

/*
 * ─────────── 把 <button data-crud-action="export"> 升级成「格式下拉」 ───────────
 * Why 运行时升级而不是改 10 个 blade：导出按钮散在框架 5 个 + 插件 5 个列表页里，而「支持哪几种格式」是**框架级**能力 —— 升级一次全站都拿到。
 */

const CHEVRON_SVG =
    '<svg class="size-3 shrink-0" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5"/></svg>';

/** 当前打开的下拉（全局只允许一个）。 */
let _openMenu = null;

function closeOpenMenu() {
    if (!_openMenu) return;
    _openMenu.menu.classList.add("hidden");
    _openMenu.btn.setAttribute("aria-expanded", "false");
    _openMenu.floating?.detach?.();
    _openMenu = null;
}

/**
 * 把导出按钮升级成格式下拉。
 * @param {HTMLButtonElement} btn
 */
function enhanceExportButton(btn) {
    if (!btn) return;

    /* 文件名前缀（data-crud-export-file-prefix） */
    const prefix = exportPrefixOf(btn);

    /* ① 按钮改成「下拉触发器」—— 去掉 data-crud-action，否则点它会直接导一次
       （顺带：升级过的按钮不再匹配 `[data-crud-action="export"]`，不会被重复升级） */
    btn.removeAttribute("data-crud-action");
    btn.removeAttribute("data-crud-export-format");
    btn.setAttribute("aria-haspopup", "true");
    btn.setAttribute("aria-expanded", "false");

    /* ② 按钮改成「只留图标」—— 下载图标 + 下拉箭头，文案挪到 title / aria-label。
       ⚠️ 图标间距由按钮自身的 gap 负责 → 图标上的 mr-1 / ml-1 一并摘掉（iconOnlyButton）。 */
    iconOnlyButton(btn, __("admin.ui.export"));
    btn.insertAdjacentHTML("beforeend", CHEVRON_SVG);

    /* ③ 外层 relative 容器 —— 菜单的绝对定位靠它。
    ⚠️ 把按钮的左右外边距工具类挪到容器上：容器才是 flex 里的那一个 item，按钮自己身上的外边距推不动容器。 */
    const wrap = document.createElement("div");
    wrap.className = "relative";
    /* ⚠️ 给容器打标记 —— 工具栏的按钮顺序靠 CSS 的 order 排（批量 → 新增 → 导出），
       升级后原始按钮上的 data-crud-action 已被摘掉，只剩容器能定位。 */
    wrap.dataset.crudExportWrap = "1";
    const moved = [];
    btn.classList.forEach((c) => {
        if (/^(ml|mr)-/.test(c)) moved.push(c);
    });
    moved.forEach((c) => {
        btn.classList.remove(c);
        wrap.classList.add(c);
    });
    btn.parentNode?.insertBefore(wrap, btn);
    wrap.appendChild(btn);

    /* ④ 菜单 —— 每一项仍带 data-crud-action="export" → 走 crud-table 的全局委托
       ⚠️ 菜单挂到 body 下（fixed 定位）—— 工具栏在 .la-panel 里且它是 overflow:hidden → 就地 absolute 的菜单超出面板高度就被裁掉。见 admin/crud/floating.js。 */
    const menu = document.createElement("div");
    menu.className = "hidden fixed z-50 w-32 rounded-md border border-line bg-surface p-1 shadow-card-lg";
    menu.setAttribute("role", "menu");
    /* ⚠️ 标记「这是本模块生成的菜单」—— 重复 init 时用它把菜单项排除在升级范围外 */
    menu.dataset.crudExportMenu = "1";
    /* ⚠️ **按钮可以只给一部分格式**（`data-crud-export-formats="csv,xlsx"`）——
       没写就是六种全给。表配置驱动的导出按钮按需声明。 */
    const wanted = String(btn.dataset.crudExportFormats || "")
        .split(",")
        .map((s) => s.trim())
        .filter(Boolean);
    const formats = wanted.length ? EXPORT_FORMATS.filter((f) => wanted.includes(f.key)) : EXPORT_FORMATS;
    formats.forEach((f) => {
        const item = document.createElement("button");
        item.type = "button";
        item.setAttribute("role", "menuitem");
        item.className = "block w-full rounded-md px-2.5 py-2 text-left transition hover:bg-surface-2";
        item.dataset.crudAction = "export";
        item.dataset.crudExportFormat = f.key;
        if (prefix) item.dataset.crudExportPrefix = prefix;
        /* 菜单项只有格式名一行 —— 不加任何说明文字 */
        item.innerHTML = `<span class="block text-sm font-medium text-fg">${escapeHtml(f.label)}</span>`;
        menu.appendChild(item);
    });
    wrap.appendChild(menu);
    /* 挪到 body 下 → 不再被 .la-panel 的 overflow:hidden 裁掉 */
    const floating = attachFloating(menu, btn, { align: "right" });

    /* ⑤ 开合交互 —— 自己实现（不接 preline）：运行时注入的 DOM preline 不会 autoInit，
       而 preline 的下拉还要额外引 floating-ui；这里只要一个显隐开关。 */
    btn.addEventListener("click", () => {
        const willOpen = menu.classList.contains("hidden");
        closeOpenMenu();
        if (willOpen) {
            menu.classList.remove("hidden");
            btn.setAttribute("aria-expanded", "true");
            floating.place();
            _openMenu = { menu, btn, wrap, floating };
        }
    });

    /* 点菜单项 → 先收起下拉（事件在冒泡到 document 的 crud 委托之前触发） */
    menu.addEventListener("click", (e) => {
        if (e.target.closest("[data-crud-action]")) closeOpenMenu();
    });
}

/** 扫描并升级页面里所有导出按钮。 */
export function enhanceExportButtons(root = document) {
    if (!root || typeof root.querySelectorAll !== "function") return;
    root.querySelectorAll('[data-crud-action="export"]').forEach((btn) => {
        /*
         * ⚠️ **只升级「原始按钮」** —— 格式下拉的菜单项自己也是 data-crud-action="export"，
         *    判据：位于本模块生成的菜单内 → 跳过（升级过的按钮已被摘掉 data-crud-action，不会再匹配到）。
         */
        if (btn.closest("[data-crud-export-menu]")) return;
        enhanceExportButton(btn);
    });
}

/* 点空白处 / Esc 收起下拉（模块只求值一次 → 监听只挂一次）。
⚠️ 判「点在浮层外」要用 composedPath —— 菜单挂在 body 下，contains(e.target) 在 DOM 被改过之后会误判 → 下拉被无辜关掉。 */
if (typeof document !== "undefined") {
    document.addEventListener("click", (e) => {
        if (!_openMenu) return;
        const path = e.composedPath ? e.composedPath() : [e.target];
        if (path.includes(_openMenu.menu) || path.includes(_openMenu.btn)) return;
        closeOpenMenu();
    });
    document.addEventListener("keydown", (e) => {
        if (e.key === "Escape") closeOpenMenu();
    });
}
