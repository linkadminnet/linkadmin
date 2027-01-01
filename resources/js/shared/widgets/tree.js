/*!
 * tree.js — linkadmin 树形选择的折叠交互（preline 5 HSTreeView 只管级联，不管展开/收起）
 * ⚠️ 子容器不能用 hidden（display:none）折叠：shared/form/form.js 的 excludeHiddenInputs() 会把 display:none 祖先里的 input 全部 disabled + data-parsley-excluded → disabled 的 input 不参与提交
 */

/** 展开 / 收起一个目录节点。 */
export function setExpanded(item, expanded) {
    if (!item) return;
    item.setAttribute("aria-expanded", String(expanded));

    const kids = item.querySelector(":scope > [data-tree-children]");
    if (kids) {
        kids.classList.toggle("h-0", !expanded);
        kids.classList.toggle("overflow-hidden", !expanded);
        if (expanded) kids.removeAttribute("inert");
        else kids.setAttribute("inert", "");
    }

    const svg = item.querySelector(":scope > div svg");
    if (svg) svg.style.transform = expanded ? "" : "rotate(-90deg)";
}

/** 绑定一棵树（幂等）。 */
export function bind(tree) {
    if (!tree || tree.dataset.laTreeBound === "1") return;
    tree.dataset.laTreeBound = "1";

    tree.querySelectorAll("[data-tree-toggle]").forEach((btn) => {
        btn.addEventListener("click", (e) => {
            e.preventDefault();
            const item = btn.closest("[data-hs-tree-view-item]");
            setExpanded(item, item.getAttribute("aria-expanded") === "false");
        });
    });

    /* 半选态还原：indeterminate 是 DOM 属性（HTML 无对应 attribute），服务端只能渲染成 data-indeterminate="1"。
    ⚠️ 必须与 input 的 checked 一致 —— preline 的 HSTreeView 只读 JSON 里的 isSelected，两者不一致时用户点一下就会把状态翻转成反的。 */
    tree.querySelectorAll('input[data-indeterminate="1"]').forEach((i) => {
        i.indeterminate = true;
    });

    // 初始状态按 aria-expanded 对齐（服务端渲染时可能已展开根节点）
    tree.querySelectorAll(":scope > [data-hs-tree-view-item]").forEach((root) => {
        setExpanded(root, root.getAttribute("aria-expanded") === "true");
    });
}

/** 扫描页面上的树并绑定。 */
export function bindAll(root = document) {
    (root || document).querySelectorAll("[data-tree]").forEach(bind);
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
const tree = { bind, bindAll, setExpanded };

export default tree;
