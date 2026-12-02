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
 * and icons exported from design tools pass (their editor data, such as
 * Inkscape's and Illustrator's, is in namespaces browsers ignore).
 *
 * inspect() also says why a file is refused: one with active content
 * (scripts, event handlers, javascript: links, entities) is DANGEROUS and
 * worth a security event; one that only uses something the allowlist
 * can't vouch for (an external image, a font) is UNSUPPORTED.
 *
 * @internal
 */
final class SafeSvg
{
    private const SVG_NAMESPACE = 'http://www.w3.org/2000/svg';

    private const XLINK_NAMESPACE = 'http://www.w3.org/1999/xlink';

    private const XML_NAMESPACE = 'http://www.w3.org/XML/1998/namespace';

    private const FRAGMENT_PATTERN = '/^#[A-Za-z_][A-Za-z0-9_.:-]*$/';

    public const SAFE = 'safe';

    public const UNSUPPORTED = 'unsupported';

    public const DANGEROUS = 'dangerous';

    /**
     * Namespaces of editor data (Inkscape, Sodipodi, Illustrator, Sketch,
     * Affinity, RDF/Creative Commons/Dublin Core metadata). Browsers neither
     * render nor run elements and attributes in them, so they're allowed
     * as they are; elements inside them are still checked.
     */
    private const INERT_NAMESPACES = [
        'http://www.inkscape.org/namespaces/inkscape',
        'http://sodipodi.sourceforge.net/DTD/sodipodi-0.dtd',
        'http://www.w3.org/1999/02/22-rdf-syntax-ns#',
        'http://creativecommons.org/ns#',
        'http://web.resource.org/cc/',
        'http://purl.org/dc/elements/1.1/',
        'http://purl.org/dc/terms/',
        'http://www.bohemiancoding.com/sketch/ns',
        'http://www.serif.com/',
    ];

    /** Illustrator's namespaces all start with this. */
    private const ADOBE_NAMESPACE_PREFIX = 'http://ns.adobe.com/';

    /** What <animate> may change: geometry and paint, never a link or a style. */
    private const ANIMATABLE_ATTRIBUTES = [
        'opacity', 'fill-opacity', 'stroke-opacity', 'stroke-width', 'stroke-dashoffset', 'stroke-dasharray',
        'r', 'rx', 'ry', 'cx', 'cy', 'x', 'y', 'x1', 'y1', 'x2', 'y2', 'width', 'height', 'offset',
        'stop-opacity', 'stop-color', 'fill', 'stroke', 'd', 'points', 'stddeviation', 'visibility', 'display',
    ];

    /** What <animateTransform> may change. */
    private const TRANSFORM_ATTRIBUTES = ['transform', 'gradienttransform', 'patterntransform'];

    /** At-rules allowed in a <style>: neither loads anything. */
    private const ALLOWED_AT_RULES = ['media', 'keyframes', '-webkit-keyframes'];

    /** Raster images an <image> may embed: none of them can run code. */
    private const DATA_IMAGE_PATTERN = '/^data:image\/(?:png|jpe?g|gif|webp);base64,[A-Za-z0-9+\/=\s]+$/';

    /** Static SVG elements permitted by the allowlist. */
    private const ALLOWED_ELEMENTS = [
        'svg', 'g', 'defs', 'symbol', 'use', 'a', 'switch', 'title', 'desc', 'metadata', 'view',
        'circle', 'ellipse', 'line', 'path', 'polygon', 'polyline', 'rect',
        'text', 'tspan', 'tref', 'textpath',
        'clippath', 'mask', 'marker', 'pattern', 'lineargradient', 'radialgradient', 'stop', 'solidcolor', 'style',
        'image', 'animate', 'animatetransform', 'foreignobject',
        'filter', 'feblend', 'fecolormatrix', 'fecomponenttransfer', 'fecomposite', 'feconvolvematrix',
        'fediffuselighting', 'fedisplacementmap', 'fedistantlight', 'fedropshadow', 'feflood',
        'fefunca', 'fefuncb', 'fefuncg', 'fefuncr', 'fegaussianblur', 'femerge', 'femergenode',
        'femorphology', 'feoffset', 'fepointlight', 'fespecularlighting', 'fespotlight', 'fetile', 'feturbulence',
    ];

    /** Elements allowed to carry a local #fragment href reference. */
    private const FRAGMENT_HREF_ELEMENTS = [
        'use', 'lineargradient', 'radialgradient', 'pattern', 'textpath', 'filter', 'image', 'animate', 'animatetransform',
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
        'enable-background', 'clip', 'systemlanguage', 'requiredfeatures', 'requiredextensions',
        'attributename', 'attributetype', 'from', 'to', 'by', 'dur', 'begin', 'end', 'repeatcount', 'repeatdur',
        'calcmode', 'keytimes', 'keysplines', 'additive', 'accumulate', 'restart', 'min', 'max',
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
        return self::inspect($svg) === self::SAFE;
    }

    /**
     * SAFE, UNSUPPORTED (refused, but nothing in it runs code) or
     * DANGEROUS (it has active content).
     *
     * @return self::SAFE|self::UNSUPPORTED|self::DANGEROUS
     */
    public static function inspect(string $svg): string
    {
        if (self::passesAllowlist($svg)) {
            return self::SAFE;
        }

        return self::looksActive($svg) ? self::DANGEROUS : self::UNSUPPORTED;
    }

    /** Signs of content that runs code or reads files, for telling an attack from an unusual export. */
    private static function looksActive(string $svg): bool
    {
        $decoded = html_entity_decode($svg, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $squashed = (string) preg_replace('/[\x00-\x20\x7F]+/', '', $decoded);
        $withoutDecl = (string) preg_replace('/^\s*(?:\xEF\xBB\xBF)?<\?xml\s[^?]*\?>/', '', $svg, 1);
        // Illustrator's "preserve editing" exports declare their namespaces as entities (<!ENTITY ns_svg "http://…">): refused, but no attack.
        $svg = (string) preg_replace('/<!ENTITY\s+ns_[A-Za-z0-9_]+\s+"https?:\/\/[^"<>%&]*">/', '', $svg);
        $svg = (string) preg_replace('/<!DOCTYPE\s+svg\s+PUBLIC\s+"[^"]*"\s+"[^"]*"\s*\[\s*\]>/i', '', $svg);
        $svg = (string) preg_replace('/&ns_[A-Za-z0-9_]+;/', 'http://ns.invalid/', $svg);

        return str_contains($withoutDecl, '<?')
            || preg_match('/<!(?:ENTITY|ELEMENT|ATTLIST)\b|<!DOCTYPE[^>]*\[/i', $svg) === 1
            || preg_match('/<(?:[\w.-]+:)?(?:script|foreignobject|iframe|embed|object|handler|listener|set)\b/i', $decoded) === 1
            || preg_match('/[\s"\'\/]on[a-z]+\s*=/i', $decoded) === 1
            || preg_match('/(?:javascript|vbscript|livescript):|data:(?:text\/html|application\/xhtml|image\/svg)|-moz-binding|behavior:|expression\(|@import/i', $squashed) === 1
            || preg_match('/attributename\s*=\s*["\']?\s*(?:[\w.-]+:)?(?:href|style)\b/i', $decoded) === 1
            || str_contains($svg, 'http://www.w3.org/1999/xhtml');
    }

    private static function passesAllowlist(string $svg): bool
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
        if ($dom->doctype !== null && ! self::emptySubset($dom->doctype)) {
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
                if (! self::emptySubset($child)) {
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

    /** libxml reports no internal subset as null, an empty one ("<!DOCTYPE svg []>") as "". */
    private static function emptySubset(DOMDocumentType $doctype): bool
    {
        return $doctype->internalSubset === null || $doctype->internalSubset === '';
    }

    private static function allowedElement(DOMElement $element): bool
    {
        // Editor data: never rendered or run. What's inside it is still walked, and its
        // attributes are still kept from event handlers and script links (in case the
        // SVG's source is ever put into an HTML page, where a foreignObject's is HTML).
        if (self::inertNamespace($element->namespaceURI)) {
            foreach ($element->attributes as $attribute) {
                if (str_starts_with(strtolower((string) $attribute->localName), 'on') || self::hasScriptScheme($attribute->value)) {
                    return false;
                }
            }

            return true;
        }
        if (! self::allowedNamespace($element->namespaceURI, allowXlink: false)) {
            return false;
        }
        $tag = strtolower((string) $element->localName);
        if (! in_array($tag, self::ALLOWED_ELEMENTS, true)) {
            return false;
        }
        // A browser's stylesheet is the style element's own text: nothing else may be in it to hide text from this check.
        if ($tag === 'style') {
            $css = '';
            foreach ($element->childNodes as $child) {
                if (! $child instanceof DOMText) {
                    return false;
                }
                $css .= $child->data;
            }
            if (! self::isSafeCss($css)) {
                return false;
            }
        }
        if (($tag === 'animate' || $tag === 'animatetransform') && ! self::safeAnimationTarget($tag, $element)) {
            return false;
        }
        // Illustrator's "preserve editing" data sits in a <foreignObject>: allowed only when everything in it is editor data.
        if ($tag === 'foreignobject' && ! self::holdsOnlyEditorData($element)) {
            return false;
        }

        foreach ($element->attributes as $attribute) {
            if (! self::allowedAttribute($tag, $attribute)) {
                return false;
            }
        }

        return true;
    }

    private static function holdsOnlyEditorData(DOMElement $element): bool
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMText || $child instanceof DOMComment) {
                continue;
            }
            if (! $child instanceof DOMElement || ! self::inertNamespace($child->namespaceURI) || ! self::holdsOnlyEditorData($child)) {
                return false;
            }
        }

        return true;
    }

    private static function safeAnimationTarget(string $tag, DOMElement $element): bool
    {
        $target = strtolower(trim($element->getAttribute('attributeName')));

        return in_array($target, $tag === 'animatetransform' ? self::TRANSFORM_ATTRIBUTES : self::ANIMATABLE_ATTRIBUTES, true);
    }

    private static function allowedAttribute(string $tag, DOMAttr $attribute): bool
    {
        if (self::inertNamespace($attribute->namespaceURI)) {
            return true;
        }
        if (! self::allowedNamespace($attribute->namespaceURI, allowXlink: true)) {
            return false;
        }
        $name = strtolower((string) $attribute->localName);
        if ($name === '' || str_starts_with($name, 'on')) {
            return false;
        }
        // data-* attributes (Illustrator's data-name) are inert.
        if (preg_match('/^data-[a-z0-9_.-]+$/', $name) === 1) {
            return true;
        }
        if (! in_array($name, self::ALLOWED_ATTRIBUTES, true) && preg_match('/^aria-[a-z0-9-]+$/', $name) !== 1) {
            return false;
        }

        $value = $attribute->value;
        if ($name === 'href') {
            if ($tag === 'a') {
                return self::isSafeLinkHref($value);
            }
            if ($tag === 'image' && preg_match(self::DATA_IMAGE_PATTERN, trim($value)) === 1) {
                return true;
            }
            if (in_array($tag, self::FRAGMENT_HREF_ELEMENTS, true)) {
                return preg_match(self::FRAGMENT_PATTERN, trim($value)) === 1;
            }

            return false;
        }
        if ($name === 'values' && $tag === 'fecolormatrix') {
            return preg_match('/^[\s,\d.+-]+$/', $value) === 1;
        }
        if ($name === 'values' && $tag !== 'animate' && $tag !== 'animatetransform') {
            return false;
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

    private static function hasScriptScheme(string $value): bool
    {
        $squashed = (string) preg_replace('/[\x00-\x20\x7F]+/', '', html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return preg_match('/(?:javascript|vbscript|livescript):/i', $squashed) === 1;
    }

    /** CSS without its comments, as a browser reads it: a comment never starts inside a string. Null for one that isn't closed. */
    private static function withoutCssComments(string $css): ?string
    {
        $out = '';
        $quote = null;
        $length = strlen($css);
        for ($i = 0; $i < $length; $i++) {
            $char = $css[$i];
            if ($quote !== null) {
                $out .= $char;
                if ($char === $quote) {
                    $quote = null;
                }
            } elseif ($char === '"' || $char === "'") {
                $quote = $char;
                $out .= $char;
            } elseif ($char === '/' && ($css[$i + 1] ?? '') === '*') {
                $end = strpos($css, '*/', $i + 2);
                if ($end === false) {
                    return null;
                }
                $i = $end + 1;
            } else {
                $out .= $char;
            }
        }

        return $out;
    }

    private static function inertNamespace(?string $namespace): bool
    {
        return $namespace !== null && (in_array($namespace, self::INERT_NAMESPACES, true) || str_starts_with($namespace, self::ADOBE_NAMESPACE_PREFIX));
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
        // Comments go first (a browser reads one as a break between tokens), so a keyword split by one is caught joined up.
        $css = self::withoutCssComments($css);
        if ($css === null || str_contains($css, '\\') || str_contains($css, '<') || str_contains($css, '&#')) {
            return false;
        }
        // Functions that load an image without url().
        if (preg_match('/(?:image-set|image|cross-fade|element|src)\s*\(/i', $css) === 1) {
            return false;
        }
        // Only at-rules that load nothing: @media, @keyframes.
        $at = preg_match_all('/@/', $css);
        $named = preg_match_all('/@([A-Za-z-]+)/', $css, $rules);
        if ($at !== $named) {
            return false;
        }
        foreach ($rules[1] as $rule) {
            if (! in_array(strtolower($rule), self::ALLOWED_AT_RULES, true)) {
                return false;
            }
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
