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
 * instance plus the listing. When the API cannot be read, a stale cache is
 * served rather than no broker at all.
 */
class CloudAmqp
{
    public const API_URL = "https://customer.cloudamqp.com/api";

    public const CACHE_TTL_SECONDS = 3600;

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
     * Builds the client for the given API key.
     *
     * @param string       $apiKey    The CloudAMQP customer API key.
     * @param Request|null $request   The HTTP client, a new one when null.
     * @param string       $cachePath The cache file (CACHE_FILE for the dashboard).
     * @param string       $apiUrl    The base URL of the API.
     */
    public function __construct(
        string $apiKey,
        ?Request $request = null,
        string $cachePath = self::CACHE_FILE,
        string $apiUrl = self::API_URL
    ) {
        $this->request   = ($request ?? new Request());
        $this->cachePath = $cachePath;
        $this->apiUrl    = rtrim($apiUrl, "/");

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
            [$urls, $complete] = $this->fetchConnectionStrings();
        } catch (RequestException $exception) {
            if ($cached !== null) {
                return $cached["urls"];
            }

            throw $exception;
        }

        // A partial answer is served but not cached, so the next call retries
        // the instances that failed.
        if ($complete === true) {
            $this->writeCache($urls);
        }

        return $urls;

    }//end getConnectionStrings()


    /**
     * Lists the instances and reads the URL of each one.
     *
     * @return array The connection strings and whether every instance was read.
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

        $ids = [];
        foreach ($instances as $instance) {
            if (isset($instance["id"]) === true) {
                $ids[] = (int) $instance["id"];
            }
        }

        sort($ids);

        $urls     = [];
        $complete = true;
        foreach ($ids as $id) {
            $url = $this->fetchInstanceUrl($id);
            if ($url === null) {
                $complete = false;
                continue;
            }

            $urls[] = $url;
        }

        return [$urls, $complete];

    }//end fetchConnectionStrings()


    /**
     * The AMQP URL of one instance.
     *
     * @param integer $id The instance id.
     *
     * @return string|null The URL, or null when the instance cannot be read.
     */
    private function fetchInstanceUrl(int $id): ?string
    {
        $response = $this->request->get("{$this->apiUrl}/instances/{$id}", $this->headers);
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
     * The cached connection strings and whether they are within the TTL, or
     * null when there is no readable cache.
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
        if (is_array($cache) === false || isset($cache["time"], $cache["urls"]) === false || is_array($cache["urls"]) === false) {
            return null;
        }

        return [
            "urls"  => array_values(array_filter($cache["urls"], "is_string")),
            "fresh" => ((time() - (int) $cache["time"]) < self::CACHE_TTL_SECONDS),
        ];

    }//end readCache()


    /**
     * Writes the connection strings to the cache file, atomically and
     * readable only by its owner, since they carry the broker passwords.
     *
     * @param array $urls The connection strings.
     *
     * @return void
     */
    private function writeCache(array $urls): void
    {
        $directory = dirname($this->cachePath);
        if (is_dir($directory) === false && @mkdir($directory, 0700, true) === false) {
            return;
        }

        $temporary = sprintf("%s.%s.tmp", $this->cachePath, uniqid("", true));
        $payload   = json_encode(["time" => time(), "urls" => $urls]);
        if (@file_put_contents($temporary, $payload) === false) {
            return;
        }

        @chmod($temporary, 0600);
        rename($temporary, $this->cachePath);

    }//end writeCache()
}//end class
