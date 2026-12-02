<?php
declare(strict_types=1);

namespace OpenGraph\Branding;

use DOMAttr;
use DOMDocument;
use DOMElement;
use DOMNode;
use OpenGraph\Core\HttpException;

/**
 * Allowlist SVG sanitiser: keeps only drawing elements and presentation
 * attributes, drops scripts, event handlers, foreignObject, animations,
 * external references and entity declarations.
 *
 * Defence in depth: sanitised SVGs are also served with a CSP sandbox that
 * forbids scripts (see BrandingController::serve), and pages show them via <img>.
 */
final class SvgSanitizer
{
    private const SVG_NS = 'http://www.w3.org/2000/svg';
    private const XLINK_NS = 'http://www.w3.org/1999/xlink';
    private const XML_NS = 'http://www.w3.org/XML/1998/namespace';

    private const ELEMENTS = [
        'svg', 'g', 'a', 'switch', 'defs', 'symbol', 'use', 'title', 'desc', 'style',
        'path', 'rect', 'circle', 'ellipse', 'line', 'polyline', 'polygon',
        'text', 'tspan', 'textpath', 'image', 'marker', 'pattern', 'clippath', 'mask',
        'lineargradient', 'radialgradient', 'stop',
        'filter', 'feblend', 'fecolormatrix', 'fecomponenttransfer', 'fecomposite', 'fedropshadow',
        'feflood', 'fefunca', 'fefuncb', 'fefuncg', 'fefuncr', 'fegaussianblur', 'femerge',
        'femergenode', 'femorphology', 'feoffset', 'fetile',
    ];

    public static function sanitize(string $svg): string
    {
        if (preg_match('/<!ENTITY/i', $svg)) {
            throw new HttpException(422, 'SVG com declarações de entidade não é permitido.');
        }
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        // No LIBXML_NOENT / LIBXML_DTDLOAD: entities are not expanded and external DTDs are not fetched.
        $ok = $doc->loadXML($svg, LIBXML_NONET | LIBXML_COMPACT | LIBXML_NOBLANKS);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->documentElement;
        if (!$ok || !$root || strtolower($root->localName) !== 'svg') {
            throw new HttpException(422, 'SVG inválido (XML malformado).');
        }
        if ($root->namespaceURI !== self::SVG_NS) {
            throw new HttpException(422, 'SVG inválido: falta xmlns="http://www.w3.org/2000/svg".');
        }
        self::clean($root);

        $out = $doc->saveXML($root);
        if ($out === false || $out === '') {
            throw new HttpException(422, 'SVG vazio após a sanitização.');
        }
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . $out;
    }

    private static function clean(DOMElement $el): void
    {
        // Attributes
        /** @var list<DOMAttr> $attrs */
        $attrs = iterator_to_array($el->attributes ?? []);
        foreach ($attrs as $a) {
            if (!self::attributeAllowed($el, $a)) {
                $el->removeAttributeNode($a);
            }
        }
        // Children
        foreach (iterator_to_array($el->childNodes) as $child) {
            /** @var DOMNode $child */
            switch ($child->nodeType) {
                case XML_ELEMENT_NODE:
                    /** @var DOMElement $child */
                    $name = strtolower($child->localName);
                    if ($child->namespaceURI !== self::SVG_NS || !in_array($name, self::ELEMENTS, true)) {
                        $el->removeChild($child);
                        break;
                    }
                    if ($name === 'style' && !self::styleSafe($child->textContent)) {
                        $el->removeChild($child);
                        break;
                    }
                    self::clean($child);
                    break;
                case XML_TEXT_NODE:
                case XML_CDATA_SECTION_NODE:
                    break;
                default:
                    // comments, processing instructions, entity references...
                    $el->removeChild($child);
            }
        }
    }

    private static function attributeAllowed(DOMElement $el, DOMAttr $a): bool
    {
        $name = strtolower($a->localName);
        $ns = $a->namespaceURI;
        $value = (string) $a->value;
        if (str_starts_with($name, 'on')) {
            return false; // event handlers
        }
        if ($ns !== null && $ns !== self::XLINK_NS && $ns !== self::XML_NS) {
            return false; // editor metadata (inkscape:, sodipodi:, ...)
        }
        if ($ns === self::XML_NS && $name !== 'space' && $name !== 'lang') {
            return false;
        }
        if ($name === 'href') {
            return self::hrefSafe($el, $value);
        }
        if ($ns === self::XLINK_NS) {
            return false; // xlink:show, xlink:actuate...
        }
        return self::valueSafe($value);
    }

    private static function hrefSafe(DOMElement $el, string $v): bool
    {
        $v = trim($v);
        if (str_starts_with($v, '#')) {
            return strtolower($el->localName) !== 'image';
        }
        // Embedded raster images only.
        return strtolower($el->localName) === 'image'
            && (bool) preg_match('#^data:image/(png|jpe?g|gif|webp);base64,[A-Za-z0-9+/=\s]+$#', $v);
    }

    private static function valueSafe(string $v): bool
    {
        $n = strtolower(preg_replace('/[\s\x00-\x1f]+/', '', $v) ?? '');
        if (str_contains($n, 'javascript:') || str_contains($n, 'vbscript:') || str_contains($n, 'expression(')
            || str_contains($n, '@import') || str_contains($n, 'data:text')) {
            return false;
        }
        // url(...) may only point to fragments inside the document.
        if (preg_match_all('/url\(([^)]*)\)/', $n, $m)) {
            foreach ($m[1] as $target) {
                if (!str_starts_with(trim($target, "'\""), '#')) {
                    return false;
                }
            }
        }
        return true;
    }

    private static function styleSafe(string $css): bool
    {
        return self::valueSafe($css) && !str_contains($css, '<');
    }

    /** @return array{0:?int,1:?int} */
    public static function dimensions(string $svg): array
    {
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $root = $doc->documentElement;
        if (!$root) {
            return [null, null];
        }
        $w = (float) $root->getAttribute('width');
        $h = (float) $root->getAttribute('height');
        if ((!$w || !$h) && preg_match('/^\s*[-\d.]+[\s,]+[-\d.]+[\s,]+([\d.]+)[\s,]+([\d.]+)\s*$/', $root->getAttribute('viewBox'), $m)) {
            $w = (float) $m[1];
            $h = (float) $m[2];
        }
        return [$w > 0 ? (int) round($w) : null, $h > 0 ? (int) round($h) : null];
    }
}
