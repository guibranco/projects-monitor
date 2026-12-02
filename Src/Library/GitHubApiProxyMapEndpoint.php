<?php

namespace GuiBranco\ProjectsMonitor\Library;

/**
 * The api/v1/github-api-proxy/map endpoint: reads ?range and ?theme, asks
 * github-api-proxy for its flow map and returns the HTTP answer to send.
 * The SVG is not request data: it is the proxy's own rendering, and
 * GitHubApiProxy::getFlowMap() refuses any document SvgSafety finds unsafe.
 * A failure is reported and answered with 502 (not 401/403, which would
 * show the dashboard's session-expired modal).
 */
class GitHubApiProxyMapEndpoint
{

    /**
     * Headers sent with the SVG: the proxy renders each map at most once a
     * minute, and nothing in the document may load or run anything.
     */
    private const SVG_HEADERS = [
                                 'Content-Type: image/svg+xml; charset=UTF-8',
                                 'Cache-Control: private, max-age=60',
                                 "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'",
                                ];

    /**
     * Builds the proxy client; called inside the error handling, because the
     * client's constructor fails when its secrets file is missing.
     *
     * @var callable(): GitHubApiProxy
     */
    private $makeProxy;

    /**
     * Called with (message, context) when the map cannot be loaded.
     *
     * @var callable
     */
    private $reportError;


    /**
     * @param callable $makeProxy   Builds the proxy client (callable(): GitHubApiProxy).
     * @param callable $reportError Called with (message, context) on failure.
     */
    public function __construct(callable $makeProxy, callable $reportError)
    {
        $this->makeProxy   = $makeProxy;
        $this->reportError = $reportError;

    }//end __construct()


    /**
     * The answer for a request's query parameters.
     *
     * @param array $query The request's query parameters ($_GET).
     *
     * @return array{status: int, headers: array<int, string>, body: string}
     */
    public function respond(array $query): array
    {
        $range = new GitHubApiProxyRange(self::stringParam($query, 'range'));
        $theme = 'dark';
        if (self::stringParam($query, 'theme') === 'light') {
            $theme = 'light';
        }

        try {
            $svg = ($this->makeProxy)()->getFlowMap($range, $theme);
        } catch (\Throwable $e) {
            ($this->reportError)(
                'GitHub API proxy flow map failed to load: {reason}',
                [
                 'reason'    => $e->getMessage(),
                 'exception' => $e,
                ]
            );

            return [
                    'status'  => 502,
                    'headers' => ['Content-Type: application/json; charset=UTF-8'],
                    'body'    => (string) json_encode(['error' => 'GitHub API proxy flow map unavailable']),
                   ];
        }

        return [
                'status'  => 200,
                'headers' => self::SVG_HEADERS,
                'body'    => $svg,
               ];

    }//end respond()


    /**
     * A query parameter as a string, or null when missing or not a string
     * (e.g. ?range[]=x).
     *
     * @param array  $query Query parameters.
     * @param string $name  Parameter name.
     *
     * @return string|null
     */
    private static function stringParam(array $query, string $name): ?string
    {
        if (isset($query[$name]) === false || is_string($query[$name]) === false) {
            return null;
        }

        return $query[$name];

    }//end stringParam()


}//end class
