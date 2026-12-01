<?php

declare(strict_types=1);

namespace Sunrice\Admin\Media;

use DOMAttr;
use DOMComment;
use DOMDocument;
use DOMDocumentType;
use DOMElement;
use DOMEntity;
use DOMEntityReference;
use DOMNode;
use DOMProcessingInstruction;
use DOMText;

/**
 * Whether an SVG is free of anything that runs code. Media is served from
 * the app's own domain, so a script in an SVG opened directly would run
 * with the app's (and the admin's) origin.
 *
 * It refuses rather than cleans: nothing is silently changed, and logos
 * and icons exported from design tools pass.
 *
 * @internal
 */
final class SafeSvg
{
    private const SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

    private const XLINK_NAMESPACE = 'http://www.w3.org/1999/xlink';

    private const XML_NAMESPACE = 'http://www.w3.org/XML/1998/namespace';

    private const FRAGMENT_PATTERN = '/^#[A-Za-z_][A-Za-z0-9_.:-]*$/';

    /** Static SVG elements permitted by the allowlist. */
    private const ALLOWED_ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'a', 'switch', 'title', 'desc', 'metadata', 'view',
        'circle', 'ellipse', 'line', 'path', 'polygon', 'polyline', 'rect',
        'text', 'tspan', 'tref', 'textpath',
        'clippath', 'mask', 'marker', 'pattern', 'lineargradient', 'radialgradient', 'stop', 'solidcolor', 'style',
        'filter', 'feblend', 'fecolormatrix', 'fecomponenttransfer', 'fecomposite', 'feconvolvematrix',
        'fediffuselighting', 'fedisplacementmap', 'fedistantlight', 'fedropshadow', 'feflood',
        'fefunca', 'fefuncb', 'fefuncg', 'fefuncr', 'fegaussianblur', 'femerge', 'femergenode',
        'femorphology', 'feoffset', 'fepointlight', 'fespecularlighting', 'fespotlight', 'fetile', 'feturbulence',
    ];

    /** Elements allowed to carry a local #fragment href reference. */
    private const FRAGMENT_HREF_ELEMENTS = [
        'use', 'lineargradient', 'radialgradient', 'pattern', 'textpath', 'filter',
    ];

    /** Attributes permitted by the allowlist (plus aria-*). */
    private const ALLOWED_ATTRIBUTES = [
        'id', 'class', 'style', 'viewbox', 'preserveaspectratio', 'width', 'height',
        'x', 'y', 'x1', 'y1', 'x2', 'y2', 'cx', 'cy', 'r', 'rx', 'ry', 'd', 'points', 'pathlength',
        'transform', 'transform-origin', 'fill', 'fill-opacity', 'fill-rule',
        'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit',
        'stroke-dasharray', 'stroke-dashoffset', 'stroke-opacity', 'opacity', 'color',
        'color-interpolation', 'color-interpolation-filters', 'stop-color', 'stop-opacity', 'offset',
        'gradientunits', 'gradienttransform', 'spreadmethod', 'fx', 'fy', 'fr',
        'clip-path', 'clip-rule', 'mask', 'maskunits', 'maskcontentunits',
        'filter', 'filterunits', 'primitiveunits', 'patternunits', 'patterncontentunits', 'patterntransform',
        'marker-start', 'marker-mid', 'marker-end', 'markerunits', 'markerwidth', 'markerheight', 'refx', 'refy', 'orient',
        'font-family', 'font-size', 'font-weight', 'font-style', 'font-variant', 'font-stretch',
        'letter-spacing', 'word-spacing', 'text-anchor', 'text-decoration',
        'dominant-baseline', 'alignment-baseline', 'baseline-shift', 'writing-mode', 'direction', 'unicode-bidi',
        'dx', 'dy', 'rotate', 'textlength', 'lengthadjust', 'startoffset', 'method', 'spacing', 'side',
        'display', 'visibility', 'overflow', 'vector-effect', 'shape-rendering', 'image-rendering', 'text-rendering',
        'paint-order', 'mix-blend-mode', 'isolation', 'tabindex', 'role', 'focusable', 'lang', 'space',
        'xmlns', 'version', 'baseprofile', 'title', 'href', 'target', 'rel',
        'in', 'in2', 'result', 'mode', 'type', 'values', 'stddeviation', 'edge-mode', 'edgemode',
        'k1', 'k2', 'k3', 'k4', 'operator', 'arithmetic', 'radius', 'order', 'kernelmatrix', 'divisor', 'bias',
        'targetx', 'targety', 'preservealpha', 'surfacescale', 'specularconstant', 'specularexponent',
        'diffuseconstant', 'azimuth', 'elevation', 'pointsatx', 'pointsaty', 'pointsatz', 'limitingconeangle',
        'basefrequency', 'numoctaves', 'seed', 'stitchtiles', 'flood-color', 'flood-opacity', 'lighting-color',
        'slope', 'intercept', 'amplitude', 'exponent', 'tablevalues', 'scale', 'xchannelselector', 'ychannelselector',
    ];

    /**
     * Its size from the root element: the viewBox's width and height, else
     * numeric width and height attributes (px or none), rounded; nulls
     * when it says neither.
     *
     * @return array{0: int|null, 1: int|null}
     */
    public static function dimensions(string $svg): array
    {
        if (preg_match('/<svg\b[^>]*>/i', $svg, $root) !== 1) {
            return [null, null];
        }
        $attribute = fn (string $name): ?string => preg_match('/\s'.$name.'\s*=\s*["\']([^"\']*)["\']/i', $root[0], $m) === 1 ? trim($m[1]) : null;
        $box = preg_split('/[\s,]+/', $attribute('viewBox') ?? '') ?: [];
        if (count($box) === 4 && is_numeric($box[2]) && is_numeric($box[3]) && (float) $box[2] > 0 && (float) $box[3] > 0) {
            return [max(1, (int) round((float) $box[2])), max(1, (int) round((float) $box[3]))];
        }
        $width = preg_replace('/px$/i', '', $attribute('width') ?? '');
        $height = preg_replace('/px$/i', '', $attribute('height') ?? '');

        return is_numeric($width) && is_numeric($height) && (float) $width > 0 && (float) $height > 0
            ? [max(1, (int) round((float) $width)), max(1, (int) round((float) $height))]
            : [null, null];
    }

    public static function isSafe(string $svg): bool
    {
        if (preg_match('/<!(?:ENTITY|ELEMENT|ATTLIST)\b|<!DOCTYPE[^>]*\[/i', $svg) === 1) {
            return false;
        }
        // Only one optional leading XML declaration is allowed; reject PHP tags, xml-stylesheet, and all other processing instructions.
        $withoutBom = preg_replace('/^\xEF\xBB\xBF/', '', $svg) ?? $svg;
        $withoutDecl = preg_replace(
            '/^\s*<\?xml\s+version\s*=\s*["\']1\.[01]["\'](?:\s+encoding\s*=\s*["\'][A-Za-z0-9._-]+["\'])?(?:\s+standalone\s*=\s*["\'](?:yes|no)["\'])?\s*\?>/',
            '',
            $withoutBom,
            1,
        );
        if (! is_string($withoutDecl) || str_contains($withoutDecl, '<?')) {
            return false;
        }

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        try {
            $loaded = $dom->loadXML($svg, LIBXML_NONET | LIBXML_COMPACT);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        if (! $loaded || ! $dom->documentElement instanceof DOMElement) {
            return false;
        }
        if ($dom->doctype !== null && $dom->doctype->internalSubset !== '') {
            return false;
        }
        if (strtolower((string) $dom->documentElement->localName) !== 'svg' || ! self::allowedNamespace($dom->documentElement->namespaceURI, allowXlink: false)) {
            return false;
        }

        return self::walkNodes($dom);
    }

    private static function walkNodes(DOMNode $node): bool
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMProcessingInstruction || $child instanceof DOMEntityReference || $child instanceof DOMEntity) {
                return false;
            }
            if ($child instanceof DOMDocumentType) {
                if ($child->internalSubset !== '') {
                    return false;
                }

                continue;
            }
            if ($child instanceof DOMText || $child instanceof DOMComment) {
                continue;
            }
            if (! $child instanceof DOMElement || ! self::allowedElement($child) || ! self::walkNodes($child)) {
                return false;
            }
        }

        return true;
    }

    private static function allowedElement(DOMElement $element): bool
    {
        if (! self::allowedNamespace($element->namespaceURI, allowXlink: false)) {
            return false;
        }
        $tag = strtolower((string) $element->localName);
        if (! in_array($tag, self::ALLOWED_ELEMENTS, true)) {
            return false;
        }
        if ($tag === 'style' && ! self::isSafeCss($element->textContent)) {
            return false;
        }

        foreach ($element->attributes as $attribute) {
            if (! self::allowedAttribute($tag, $attribute)) {
                return false;
            }
        }

        return true;
    }

    private static function allowedAttribute(string $tag, DOMAttr $attribute): bool
    {
        if (! self::allowedNamespace($attribute->namespaceURI, allowXlink: true)) {
            return false;
        }
        $name = strtolower((string) $attribute->localName);
        if ($name === '' || str_starts_with($name, 'on')) {
            return false;
        }
        if (! in_array($name, self::ALLOWED_ATTRIBUTES, true) && preg_match('/^aria-[a-z0-9-]+$/', $name) !== 1) {
            return false;
        }

        $value = $attribute->value;
        if ($name === 'href') {
            if ($tag === 'a') {
                return self::isSafeLinkHref($value);
            }
            if (in_array($tag, self::FRAGMENT_HREF_ELEMENTS, true)) {
                return preg_match(self::FRAGMENT_PATTERN, trim($value)) === 1;
            }

            return false;
        }
        if ($name === 'values') {
            return $tag === 'fecolormatrix' && preg_match('/^[\s,\d.+-]+$/', $value) === 1;
        }
        if ($name === 'style') {
            return self::isSafeCss($value);
        }
        if (in_array($name, ['title', 'aria-label', 'd'], true)) {
            return true;
        }
        if (str_contains($value, '\\') || preg_match('/(?:javascript|vbscript|expression)\s*[:(]/i', $value) === 1) {
            return false;
        }
        if (preg_match('/url\s*\(/i', $value) === 1) {
            return self::hasOnlyLocalFragmentUrls($value);
        }

        return true;
    }

    private static function allowedNamespace(?string $namespace, bool $allowXlink): bool
    {
        $allowed = ['', self::SVG_NAMESPACE];
        if ($allowXlink) {
            $allowed[] = self::XLINK_NAMESPACE;
            $allowed[] = self::XML_NAMESPACE;
        }

        return $namespace === null || in_array($namespace, $allowed, true);
    }

    private static function isSafeLinkHref(string $value): bool
    {
        $trimmed = trim($value);
        if (preg_match(self::FRAGMENT_PATTERN, $trimmed) === 1) {
            return true;
        }
        $clean = (string) preg_replace('/[\x00-\x20\x7F]+/', '', $trimmed);
        if ($clean === '' || str_contains($clean, '\\') || str_starts_with($clean, '//')) {
            return false;
        }
        $scheme = parse_url($clean, PHP_URL_SCHEME);

        return is_string($scheme) && in_array(strtolower($scheme), ['http', 'https', 'mailto'], true);
    }

    private static function isSafeCss(string $css): bool
    {
        if (str_contains($css, '\\') || str_contains($css, '@') || str_contains($css, '/*') || str_contains($css, '<') || str_contains($css, '>') || str_contains($css, '&#')) {
            return false;
        }
        if (preg_match('/(?:javascript|vbscript|expression|behavior|-moz-binding|data\s*:)/i', $css) === 1) {
            return false;
        }
        if (preg_match('/url\s*\(/i', $css) === 1) {
            return self::hasOnlyLocalFragmentUrls($css);
        }

        return true;
    }

    private static function hasOnlyLocalFragmentUrls(string $value): bool
    {
        $opened = preg_match_all('/url\s*\(/i', $value);
        $matched = preg_match_all('/url\s*\(([^)]*)\)/i', $value, $matches);
        if ($opened === false || $matched === false || $opened !== $matched) {
            return false;
        }
        foreach ($matches[1] as $target) {
            $target = trim($target);
            if (strlen($target) >= 2 && (($target[0] === '"' && str_ends_with($target, '"')) || ($target[0] === "'" && str_ends_with($target, "'")))) {
                $target = trim(substr($target, 1, -1));
            }
            if (preg_match(self::FRAGMENT_PATTERN, $target) !== 1) {
                return false;
            }
        }

        return true;
    }
}
