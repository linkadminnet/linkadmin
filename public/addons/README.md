# 运行时 addon 目录说明

> 本目录是 addon 资源的运行时入口。每个子目录对应一个 addon。
>
> **形态**：`public/addons/<name>` 是 **相对符号链接** → `addons/<name>/public`
> （由 `php artisan addon:link <name>` 创建，类似 `storage:link`）。
> dev / prod **同一形态** —— 改完源码刷新浏览器即生效，不用重发布。
>
> **新增 / 修改**请到源目录 `addons/<name>/public/`。
>
> ✅ **自动落地**：`addon:install` / `addon:enable` / 插件市场升级
> 都会把资源外链到这里（`LinkAdmin\AddonEngine\Engine\AddonAssetPublisher`），
> 不必再靠人记得手工跑 `addon:link`。
> ⚠️ 软链失败时**自动回退成物理复制**（跨设备 / 目标已存在实体目录等）——
> 这种形态下本目录是**快照**，会遮蔽源码；切回软链见 §5。

---

## 1. 目录结构（每个 addon 与主项目 `public/static/` 同构）

```
public/addons/<kebab-name>/
├── ext/                              ← 第三方组件（vue/jquery 等 vendored）
├── lib/                              ← 自封装「真正的组件」
├── js/                               ← 基础工具
├── admin/
│   ├── js/                           ← admin 业务能力层
│   ├── mods/                         ← admin 页面 module（LinkAdmin 自研风格）
│   └── app/index.html                ← Vue SPA admin 入口
├── web/
│   ├── js/                           ← web 业务能力层
│   ├── mods/                         ← web 页面 module
│   └── app/index.html                ← Vue SPA web 入口
├── assets/                           ← Vite 构建产物（admin/web 共用 chunk）
└── ...                               ← 其他 publish 时的静态资源
```

插件资源的完整分层说明见本仓根 [`README.md`](../../README.md)。

---

## 2. 当前已发布 addon

| addon | 用途 | 入口 URL |
|---|---|---|
| `demo` | 端到端参考实现 | `/admin/addon/demo`、`/addon/demo`、`/admin/addons/demo/admin/app/index.html`（SPA） |

> **如何查看所有 addon**：`php artisan addon:list`

---

## 3. URL 约定

| 路径模式 | 含义 | 例 |
|---|---|---|
| `/addons/<name>/admin/mods/<x>.js` | addon admin 端 ES Module | `/addons/demo/admin/mods/gifts.js` |
| `/addons/<name>/web/mods/<x>.js` | addon web 端 ES Module | `/addons/demo/web/mods/demo.js` |
| `/addons/<name>/admin/mods/_shared/<x>.js` | addon admin 共享 helper | `/addons/demo/admin/mods/_shared/crud-list.js` |
| `/addons/<name>/admin/app/index.html` | Vue SPA admin 入口 HTML | `/addons/demo/admin/app/index.html` |
| `/addons/<name>/web/app/index.html` | Vue SPA web 入口 HTML | `/addons/demo/web/app/index.html` |
| `/addons/<name>/assets/<chunk>.js` | Vite 构建产物（admin/web 共用） | `/addons/demo/assets/admin-*.js` |

> 加载机制：`admin/core.js` boot() 自动从 URL 推导或 `moduleName()` 显式 import addon module。

---

## 4. SPA iframe 加载（AdminMenu `spa-iframe`）

admin 后台菜单可以用 `target_type='spa-iframe'` 把 addon 的 Vue SPA 入口嵌入 iframe：

```php
// addons/<name>/Config/<name>.php
return [
    'menus' => [
        [
            'key'   => 'addons.<name>',
            'title' => '示例',
            'children' => [
                [
                    'key'         => 'addons.<name>.frontend',
                    'title'       => 'Frontend Demo',
                    'target_type' => 'spa-iframe',
                    'target_url'  => '/addons/<name>/admin/app/index.html',
                ],
            ],
        ],
    ],
];
```

iframe 通过同源 cookie + session 自动继承主项目鉴权（`admin.auth` 中间件保护）。

---

## 5. 如何更新 / 重新发布

### 常规链路（符号链接形态）
源码改动直接生效，浏览器刷新即可。**无需任何命令**。

```bash
# 改了 addons/<name>/public/admin/mods/foo.js
# 浏览器刷新即可看到
```

> ⚠️ **形态必须是软链**。一旦 `public/addons/<name>` 变成实体目录
> （软链失败时自动回退的物理复制），它就是一份**快照**，会遮蔽源码 ——
> 改了 `addons/<name>/public/**` 不生效。
> 发现改不动了就用下面这条切回软链：
>
> ```bash
> php artisan addon:link --all --force   # 批量：实体目录 → 软链
> php artisan addon:link <name> --force   # 单个：实体目录 → 软链
> ```
>
> 实体目录是旧形态的残留，删掉不丢东西 —— 源码永远在 `addons/<name>/public/`。

### 资源没落地时（404 / 白屏）
```bash
# 插件装完但 public/addons/<name>/ 不存在 → 外链一次
php artisan addon:link <name> --force

# 插件自带 Vue SPA 前端 → 先构建再外链
cd addons/<name>/frontend
npm run build
cd ../../../
php artisan addon:link <name> --force

# 一次补齐全部 addon
php artisan addon:link --all --force
```

> `addon:link --all` 遍历 `addons/` 下全部已发现的 addon，逐个外链，
> 最后出一张汇总表（成功 / 跳过 / 失败 各多少）。
> 单个 addon 失败**不中断**整批，全部跑完再汇总；有失败则退出码非 0。
> 没有 `public/` 目录的 addon 会单独列一行，不进表。

---

## 6. 故障排查

| 症状 | 原因 | 修复 |
|---|---|---|
| 访问 `/addons/<name>/admin/mods/<x>.js` 404 | 没外链 | `php artisan addon:link <name>` |
| addon 页面 JS 不生效 | boot() 找不到 module | 检查 `moduleName()` 返回路径是否以 `/addons/<name>/admin/mods/` 开头 |
| 改了插件源码但页面没变 | 本目录是实体副本（快照）遮蔽了源码 | `php artisan addon:link <name> --force` 切回软链 |
| SPA iframe 白屏 | Vite 没 build | `cd addons/<name>/frontend && npm run build` |
| addon 启用但找不到类 | 没 dump-autoload | `composer dump-autoload` |

---

## 7. 跨 addon 共享资源

addon 之间可以共享主项目 `public/static/` 下的所有资源：

```js
// 在 addons/<name>/public/admin/mods/foo.js
import crudList from '/static/admin/mods/_shared/crud-list.js';  // 主项目共享 helper
```

> ⚠️ **mod JS 拿不到框架的模块图** —— 框架用 `import(绝对URL)` 动态加载 mod，
> mod 与框架 lib 不在同一套模块图里 → **不能 `import` 框架的 lib**。
> 框架能力通过注入的全局命名空间取（见 §「前端的 4 个全局入口」）：
> `Admin.libs.*`（组件注册表）、`window.__config`（页面配置）、`MSG.*`（协议常量）。

**不要在 addon 内部重复实现主项目已有的能力**（如 csrf、debounce、url 等）—— 直接用上面的全局命名空间。

---

## 8. 相关文档

- 框架用法与插件开发规范见仓库根 [`README.md`](../../README.md)
