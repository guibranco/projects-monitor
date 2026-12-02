<?php

require_once 'session_validator.php';
require_once '../../vendor/autoload.php';

use GuiBranco\ProjectsMonitor\Library\IdlePullRequestsFeed;
use GuiBranco\ProjectsMonitor\Library\WebhooksEndpoint;

$feed = new IdlePullRequestsFeed();
(new WebhooksEndpoint())->respond(fn () => $feed->fetch($feed->normalizeFilter(($_GET["filter"] ?? null))), "pull-requests/idle");
