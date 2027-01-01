/*!
 * admin/crud/table-context.js —— 当前表格的运行时上下文（模块级，不挂 window）
 */

let _current = null;

/**
 * 登记当前表格的上下文（crud-table 建表时调）。
 * @param {{multiUrl?: string, keyword?: () => string}} ctx
 */
export function setTableContext(ctx) {
    _current = ctx || null;
}

/** 当前表格的批量更新端点（`toggle()` 列用）。 */
export function currentMultiUrl() {
    return _current?.multiUrl || null;
}

/** 当前表格的搜索关键词（`search()` 列用）。 */
export function currentSearchKeyword() {
    try {
        return String(_current?.keyword?.() || "");
    } catch (e) {
        return "";
    }
}
