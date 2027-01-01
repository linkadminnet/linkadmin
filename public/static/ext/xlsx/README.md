# SheetJS（xlsx.core.min.js）

| 项 | 值 |
| --- | --- |
| 库 | [SheetJS Community Edition](https://sheetjs.com/) |
| 版本 | 0.20.3 |
| 许可 | Apache-2.0（见仓库根 `ATTRIBUTION.md`） |
| 来源 | https://cdn.sheetjs.com/xlsx-0.20.3/package/dist/xlsx.core.min.js |
| 落位 | `public/static/ext/xlsx/xlsx.core.min.js`（随仓库提交，运行时懒加载） |

**为什么 vendored 而不是走 CDN**：项目约定第三方资源统一放 `public/static/ext/`，不用 CDN、不换版本。

**为什么用 core build 而不是 full build**：只需要**写**能力（`book_new` / `sheet_add_aoa` /
`encode_range` / `write`），core build 437KB ≈ full build 951KB 的一半。
core build **不含解析能力**（`XLSX.read`）—— 本仓只导出、不导入，用不上。

**谁在用**：`resources/js/lib/export.js` 的 `ensureSheetJs()` —— 列表页导出 **xlsx / xls** 两种格式
（`xls` = 同一个 downloader 把 `writeOptions.bookType` 换成 `'biff8'`）。csv / pdf 不需要它。

> ⚠️ 改动这个文件前先看 `docs/admin/后台表格规范.md` §11（导出规范）。
