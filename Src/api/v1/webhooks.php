<?php

require_once 'session_validator.php';
require_once '../../vendor/autoload.php';

use GuiBranco\ProjectsMonitor\Library\Webhooks;
use GuiBranco\ProjectsMonitor\Library\WebhooksEndpoint;

$allowedFilters = ['all', 'mine'];
$feedOptionsFilter = isset($_GET["feedOptionsFilter"]) && in_array($_GET["feedOptionsFilter"], $allowedFilters)
    ? $_GET["feedOptionsFilter"]
    : "all";

(new WebhooksEndpoint())->respond(fn () => (new Webhooks())->getDashboard($feedOptionsFilter), "github");
