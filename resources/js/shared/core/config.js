/*!
 * shared/core/config.js —— 页面级配置的唯一读取入口
 * ⚠️ 别直接读 window.__config —— 一律走本模块。
 */


/** 原始配置对象（惰性取 —— 注入可能发生在本模块求值之后）。 */
function raw() {
  return (typeof window !== 'undefined' && window.__config) || {}
}

/**
 * 取一个配置项：`window.__config[key]`，没有则用默认值。
 * @param {string} key
 * @param {any} fallback
 */
function pick(key, fallback = null) {
  const v = raw()[key]
  return v !== undefined && v !== null ? v : fallback
}

export const config = {
  /** admin 端模块配置 —— `{ name, action }`，由 `@adminModule('system/operation-log', 'index')` 指令注入。 */
  get adminModule() { return pick('adminModule', null) },

  /** web 端模块配置 —— `{ name, action }`，由 `@webModule('auth', 'login')` 指令注入（**已有值不覆盖**）。 */
  get webModule() { return pick('webModule', null) },

  /** 按钮级权限表 —— `{ super, granted, enabled, actions }`；空载荷 = 一律放行（fail-open，与后端一致）。 */
  get perms() { return pick('perms', null) },

  /** 页面路由表（前端拼 URL 用）。 */
  get routes() { return pick('routes', {}) },

  /**
   * 富文本编辑器注册表 —— `[{ name, weight, selector, options, ... }]`。
   * ⚠️ 不兜底 window.LinkAdminEditors —— 那个全局是插件的 adapter 注册表（对象），兜底会让 scan() 拿到对象、`.slice()` 直接抛。
   */
  get editors() {
    const v = raw().editors;
    return Array.isArray(v) ? v : [];
  },

  /** CSRF token（页面渲染时的明文快照）。 */
  get csrf() { return pick('csrf', '') },

  /** 插件市场配置（端点 / 版本约束等）。 */
  get market() { return pick('market', {}) },

  /** 插件市场登录态（uid / token / domain）。 */
  get marketAuth() { return pick('marketAuth', null) },

  /**
   * CRUD 通用配置（所有 CRUD 模块共用的一份）—— 批量字段定义 / 批量端点。
   * ⚠️ 与 adminModule（每页自己那份）不同 —— 这一份是框架级的。
   */
  get crud() { return pick('crud', {}) },

  /** ajax 取语言包的地址（**空串 = 不走 ajax**）—— 由服务端注入，i18n.js 用它拉字典。 */
  get langUrl() { return pick('langUrl', '') },

  /** 资源信息 —— `{ base, paths, version }`。 */
  get asset() { return pick('asset', null) },

  /** 地区选择器数据源 —— `{ url }`（admin / web 各一条路由，服务端按端注入）。 */
  get region() { return pick('region', null) },

  /** 登录页地址 —— 前端「未登录就点收藏 / 立即购买」时拼 `?redirect=<当前页>` 跳过去。 */
  get loginUrl() { return pick('loginUrl', '') },

  /**
   * 页面文案（服务端翻译好的句子）—— `{ <命名空间>: { <key>: <文案> } }`。
   * ⚠️ 用途：Blade 里内联的 JS 片段用 `@json(__('…'))` 拿译文。
   */
  get strings() { return pick('strings', {}) },

  /**
   * 页面自定义配置（控制器经 ViewBuilder::config() 注入的那批）。
   * ⚠️ 键名由控制器动态决定（约定带命名空间）→ 做不成具名 getter，所以按点号路径取；不传 key 返回整包。
   */
  page(key = null, fallback = null) {
    const all = raw()
    if (key === null || key === '') return all
    const v = String(key).split('.').reduce((acc, k) => (acc == null ? acc : acc[k]), all)
    return v === undefined || v === null ? fallback : v
  },
}

export default config
