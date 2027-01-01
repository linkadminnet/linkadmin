/**
 * admin/shell/shell.js · 壳模式启动链（仅 shell 模式加载）
 * ⚠️ 本文件**只单向 import core.js** —— 互相 import 会导致同模块双实例、监听器双绑。
 */
import Admin from '../core.js'
import * as menuApi from './menu.js'
import tabsApi from './tabs.js'
import * as themeApi from './theme.js'
import { MSG } from '../../shared/core/protocol.js'
import { __ } from '../../shared/core/i18n.js'
import { xsrfHeaders } from '../../shared/core/csrf.js'
import { debounce } from '../../shared/core/time.js'

/** 壳配置端点（RBAC 真实菜单 + 主题色板 + 站点信息）。 */
const CONFIG_URL = '/admin/config'

/** 顶部菜单搜索的「按当前关键字重跑」钩子（bindLayout 里赋值）—— 菜单重载后刷新**已打开**的搜索面板结果。 */
let refreshSearchResults = () => {}

export async function bootShell() {
  // 1) 配置
  const config = await fetch(CONFIG_URL, { headers: { Accept: 'application/json' } })
    .then((r) => r.json())
    // ⚠️ 统一信封：配置在 data 里
    .then((j) => j?.data || j)
    .catch(() => ({}))
  Admin.config = config
  // ⚠️ 不调 Admin.fetch.configure()：上游那套「配置响应信封字段名可配」的机制框架里不存在

  // 2) 主题（还原偏好 + 面板）—— ⚠️ 用 themeApi 命名空间
  themeApi.init(config.theme || {}, (pref) => {
    Admin.tabs?.broadcast?.(MSG.THEME, pref)
  })

  // 3) 菜单
  await loadMenu(config)

  // 4) Tab 系统
  Admin.tabs = tabsApi
  // ⚠️ 监听器必须在 tabsApi.init() **之前**注册：init() 会同步打开首页签并 emit('tab:activated')，
  //    注册晚了 → 首次激活的「菜单高亮 + 面包屑」被丢弃。
  Admin.on('tab:activated', (tab) => menuApi.select(tab.href || tab.id))
  Admin.on('menu:highlight', (href) => href && menuApi.select(href))
  // 启停插件 → 菜单变（插件菜单随 sys_addon.status 显隐）→ 子页发 pat:menu-refresh
  //   → 重拉菜单：左侧菜单重绘 + 顶部 Ctrl+K 菜单搜索的索引跟着换新
  Admin.on('menu:refresh', async () => {
    await loadMenu()
    refreshSearchResults()
  })
  Admin.on('theme:apply', (payload) => payload && themeApi.set(payload))

  tabsApi.init(
    { ...(config.tab || {}) },
    {
      tabBar: document.getElementById('la-tabbar'),
      framesEl: document.getElementById('la-frames'),
    },
    (event, payload) => Admin.emit(event, payload),
  )

  // 5) layout 交互（折叠/移动抽屉/用户下拉/设置面板入口/搜索）
  bindLayout(config)

  // 6) 壳 chrome 上的「在新标签打开」委托（[data-tab-open]）
  bindTabOpen()

  // 7) iframe 内的点击 → 关掉壳上下拉（见 bindFrameDropdownGuard 注释）
  bindFrameDropdownGuard()

  // 8) 全量初始化 + 就绪
  Admin.init(document)
  document.getElementById('la-loading')?.remove()
}


/**
 * 载入 / 重新载入菜单并重绘左侧栏。
 * ⚠️ 启停插件会改菜单（随 sys_addon.status 显隐）→ 壳持有的菜单会过期：子页发 pat:menu-refresh → 父端转成 menu:refresh 事件 → 这里重拉。
 */
/** 折叠 / 展开侧栏（桌面图标态）—— 状态落进外观偏好，刷新后还原 */
function toggleCollapse(state) {
  const collapsed = menuApi.collapse(state)
  themeApi.set({ sidebarCollapsed: collapsed })
}

async function loadMenu(config = Admin.config || {}) {
  await menuApi.load(config.menu || {})
  menuApi.render(document.getElementById('la-sidebar-menu'))
  menuApi.setBreadcrumb(document.getElementById('la-breadcrumb'))
  // 折叠态下点分组：子菜单被 CSS 收起点不开 → 展开侧栏后再展开该分组
  menuApi.setOnExpandRequest(() => toggleCollapse(false))
  menuApi.setOnSelect((item) => {
    Admin.tabs?.open({ href: item.href, title: item.title, id: item.id, pinned: item.pinned })
    if (window.innerWidth < 1024) setMobileSidebar(false)
  })
  // 重绘会清掉选中态 → 把当前 tab 的高亮 + 面包屑补回来
  const cur = Admin.tabs?.current?.()
  if (cur) menuApi.select(cur.href || cur.id)
}


function setMobileSidebar(open) {
  const sidebar = document.getElementById('la-sidebar')
  const backdrop = document.getElementById('la-sidebar-backdrop')
  sidebar?.classList.toggle('-translate-x-full', !open)
  backdrop?.classList.toggle('hidden', open)
}

/** 壳 chrome 上的 [data-tab-open] 委托。取值优先级：href = data-tab-open → href 属性 → data-url；title = data-tab-title → 元素文本。 */
function bindTabOpen() {
  document.addEventListener('click', (e) => {
    const el = e.target.closest?.('[data-tab-open]')
    if (!el) return
    e.preventDefault()

    const href = el.getAttribute('data-tab-open') || el.getAttribute('href') || el.dataset.url || ''
    const title = el.dataset.tabTitle || (el.textContent || '').trim()

    const dd = el.closest('.hs-dropdown')
    if (dd) window.HSDropdown?.close?.(dd)

    if (href) Admin.tabs?.open({ href, title })
  })
}


/**
 * 壳里的页面内容跑在**同源 iframe** 里（多 tab 控制台，容器 `#la-frames`）。
 * ⚠️ preline 下拉「点别处自动关闭」靠壳文档 window 上的 click 监听器，iframe 内的点击冒不到壳文档 → 头像下拉关不掉，这里转发 iframe 点击。
 */
function bindFrameDropdownGuard() {
  const framesEl = document.getElementById('la-frames')
  if (!framesEl) return

  const closeParentDropdowns = () => {
    window.HSDropdown?.closeCurrentlyOpened?.()
  }

  /** 往 iframe 文档挂转发监听（跨源 / 拿不到文档时静默跳过） */
  const attach = (frame) => {
    try {
      const doc = frame.contentDocument
      if (!doc || doc.readyState !== 'complete') return false
      doc.addEventListener('click', closeParentDropdowns, true)
      return true
    } catch (e) {
      return false // 跨源 iframe
    }
  }

  const bindFrame = (frame) => {
    if (!frame || frame.dataset.laDdGuard === '1') return
    frame.dataset.laDdGuard = '1'
    // 重载后是新文档 → 每次 load 都要重新挂
    frame.addEventListener('load', () => attach(frame))
    // 绑定时可能已经加载完（load 事件不会再来）→ 立即挂一次
    attach(frame)
  }

  framesEl.querySelectorAll('iframe').forEach(bindFrame)
  new MutationObserver((muts) => {
    muts.forEach((m) =>
      m.addedNodes.forEach((n) => {
        if (n.tagName === 'IFRAME') bindFrame(n)
      }),
    )
  }).observe(framesEl, { childList: true })
}

function bindLayout(config) {
  document.getElementById('la-sidebar-collapse')?.addEventListener('click', () => toggleCollapse())
  document.querySelector('[data-shell-brand]')?.addEventListener('click', () => {
    if (menuApi.isCollapsed()) toggleCollapse(false)
  })
  // 恢复折叠偏好（theme.init/apply 已把属性挂到侧栏元素上）
  if (themeApi.get().sidebarCollapsed) menuApi.collapse(true)

  document.getElementById('la-sidebar-toggle')?.addEventListener('click', () => setMobileSidebar(true))
  document.getElementById('la-sidebar-backdrop')?.addEventListener('click', () => setMobileSidebar(false))

  // 顶栏左侧工具组：折叠 / 刷新当前页 / 前台首页（地址 config.site.home，新窗口）
  document.getElementById('la-header-collapse')?.addEventListener('click', () => toggleCollapse())
  document.getElementById('la-header-refresh')?.addEventListener('click', () => {
    const cur = Admin.tabs?.current?.()
    if (cur) Admin.tabs.refresh(cur.id)
    else Admin.notify.warn(__("admin.addon.no_tabs_refresh"))
  })
  const homeLink = document.getElementById('la-header-home')
  if (homeLink) homeLink.href = config.site?.home || '/'

  const fsBtn = document.getElementById('la-fullscreen-btn')
  if (fsBtn) {
    fsBtn.addEventListener('click', () => {
      if (document.fullscreenElement) document.exitFullscreen()
      else document.documentElement.requestFullscreen().catch(() => Admin.notify.warn(__("admin.addon.browser_denied_fullscreen_request")))
    })
    document.addEventListener('fullscreenchange', () => {
      const on = !!document.fullscreenElement
      fsBtn.querySelector('[data-fs-open]')?.classList.toggle('hidden', on)
      fsBtn.querySelector('[data-fs-close]')?.classList.toggle('hidden', !on)
    })
  }

  document.getElementById('la-theme-btn')?.addEventListener('click', () => themeApi.openPanel())

  // 清除缓存下拉：点一项 → POST /admin/cache/clear { type }
  // ⚠️ 类型白名单在后端（CacheManager），前端只负责把 key 传过去。
  document.querySelectorAll('[data-cache-clear]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      const type  = btn.dataset.cacheClear
      const label = btn.dataset.cacheLabel || __("admin.addon.cache")
      const url   = btn.dataset.cacheUrl

      const dd = btn.closest('.hs-dropdown')
      if (dd) window.HSDropdown?.close?.(dd)

      const ok = await Admin.confirm(__("admin.addon.sure_clear_text", label))
      if (!ok) return

      // 清缓存是慢操作（optimize:clear 会重编译视图缓存）→ 给个 loading
      const token = Admin.loading?.show?.(__("admin.addon.clearing"))
      try {
        const r = await Admin.api.post(url, { type })
        if (r.ok) Admin.notify.success(r.message || __("admin.addon.cleared_text", label))
        else Admin.notify.error(r.data || __("admin.addon.failed_clear_text", label))
      } finally {
        if (token) Admin.loading.hide(token)
      }
    })
  })

  // 菜单搜索（Ctrl/Cmd+K → 命令面板式下拉）
  // ⚠️ 下面的 class 是**运行时拼出来的**字符串 → 新增类名后必须 `npm run build` 并提交产物 public/static/build/entry/admin-<hash>.css（被跟踪）
  const searchBtn = document.getElementById('la-search-btn')
  // 快捷键提示按平台显示（macOS 用 ⌘；监听器本身 meta / ctrl 都认）
  const searchKbd = searchBtn?.querySelector('kbd')
  if (searchKbd && /Mac|iPhone|iPad/.test(navigator.platform || '')) searchKbd.textContent = '⌘ K'
  const searchWrap = document.getElementById('la-search-wrap')
  const searchInput = searchWrap?.querySelector('[data-search-input]')
  const searchList = searchWrap?.querySelector('[data-search-list]')

  /** 当前高亮项索引（键盘 ↑↓ 导航） */
  let searchActiveIdx = -1

  /** 关闭淡出的定时器（openSearch 要能打断它） */
  let closeTimer = null

  function renderSearchItem(h, i) {
    const active = i === searchActiveIdx
    // ⚠️ 标题 / 地址 / 路径来自规则表（管理员可编辑）→ 拼进 innerHTML 前必须转义，否则是存储型 XSS
    const esc = Admin.util.escapeHtml
    return `<button type="button" data-search-href="${esc(h.href)}" data-search-title="${esc(h.title)}" data-search-idx="${i}"
      class="flex w-full items-center gap-2.5 rounded px-3 py-2 text-left transition ${active ? 'bg-primary-soft' : 'hover:bg-surface-2'}">
      <span data-search-box class="flex h-7 w-7 shrink-0 items-center justify-center rounded border ${active ? 'border-primary/30 bg-surface text-primary' : 'border-line bg-surface-2 text-muted'}">${Admin.util.icon(h.icon || 'ti-file-text', 'h-3.5 w-3.5')}</span>
      <span class="min-w-0 flex-1">
        <span data-search-title class="block truncate text-xs font-medium ${active ? 'text-primary' : 'text-fg'}">${esc(h.title)}</span>
        <span class="block truncate text-[10px] text-faint">${esc(h.path)}</span>
      </span>
    </button>`
  }

  // ⚠️ 必须按 data-search-box / data-search-title 精确取元素再双向 toggle —— 按类名找会命中已被替换掉的类，
  //    上一个高亮项的标题色 / 边框色留在原地。
  function paintSearchActive() {
    searchList.querySelectorAll('[data-search-href]').forEach((btn) => {
      const active = Number(btn.dataset.searchIdx) === searchActiveIdx
      btn.classList.toggle('bg-primary-soft', active)
      btn.classList.toggle('hover:bg-surface-2', !active)
      const box = btn.querySelector('[data-search-box]')
      const title = btn.querySelector('[data-search-title]')
      box?.classList.toggle('border-primary/30', active)
      box?.classList.toggle('border-line', !active)
      box?.classList.toggle('bg-surface', active)
      box?.classList.toggle('bg-surface-2', !active)
      box?.classList.toggle('text-primary', active)
      box?.classList.toggle('text-muted', !active)
      title?.classList.toggle('text-primary', active)
      title?.classList.toggle('text-fg', !active)
    })
    if (searchActiveIdx >= 0) {
      searchList.querySelector(`[data-search-idx="${searchActiveIdx}"]`)?.scrollIntoView({ block: 'nearest' })
    }
  }

  function runSearch(kw) {
    const hits = menuApi.search(kw).slice(0, 8)
    searchActiveIdx = hits.length ? 0 : -1
    searchList.innerHTML = hits.length
      ? hits.map((h, i) => renderSearchItem(h, i)).join('')
      : `<div class="flex flex-col items-center gap-1.5 px-3 py-6 text-center">
          ${Admin.util.icon('ti-search', 'h-5 w-5 text-faint')}
          <p class="text-xs text-faint">${Admin.util.escapeHtml(__("admin.addon.no_menu_matching_text", kw))}</p>
        </div>`
  }

  function openSearch() {
    clearTimeout(closeTimer)
    searchWrap.classList.remove('hidden')
    /*
     * ⚠ 下一帧再挂 `is-open` —— display:none→block 那一帧会**直接跳到终态**，
     *    过渡跑不起来 → 整屏遮罩一帧内突变（看着就是「闪」）。
     */
    requestAnimationFrame(() => searchWrap.classList.add('is-open'))
    searchInput.focus()
    runSearch(searchInput.value.trim())
  }

  // 菜单重载（启停插件）后 → 刷新**已打开**的搜索面板里的结果
  refreshSearchResults = () => {
    if (searchInput && searchList) runSearch(searchInput.value.trim())
  }

  function closeSearch() {
    searchWrap.classList.remove('is-open')
    searchInput.value = ''
    // 淡出跑完再 display:none —— 硬切的话整屏亮度一下子跳回去，同样是「闪」
    clearTimeout(closeTimer)
    closeTimer = setTimeout(() => {
      if (!searchWrap.classList.contains('is-open')) searchWrap.classList.add('hidden')
    }, 160)
  }

  /** 面板是否展开（淡出期间仍算「开着」→ 此刻再按 Ctrl+K 是重新展开，不是再关一次）。 */
  const searchOpened = () => searchWrap.classList.contains('is-open')

  if (searchInput) {
    /* ⚠️ 防抖 100ms —— 每次按键都 walk 整棵菜单树，敲快了就白算好几次。 */
    searchInput.addEventListener('input', debounce(() => runSearch(searchInput.value.trim()), 100))
    searchInput.addEventListener('keydown', (e) => {
      const count = searchList.querySelectorAll('[data-search-href]').length
      if (e.key === 'ArrowDown' && count) {
        e.preventDefault()
        searchActiveIdx = (searchActiveIdx + 1) % count
        paintSearchActive()
      } else if (e.key === 'ArrowUp' && count) {
        e.preventDefault()
        searchActiveIdx = (searchActiveIdx - 1 + count) % count
        paintSearchActive()
      } else if (e.key === 'Enter') {
        searchList.querySelector(`[data-search-idx="${searchActiveIdx}"]`)?.click()
      } else if (e.key === 'Escape') {
        closeSearch()
      }
    })
    searchList?.addEventListener('click', (e) => {
      const btn = e.target.closest('[data-search-href]')
      if (!btn) return
      Admin.tabs.open({ href: btn.dataset.searchHref, title: btn.dataset.searchTitle })
      closeSearch()
    })
    searchList?.addEventListener('mousemove', (e) => {
      const btn = e.target.closest('[data-search-href]')
      if (!btn || Number(btn.dataset.searchIdx) === searchActiveIdx) return
      searchActiveIdx = Number(btn.dataset.searchIdx)
      paintSearchActive()
    })
    searchWrap.querySelector('[data-search-mask]')?.addEventListener('click', closeSearch)
    document.addEventListener('keydown', (e) => {
      if ((e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
        e.preventDefault()
        searchOpened() ? closeSearch() : openSearch()
      }
    })
  }
  searchBtn?.addEventListener('click', () => {
    searchOpened() ? closeSearch() : openSearch()
  })

  // 修改密码走**弹窗**：Admin.modal.open({url}) 以 iframe 打开 admin::password.edit。
  //   该页用 <x-form> 提交 → form.js 走 notifyModalClosed() → 宿主关弹窗 + 弹 toast。
  document.getElementById('la-user-password')?.addEventListener('click', () => {
    const btn = document.getElementById('la-user-password')
    const dd = btn?.closest('.hs-dropdown')
    if (dd) window.HSDropdown?.close?.(dd)

    const url = btn?.dataset?.url
    if (!url) return
    Admin.modal?.open?.({
      url,
      title: __("admin.addon.update_password"),
      // ⚠️ 尺寸贴着内容走：弹窗里只有三个密码框（+ 一行提示），
      //    480px 宽显得空 → 收到 400px；iframe 高 = 表单内容实测 286px + 余量。
      width: '400px',
      // ⚠️ iframe 高度只能是 px / %（modal.js 的 fork 只认这两个）—— 不能写 'auto'
      height: '310px',
    })
  })

  // 退出登录：POST 框架的 admin.logout（LoginController 负责后续跳转）
  document.getElementById('la-logout')?.addEventListener('click', async () => {
    const ok = await Admin.confirm(__("admin.addon.sure_sign_out_current_session"))
    if (!ok) return
    try {
      // ⚠️ **CSRF 只认 cookie**（`X-XSRF-TOKEN`）—— 页面里烤死的 token 是快照，session 一换（另一端登录 / 登出 / 一键登录）就作废 → 419。
      //    cookie 每个响应都重写 → 永不过期；否则「后台其实没退出、页面却照跳确认页」（老坑：退出要点两次）。
      const res = await fetch('/admin/logout', {
        method: 'POST',
        headers: { Accept: 'text/html', ...xsrfHeaders() },
        credentials: 'same-origin',
      })
      if (!res.ok) {
        // 失败（419 等）→ 如实报错，**别假装退出了**（这次响应已把 cookie 刷新 → 再点一次就能成）。
        Admin.notify.error(__("admin.addon.sign_out_failed_again"))
        return
      }
      // ★ **跟随服务端的跳转**（`res.url` = 跟随 302 之后的最终 URL）：
      //    「另一端还登录着」要不要走确认页，由服务端按开关与登录态决定 —— 前端不再写死路径。
      location.href = res.url
    } catch (err) {
      console.error('[Admin.shell] logout failed', err)
      Admin.notify.error(__("admin.addon.sign_out_failed_again"))
    }
  })
}

export default bootShell
