<?php

namespace App\Common\Services\Html;

/**
 * HTML / URL 净化 —— **框架级**「原样输出」的最后一道闸。⚠️ **三条防线都要有**（写入前净化 / 输出前净化 / 后台编辑页回显前净化）—— 缺一条就漏；**用 DOM 白名单不用正则**（正则净化器能被绕过）；放**框架层**（插件各自引用，不互相依赖）。
 */
final class HtmlSanitizer
{
    /** 允许的标签（编辑器产出的 + 常见排版标签）。 */
    private const ALLOWED_TAGS = [
        'p', 'br', 'hr', 'span', 'div', 'section', 'article',
        'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'del', 'ins',
        'sub', 'sup', 'small', 'mark',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'ul', 'ol', 'li', 'dl', 'dt', 'dd',
        'blockquote', 'pre', 'code', 'kbd', 'samp',
        'a', 'img', 'figure', 'figcaption',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption', 'colgroup', 'col',
    ];

    /**
     * 标签 → 允许的属性。⚠️ **默认一个属性都不给**（`class` / `style` / `id` 都不放行）—— `style` 能带 `expression()` / `url(javascript:)`，`class` 能配合站内的 CSS 做点击劫持。
     */
    private const ALLOWED_ATTRS = [
        'a' => ['href', 'title', 'target', 'rel'],
        'img' => ['src', 'alt', 'title', 'width', 'height'],
        'td' => ['colspan', 'rowspan'],
        'th' => ['colspan', 'rowspan', 'scope'],
        'col' => ['span'],
        'colgroup' => ['span'],
        'ol' => ['start'],
    ];

    /** 整类禁止（**连内容一起丢**）——脚本宿主 / 表单 / 外链资源。 */
    private const DROP_TAGS = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed', 'applet',
        'form', 'input', 'button', 'select', 'option', 'textarea', 'label', 'fieldset',
        'link', 'meta', 'base', 'noscript', 'template', 'svg', 'math', 'xmp', 'plaintext',
    ];

    /** URL 属性允许的协议（绝对 URL 才查表；相对路径 / 锚点一律放行）。 */
    private const ALLOWED_SCHEMES = ['http', 'https', 'mailto', 'tel', 'ftp'];

    /** 允许的 `data:` 图片类型（**不含 svg** —— svg 能带脚本）。 */
    private const ALLOWED_DATA_IMAGE = ['png', 'jpeg', 'jpg', 'gif', 'webp', 'bmp'];

    /**
     * 净化 HTML —— 标签 / 属性白名单，危险 URL 一律摘掉。
     */
    public static function clean(?string $html): string
    {
        $html = (string) $html;

        if (trim($html) === '') {
            return '';
        }

        $document = self::parse($html);

        if ($document === null) {
            return '';   // 解析不出来 → 宁可不输出，也不原样吐出去
        }

        $body = $document->getElementsByTagName('body')->item(0);

        if (! $body instanceof \DOMElement) {
            return '';
        }

        self::walk($body);

        $out = '';

        foreach ($body->childNodes as $child) {
            $out .= (string) $document->saveHTML($child);
        }

        return trim($out);
    }

    /**
     * 净化 URL —— 用来做 `href` / `src`。⚠️ `javascript:` / `vbscript:` / `data:text/html` 一律判为不安全；`data:image/*` 只放行位图（**不含 svg**）。
     *
     * @return string 安全可用的 URL；不安全时返回空串（调用方按「无链接」处理）
     */
    public static function url(?string $url): string
    {
        $url = trim((string) $url);

        if ($url === '') {
            return '';
        }

        // ⚠️ 先把控制字符 / 空白去掉再判协议 —— `java\tscript:` 这类靠空白拆开的写法
        $probe = strtolower((string) preg_replace('/[\s\x00-\x1F]+/', '', $url));

        if (str_starts_with($probe, 'javascript:') || str_starts_with($probe, 'vbscript:')) {
            return '';
        }

        if (str_starts_with($probe, 'data:')) {
            return self::isSafeDataImage($probe) ? $url : '';
        }

        // 站内绝对路径 / 锚点 / 查询串 / 协议相对 → 放行
        if (str_starts_with($url, '/') || str_starts_with($url, '#') || str_starts_with($url, '?')) {
            return $url;
        }

        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $probe)) {
            $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

            return in_array($scheme, self::ALLOWED_SCHEMES, true) ? $url : '';
        }

        return $url;   // 相对路径（products/x.html）
    }

    /**
     * 解析 HTML —— 强制 UTF-8（不加编码声明会把中文当 latin1 → 乱码）。
     */
    private static function parse(string $html): ?\DOMDocument
    {
        $document = new \DOMDocument('1.0', 'UTF-8');

        $previous = libxml_use_internal_errors(true);

        // ⚠️ LIBXML_NONET：不让解析器去拉外部实体（XXE / SSRF）
        $loaded = $document->loadHTML(
            '<?xml encoding="UTF-8"?><body>'.$html.'</body>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        );

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $loaded ? $document : null;
    }

    /**
     * 递归处理一个节点的所有子节点。
     */
    private static function walk(\DOMNode $node): void
    {
        // ⚠️ 遍历**副本** —— 边遍历边删会跳过元素
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof \DOMComment) {
                $child->parentNode?->removeChild($child);

                continue;
            }

            if (! $child instanceof \DOMElement) {
                continue;
            }

            $tag = strtolower($child->nodeName);

            if (in_array($tag, self::DROP_TAGS, true)) {
                // 脚本宿主 / 表单类：连内容一起丢
                $child->parentNode?->removeChild($child);

                continue;
            }

            if (! in_array($tag, self::ALLOWED_TAGS, true)) {
                // 不在白名单 → **拆掉标签、保留文字内容**（unwrap）
                self::walk($child);
                self::unwrap($child);

                continue;
            }

            self::cleanAttributes($child, $tag);
            self::walk($child);
        }
    }

    /**
     * 按白名单清理属性。
     */
    private static function cleanAttributes(\DOMElement $element, string $tag): void
    {
        $allowed = self::ALLOWED_ATTRS[$tag] ?? [];

        foreach (iterator_to_array($element->attributes ?? []) as $attribute) {
            if (! $attribute instanceof \DOMAttr) {
                continue;
            }

            $name = strtolower($attribute->nodeName);

            // ① 事件处理器（onclick / onerror / onload …）—— **一律摘掉**
            if (str_starts_with($name, 'on')) {
                $element->removeAttribute($attribute->nodeName);

                continue;
            }

            // ② 不在白名单（style / class / id / srcset / formaction …）—— 摘掉
            if (! in_array($name, $allowed, true)) {
                $element->removeAttribute($attribute->nodeName);

                continue;
            }

            // ③ URL 属性 —— 协议校验
            if (in_array($name, ['href', 'src'], true)) {
                $safe = self::url((string) $attribute->nodeValue);

                if ($safe === '') {
                    $element->removeAttribute($attribute->nodeName);
                } elseif ($safe !== (string) $attribute->nodeValue) {
                    $element->setAttribute($attribute->nodeName, $safe);
                }
            }
        }

        // ④ `target="_blank"` 补 `rel="noopener"`（防 window.opener 反向操纵）
        if ($tag === 'a' && $element->getAttribute('target') === '_blank') {
            $element->setAttribute('rel', 'noopener noreferrer');
        }
    }

    /**
     * 拆掉元素、保留它的子节点（用于白名单外的标签）。
     */
    private static function unwrap(\DOMElement $element): void
    {
        $parent = $element->parentNode;

        if ($parent === null) {
            return;
        }

        while ($element->firstChild !== null) {
            $parent->insertBefore($element->firstChild, $element);
        }

        $parent->removeChild($element);
    }

    /**
     * `data:` URL 是不是一张安全的位图。
     */
    private static function isSafeDataImage(string $probe): bool
    {
        if (! preg_match('#^data:image/([a-z0-9+.\-]+)#i', $probe, $m)) {
            return false;
        }

        return in_array(strtolower($m[1]), self::ALLOWED_DATA_IMAGE, true);
    }
}
