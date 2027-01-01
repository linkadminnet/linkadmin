# preline overlay v2.12 examples

> v2.12 在 preline 5 overlay 基础上扩展 iframe modal 能力（url / size / width / height / autoHeight），
> 保持 preline 声明式风格。

## 目录

```
examples/overlay/
├── index.html              ← 标准 modal（无 iframe,验证向后兼容）
├── iframe.html             ← iframe 扩展 demo（5 个场景）
├── assets/
│   └── target.html         ← iframe 加载的目标页面（带 + 行 / 折叠 / 表单,演示 autoHeight）
└── README.md               ← 本文件
```

## 运行

需要本地 HTTP server（不能 `file://` 直接打开,iframe 同源策略限制 + CDN 加载）：

```bash
# 方法 1:用 npx serve（推荐,无需安装）
cd resources/js/ext/preline
npx serve examples/
# 访问 http://localhost:3000/overlay/

# 方法 2:Python
cd resources/js/ext/preline
python3 -m http.server 8000 --directory examples
# 访问 http://localhost:8000/overlay/

# 方法 3:把 examples 整个目录拷到任意静态 server 根目录
```

## 外部依赖

| 依赖 | 来源 | 是否必须 |
|---|---|---|
| Tailwind CSS | CDN（`https://cdn.jsdelivr.net/npm/@tailwindcss/browser@4`） | **必须**,负责页面 chrome 样式 |
| preline 5 UMD | `../../dist/index.js`（本地,vendored） | **必须**,核心依赖 |

> CDN 失败后没动 Tailwind 页面会破。如需离线,可把 Tailwind 4.3.3 的编译产物 vendor 到 `assets/tailwind.css` 并改 HTML 引用。

## iframe.html 演示矩阵

| § | 场景 | 配置 | 验证点 |
|---|---|---|---|
| 1 | 预设 size | `[--size:sm\|md\|lg\|xl\|2xl\|full]` | 6 个不同宽度的 modal |
| 2 | 精确尺寸 | `[--width:800px] [--height:600px]` / `[--width:60%] [--height:70%]` | 像素 + 百分比混合 |
| 3 | autoHeight | `[--auto-height:true] [--auto-height-min:300]` | iframe 跟随内部 DOM 变化 |
| 4 | JSON 配置 + 自定义布局 | `data-hs-overlay-options='{...}'` + `[data-hs-iframe-header]` + `[data-hs-iframe-body]` | 插件不会覆盖用户提供的插槽 |
| 5 | onClose 事件 | `HSOverlay.on('#id', 'close', cb)` | 关闭时触发回调 |

## index.html 演示矩阵

| § | 场景 | 验证点 |
|---|---|---|
| 1 | 标准 modal | 无 iframe-url 时行为与 v5.0.0 完全一致 |
| 2 | static backdrop | `[--overlay-backdrop:static]` 等价于 modal.js 的 `closeOnBackdrop: false` |
| 3 | 编程式 API | `HSOverlay.open('#id')` 静态方法,无需 trigger button |

## 关键代码片段

### §1 预设 size

```html
<button data-hs-overlay="#my-modal">打开</button>
<div id="my-modal" class="hs-overlay hidden ..."
     style="--iframe-url: '/admin/users/create'; --size: 'lg'; --modal-title: '新增用户';">
  <div class="...sm:max-w-lg sm:w-full...">
    <!-- iframe 注入到这里 -->
  </div>
</div>
```

### §2 精确尺寸

```html
<div id="my-modal" class="hs-overlay ..."
     style="--iframe-url: '/foo'; --width: '800px'; --height: '70%';">  <!-- 70% 自动转 70vh,iframe 没有 % 高度 -->
  <div class="..."></div>
</div>
```

### §3 autoHeight

```html
<div id="my-modal" class="hs-overlay ..."
     style="--iframe-url: '/foo'; --size: 'lg'; --auto-height: 'true'; --auto-height-min: '300';">  <!-- 最小高度 300px -->
  <div class="..."></div>
</div>
```

⚠️ **同源要求**:autoHeight 依赖 `iframe.contentDocument.body` 访问。跨源 iframe 抛 SecurityError,插件静默回退。

### §4 JSON 配置 + 自定义插槽

```html
<div id="my-modal" class="hs-overlay ..."
     data-hs-overlay-options='{"iframeUrl":"/foo","size":"xl","modalTitle":"..."}'>  <!-- JSON 覆盖 CSS 修饰符 -->
  <div class="...">

    <!-- 自定义 header（插件检测到就不注入默认 header）-->
    <div data-hs-iframe-header>
      <h3>自定义标题</h3>
      <button data-hs-overlay="#my-modal">×</button>
    </div>

    <!-- 自定义 body（插件检测到就不注入默认 body）-->
    <div data-hs-iframe-body>
      <!-- iframe 会注入到这里 -->
    </div>

  </div>
</div>
```

### §5 onClose 事件

```js
const instance = HSOverlay.getInstance('#my-modal', true);
if (instance) {
  instance.element.on('close', () => {
    console.log('modal closed');
    // location.reload(); 等
  });
}
```

## 优先级（CSS 修饰符 vs JSON）

| 字段 | 优先级 |
|---|---|
| `iframeUrl` / `modalTitle` / `iframeTitle` / `size` / `width` / `height` / `autoHeight` / `autoHeightMin` | **JSON (data-hs-overlay-options) > CSS 修饰符 > 默认** |

JSON 里没写某字段时,fallback 到 CSS 修饰符。这样可以:
- 模板里写 CSS 修饰符做默认配置
- 触发按钮临时覆盖（`data-hs-overlay-options` 在 button 上）

## 修改源码后如何重新跑 demo

```bash
cd resources/js/ext/preline
npm run build           # 重新构建 dist/index.js
# 浏览器刷新 http://localhost:3000/overlay/iframe.html
```

Vite HMR 监听不到 dist/（它只监听 src/）,需要手动 rebuild + 刷新。dev 工作流参见 `docs/release/v2.12-preline-vite-integration.md` §7.3。

## 已知限制

- iframe 同源策略:autoHeight 只对同源 iframe 生效,跨源静默回退
- `modalTitle` 为空时不注入默认 header（你可以完全自定义 `[data-hs-iframe-header]`）
- `width` / `height` 只接受 `Npx` / `N%` / `auto`,非法值静默回退到默认
- 不支持以下 modal.js 行为（暂未实现）:
  - `close({ refresh: true })` 从 iframe 内传值给父级 onClose —— 用 postMessage 自己实现
  - 嵌套弹窗（modal in modal）—— 共享 z-index 体系可能有冲突