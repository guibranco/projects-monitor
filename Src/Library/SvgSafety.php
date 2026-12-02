<?php

namespace GuiBranco\ProjectsMonitor\Library;

/**
 * Decides whether an SVG document is safe to show on the dashboard: it must
 * parse as XML without a DOCTYPE (no entities), have an <svg> root, and carry
 * no active elements, event handlers, links or styles that load or run
 * anything. Used for the github-api-proxy flow map, which draws none of
 * these; the check keeps a compromised or misconfigured upstream from
 * reaching the page.
 */
class SvgSafety
{

    /**
     * Elements an SVG shown on the dashboard must not contain: anything that
     * runs script, embeds other documents or links elsewhere.
     */
    private const UNSAFE_ELEMENTS = [
                                         'script',
                                         'foreignobject',
                                         'iframe',
                                         'object',
                                         'embed',
                                         'a',
                                         'use',
                                         'image',
                                         'handler',
                                         'listener',
                                        ];


    /**
     * Why an SVG document is unsafe to serve to the dashboard, or null when it
     * is safe: it must parse as XML without a DOCTYPE (no entities), have an
     * <svg> root, and carry no active elements, event handlers, links or
     * styles that load or run anything. The proxy draws none of these; this
     * keeps a compromised or misconfigured upstream from reaching the page.
     *
     * @param string $svg SVG document.
     *
     * @return string|null
     */
    public function refusalReason(string $svg): ?string
    {
        if (stripos($svg, '<!DOCTYPE') !== false || stripos($svg, '<!ENTITY') !== false) {
            return 'DOCTYPE or entity declarations are not allowed';
        }

        $root = $this->parseSvgRoot($svg);
        if ($root === null) {
            return 'not well-formed SVG';
        }

        $reason = $this->unsafeElementReason($root);
        foreach ($root->getElementsByTagName('*') as $element) {
            $reason = ($reason ?? $this->unsafeElementReason($element));
        }

        return $reason;

    }//end refusalReason()


    /**
     * Parses an SVG document without network access and returns its <svg>
     * root, or null when it is not well-formed or has another root.
     *
     * @param string $svg SVG document.
     *
     * @return \DOMElement|null
     */
    private function parseSvgRoot(string $svg): ?\DOMElement
    {
        $previous = libxml_use_internal_errors(true);
        $document = new \DOMDocument();
        $loaded   = $document->loadXML($svg, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $document->documentElement;
        if ($loaded === false || $root === null || strtolower($root->localName) !== 'svg') {
            return null;
        }

        return $root;

    }//end parseSvgRoot()


    /**
     * Why one element is unsafe (its name, a style that loads content, or an
     * unsafe attribute), or null when it is safe.
     *
     * @param \DOMElement $element Element.
     *
     * @return string|null
     */
    private function unsafeElementReason(\DOMElement $element): ?string
    {
        $name = strtolower($element->localName);
        if (in_array($name, self::UNSAFE_ELEMENTS, true) === true) {
            return 'element <'.$name.'>';
        }

        if ($name === 'style' && $this->isActiveStyle($element->textContent) === true) {
            return 'style loads external content';
        }

        $reason = null;
        foreach ($element->attributes as $attribute) {
            $reason = ($reason ?? $this->unsafeAttributeReason($attribute));
        }

        return $reason;

    }//end unsafeElementReason()


    /**
     * Why one attribute is unsafe (an event handler, a link or source, or a
     * style that loads content), or null when it is safe.
     *
     * @param \DOMAttr $attribute Attribute.
     *
     * @return string|null
     */
    private function unsafeAttributeReason(\DOMAttr $attribute): ?string
    {
        $name = strtolower($attribute->nodeName);
        if (str_starts_with($name, 'on') === true || in_array($name, ['href', 'xlink:href', 'src'], true) === true) {
            return 'attribute '.$name;
        }

        if ($name === 'style' && $this->isActiveStyle($attribute->value) === true) {
            return 'style loads external content';
        }

        return null;

    }//end unsafeAttributeReason()


    /**
     * Whether CSS text could load or run anything: url(), expression(),
     * javascript:, any at-rule other than @media (e.g. @import, @font-face),
     * or any backslash escape, which CSS lets spell those constructs in
     * disguise (@im\port). The proxy's styles use none of them.
     *
     * @param string $css CSS text.
     *
     * @return boolean
     */
    private function isActiveStyle(string $css): bool
    {
        if (str_contains($css, '\\') === true) {
            return true;
        }

        if (preg_match('/url\s*\(|expression\s*\(|javascript:/i', $css) === 1) {
            return true;
        }

        return preg_match('/@(?!media\b)/i', $css) === 1;

    }//end isActiveStyle()


}//end class
