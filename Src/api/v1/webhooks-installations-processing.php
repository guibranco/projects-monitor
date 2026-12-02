<?php

require_once 'session_validator.php';
require_once '../../vendor/autoload.php';

use GuiBranco\ProjectsMonitor\Library\Webhooks;
use GuiBranco\ProjectsMonitor\Library\WebhooksEndpoint;

(new WebhooksEndpoint())->respond(fn () => (new Webhooks())->getInstallationsProcessing(), "installations/processing");
