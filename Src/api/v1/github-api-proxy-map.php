<?php

require_once 'session_validator.php';
require_once '../../vendor/autoload.php';

use GuiBranco\ProjectsMonitor\Library\GitHubApiProxy;
use GuiBranco\ProjectsMonitor\Library\GitHubApiProxyRange;
use GuiBranco\ProjectsMonitor\Library\ErrorReporter;

// The github-api-proxy flow map (calling host → user agent → endpoint) as
// SVG, fetched server-side because the proxy's stats API needs its bearer
// token. ?range=1h|24h|7d|30d|90d (anything else is 24h), ?theme=light|dark.
$rangeKey = null;
if (isset($_GET["range"]) === true) {
    $rangeKey = (string) $_GET["range"];
}

$theme = "dark";
if (isset($_GET["theme"]) === true && $_GET["theme"] === "light") {
    $theme = "light";
}

$range = new GitHubApiProxyRange($rangeKey);

try {
    $svg = (new GitHubApiProxy())->getFlowMap($range, $theme);
} catch (\Throwable $e) {
    $context = [
                "reason"    => $e->getMessage(),
                "exception" => $e,
               ];
    (new ErrorReporter())->error("GitHub API proxy flow map failed to load: {reason}", $context, "github-api-proxy");
    // 502, not 401/403: the page must say the map is unavailable, not show the session-expired modal.
    http_response_code(502);
    echo json_encode(["error" => "GitHub API proxy flow map unavailable"]);
    exit();
}

// $svg is not request data: it is github-api-proxy's own rendering, and
// getFlowMap() refuses any document with scripts, event handlers, links,
// entities or styles that load content (GitHubApiProxy::unsafeSvgReason).
header("Content-Type: image/svg+xml; charset=UTF-8");
// The proxy renders each map at most once a minute; the browser may reuse it as long.
header("Cache-Control: private, max-age=60");
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'");
echo $svg;
