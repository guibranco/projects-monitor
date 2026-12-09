<?php

namespace GuiBranco\ProjectsMonitor\Library;

use GuiBranco\Pancake\Request;
use GuiBranco\Pancake\Response;

/**
 * The connection strings of every CloudAMQP instance of the account, read
 * from the CloudAMQP customer API instead of being kept as secrets: the
 * instances are listed, then each one is read for its AMQP URL.
 *
 * The URLs are cached for CACHE_TTL_SECONDS, since the dashboard asks for the
 * queues every minute and each refresh would otherwise cost one request per
 * instance plus the listing. When an instance cannot be read, the previous
 * list (or the partial one when there is none) is served and retried after
 * PARTIAL_TTL_SECONDS; when the API cannot be listed, a stale cache is served
 * rather than no broker at all. The cache belongs to the API key that filled
 * it, so changing the key discards it.
 */
class CloudAmqp
{
    public const API_URL = "https://customer.cloudamqp.com/api";

    public const CACHE_TTL_SECONDS = 3600;

    public const PARTIAL_TTL_SECONDS = 300;

    public const REQUEST_TIMEOUT_SECONDS = 10;

    public const CACHE_FILE = __DIR__."/../cache/cloudamqp_instances.json";

    /**
     * The HTTP client of the API.
     *
     * @var Request
     */
    private $request;

    /**
     * The headers of every API request.
     *
     * @var array
     */
    private $headers;

    /**
     * The cache file of the connection strings.
     *
     * @var string
     */
    private $cachePath;

    /**
     * The base URL of the API, without a trailing slash.
     *
     * @var string
     */
    private $apiUrl;

    /**
     * A hash of the API URL and key, stored with the cache to tie it to them.
     *
     * @var string
     */
    private $identity;


    /**
     * Builds the client for the given API key.
     *
     * @param string       $apiKey    The CloudAMQP customer API key.
     * @param Request|null $request   The HTTP client, a new one with a timeout when null.
     * @param string       $cachePath The cache file (CACHE_FILE for the dashboard).
     * @param string       $apiUrl    The base URL of the API.
     */
    public function __construct(
        string $apiKey,
        ?Request $request = null,
        string $cachePath = self::CACHE_FILE,
        string $apiUrl = self::API_URL
    ) {
        if ($request === null) {
            $request = new Request();
            $request->setTimeout(self::REQUEST_TIMEOUT_SECONDS);
        }

        $this->request   = $request;
        $this->cachePath = $cachePath;
        $this->apiUrl    = rtrim($apiUrl, "/");
        $this->identity  = hash("sha256", "{$this->apiUrl}|{$apiKey}");

        // Basic auth: empty username, the API key as the password.
        $this->headers   = [];
        $this->headers[] = "Authorization: Basic ".base64_encode(":{$apiKey}");
        $this->headers[] = "Accept: application/json";
        if (defined("USER_AGENT") === true) {
            $this->headers[] = constant("USER_AGENT");
        }

    }//end __construct()


    /**
     * The AMQP connection string of every instance, from the cache while it
     * is fresh, otherwise from the API.
     *
     * @return array The connection strings, ordered by instance id.
     *
     * @throws RequestException When the API cannot be read and nothing is cached.
     */
    public function getConnectionStrings(): array
    {
        $cached = $this->readCache();
        if ($cached !== null && $cached["fresh"] === true) {
            return $cached["urls"];
        }

        try {
            $discovery = $this->fetchConnectionStrings();
        } catch (RequestException $exception) {
            if ($cached !== null) {
                return $cached["urls"];
            }

            throw $exception;
        }

        if ($discovery["complete"] === true) {
            $this->writeCache($discovery["urls"], true);
            return $discovery["urls"];
        }

        // Some instance could not be read: keep serving the previous list
        // when there is one, and retry sooner than a complete discovery.
        $urls = $discovery["urls"];
        if ($cached !== null) {
            $urls = $cached["urls"];
        }

        $this->writeCache($urls, false);
        return $urls;

    }//end getConnectionStrings()


    /**
     * Lists the instances and reads the URL of each one.
     *
     * @return array The connection strings ("urls") and whether every instance was read ("complete").
     *
     * @throws RequestException When the instances cannot be listed.
     */
    private function fetchConnectionStrings(): array
    {
        $response = $this->request->get("{$this->apiUrl}/instances", $this->headers);
        $this->ensureSuccess($response);

        $instances = json_decode($response->getBody(), true);
        if (is_array($instances) === false) {
            throw new RequestException("Invalid CloudAMQP instances response");
        }

        $instanceIds = [];
        foreach ($instances as $instance) {
            if (isset($instance["id"]) === true) {
                $instanceIds[] = (int) $instance["id"];
            }
        }

        sort($instanceIds);

        $result             = [];
        $result["urls"]     = [];
        $result["complete"] = true;
        foreach ($instanceIds as $instanceId) {
            $url = $this->fetchInstanceUrl($instanceId);
            if ($url === null) {
                $result["complete"] = false;
                continue;
            }

            $result["urls"][] = $url;
        }

        return $result;

    }//end fetchConnectionStrings()


    /**
     * The AMQP URL of one instance.
     *
     * @param integer $instanceId The instance id.
     *
     * @return string|null The URL, or null when the instance cannot be read.
     */
    private function fetchInstanceUrl(int $instanceId): ?string
    {
        $response = $this->request->get("{$this->apiUrl}/instances/{$instanceId}", $this->headers);
        if ($response->getStatusCode() !== 200) {
            return null;
        }

        $instance = json_decode($response->getBody(), true);
        $url      = ($instance["url"] ?? null);
        if (is_string($url) === false || $url === "") {
            return null;
        }

        return $url;

    }//end fetchInstanceUrl()


    /**
     * Fails with the status code and the body, or the transport error, of
     * an answer other than 200.
     *
     * @param Response $response The answer of the API.
     *
     * @return void
     *
     * @throws RequestException When the API does not answer 200.
     */
    private function ensureSuccess(Response $response): void
    {
        if ($response->getStatusCode() === 200) {
            return;
        }

        $error = $response->getBody();
        if ($response->getStatusCode() === -1) {
            $error = $response->getMessage();
        }

        throw new RequestException("CloudAMQP API - Code: {$response->getStatusCode()} - Error: {$error}");

    }//end ensureSuccess()


    /**
     * The cached connection strings and whether they are within their TTL,
     * or null when there is no readable cache of this API key.
     *
     * @return array|null The urls and the fresh flag.
     */
    private function readCache(): ?array
    {
        if (file_exists($this->cachePath) === false) {
            return null;
        }

        $contents = file_get_contents($this->cachePath);
        if ($contents === false) {
            return null;
        }

        $cache = json_decode($contents, true);
        if (is_array($cache) === false || isset($cache["time"], $cache["urls"], $cache["identity"]) === false) {
            return null;
        }

        if (is_array($cache["urls"]) === false || $cache["identity"] !== $this->identity) {
            return null;
        }

        $ttl = self::PARTIAL_TTL_SECONDS;
        if (($cache["complete"] ?? false) === true) {
            $ttl = self::CACHE_TTL_SECONDS;
        }

        $result          = [];
        $result["urls"]  = array_values(array_filter($cache["urls"], "is_string"));
        $result["fresh"] = ((time() - (int) $cache["time"]) < $ttl);

        return $result;

    }//end readCache()


    /**
     * Writes the connection strings to the cache file, atomically and
     * readable only by its owner, since they carry the broker passwords.
     *
     * @param array   $urls     The connection strings.
     * @param boolean $complete Whether every instance was read.
     *
     * @return void
     */
    private function writeCache(array $urls, bool $complete): void
    {
        $directory = dirname($this->cachePath);
        if (is_dir($directory) === false && @mkdir($directory, 0700, true) === false) {
            return;
        }

        $cache             = [];
        $cache["time"]     = time();
        $cache["identity"] = $this->identity;
        $cache["complete"] = $complete;
        $cache["urls"]     = $urls;

        $temporary = sprintf("%s.%s.tmp", $this->cachePath, uniqid("", true));

        // Created private from the start: no window where the passwords are readable.
        $previousUmask = umask(0077);
        $written       = @file_put_contents($temporary, json_encode($cache));
        umask($previousUmask);

        if ($written === false) {
            return;
        }

        if (@chmod($temporary, 0600) === false) {
            @unlink($temporary);
            return;
        }

        rename($temporary, $this->cachePath);

    }//end writeCache()


}//end class
