<?php
declare(strict_types=1);

namespace app\service;

/**
 * 富文本白名单净化
 *
 * 商品详情、激活说明、弹窗提示等字段允许运营粘贴 HTML，但绝不能把
 * <script>、onerror、javascript: 原样存库并在管理端/C 端用 v-html 渲染。
 *
 * 这里采用「白名单标签 + 白名单属性」的保守策略：
 *   - 未知标签一律拆掉标签、保留文字（避免整段内容消失）
 *   - script/style/iframe/object/form/svg 等危险容器整体删除
 *   - a/img 的 URL 只允许 http(s)、mailto/tel、站内路径
 *   - 所有 on* 事件属性删除；style 里禁止 url()/expression 等
 *
 * 不依赖第三方库，避免为了一个净化器再引入一套 HTML 解析依赖。
 */
final class HtmlSanitizer
{
    /** 允许保留的标签 */
    private const ALLOWED_TAGS = [
        'p', 'br', 'div', 'span', 'strong', 'b', 'em', 'i', 'u', 's', 'del', 'ins',
        'ul', 'ol', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'blockquote', 'pre', 'code', 'hr',
        'a', 'img',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
        'figure', 'figcaption',
    ];

    /** 危险容器：连同内容一起删除 */
    private const DROP_TAGS = [
        'script', 'style', 'iframe', 'frame', 'frameset', 'object', 'embed',
        'applet', 'form', 'input', 'button', 'textarea', 'select', 'option',
        'meta', 'link', 'base', 'svg', 'math', 'template', 'noscript',
    ];

    /** 允许保留的属性 */
    private const ALLOWED_ATTRS = [
        'href', 'src', 'alt', 'title', 'width', 'height', 'class', 'style',
        'target', 'rel', 'colspan', 'rowspan', 'align',
    ];

    /**
     * 带缓存的清洗（C 端商品详情等高频繁场景）
     *
     * 用内容 md5 做缓存键：产品详情一改，键自然变化，旧缓存自动失效，
     * 不需要在任何保存入口登记失效逻辑。TTL 只是清理兜底。
     */
    public static function cleanCached(?string $html): string
    {
        $html = (string) $html;
        if ($html === '') {
            return '';
        }
        $key = 'htmlclean:' . md5($html);
        try {
            $hit = \think\facade\Cache::get($key);
            if (is_string($hit)) {
                return $hit;
            }
        } catch (\Throwable) {
            // 缓存不可用不影响主流程
        }
        $out = self::clean($html);
        try {
            \think\facade\Cache::set($key, $out, 604800); // 7 天
        } catch (\Throwable) {
        }
        return $out;
    }

    public static function clean(?string $html): string
    {
        $html = (string) $html;
        if (trim($html) === '') {
            return '';
        }

        if (!class_exists(\DOMDocument::class)) {
            return self::fallback($html);
        }

        $previous = libxml_use_internal_errors(true);
        try {
            $doc = new \DOMDocument('1.0', 'UTF-8');
            // 用固定 id 包一层，避免 DOMDocument 自动补 html/body
            $wrapped = '<?xml encoding="UTF-8"><div id="__hz_sanitize_root__">' . $html . '</div>';
            $ok = $doc->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
            if (!$ok) {
                return self::fallback($html);
            }

            $root = null;
            $xpath = new \DOMXPath($doc);
            $nodes = $xpath->query('//*[@id="__hz_sanitize_root__"]');
            if ($nodes !== false && $nodes->length > 0) {
                $root = $nodes->item(0);
            }
            if (!$root instanceof \DOMElement) {
                return self::fallback($html);
            }

            self::walk($root);

            $out = '';
            foreach ($root->childNodes as $child) {
                $out .= $doc->saveHTML($child);
            }
            return trim($out);
        } catch (\Throwable) {
            return self::fallback($html);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** 递归净化 */
    private static function walk(\DOMNode $node): void
    {
        if (!$node->hasChildNodes()) {
            return;
        }

        // 先复制一份 childNodes，遍历过程中会删除/移动节点
        $children = [];
        foreach ($node->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child instanceof \DOMElement) {
                $tag = strtolower($child->tagName);

                if (in_array($tag, self::DROP_TAGS, true)) {
                    $node->removeChild($child);
                    continue;
                }

                self::walk($child);

                if (!in_array($tag, self::ALLOWED_TAGS, true)) {
                    self::unwrap($child);
                    continue;
                }

                self::cleanAttributes($child);
                continue;
            }

            // 注释、CDATA、处理指令一律删除；文本节点保留
            if ($child instanceof \DOMComment || $child instanceof \DOMProcessingInstruction) {
                $node->removeChild($child);
            }
        }
    }

    /** 去掉标签但保留子节点 */
    private static function unwrap(\DOMElement $el): void
    {
        $parent = $el->parentNode;
        if (!$parent) {
            return;
        }
        while ($el->firstChild) {
            $parent->insertBefore($el->firstChild, $el);
        }
        $parent->removeChild($el);
    }

    private static function cleanAttributes(\DOMElement $el): void
    {
        $remove = [];
        foreach ($el->attributes as $attr) {
            $name = strtolower($attr->nodeName);
            $value = (string) $attr->nodeValue;

            if (str_starts_with($name, 'on')) {
                $remove[] = $attr->nodeName;
                continue;
            }
            if (!in_array($name, self::ALLOWED_ATTRS, true)) {
                $remove[] = $attr->nodeName;
                continue;
            }

            if ($name === 'href' || $name === 'src') {
                if (!self::safeUrl($value, $name === 'src')) {
                    $remove[] = $attr->nodeName;
                    continue;
                }
            }

            if ($name === 'target' && !in_array(strtolower(trim($value)), ['_blank', '_self'], true)) {
                $remove[] = $attr->nodeName;
                continue;
            }

            if ($name === 'style') {
                $style = self::cleanStyle($value);
                if ($style === '') {
                    $remove[] = $attr->nodeName;
                } else {
                    $el->setAttribute('style', $style);
                }
                continue;
            }

            if (in_array($name, ['width', 'height'], true) && !preg_match('/^\d{1,5}(%|px)?$/i', trim($value))) {
                $remove[] = $attr->nodeName;
            }
        }

        foreach ($remove as $name) {
            $el->removeAttribute($name);
        }

        // 新窗口打开的外链补 rel，避免 window.opener 被利用
        if (strtolower($el->tagName) === 'a' && strtolower($el->getAttribute('target')) === '_blank') {
            $rel = strtolower($el->getAttribute('rel'));
            if (!str_contains($rel, 'noopener')) {
                $el->setAttribute('rel', trim($rel . ' noopener noreferrer'));
            }
        }
    }

    /** 只允许 http(s)、mailto/tel、站内路径 */
    private static function safeUrl(string $url, bool $isSrc): bool
    {
        $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        // 去掉控制字符（包括 \0、换行、制表），防止 `java\nscript:`
        $url = preg_replace('/[\x00-\x20\x7F]+/', '', $url) ?? '';
        if ($url === '') {
            return false;
        }

        $lower = strtolower($url);
        if (str_starts_with($lower, 'http://') || str_starts_with($lower, 'https://')) {
            return true;
        }
        if (!$isSrc && (str_starts_with($lower, 'mailto:') || str_starts_with($lower, 'tel:'))) {
            return true;
        }
        // 站内绝对路径 / 相对路径 / 锚点；协议相对地址也按外链处理
        if (str_starts_with($url, '/') || str_starts_with($url, '#')) {
            return !str_starts_with($url, '//') || $isSrc;
        }

        return false;
    }

    /** 允许有限的排版样式，禁止 url()/expression/behavior 等 */
    private static function cleanStyle(string $style): string
    {
        $style = trim($style);
        if ($style === '') {
            return '';
        }
        $bad = ['url(', 'expression', 'behavior', '@import', '-moz-binding', 'javascript:', 'vbscript:', 'data:'];
        $lower = strtolower($style);
        foreach ($bad as $needle) {
            if (str_contains($lower, $needle)) {
                return '';
            }
        }
        // 去控制字符，限制长度，避免塞入超长样式
        $style = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $style) ?? '';
        return mb_substr(trim($style), 0, 1000);
    }

    /** DOM 不可用时的保守兜底 */
    private static function fallback(string $html): string
    {
        $html = strip_tags($html, '<p><br><strong><b><em><i><u><s><ul><ol><li><h1><h2><h3><h4><h5><h6><blockquote><pre><code><hr><a><img><table><thead><tbody><tfoot><tr><th><td><div><span>');
        $html = preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? '';
        $html = preg_replace('/(href|src)\s*=\s*(["\']?)\s*javascript:[^"\'>\s]*/i', '$1="#"', $html) ?? '';
        return trim($html);
    }
}
