/*!
 * time.js — 防抖与节流
 */

export function debounce(fn, ms = 200) {
    let t = null;
    return function (...args) {
        clearTimeout(t);
        t = setTimeout(() => fn.apply(this, args), ms);
    };
}

export function throttle(fn, ms = 200) {
    let last = 0;
    let timer = null;
    return function (...args) {
        const now = Date.now();
        const remaining = ms - (now - last);
        if (remaining <= 0) {
            clearTimeout(timer);
            timer = null;
            last = now;
            fn.apply(this, args);
        } else if (!timer) {
            timer = setTimeout(() => {
                last = Date.now();
                timer = null;
                fn.apply(this, args);
            }, remaining);
        }
    };
}
