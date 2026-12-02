<?php

namespace GuiBranco\ProjectsMonitor\Library;

/**
 * Client for the github-api-proxy (guibranco/github-api-proxy) stats API —
 * the Go service every GitHub API call goes through, which records who
 * called what and when, plus each caller's rate limits. Its admin listener
 * is bearer-token protected (Admin--ApiToken in Grimoire) and limited to the
 * proxy's network allow-list, which includes this host.
 */
class GitHubApiProxy extends BearerTokenApiClient
{
    /**
     * Total transfer timeout per call, in seconds; even if all seven calls
     * of one refresh ran to the limit, they would end inside the
     * dashboard's 60-second refresh.
     */
    private const TIMEOUT_SECONDS = 8;


    /**
     * Loads the API URL and token from githubApiProxy.secrets.php. The URL
     * must be HTTPS (the bearer token is the proxy's admin token).
     *
     * @throws SecretsFileNotFoundException When the secrets file is missing.
     * @throws RequestException             When the URL is not HTTPS.
     */
    public function __construct()
    {
        $this->initialise(
            'githubApiProxy.secrets.php',
            'githubApiProxyUrl',
            'githubApiProxyToken',
            self::TIMEOUT_SECONDS,
            true
        );

    }//end __construct()


    /**
     * Name used in error messages.
     *
     * @return string
     */
    protected function serviceName(): string
    {
        return 'GitHub API proxy';

    }//end serviceName()


    /**
     * Returns the `data` member of a stats API response.
     *
     * @param string $endpoint Path (and query) relative to the API base URL.
     *
     * @return array
     *
     * @throws RequestException When the response has no `data` member.
     */
    private function getData(string $endpoint): array
    {
        $body = $this->doGet($endpoint);
        if (isset($body['data']) === false || is_array($body['data']) === false) {
            throw new RequestException(
                'GitHub API proxy response has no data member: GET '.$endpoint
            );
        }

        return $body['data'];

    }//end getData()


    /**
     * Everything the dashboard shows for the proxy, rendered by
     * GitHubApiProxyPresenter: the range's totals, timeline and callers,
     * plus each caller's current GitHub rate limits and the service's
     * health (version, database, allow-list); and, rendered by
     * GitHubApiProxyTrafficPresenter, the range's busiest routes and its
     * requests grouped by token, route and status (top 50).
     *
     * @param GitHubApiProxyRange|null $range Time range; defaults to the last 24 hours.
     *
     * @return array
     *
     * @throws RequestException When any stats call fails.
     */
    public function getDashboard(?GitHubApiProxyRange $range = null): array
    {
        $range  = ($range ?? new GitHubApiProxyRange());
        $period = 'period='.$range->period();

        $summary    = $this->getData('api/v1/summary?'.$period);
        $timeline   = $this->getData('api/v1/timeline?'.$period.'&bucket='.$range->bucket());
        $callers    = $this->getData('api/v1/callers?'.$period.'&limit=50');
        $rateLimits = $this->getData('api/v1/rate-limits');
        $routes     = $this->getData('api/v1/routes?'.$period.'&limit=50');
        $requests   = $this->getData('api/v1/route-usage?'.$period.'&limit=50');
        $health     = $this->doGet('health');

        $presenter = new GitHubApiProxyPresenter();
        $traffic   = new GitHubApiProxyTrafficPresenter();

        $dashboard = $presenter->present($summary, $timeline, $callers, $rateLimits, $health, $range);

        return array_merge($dashboard, $traffic->present($routes, $requests));

    }//end getDashboard()


    /**
     * The proxy's flow map for a range: an SVG flow diagram of calling host →
     * user agent → GitHub endpoint, drawn by the proxy (GET /api/v1/map.svg)
     * without a background so the dashboard's own surface shows through.
     *
     * @param GitHubApiProxyRange|null $range Time range; defaults to the last 24 hours.
     * @param string                   $theme "light" or "dark" (anything else is "dark", the dashboard default).
     *
     * @return string The SVG document.
     *
     * @throws RequestException When the call fails or the answer is not an SVG.
     */
    public function getFlowMap(?GitHubApiProxyRange $range = null, string $theme = 'dark'): string
    {
        $range = ($range ?? new GitHubApiProxyRange());
        if ($theme !== 'light') {
            $theme = 'dark';
        }

        $endpoint = 'api/v1/map.svg?period='.$range->period().'&theme='.$theme.'&transparent=true';

        $headers = [];
        foreach ($this->headers as $header) {
            if (stripos($header, 'Accept:') !== 0) {
                $headers[] = $header;
            }
        }

        $headers[] = 'Accept: image/svg+xml';

        $response = $this->request->get($this->apiUrl.$endpoint, $headers);
        $status   = $response->getStatusCode();
        $body     = (string) $response->getBody();

        if ($status !== 200) {
            $error = $body;
            if ($status === -1) {
                $error = $response->getMessage();
            }

            throw new RequestException(
                'Request to '.$this->serviceName().' failed: GET '.$endpoint.' ('.$status.'): '.$error
            );
        }

        if (preg_match('/^\s*(<\?xml[^>]*>\s*)?<svg[\s>]/', $body) !== 1) {
            throw new RequestException(
                'GitHub API proxy flow map is not an SVG document: GET '.$endpoint
            );
        }

        $problem = self::unsafeSvgReason($body);
        if ($problem !== null) {
            throw new RequestException(
                'GitHub API proxy flow map refused ('.$problem.'): GET '.$endpoint
            );
        }

        return $body;

    }//end getFlowMap()


    /**
     * Elements an SVG shown on the dashboard must not contain: anything that
     * runs script, embeds other documents or links elsewhere.
     */
    private const UNSAFE_SVG_ELEMENTS = [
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
    public static function unsafeSvgReason(string $svg): ?string
    {
        if (stripos($svg, '<!DOCTYPE') !== false || stripos($svg, '<!ENTITY') !== false) {
            return 'DOCTYPE or entity declarations are not allowed';
        }

        $root = self::parseSvgRoot($svg);
        if ($root === null) {
            return 'not well-formed SVG';
        }

        $reason = self::unsafeElementReason($root);
        foreach ($root->getElementsByTagName('*') as $element) {
            $reason = ($reason ?? self::unsafeElementReason($element));
        }

        return $reason;

    }//end unsafeSvgReason()


    /**
     * Parses an SVG document without network access and returns its <svg>
     * root, or null when it is not well-formed or has another root.
     *
     * @param string $svg SVG document.
     *
     * @return \DOMElement|null
     */
    private static function parseSvgRoot(string $svg): ?\DOMElement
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
    private static function unsafeElementReason(\DOMElement $element): ?string
    {
        $name = strtolower($element->localName);
        if (in_array($name, self::UNSAFE_SVG_ELEMENTS, true) === true) {
            return 'element <'.$name.'>';
        }

        if ($name === 'style' && self::isActiveStyle($element->textContent) === true) {
            return 'style loads external content';
        }

        $reason = null;
        foreach ($element->attributes as $attribute) {
            $reason = ($reason ?? self::unsafeAttributeReason($attribute));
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
    private static function unsafeAttributeReason(\DOMAttr $attribute): ?string
    {
        $name = strtolower($attribute->nodeName);
        if (str_starts_with($name, 'on') === true || in_array($name, ['href', 'xlink:href', 'src'], true) === true) {
            return 'attribute '.$name;
        }

        if ($name === 'style' && self::isActiveStyle($attribute->value) === true) {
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
    private static function isActiveStyle(string $css): bool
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
