/*!
 * slider.js — linkadmin 滑块控件（preline 5 HSRangeSlider + nouislider）
 * ⚠️ nouislider 是 preline 的 peer 依赖（dist 里它是 external）：全局 autoInit 时 window.noUiSlider 还不存在 → COLLECTIONS 里 range-slider 的 fn 是 null
 */

import { createVendorLoader } from "../core/vendor-loader.js";

const NOUISLIDER_JS = "/static/ext/nouislider/nouislider.min.js";
const NOUISLIDER_CSS = "/static/ext/nouislider/nouislider.min.css";

const LOAD_STATE = {};
const loader = createVendorLoader("slider.js", LOAD_STATE);

let DEPS_PROMISE = null;

/** 懒加载 nouislider（JS + CSS）。⚠️ 失败不阻断页面，只是滑块不出现。 */
function ensureDeps() {
    if (DEPS_PROMISE) return DEPS_PROMISE;
    DEPS_PROMISE = loader
        .ensureScript("noUiSlider", NOUISLIDER_JS)
        .then(() => loader.ensureCss(NOUISLIDER_CSS, "data-slider-css"))
        .catch((err) => {
            DEPS_PROMISE = null;
            throw err;
        });
    return DEPS_PROMISE;
}

/**
 * 把 nouislider 的当前值写回隐藏域（提交的就是这个 input）。
 * ⚠️ nouislider 默认 format 是 toFixed(2) → 整数滑块会写出 "60.00"。
 */
function syncValue(wrapper, values) {
    const input = wrapper.querySelector("[data-slider-input]");
    if (!input) return;
    const step = Number(wrapper.getAttribute("data-slider-step") || 0);
    const isInt = Number.isInteger(step) && step > 0;
    const fmt = (v) => (isInt ? String(Math.round(Number(v))) : String(v));
    input.value = Array.isArray(values) ? values.map(fmt).join(",") : fmt(values);
}

/** 绑定单个滑块容器（幂等）。 */
export function bind(wrapper) {
    if (!wrapper || wrapper.dataset.laSliderBound === "1") return;
    const track = wrapper.querySelector("[data-hs-range-slider]");
    if (!track || !track.noUiSlider) return;

    wrapper.dataset.laSliderBound = "1";
    track.noUiSlider.on("change", (values) => syncValue(wrapper, values));
    // 首次同步（初值来自隐藏域 / data-hs-range-slider 的 start）
    syncValue(wrapper, track.noUiSlider.get());
}

/**
 * 等 preline 的 range-slider 插件类就位。
 * ⚠️ preline UMD 由 admin/app.js 在 DOMContentLoaded 之后动态注入 → 本库可能早于它求值，必须轮询等。
 */
function whenPrelineReady(timeoutMs = 8000) {
    if (window.HSRangeSlider) return Promise.resolve(true);
    return new Promise((resolve) => {
        const started = Date.now();
        const timer = setInterval(() => {
            if (window.HSRangeSlider) {
                clearInterval(timer);
                resolve(true);
            } else if (Date.now() - started > timeoutMs) {
                clearInterval(timer);
                resolve(false);
            }
        }, 50);
    });
}

/** 扫描页面上的滑块并初始化。 */
export function bindAll(root = document) {
    const wrappers = Array.from((root || document).querySelectorAll("[data-slider]"));
    if (!wrappers.length) return;

    ensureDeps()
        .then(whenPrelineReady)
        .then((ready) => {
            if (!ready) {
                console.warn("[slider.js] preline 的 range-slider 插件没就绪，滑块不会渲染");
                return;
            }
            // ⚠️ 不能靠 HSStaticMethods.autoInit(['range-slider'])：preline 的插件注册在模块求值那一刻就定死了（fn = window.noUiSlider ? HSRangeSlider : null），nouislider 晚到时 fn 恒为 null → 改用插件类自己的 autoInit。
            try {
                window.HSRangeSlider.autoInit();
            } catch (err) {
                console.error("[slider.js] 初始化 range-slider 失败", err);
            }
            wrappers.forEach(bind);
        })
        .catch((err) => {
            console.error("[slider.js]", err);
        });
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
const slider = { bind, bindAll };

export default slider;
