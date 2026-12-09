<?php

use PHPUnit\Framework\TestCase;
use GuiBranco\Pancake\Request;
use GuiBranco\Pancake\Response;
use GuiBranco\ProjectsMonitor\Library\CloudAmqp;
use GuiBranco\ProjectsMonitor\Library\RequestException;

/**
 * Tests the discovery of the CloudAMQP connection strings through the
 * customer API: the listing, each instance's URL, and the cache.
 */
class CloudAmqpTest extends TestCase
{
    private const API_URL = "https://customer.cloudamqp.com/api";

    private const LIST_URL = self::API_URL."/instances";

    private const FIRST_URL = self::API_URL."/instances/292846";

    private const SECOND_URL = self::API_URL."/instances/412091";

    private const FIRST_AMQP = "amqps://a:"."pa"."@one.example.test/a";

    private const SECOND_AMQP = "amqps://b:"."pb"."@two.example.test/b";

    /**
     * The cache file of this test, in a folder that does not exist yet.
     *
     * @var string
     */
    private $cachePath;

    /**
     * The URLs requested, in order.
     *
     * @var array
     */
    private $urls = [];

    /**
     * The headers of each request, in order.
     *
     * @var array
     */
    private $headers = [];


    /**
     * Points the cache at a fresh temporary folder.
     *
     * @return void
     */
    protected function setUp(): void
    {
        $this->cachePath = sys_get_temp_dir()."/cloudamqp-".uniqid("", true)."/cache/cloudamqp_instances.json";
        $this->urls      = [];
        $this->headers   = [];

    }//end setUp()


    /**
     * Removes the cache file and its folders.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        if (file_exists($this->cachePath) === true) {
            unlink($this->cachePath);
        }

        $folder = dirname($this->cachePath);
        if (is_dir($folder) === true) {
            rmdir($folder);
        }

        if (is_dir(dirname($folder)) === true) {
            rmdir(dirname($folder));
        }

    }//end tearDown()


    /**
     * A Pancake response.
     *
     * @param integer $statusCode The status code.
     * @param mixed   $body       The body, JSON-encoded.
     *
     * @return Response
     */
    private function getResponse(int $statusCode, $body): Response
    {
        return new Response($statusCode === 200, json_encode($body), "", $statusCode, self::API_URL, []);

    }//end getResponse()


    /**
     * The client with the HTTP client answering by URL.
     *
     * @param array  $answers The responses keyed by URL.
     * @param string $apiKey  The API key.
     *
     * @return CloudAmqp
     */
    private function getClient(array $answers, string $apiKey = "the-key"): CloudAmqp
    {
        $request = $this->createMock(Request::class);
        $request->method('get')->willReturnCallback(
            function (string $url, array $headers = []) use ($answers): Response {
                $this->urls[]    = $url;
                $this->headers[] = $headers;
                return ($answers[$url] ?? $this->getResponse(404, ["error" => "not found"]));
            }
        );

        return new CloudAmqp($apiKey, $request, $this->cachePath, self::API_URL);

    }//end getClient()


    /**
     * The answers of an account with two instances.
     *
     * @return array
     */
    private function getAccount(): array
    {
        $first         = [];
        $first["id"]   = 412091;
        $first["name"] = "GStraccini Bot Website";

        $second         = [];
        $second["id"]   = 292846;
        $second["name"] = "GStraccini Bot 1";

        $answers = [];
        $answers[self::LIST_URL]   = $this->getResponse(200, [$first, $second]);
        $answers[self::FIRST_URL]  = $this->getResponse(200, ["url" => self::FIRST_AMQP]);
        $answers[self::SECOND_URL] = $this->getResponse(200, ["url" => self::SECOND_AMQP]);

        return $answers;

    }//end getAccount()


    /**
     * Seeds the cache file of the test.
     *
     * @param array   $urls     The connection strings.
     * @param integer $age      How many seconds ago the cache was written.
     * @param boolean $complete Whether the cache holds every instance.
     * @param string  $apiKey   The API key that filled it.
     *
     * @return void
     */
    private function seedCache(array $urls, int $age, bool $complete, string $apiKey = "the-key"): void
    {
        mkdir(dirname($this->cachePath), 0700, true);

        $cache             = [];
        $cache["time"]     = (time() - $age);
        $cache["identity"] = hash("sha256", self::API_URL."|{$apiKey}");
        $cache["complete"] = $complete;
        $cache["urls"]     = $urls;

        file_put_contents($this->cachePath, json_encode($cache));

    }//end seedCache()


    /**
     * Every instance is read, ordered by id, and every request carries the
     * key as the Basic auth password.
     *
     * @return void
     */
    public function testReadsTheUrlOfEveryInstance(): void
    {
        $urls = $this->getClient($this->getAccount())->getConnectionStrings();

        $this->assertSame([self::FIRST_AMQP, self::SECOND_AMQP], $urls);
        $this->assertSame([self::LIST_URL, self::FIRST_URL, self::SECOND_URL], $this->urls);

        $authorization = "Authorization: Basic ".base64_encode(":the-key");
        foreach ($this->headers as $headers) {
            $this->assertContains($authorization, $headers);
        }

    }//end testReadsTheUrlOfEveryInstance()


    /**
     * A fresh cache spares the API and serves exactly what was discovered.
     *
     * @return void
     */
    public function testServesTheCacheWhileFresh(): void
    {
        $this->getClient($this->getAccount())->getConnectionStrings();
        $this->urls = [];

        $urls = $this->getClient([])->getConnectionStrings();

        $this->assertSame([self::FIRST_AMQP, self::SECOND_AMQP], $urls);
        $this->assertSame([], $this->urls);

    }//end testServesTheCacheWhileFresh()


    /**
     * The cache of another API key is ignored.
     *
     * @return void
     */
    public function testIgnoresTheCacheOfAnotherKey(): void
    {
        $this->seedCache(["amqps://other-account"], 0, true, "another-key");

        $urls = $this->getClient($this->getAccount())->getConnectionStrings();

        $this->assertSame([self::FIRST_AMQP, self::SECOND_AMQP], $urls);
        $this->assertContains(self::LIST_URL, $this->urls);

    }//end testIgnoresTheCacheOfAnotherKey()


    /**
     * A stale cache is served when the API cannot be listed.
     *
     * @return void
     */
    public function testFallsBackToAStaleCacheWhenTheApiFails(): void
    {
        $this->seedCache(["amqps://old"], (CloudAmqp::CACHE_TTL_SECONDS + 1), true);

        $answers = [];
        $answers[self::LIST_URL] = $this->getResponse(500, ["error" => "down"]);
        $urls = $this->getClient($answers)->getConnectionStrings();

        $this->assertSame(["amqps://old"], $urls);
        $this->assertSame([self::LIST_URL], $this->urls);

    }//end testFallsBackToAStaleCacheWhenTheApiFails()


    /**
     * Without a cache, a failed listing is reported.
     *
     * @return void
     */
    public function testThrowsWhenTheApiFailsWithoutACache(): void
    {
        $this->expectException(RequestException::class);
        $this->expectExceptionMessage("Code: 401");

        $answers = [];
        $answers[self::LIST_URL] = $this->getResponse(401, ["error" => "unauthorized"]);
        $this->getClient($answers)->getConnectionStrings();

    }//end testThrowsWhenTheApiFailsWithoutACache()


    /**
     * When an instance cannot be read, the previous list is kept.
     *
     * @return void
     */
    public function testKeepsThePreviousListWhenAnInstanceFails(): void
    {
        $this->seedCache([self::FIRST_AMQP, self::SECOND_AMQP], (CloudAmqp::CACHE_TTL_SECONDS + 1), true);

        $answers = $this->getAccount();
        unset($answers[self::SECOND_URL]);

        $urls = $this->getClient($answers)->getConnectionStrings();

        $this->assertSame([self::FIRST_AMQP, self::SECOND_AMQP], $urls);

    }//end testKeepsThePreviousListWhenAnInstanceFails()


    /**
     * Without a previous list, the instances that answered are served, and
     * the failed one is retried once the short partial TTL is over.
     *
     * @return void
     */
    public function testRetriesAFailedInstanceAfterThePartialTtl(): void
    {
        $answers = $this->getAccount();
        unset($answers[self::SECOND_URL]);
        $client = $this->getClient($answers);

        $this->assertSame([self::FIRST_AMQP], $client->getConnectionStrings());

        // Within the partial TTL: served from the cache.
        $this->urls = [];
        $client->getConnectionStrings();
        $this->assertSame([], $this->urls);

        // Past it: discovered again, the failed instance included.
        $cache         = json_decode(file_get_contents($this->cachePath), true);
        $cache["time"] = (time() - CloudAmqp::PARTIAL_TTL_SECONDS - 1);
        file_put_contents($this->cachePath, json_encode($cache));

        $client->getConnectionStrings();
        $this->assertContains(self::SECOND_URL, $this->urls);

    }//end testRetriesAFailedInstanceAfterThePartialTtl()


    /**
     * A listing that is not a JSON array is rejected.
     *
     * @return void
     */
    public function testRejectsAnInvalidListing(): void
    {
        $this->expectException(RequestException::class);
        $this->expectExceptionMessage("Invalid CloudAMQP instances response");

        $answers = [];
        $answers[self::LIST_URL] = new Response(true, "not json", "", 200, self::API_URL, []);
        $this->getClient($answers)->getConnectionStrings();

    }//end testRejectsAnInvalidListing()


    /**
     * A transport failure reports the cURL message.
     *
     * @return void
     */
    public function testReportsATransportFailure(): void
    {
        $this->expectException(RequestException::class);
        $this->expectExceptionMessage("Operation timed out");

        $answers = [];
        $answers[self::LIST_URL] = new Response(false, "", "Operation timed out", -1, self::API_URL, []);
        $this->getClient($answers)->getConnectionStrings();

    }//end testReportsATransportFailure()


    /**
     * Listed items without an id are ignored, and an instance whose details
     * carry no URL makes the discovery partial.
     *
     * @return void
     */
    public function testSkipsItemsWithoutIdOrUrl(): void
    {
        $answers = [];
        $answers[self::LIST_URL]   = $this->getResponse(200, [["name" => "no id"], ["id" => 292846], ["id" => 412091]]);
        $answers[self::FIRST_URL]  = $this->getResponse(200, ["url" => self::FIRST_AMQP]);
        $answers[self::SECOND_URL] = $this->getResponse(200, ["name" => "no url"]);

        $urls = $this->getClient($answers)->getConnectionStrings();

        $this->assertSame([self::FIRST_AMQP], $urls);
        $this->assertSame([self::LIST_URL, self::FIRST_URL, self::SECOND_URL], $this->urls);

        $cache = json_decode(file_get_contents($this->cachePath), true);
        $this->assertFalse($cache["complete"]);

    }//end testSkipsItemsWithoutIdOrUrl()


    /**
     * A corrupt cache file is ignored.
     *
     * @return void
     */
    public function testIgnoresACorruptCache(): void
    {
        mkdir(dirname($this->cachePath), 0700, true);
        file_put_contents($this->cachePath, "{broken");

        $urls = $this->getClient($this->getAccount())->getConnectionStrings();

        $this->assertSame([self::FIRST_AMQP, self::SECOND_AMQP], $urls);

    }//end testIgnoresACorruptCache()


    /**
     * When the cache folder cannot be created, the URLs are still served.
     *
     * @return void
     */
    public function testServesTheUrlsWhenTheCacheCannotBeWritten(): void
    {
        // A file where the cache folder should be makes mkdir fail.
        mkdir(dirname(dirname($this->cachePath)), 0700, true);
        touch(dirname($this->cachePath));

        $previous = error_reporting(0);
        try {
            $urls = $this->getClient($this->getAccount())->getConnectionStrings();
        } finally {
            error_reporting($previous);
            unlink(dirname($this->cachePath));
        }

        $this->assertSame([self::FIRST_AMQP, self::SECOND_AMQP], $urls);
        $this->assertFileDoesNotExist($this->cachePath);

    }//end testServesTheUrlsWhenTheCacheCannotBeWritten()


    /**
     * Without an injected client, requests are bounded by a timeout.
     *
     * @return void
     */
    public function testDefaultClientHasATimeout(): void
    {
        $client  = new CloudAmqp("the-key", null, $this->cachePath);
        $request = (new ReflectionProperty(CloudAmqp::class, "request"))->getValue($client);

        $this->assertSame(CloudAmqp::REQUEST_TIMEOUT_SECONDS, $request->getTimeout());

    }//end testDefaultClientHasATimeout()


    /**
     * The cache file holding the passwords is readable only by its owner.
     *
     * @return void
     */
    public function testWritesAPrivateCacheFile(): void
    {
        $this->getClient($this->getAccount())->getConnectionStrings();

        $this->assertSame(0600, (fileperms($this->cachePath) & 0777));

    }//end testWritesAPrivateCacheFile()


}//end class
