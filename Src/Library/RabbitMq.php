<?php

namespace GuiBranco\ProjectsMonitor\Library;

use GuiBranco\Pancake\Request;
use GuiBranco\ProjectsMonitor\Library\Configuration;
use GuiBranco\Pancake\ShieldsIo;

class RabbitMq
{
    private const DEFAULT_PORT = 5672;

    private const SECRETS_FILE = __DIR__."/../secrets/rabbitMq.secrets.php";

    /**
     * The variables of each secrets file read, by file.
     *
     * @var array
     */
    private static $secrets = [];

    /**
     * Connection strings set by hand in the secrets file (local brokers, CI).
     *
     * @var array
     */
    private $fixedUrls = [];

    /**
     * Reads the connection strings of the CloudAMQP instances, or null when
     * no CloudAMQP API key is configured.
     *
     * @var CloudAmqp|null
     */
    private $cloudAmqp = null;

    /**
     * Every connection string, resolved on first use.
     *
     * @var array|null
     */
    private $connectionStrings = null;

    /**
     * Reports a failed discovery; a new ErrorReporter when null.
     *
     * @var ErrorReporter|null
     */
    private $reporter = null;

    private $request;

    /**
     * Reads rabbitMq.secrets.php, which may define $cloudAmqpApiKey (the
     * CloudAMQP customer API key, whose instances are discovered through the
     * API) and/or $rabbitMqConnectionStrings (fixed brokers). Both are used.
     *
     * @throws SecretsFileNotFoundException When the secrets file is missing.
     */
    public function __construct()
    {
        $config = new Configuration();
        $config->init();

        if (file_exists(self::SECRETS_FILE) === false) {
            throw new SecretsFileNotFoundException("File not found: rabbitMq.secrets.php");
        }

        $secrets = self::readSecrets(self::SECRETS_FILE);

        $this->request = new Request();
        $this->configure(
            ($secrets["rabbitMqConnectionStrings"] ?? null),
            ($secrets["cloudAmqpApiKey"] ?? null),
            ($secrets["cloudAmqpApiUrl"] ?? null)
        );
    }

    /**
     * The variables the secrets file defines, read once per process in
     * their own scope and kept, so every instance sees them (no globals).
     *
     * @param string $secretsFile The secrets file.
     *
     * @return array The variables, by name.
     */
    private static function readSecrets(string $secretsFile): array
    {
        if (isset(self::$secrets[$secretsFile]) === false) {
            self::$secrets[$secretsFile] = self::includeSecrets($secretsFile);
        }

        return self::$secrets[$secretsFile];
    }

    /**
     * Includes the secrets file and returns the variables it defines.
     *
     * @param string $secretsFile The secrets file.
     *
     * @return array The variables, by name.
     */
    private static function includeSecrets(string $secretsFile): array
    {
        include_once $secretsFile;

        $variables = get_defined_vars();
        unset($variables["secretsFile"]);

        return $variables;
    }

    /**
     * Sets the fixed brokers and, when an API key is given, the CloudAMQP
     * discovery, from the values of the secrets file.
     *
     * @param mixed $fixedUrls The fixed connection strings ($rabbitMqConnectionStrings).
     * @param mixed $apiKey    The CloudAMQP customer API key ($cloudAmqpApiKey).
     * @param mixed $apiUrl    The CloudAMQP API base URL override ($cloudAmqpApiUrl).
     *
     * @return void
     */
    private function configure($fixedUrls, $apiKey, $apiUrl): void
    {
        $this->fixedUrls = [];
        if (is_array($fixedUrls) === true) {
            $this->fixedUrls = array_values(array_filter($fixedUrls, "is_string"));
        }

        $this->cloudAmqp = null;
        if (is_string($apiKey) === false || $apiKey === "") {
            return;
        }

        if (is_string($apiUrl) === false || $apiUrl === "") {
            $apiUrl = CloudAmqp::API_URL;
        }

        $this->cloudAmqp = new CloudAmqp($apiKey, null, CloudAmqp::CACHE_FILE, $apiUrl);
    }

    /**
     * The fixed connection strings followed by those of the CloudAMQP
     * instances, without duplicates. When the CloudAMQP API cannot be read
     * and nothing is cached, the failure is reported and the fixed brokers
     * are still served.
     *
     * @return array
     */
    private function getConnectionStrings(): array
    {
        if ($this->connectionStrings !== null) {
            return $this->connectionStrings;
        }

        $discovered = [];
        if ($this->cloudAmqp !== null) {
            try {
                $discovered = $this->cloudAmqp->getConnectionStrings();
            } catch (RequestException $exception) {
                $this->reportDiscoveryFailure($exception);
            }
        }

        $this->connectionStrings = array_values(array_unique(array_merge($this->fixedUrls, $discovered)));
        return $this->connectionStrings;
    }

    /**
     * Reports a failed CloudAMQP discovery without breaking the queue tile.
     *
     * @param RequestException $exception The failure.
     *
     * @return void
     */
    private function reportDiscoveryFailure(RequestException $exception): void
    {
        try {
            $context              = [];
            $context["reason"]    = $exception->getMessage();
            $context["exception"] = $exception;
            $reporter = ($this->reporter ?? new ErrorReporter());
            $reporter->warning("CloudAMQP instance discovery failed: {reason}", $context, "rabbitmq");
        } catch (\Throwable $reportFailure) {
            error_log("CloudAMQP instance discovery failed: ".$exception->getMessage());
        }
    }

    private function getServers()
    {
        $servers = [];
        foreach ($this->getConnectionStrings() as $connectionString) {
            $url = parse_url($connectionString);

            $vhost = "/";
            if (isset($url["path"]) === true && $url["path"] !== "/") {
                $vhost = substr($url["path"], 1);
            }

            $server             = [];
            $server["host"]     = $url["host"];
            $server["port"]     = ($url["port"] ?? self::DEFAULT_PORT);
            $server["user"]     = rawurldecode(($url["user"] ?? ""));
            $server["password"] = rawurldecode(($url["pass"] ?? ""));
            $server["vhost"]    = $vhost;

            $servers[] = $server;
        }

        return $servers;
    }

    private function getColorByThreshold($quantity, $red, $orange, $yellow)
    {
        if ($quantity > $red) {
            return "red";
        }

        if ($quantity > $orange) {
            return "orange";
        }

        if ($quantity >= $yellow) {
            return "yellow";
        }

        return "green";
    }

    private function parseQueue($host, $vhost, $queue, $shieldsIo)
    {
        $name = $queue["name"];
        $messages = $queue["messages"];
        $consumers = $queue["consumers"];

        $state = "Active";
        if (isset($queue["idle_since"])) {
            $dateDiff = intval((time() - strtotime($queue["idle_since"])) / 60);

            $hours = intval($dateDiff / 60);
            if (strlen($hours) === 1) {
                $hours = "0{$hours}";
            }

            $minutes = $dateDiff % 60;
            if (strlen($minutes) === 1) {
                $minutes = "0{$minutes}";
            }

            $state = "Idle time: {$hours}:{$minutes}";
        }

        if ($messages === 0 && str_ends_with($name, "-retry")) {
            return null;
        }

        if ($messages === 0 && $consumers === 0) {
            return null;
        }

        $colorMessages = $this->getColorByThreshold($messages, 100, 50, 1);
        $badgeMessage = $shieldsIo->generateBadgeUrl($messages, $name, $colorMessages, "for-the-badge", "black", null);
        $imgMessages = "<img alt='{$messages} message in queue' src='{$badgeMessage}' />";
        $colorConsumers = isset($queue["idle_since"]) ? "red" : "green";
        $labelColor = $this->getColorByThreshold($consumers, 15, 5, 1);
        $badgeConsumers = $shieldsIo->generateBadgeUrl($consumers, $state, $colorConsumers, "for-the-badge", $labelColor, null);
        $imgConsumers = "<img alt='{$consumers} consumers in queue' src='{$badgeConsumers}' />";

        $safeHost = htmlspecialchars(urlencode($host), ENT_QUOTES, 'UTF-8');
        $safeVhost = htmlspecialchars(urlencode($vhost), ENT_QUOTES, 'UTF-8');
        $safeName = htmlspecialchars(urlencode($name), ENT_QUOTES, 'UTF-8');
        $safeLabel = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $purgeBtn = "<button class=\"btn btn-warning btn-sm\" data-action=\"purge\" data-host=\"{$safeHost}\" data-vhost=\"{$safeVhost}\" data-queue=\"{$safeName}\" aria-label=\"Purge {$safeLabel}\">Purge</button>";

        // Display only — data-host above keeps the real hostname so purge requests still work.
        $displayHost = str_replace(".lmq.cloudamqp.com", "", $host);

        $item = array($displayHost, $imgMessages, $imgConsumers, $purgeBtn);

        return array("item" => $item, "messages" => $messages);
    }

    public function getQueueLength()
    {
        $shieldsIo = new ShieldsIo();
        $data = array();
        $data["total"] = 0;
        $data["queues"][] = array("Server", "Queue", "Consumers", "Actions");
        foreach ($this->getServers() as $server) {
            $headers = array("Authorization: Basic " . base64_encode($server["user"] . ":" . $server["password"]));
            $url = "https://" . $server["host"] . "/api/queues/" . $server["vhost"] . "/";
            $response = $this->request->get($url, $headers);
            if ($response->getStatusCode() !== 200) {
                continue;
            }
            $node = json_decode($response->getBody(), true);
            foreach ($node as $queue) {
                $result = $this->parseQueue($server["host"], $server["vhost"], $queue, $shieldsIo);

                if ($result === null) {
                    continue;
                }

                $data["queues"][] = $result["item"];
                $data["total"] += $result["messages"];
            }
        }

        ksort($data);
        return $data;
    }

    public function getQueueSummary(): array
    {
        $queues = [];
        foreach ($this->getServers() as $server) {
            $headers = ["Authorization: Basic " . base64_encode($server["user"] . ":" . $server["password"])];
            $url = "https://" . $server["host"] . "/api/queues/" . $server["vhost"] . "/";
            $response = $this->request->get($url, $headers);
            if ($response->getStatusCode() !== 200) {
                continue;
            }
            $node = json_decode($response->getBody(), true);
            foreach ($node as $queue) {
                $name = $queue["name"];
                $messages = $queue["messages"];
                $consumers = $queue["consumers"];

                if ($messages === 0 && str_ends_with($name, "-retry")) {
                    continue;
                }
                if ($messages === 0 && $consumers === 0) {
                    continue;
                }

                $queues[] = ["name" => $name, "messages" => $messages];
            }
        }
        usort($queues, fn ($a, $b) => strcmp($a["name"], $b["name"]));
        return $queues;
    }

    public function purgeQueue(string $host, string $vhost, string $queueName): bool
    {
        foreach ($this->getServers() as $server) {
            if ($server["host"] !== $host) {
                continue;
            }
            $headers = array("Authorization: Basic " . base64_encode($server["user"] . ":" . $server["password"]));
            $encodedVhost = rawurlencode($vhost);
            $encodedQueue = rawurlencode($queueName);
            $url = "https://" . $server["host"] . "/api/queues/" . $encodedVhost . "/" . $encodedQueue . "/contents";
            $response = $this->request->delete($url, $headers);
            return $response->getStatusCode() === 204;
        }
        return false;
    }
}
