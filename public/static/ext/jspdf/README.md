# jsPDF + jspdf-autotable（PDF 导出用）

后台列表页 **PDF 导出**的两件套。Tabulator 内置的 `pdf` downloader 就是它们：
`new jsPDF(...)` → `doc.autoTable({head, body})` → `doc.output("arraybuffer")`。

| 文件 | 版本 | 许可 | 来源 |
| --- | --- | --- | --- |
| `jspdf.umd.min.js` | 2.5.2 | MIT | https://github.com/parallax/jsPDF |
| `jspdf.plugin.autotable.min.js` | 3.8.4 | MIT | https://github.com/simonbengtsson/jsPDF-AutoTable |

**为什么 vendored 而不是走 CDN**：项目约定第三方资源统一放 `public/static/ext/`，不用 CDN、不换版本。

## 中文字库在 `public/static/font/`

> ⚠️ **字库不在这个目录** —— 已统一收进 `public/static/font/`（所有中文字体的集中地）。
> PDF 导出用的是 `public/static/font/NotoSansSC-subset.ttf`
> （Noto Sans SC 0.20.3 子集，SIL OFL 1.1，许可原文见 `public/static/font/OFL.txt`）。

同一目录还有 `NotoSansSC.ttf`（常用字子集，给证书 PDF / 二维码海报用）——
**两份并存、用途不同，不要合并**：PDF 导出的列表内容任意（可能是生僻字）→ 要完整 GB2312；
证书/海报只出常用字 → 用子集那份。

## 为什么要带一份中文子集

jsPDF 内置字体只有 WinAnsi（**没有汉字**）→ 不内嵌中文字库的话，
导出的 PDF 里中文会**整片变空白**。子集覆盖：

- ASCII + Latin-1 补充 + 通用标点 + CJK 标点 + 全角形式
- **GB2312 全部 6763 汉字**（一级 3755 + 二级 3008）

体积 **2.2MB**（原始可变字体 17.7MB）。产物**已提交**，平时不用重新生成。

## 谁在用

`resources/js/lib/export.js` → `ensurePdfDeps()` + `ensureCjkFontBinary()` →
`exportPdf()`（把字库塞进 jsPDF 的 VFS：`addFileToVFS` → `addFont(..., 'Identity-H')`）。

> ⚠️ 字库 URL 是**硬编码字面量**（`CJK_FONT_SRC = '/static/font/NotoSansSC-subset.ttf'`），
> 移动字库文件**必须同步改这一行**，否则导出时 `fetch` 404 → 报「中文字体加载失败」。

> ⚠️ 加载顺序：**必须**先 jsPDF（挂 `window.jspdf`）再 autoTable（读 `window.jspdf` 注册
> `jsPDF.API.autoTable`）—— 动态 `<script defer>` 不保证执行顺序，故串行 `await`。
