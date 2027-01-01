/*!
 * clipboard.js — 剪贴板写入；用法：await copy('链接')
 * ⚠️ 必须带 execCommand 兜底 —— navigator.clipboard 只在安全上下文
 */

/** 兜底：临时 textarea + execCommand('copy')。成功返回 true。 */
function copyViaExecCommand(text) {
    // 临时 textarea 必须**在文档里**且有尺寸（否则部分浏览器拒绝选区）
    const ta = document.createElement("textarea");
    ta.value = text;
    ta.setAttribute("readonly", "");
    ta.style.position = "fixed";
    ta.style.top = "-1000px";
    ta.style.left = "-1000px";
    ta.style.opacity = "0";
    document.body.appendChild(ta);

    try {
        ta.focus();
        ta.select();
        // 老浏览器（iOS Safari）需要 setSelectionRange 才能选中
        ta.setSelectionRange(0, ta.value.length);
        return document.execCommand("copy");
    } catch (_) {
        return false;
    } finally {
        document.body.removeChild(ta);
    }
}

export async function copy(text) {
    const value = String(text ?? "");

    // ① 标准路径（安全上下文）
    if (navigator.clipboard && typeof navigator.clipboard.writeText === "function") {
        try {
            await navigator.clipboard.writeText(value);
            return true;
        } catch (e) {
            // 权限被拒 / 文档失焦 → 落到兜底
        }
    }

    // ② 兜底路径
    return copyViaExecCommand(value);
}
