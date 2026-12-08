<?php

namespace Goldnead\Marketing\Support;

use DOMComment;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMProcessingInstruction;
use DOMXPath;

/**
 * Takes the personal and the active parts out of a campaign's HTML before it
 * goes on the open web.
 *
 * The input is already the campaign text alone (no layout, so no footer), and
 * already rendered with neutral variables. What is left to remove is what a
 * campaign author may have written into the text itself, and because the text
 * is written in a control panel and shown to strangers on the site's own
 * origin, this is an **allowlist**, not a blocklist: an element or attribute
 * that is not named here is not carried over.
 *
 *  - Elements: the ones a mail text is made of (paragraphs, headings, lists,
 *    tables, links, images, inline emphasis). An unknown element is unwrapped:
 *    its text stays, the element does not. Active or loading elements (script,
 *    style, iframe, form, video, audio, source, frame, applet, canvas, svg,
 *    template and the like) go with everything inside them.
 *  - Attributes: a short list per purpose. Everything else, `srcset`,
 *    `background`, `ping`, `poster`, `data-*`, event handlers, is gone.
 *    `style` stays, minus any value that loads something (`url(`, `@import`,
 *    `expression`) and minus a one-pixel size.
 *  - Addresses: only http(s), mailto, tel, same-site paths and in-page anchors.
 *  - Comments and processing instructions: removed. An Outlook conditional
 *    comment around a link that was left in the source is the classic way a
 *    personal link survives a filter that only looks at elements.
 *
 * What acts for one recipient goes: unsubscribe and preference links (by path
 * segment, and by the addresses this installation actually builds for a
 * subscriber, passed in as `$personalPrefixes`), an empty or `#` link, a link
 * through this addon's own tracking endpoints, a one-pixel image. The anchor
 * is dropped with its text. "Abmelden" without its link is a word with nothing
 * behind it, and a "manage preferences" sentence on a public page addresses
 * somebody who is not there.
 */
class PublicIssueHtml
{
    /** Elements removed with everything inside them. */
    private const DROPPED_ELEMENTS = [
        'script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button',
        'select', 'textarea', 'link', 'meta', 'base', 'svg', 'math', 'noscript',
        'video', 'audio', 'source', 'picture', 'track', 'frame', 'frameset', 'applet',
        'canvas', 'template', 'head', 'title',
    ];

    /** Elements that are kept. Anything else is unwrapped. */
    private const ALLOWED_ELEMENTS = [
        'a', 'b', 'blockquote', 'br', 'caption', 'center', 'code', 'col', 'colgroup', 'div',
        'em', 'figcaption', 'figure', 'font', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'hr', 'i', 'img',
        'li', 'ol', 'p', 'pre', 's', 'small', 'span', 'strike', 'strong', 'sub', 'sup', 'table',
        'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'u', 'ul',
    ];

    /** @var array<string, array<int, string>> Attributes kept, per element; `*` is every element. */
    private const ALLOWED_ATTRIBUTES = [
        '*' => ['style', 'title', 'align', 'lang', 'dir'],
        'a' => ['href', 'target', 'rel'],
        'img' => ['src', 'alt', 'width', 'height'],
        'table' => ['width', 'border', 'cellpadding', 'cellspacing', 'bgcolor'],
        'td' => ['width', 'colspan', 'rowspan', 'valign', 'bgcolor'],
        'th' => ['width', 'colspan', 'rowspan', 'valign', 'bgcolor'],
        'tr' => ['bgcolor'],
        'font' => ['color', 'size', 'face'],
        'ol' => ['start', 'type'],
        'col' => ['width', 'span'],
    ];

    /**
     * An address that belongs to one recipient, by path segment, so that an
     * article called `/artikel/preference-of-singers` is left alone.
     */
    private const PERSONAL_PATH = '#(?:^|/)(?:unsubscribe|unsub|optout|abmeld\w*|austragen|preferences?|preference-center|praeferenz\w*|manage-subscription)(?=/|\?|\#|$)#i';

    /**
     * @param  array<int, string>  $personalPrefixes  the start of every address this
     *                                                installation builds for one
     *                                                subscriber (unsubscribe, preference
     *                                                page, tracking endpoints); a link
     *                                                that begins with one is removed.
     */
    public static function clean(string $html, array $personalPrefixes = []): string
    {
        $html = trim($html);

        if ($html === '') {
            return '';
        }

        $previous = libxml_use_internal_errors(true);

        // The text goes into a body: a stray closing tag in it has nothing to
        // close and is ignored, where a wrapper div of our own would be closed
        // by it and the rest of the text dropped without a word.
        $document = new DOMDocument('1.0', 'UTF-8');
        $document->loadHTML(
            '<?xml encoding="utf-8" ?><html><body>'.$html.'</body></html>',
            LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING,
        );

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $body = $document->getElementsByTagName('body')->item(0);

        if (! $body instanceof DOMElement) {
            return '';
        }

        $xpath = new DOMXPath($document);

        // Comments and processing instructions, wherever they sit.
        foreach (iterator_to_array($xpath->query('//comment() | //processing-instruction()') ?: []) as $node) {
            if ($node instanceof DOMComment || $node instanceof DOMProcessingInstruction) {
                $node->parentNode?->removeChild($node);
            }
        }

        foreach (self::DROPPED_ELEMENTS as $tag) {
            self::remove($body->getElementsByTagName($tag));
        }

        // Document order, children before parents: unwrapping a parent first
        // would move children out of the list being walked.
        $elements = array_reverse(iterator_to_array($body->getElementsByTagName('*')));

        foreach ($elements as $element) {
            if (! in_array(strtolower($element->tagName), self::ALLOWED_ELEMENTS, true)) {
                self::unwrap($element);

                continue;
            }

            if (self::isPersonalLink($element, $personalPrefixes) || self::isTrackingImage($element, $personalPrefixes)) {
                $element->parentNode?->removeChild($element);

                continue;
            }

            self::filterAttributes($element);
        }

        $out = '';

        foreach ($body->childNodes as $child) {
            $out .= $document->saveHTML($child);
        }

        return trim($out);
    }

    /** @param  array<int, string>  $personalPrefixes */
    private static function isPersonalLink(DOMElement $element, array $personalPrefixes): bool
    {
        if (strtolower($element->tagName) !== 'a') {
            return false;
        }

        $href = trim($element->getAttribute('href'));

        if ($href === '' || $href === '#') {
            return true;
        }

        if (preg_match(self::PERSONAL_PATH, (string) parse_url($href, PHP_URL_PATH)) === 1) {
            return true;
        }

        foreach ($personalPrefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($href, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<int, string>  $personalPrefixes */
    private static function isTrackingImage(DOMElement $element, array $personalPrefixes): bool
    {
        if (strtolower($element->tagName) !== 'img') {
            return false;
        }

        $src = trim($element->getAttribute('src'));

        // No address a browser can fetch safely, nothing to show.
        if ($src === '' || ! self::isSafeAddress($src, forImage: true)) {
            return true;
        }

        if (self::isOnePixel($element->getAttribute('width'), $element->getAttribute('height'), $element->getAttribute('style'))) {
            return true;
        }

        foreach ($personalPrefixes as $prefix) {
            if ($prefix !== '' && str_starts_with($src, $prefix)) {
                return true;
            }
        }

        return false;
    }

    private static function isOnePixel(string $width, string $height, string $style): bool
    {
        foreach ([$width, $height] as $value) {
            $value = strtolower(trim($value));

            if ($value !== '' && in_array(rtrim($value, 'px'), ['0', '1'], true)) {
                return true;
            }
        }

        return preg_match('/(?:^|;)\s*(?:width|height)\s*:\s*[01](?:px)?\s*(?:;|$)/i', $style) === 1;
    }

    private static function filterAttributes(DOMElement $element): void
    {
        $tag = strtolower($element->tagName);
        $allowed = array_merge(self::ALLOWED_ATTRIBUTES['*'], self::ALLOWED_ATTRIBUTES[$tag] ?? []);

        foreach (iterator_to_array($element->attributes) as $attribute) {
            $name = strtolower($attribute->name);
            $value = $attribute->value;

            $keep = in_array($name, $allowed, true);

            if ($keep && $name === 'style') {
                $keep = preg_match('/url\s*\(|@import|expression|behavio(?:u)?r|javascript:|-moz-binding/i', $value) !== 1
                    && ! self::isOnePixel('', '', $value);
            }

            if ($keep && ($name === 'href' || $name === 'src')) {
                $keep = self::isSafeAddress($value, forImage: $name === 'src');
            }

            if ($keep && $name === 'target') {
                $keep = $value === '_blank';
            }

            if (! $keep) {
                $element->removeAttribute($attribute->name);
            }
        }

        if ($tag === 'a' && $element->getAttribute('target') === '_blank') {
            $element->setAttribute('rel', 'noopener noreferrer');
        }
    }

    /** http(s), mailto, tel, a same-site path or an in-page anchor; an image may not be mailto or tel. */
    private static function isSafeAddress(string $address, bool $forImage = false): bool
    {
        $normalized = strtolower((string) preg_replace('/[\s\x00-\x1f]+/', '', html_entity_decode($address)));

        if (str_starts_with($normalized, '//')) {
            return false;
        }

        if (preg_match('#^([a-z][a-z0-9+.-]*):#', $normalized, $scheme) === 1) {
            return in_array($scheme[1], $forImage ? ['http', 'https'] : ['http', 'https', 'mailto', 'tel'], true);
        }

        return true;
    }

    /** @param  \DOMNodeList<DOMNode>|false  $nodes */
    private static function remove($nodes): void
    {
        if ($nodes === false) {
            return;
        }

        // A live list shrinks as it is edited; take a copy first.
        foreach (iterator_to_array($nodes) as $node) {
            $node->parentNode?->removeChild($node);
        }
    }

    /** Replace an element with its children: the words stay, the element goes. */
    private static function unwrap(DOMElement $element): void
    {
        $parent = $element->parentNode;

        if ($parent === null) {
            return;
        }

        while ($element->firstChild !== null) {
            $child = $element->firstChild;

            $parent->insertBefore($child, $element);
        }

        $parent->removeChild($element);
    }
}
