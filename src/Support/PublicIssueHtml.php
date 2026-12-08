<?php

namespace Goldnead\Marketing\Support;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * Takes the personal and the active parts out of a campaign's HTML before it
 * goes on the open web.
 *
 * The input is already the campaign text alone (no layout, so no footer), and
 * already rendered with neutral variables. What is left to remove is what a
 * campaign author may have written into the text itself:
 *
 *  - anything that acts for one recipient: unsubscribe and preference links,
 *    an inert `#` link left over from an unresolved placeholder, a link
 *    through this addon's own tracking endpoints;
 *  - a tracking pixel: any image of one by one pixel, and any image served from
 *    this addon's endpoints;
 *  - anything that runs or loads: script, style, iframe, form, event handler
 *    attributes and `javascript:` addresses. The text is written in a control
 *    panel and shown to strangers on the site's own origin.
 *
 * The anchor is dropped with its text. "Abmelden" without its link is a word
 * with nothing behind it, and a "manage preferences" sentence on a public page
 * addresses somebody who is not there.
 */
class PublicIssueHtml
{
    /** Elements removed with everything inside them. */
    private const DROPPED_ELEMENTS = [
        'script', 'style', 'iframe', 'object', 'embed', 'form', 'input', 'button',
        'select', 'textarea', 'link', 'meta', 'base', 'svg', 'math', 'noscript',
    ];

    /** An address that belongs to one recipient, not to the issue. */
    private const PERSONAL_HREF = '#(/!/marketing/|unsubscribe|abmeld|austragen|preference|praeferenz|manage-subscription)#i';

    public static function clean(string $html): string
    {
        $html = trim($html);

        if ($html === '') {
            return '';
        }

        $previous = libxml_use_internal_errors(true);

        $document = new DOMDocument('1.0', 'UTF-8');
        $document->loadHTML(
            '<?xml encoding="utf-8" ?><div data-root="1">'.$html.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NOERROR | LIBXML_NOWARNING,
        );

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($document);
        $roots = $xpath->query('//div[@data-root="1"]');
        $root = $roots === false ? null : $roots->item(0);

        if (! $root instanceof DOMElement) {
            return '';
        }

        foreach (self::DROPPED_ELEMENTS as $tag) {
            self::remove($document->getElementsByTagName($tag));
        }

        self::removeWhere($xpath->query('//a', $root), function (DOMElement $a): bool {
            $href = trim($a->getAttribute('href'));

            return $href === '' || $href === '#' || preg_match(self::PERSONAL_HREF, $href) === 1;
        });

        self::removeWhere($xpath->query('//img', $root), function (DOMElement $img): bool {
            return self::isPixel($img) || preg_match('#/!/marketing/#', $img->getAttribute('src')) === 1;
        });

        self::stripActiveAttributes($xpath->query('//*', $root));

        $root->removeAttribute('data-root');

        $out = '';

        foreach ($root->childNodes as $child) {
            $out .= $document->saveHTML($child);
        }

        return trim($out);
    }

    private static function isPixel(DOMElement $img): bool
    {
        foreach (['width', 'height'] as $attribute) {
            $value = trim($img->getAttribute($attribute));

            if ($value !== '' && in_array(rtrim($value, 'px'), ['0', '1'], true)) {
                return true;
            }
        }

        return false;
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

    /**
     * @param  \DOMNodeList<DOMNode>|false  $nodes
     * @param  callable(DOMElement): bool  $when
     */
    private static function removeWhere($nodes, callable $when): void
    {
        if ($nodes === false) {
            return;
        }

        foreach (iterator_to_array($nodes) as $node) {
            if ($node instanceof DOMElement && $when($node)) {
                $node->parentNode?->removeChild($node);
            }
        }
    }

    /** @param  \DOMNodeList<DOMNode>|false  $nodes */
    private static function stripActiveAttributes($nodes): void
    {
        if ($nodes === false) {
            return;
        }

        foreach ($nodes as $node) {
            if (! $node instanceof DOMElement) {
                continue;
            }

            $drop = [];

            foreach ($node->attributes as $attribute) {
                $name = strtolower($attribute->name);
                $value = strtolower(preg_replace('/[\s\x00-\x1f]+/', '', $attribute->value) ?? '');

                if (str_starts_with($name, 'on')
                    || (in_array($name, ['href', 'src', 'action', 'formaction', 'xlink:href'], true)
                        && (str_starts_with($value, 'javascript:') || str_starts_with($value, 'data:text/html')))) {
                    $drop[] = $attribute->name;
                }
            }

            foreach ($drop as $name) {
                $node->removeAttribute($name);
            }
        }
    }
}
