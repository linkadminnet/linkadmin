/**
 * shared/core/store.js · 分层持久化：localStorage = UI 偏好，sessionStorage = 工作区
 * ⚠️ 'pat:' 是存储键前缀，与 protocol.js 的通信前缀同形但无关 —— 两边别互相 import 常量
 */
const PREFIX = "pat:";

function read(storage, key, fallback = null, prefix = PREFIX) {
    try {
        const raw = storage.getItem(prefix + key);
        return raw === null ? fallback : JSON.parse(raw);
    } catch (e) {
        return fallback;
    }
}

function write(storage, key, value, prefix = PREFIX) {
    try {
        storage.setItem(prefix + key, JSON.stringify(value));
    } catch (e) {
        /* quota / privacy mode：静默 */
    }
}

function drop(storage, key, prefix = PREFIX) {
    try {
        storage.removeItem(prefix + key);
    } catch (e) {
        /* privacy mode：静默 */
    }
}

export const store = {
    local: {
        get: (key, fallback, prefix) => read(window.localStorage, key, fallback, prefix),
        set: (key, value, prefix) => write(window.localStorage, key, value, prefix),
        remove: (key, prefix) => drop(window.localStorage, key, prefix),
    },
    session: {
        get: (key, fallback, prefix) => read(window.sessionStorage, key, fallback, prefix),
        set: (key, value, prefix) => write(window.sessionStorage, key, value, prefix),
        remove: (key, prefix) => drop(window.sessionStorage, key, prefix),
    },
};
