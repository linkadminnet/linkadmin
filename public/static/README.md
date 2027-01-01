# `public/static/` —— 静态资源目录（**产物，不是源码**）

> 本目录里的东西**全部由构建 / 发布流程产出或 vendored**，**不要在这里写业务代码**。
> 前端源码在 [`resources/js/`](../../resources/js/) 与 [`resources/css/`](../../resources/css/)，
> 由 Vite 编译；插件资源由插件自己的构建产出，再由 `addon:link` 发布到 `public/addons/`。

完整的前端规范见仓库根 [`README.md`](../../README.md)。

---

## 1. 目录地图

| 路径 | 是什么 | 谁产出 | 能否手改 |
|---|---|---|---|
| `build/` | **Vite 编译产物**（`entry/` 入口产物 + `assets/` 共享 chunk） | `npm run build`（`vite.config.js`） | ❌ 会被下次构建覆盖 |
| `ext/` | **vendored 第三方库**（Tabler / Tabulator / jQuery / Parsley / floating-ui / SheetJS / jsPDF / Dropzone / nouislider / vanilla-calendar-pro …）—— **一个库一个子目录**，文件名带版本号 | 手工 vendored，版本固定 | ❌ vendored 文件，升级时整体替换 |
| `icons/` | **Tabler 图标子集**（字体 + css，文件名带内容哈希） | `php artisan system:icons-subset` | ❌ 重新生成 |
| `font/` | 自托管中文字体（Noto Sans SC）+ 许可文本 | 手工放置 | ⚠️ 字体文件不要动；改用要看许可 |
| `img/` | 少量静态图片（插件占位图等） | 手工放置 | ✅ |
| `admin/` `web/` | **框架自己的 mod JS**（每个后台 / 前台页面的 action handler） | 手工维护 | ✅ |
| `addons/` | **插件发布的资源**（`addon:link` 外链而来；dev 形态是软链） | `php artisan addon:link <name>` | ❌ 发布产物 |

> ⚠️ **`build/` 里的文件名带内容哈希**（`admin-<hash>.css` / `common-<hash>.js`）——
> 内容变 → 文件名变 → URL 变。真实文件名从 `build/manifest.json` 解析，
> 写死 `entry/admin.css` **读不到**（这是最常见的「改了样式没生效」）。

### 1.1 ★ 静态资源的归属判据：**框架自己有没有页面用它**

> 2026-12-17 起这条是硬规则 —— 框架仓只留**框架自己的页面**要用的东西。

| 归属 | 判据 | 落位 |
|---|---|---|
| **框架** | 框架自己的页面 / 组件要加载它 | `public/static/…` |
| **插件** | **只有某个插件**的页面要加载它 | 该插件的 `addons/<n>/public/…`（对外 URL `/addons/<n>/…`）|

已按此判据迁走的（2026-12-17）：

| 原落位 | 新落位 | 理由 |
|---|---|---|
| `public/static/web/mods/{about,contact,agreement,home,download}.js` | `addons/center/public/web/mods/` | 框架侧已无这 5 个页面 → 只有 center 在用 |

> 图表库（2026-12-20）：**apexcharts → chart.js**（apexcharts 是 Community/Commercial/OEM 三选一，**不是 MIT** → 开源前是硬阻断）。
> 现在是 `public/static/ext/chartjs/`（MIT）—— **框架仪表盘 + yunexamine / yungift 共用**（框架自己要用 ⇒ 落框架）。

⚠️ **迁走后要做两件事**，否则静默 404：
① 插件视图的 `@webModule('x','index')` 用**相对名**（框架会补 `/addons/<插件>/web/mods/`），
   不再写框架的绝对路径；
② 框架侧那些**原本靠 URL 自动推导**会撞上被迁走的 mod 的页面 → 补 `@webModule('')` 显式声明「本页无模块」。

### 1.2 ⚠️ 零引用资源（**暂留，待处理** —— 2026-12-17 记录）

下面两个文件**全仓零引用**（框架 + 全部插件 + 引擎 + 工具），但**先留着**不删：

| 文件 | 大小 | 为什么还在 | 为什么零引用 |
|---|---|---|---|
| `public/static/ext/dropzone/dropzone-6.{min.js,css}` | 48 KB | 上游可重新 vendor；preline 自带一份 | 框架上传控件是 LinkAdmin 自研（`resources/js/shared/widgets/upload.js`），早就不用 dropzone 了 —— 代码里那句「upload→lodash+dropzone」是**过期注释** |
| `public/static/font/NotoSansSC.ttf` | 1.15 MB | 运行时只用 `NotoSansSC-subset.ttf`（jsPDF 导出内嵌中文字库）；子集由构建脚本**从 CDN 下载源字库**生成，不依赖这个文件 | 页面 CSS 走系统字体栈（`"Inter","PingFang SC","Microsoft YaHei",…`），没有它的 `@font-face` |

> ⚠️ 这两个是**记录在案**、不是「已确认无害」—— 下次清理框架静态资源时一并处理。

---

## 2. 构建 / 发布流程

```bash
npm install            # 首次
npm run build:preline  # 编 preline（resources/js/ext/preline/src → dist/）
npm run build          # build:preline → vite build → build:addons → check:assets
npm run build:addons   # 只重编插件的 Tailwind 产物
npm run build:addon center   # 只重编一个插件
```

- **框架层**：改 `resources/**` → `npm run build` → **产物要一起提交**（`build/` 是被跟踪的）。
- **插件层**：改 `addons/<n>/resources/**` → `npm run build:addon <n>` → 产物落在
  `addons/<n>/public/<area>/css/app-<hash>.css`（**在插件仓**，不在本仓）。
- ⚠️ **插件的产物用 `@reference` 引用框架的 token 文件** → **改框架 token 后必须重编全部插件**
  （`npm run build:addons`），否则插件的 utility 类对不上。
- ⚠️ **`@reference` 是编译期取值**：`resources/css/theme/<area>.css` 改了 → 插件产物不会自动跟着变。

---

## 3. 前端的 4 个全局入口

框架不再往 `window` 上挂几十个名字，只保留 4 个入口：

| 入口 | 是什么 | 源码 |
|---|---|---|
| `window.__config` | 页面级配置（服务端注入的唯一入口） | `resources/js/shared/core/config.js` |
| `window.__` | 全局翻译函数 `__('Save')` | `resources/js/shared/core/i18n.js` |
| `Admin.libs.*` / `Web.libs.*` | 组件注册表（mod JS 拿不到框架 lib，由框架注入） | `resources/js/{admin,web}/core.js` |
| `MSG.*` / `EVT.*` | 跨 iframe 协议常量表 | `resources/js/shared/core/protocol.js` |

**写新代码时的规矩**：

- 读配置 → `import { config } from '../lib/config.js'`（**别直接读 `window.__xxx`**）。
- 调组件 → `Admin.libs.<组件>.<方法>`（**别再用 `window.laXxx`** —— 那批全局早已收敛掉，
  插件里再用会**恒不命中**且零报错）。
- 发跨 iframe 消息 → `import { MSG, post, onMessage } from '../lib/protocol.js'`
  （**别手写 `'pat:xxx'` 字面量**）。

---

## 4. 上游 API → 当前命名的迁移表

从旧版 `linkadmin-admin`（`window.laXxx` / 顶层全局函数）迁过来时的对照：

| 旧写法 | 现在 | 备注 |
|---|---|---|
| `Admin.fixurl(url)` | `Admin.url.fix(url)` | |
| `Admin.cdnurl(url)` | `Admin.url.cdn(url)` | |
| `Admin.query(name)` | `Admin.url.q(name)` | |
| `Admin.parseQuery(s)` | `Admin.url.parse(s)` | |
| `Admin.debounce(fn)` | `Admin.time.debounce(fn)` | |
| `Admin.api` | `Admin.fetch` | `Admin.api` 仍保留为别名（旧 mod 不用改） |
| `Admin.csrf()` | `Admin.csrf()` | 保留 |
| `window.laTree` / `laSelect` / … | `Admin.libs.tree` / `Admin.libs.select` / … | **旧全局已删** |

> ⚠️ `Admin.url.*` / `Admin.time.*` / `Admin.libs.*` 即使当前没有调用点，也是**对外契约**
> —— 插件作者按这张表写代码，**不要当死代码删掉**。

---

## 5. Modal（弹窗）的 data 属性契约

带 `data-modal="true"` 的 `<a>` 点击后由框架全局委托接管，调用 `Admin.modal.open(url, title, options)`。
**`data-modal` 之外**的属性控制尺寸与行为：

| data 属性 | 取值 | 说明 |
|---|---|---|
| `data-modal="true"` | — | **必填**，触发拦截（其余属性都不生效） |
| `data-title="..."` | 字符串 | 弹窗标题；缺省 = 链接文字 |
| `data-modal-size` | `sm\|md\|lg\|xl\|2xl\|full` | 预设宽度：`sm=24rem / md=32rem / lg=48rem / xl=64rem / 2xl=72rem / full=100%` |
| `data-modal-width` | `Npx\|N%` | 精确宽度；与 `size` 互斥，设置后覆盖预设 |
| `data-modal-height` | `Npx\|N%` | iframe 高度（`N%` 自动转 `Nvh`） |
| `data-modal-auto-height` | `true` | iframe 高度自动适配内部内容（**同源前提**；跨源静默回退） |
| `data-modal-static` | `true` | 点遮罩不关弹窗（`closeOnBackdrop=false`） |

**单位限制**：只接受 `px` 与 `%`。`vw / rem / em / calc(...)` 会被**静默降级**到默认（`size=lg`）。

**⚠️ iframe 高度默认固定、不自动测高** —— 要开必须显式 `data-modal-auto-height="true"`。
（fork 的 autoHeight 量的是 iframe **视口**高度，而 `admin::layouts.embed` 的
`<html class="h-full">` 让 inner 文档高 = 视口高 → 自动测高会高度虚高 + 抖动。）

### Blade 用法

```blade
<a href="{{ route('admin.xxx.index') }}"
   data-modal="true"
   data-title="编辑"
   data-modal-size="lg">编辑</a>
```

### JS 直接调用

```js
Admin.modal.open(url, '标题', { size: 'lg', width: '640px', height: '80%', autoHeight: false })
Admin.modal.close()                       // 关闭栈顶
```

---

## 6. 常见问题

**Q：改了 `resources/**` 但页面没变？**
→ 没重建。`npm run build`（框架层）或 `npm run build:addon <name>`（插件层）。
⚠️ 插件的产物不在本仓 —— 改插件要去**插件仓**改 + 重编 + 提交那边的产物。

**Q：CSS 类「没生效」（元素有 class，样式表里查无此项）？**
→ 三种可能：① 没重建；② 该类只在**插件视图**里 → 属于插件自己的产物，框架产物里本来就没有；
③ 类名是**动态拼出来的** → Tailwind 静态扫描看不见 → 要在 `@source inline(...)` 里显式登记。

**Q：图标 `<i class="ti ti-xxx">` 渲染成空白？**
→ 字体是**子集**：清单外的图标不在字体里 → **静默空白**。加图标要重跑
`php artisan system:icons-subset`。

**Q：跨产物同名 class 互相压制（插件的 `.hidden` 盖掉框架的 `.md:flex`）？**
→ utility 类名是**全局共享命名空间**，跨产物同名会按层顺序互相压制。
构建器会剔除「框架产物已有」的类来规避。
