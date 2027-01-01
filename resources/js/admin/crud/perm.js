/*!
 * admin/crud/perm.js —— 后台按钮级权限控制；⚠️ 规则不存在 → 放行（fail-open）：规则刚改完还没同步时库里查不到，后端此时放行、前端也必须放行，否则「按钮没了、后端却允许」→ 用户既点不到也改不了。
 */

/** CRUD 按钮名 → 本页动作（view / create / update / delete）。 */
const CRUD_ACTION_PERM = {
    add: "create",
    create: "create",
    edit: "update",
    update: "update",
    del: "delete",
    delete: "delete",
    "bulk-del": "delete",
    "bulk-delete": "delete",
    "bulk-update": "bulk",
    // 「批量修改」弹窗入口（框架注入到「批量」下拉里）—— 与下拉里的 bulk-update 同一条规则
    "bulk-edit": "bulk",
    sort: "update",
    // ⚠️ 拖动手柄 → sort 这条独立规则（<模块>.sort）—— 服务端 sort 端点按路由名推导规则，前端按同一条判；按 update 判会出现「有 update 没 sort」的角色拖下去吃 403。
    drag: "sort",
    download: "view",
    export: "view",
};

/**
 * 由服务端注入的载荷构造权限对象。
 * @param {object|null} payload  window.__config.perms
 */
export const createPerm = (payload) => {
    const p = payload && typeof payload === "object" ? payload : {};
    const isSuper = !!p.super;
    const granted = Array.isArray(p.granted) ? p.granted : [];
    const enabled = Array.isArray(p.enabled) ? p.enabled : [];
    const actions = p.actions && typeof p.actions === "object" ? p.actions : {};

    const perm = {
        super: isSuper,
        granted,
        enabled,
        actions,

        /** 是否持有某条规则（规则不存在 → 放行，与后端 fail-open 一致）。 */
        can(rule) {
            if (isSuper) return true;
            if (!rule) return true;
            if (enabled.indexOf(rule) === -1) return true; // 规则还没同步 → 后端也放行
            return granted.indexOf(rule) !== -1;
        },

        /** 是否持有本页某个动作的权限（view / create / update / delete）。 */
        canAction(action) {
            const rule = actions[action];
            if (!rule) return true;
            return perm.can(rule);
        },

        /** CRUD 按钮名 → 权限动作名（不在表里 → 不限权限）。 */
        actionOfButton(name) {
            return CRUD_ACTION_PERM[name] || "";
        },
    };

    return perm;
};

/**
 * ⚠️ 按权限把没权限的按钮从 DOM 里**摘掉**（不是加隐藏类）：按「按钮是否存在」判断的逻辑（如 crud-table 的 needRowSelect() 判 bulk- 按钮决定多选列）只认 DOM。
 * @param {object} perm  createPerm() 的返回值
 * @param {Document} doc
 * @param {{crud?: boolean}} [opts]  `crud: false` = 只处理 `data-perm`（显式规则）
 */
export const applyPerms = (perm, doc = document, opts = {}) => {
    if (!perm || typeof doc?.querySelectorAll !== "function") return;
    const withCrud = opts.crud !== false;

    // ① 显式声明规则：<button data-perm="admin.marketplace.install">
    doc.querySelectorAll("[data-perm]").forEach((el) => {
        const rule = el.getAttribute("data-perm") || "";
        if (rule && !perm.can(rule)) el.remove();
    });

    if (!withCrud) return;

    // ② CRUD 动作：<button data-crud-action="add"> → 本页的 create / update / delete 规则
    doc.querySelectorAll("[data-crud-action]").forEach((el) => {
        const action = perm.actionOfButton(el.getAttribute("data-crud-action") || "");
        if (!action) return;
        if (!perm.canAction(action)) el.remove();
    });
};

export default { createPerm, applyPerms };
