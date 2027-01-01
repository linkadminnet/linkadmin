/*!
 * autocomplete.js — linkadmin 自动完成（preline 5 HSComboBox 的值回填胶水）
 * ⚠️ combobox 选中时只改 input.value（键盘回车连 click 都不派发）→ 两条路兜底：select.hs.combobox 事件 + 点候选项读 data-autocomplete-item。
 */

/** 取选中行的值：静态候选的 stored-data 是 {value,label}；远端候选是原始行 JSON（字段名由 data-autocomplete-value-field 指定）。 */
function valueFromPayload(box, payload) {
    if (!payload || typeof payload !== "object") return null;
    const field = box.dataset.laAutocompleteValueField || "value";
    const value = payload[field];
    return value === undefined || value === null ? null : String(value);
}

/** 按显示名找候选项。 */
function findItemByLabel(box, label) {
    const items = box.querySelectorAll("[data-autocomplete-item]");
    for (const item of items) {
        const span = item.querySelector("[data-hs-combo-box-search-text]");
        if (span && span.getAttribute("data-hs-combo-box-search-text") === label) return item;
    }
    return null;
}

/** 绑定单个自动完成框（幂等）。 */
export function bind(box) {
    if (!box || box.dataset.laAutocompleteBound === "1") return;
    const input = box.querySelector("[data-autocomplete-input]");
    const hidden = box.querySelector("[data-autocomplete-value]");
    if (!input || !hidden) return;

    box.dataset.laAutocompleteBound = "1";

    const setValue = (value) => {
        hidden.value = value === null || value === undefined ? "" : String(value);
    };

    // 主路径：preline 选中（点击 / 键盘回车）→ select.hs.combobox（detail.payload = 选中行）
    box.addEventListener("select.hs.combobox", (e) => {
        const value = valueFromPayload(box, e.detail && e.detail.payload);
        if (value !== null) setValue(value);
    });

    // 兜底：点候选项 → 值就是它身上的 data-autocomplete-item
    box.addEventListener("click", (e) => {
        const item = e.target.closest("[data-autocomplete-item]");
        if (!item) return;
        setValue(item.getAttribute("data-autocomplete-item"));
    });

    // 兜底：文本与某个候选的显示名完全一致 → 取它的值（键盘选中 / 手输全名）
    const syncByLabel = () => {
        const label = input.value.trim();
        if (label === "") {
            setValue("");
            return;
        }
        const item = findItemByLabel(box, label);
        setValue(item ? item.getAttribute("data-autocomplete-item") : "");
    };
    input.addEventListener("change", syncByLabel);
    input.addEventListener("blur", syncByLabel);
}

/** 扫描页面上的自动完成框并绑定。 */
export function bindAll(root = document) {
    (root || document).querySelectorAll("[data-autocomplete]").forEach(bind);
}

if (typeof document !== "undefined") {
    if (document.readyState === "loading") {
        document.addEventListener("DOMContentLoaded", () => bindAll());
    } else {
        bindAll();
    }
}

/**
 * 组件 API（默认导出）—— 组件不挂 window：mod 由框架 import(绝对URL) 动态加载（另一套模块图，import 不到框架 lib）⇒ 统一由 Admin.libs.* / Web.libs.* 注入。
 */
const autocomplete = { bind, bindAll };

export default autocomplete;
