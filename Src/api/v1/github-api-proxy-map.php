<?php

require_once 'session_validator.php';
require_once '../../vendor/autoload.php';

use GuiBranco\ProjectsMonitor\Library\ErrorReporter;
use GuiBranco\ProjectsMonitor\Library\GitHubApiProxy;
use GuiBranco\ProjectsMonitor\Library\GitHubApiProxyMapEndpoint;

// The github-api-proxy flow map (calling host → user agent → endpoint) as
// SVG, fetched server-side because the proxy's stats API needs its bearer
// token. ?range=1h|24h|7d|30d|90d (anything else is 24h), ?theme=light|dark.
// The logic, including the SVG safety check, is in GitHubApiProxyMapEndpoint.
$endpoint = new GitHubApiProxyMapEndpoint(
    static fn(): GitHubApiProxy => new GitHubApiProxy(),
    static function (string $message, array $context): void {
        (new ErrorReporter())->error($message, $context, 'github-api-proxy');
    }
);
$answer   = $endpoint->respond($_GET);

http_response_code($answer['status']);
foreach ($answer['headers'] as $header) {
    header($header);
}

echo $answer['body'];
