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
     * The headers of the last request.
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
     * @param array $answers The responses keyed by URL.
     *
     * @return CloudAmqp
     */
    private function getClient(array $answers): CloudAmqp
    {
        $request = $this->createMock(Request::class);
        $request->method('get')->willReturnCallback(
            function (string $url, array $headers = []) use ($answers): Response {
                $this->urls[]  = $url;
                $this->headers = $headers;
                return ($answers[$url] ?? $this->getResponse(404, ["error" => "not found"]));
            }
        );

        return new CloudAmqp("the-key", $request, $this->cachePath, self::API_URL);

    }//end getClient()


    /**
     * The answers of an account with two instances.
     *
     * @return array
     */
    private function getAccount(): array
    {
        $list = [
            ["id" => 412091, "name" => "GStraccini Bot Website"],
            ["id" => 292846, "name" => "GStraccini Bot 1"],
        ];

        return [
            self::API_URL."/instances"        => $this->getResponse(200, $list),
            self::API_URL."/instances/292846" => $this->getResponse(200, ["id" => 292846, "url" => "amqps://a:pa@one.lmq.cloudamqp.com/a"]),
            self::API_URL."/instances/412091" => $this->getResponse(200, ["id" => 412091, "url" => "amqps://b:pb@two.lmq.cloudamqp.com/b"]),
        ];

    }//end getAccount()


    /**
     * Every instance is read, ordered by id, with the key as the Basic auth password.
     *
     * @return void
     */
    public function testReadsTheUrlOfEveryInstance(): void
    {
        $urls = $this->getClient($this->getAccount())->getConnectionStrings();

        $this->assertSame(["amqps://a:pa@one.lmq.cloudamqp.com/a", "amqps://b:pb@two.lmq.cloudamqp.com/b"], $urls);
        $this->assertSame(
            [self::API_URL."/instances", self::API_URL."/instances/292846", self::API_URL."/instances/412091"],
            $this->urls
        );
        $this->assertContains("Authorization: Basic ".base64_encode(":the-key"), $this->headers);

    }//end testReadsTheUrlOfEveryInstance()


    /**
     * A fresh cache spares the API.
     *
     * @return void
     */
    public function testServesTheCacheWhileFresh(): void
    {
        $this->getClient($this->getAccount())->getConnectionStrings();
        $this->urls = [];

        $urls = $this->getClient([])->getConnectionStrings();

        $this->assertCount(2, $urls);
        $this->assertSame([], $this->urls);

    }//end testServesTheCacheWhileFresh()


    /**
     * A stale cache is served when the API cannot be listed.
     *
     * @return void
     */
    public function testFallsBackToAStaleCacheWhenTheApiFails(): void
    {
        mkdir(dirname($this->cachePath), 0700, true);
        $stale = ["time" => (time() - CloudAmqp::CACHE_TTL_SECONDS - 1), "urls" => ["amqps://old"]];
        file_put_contents($this->cachePath, json_encode($stale));

        $answers = [self::API_URL."/instances" => $this->getResponse(500, ["error" => "down"])];
        $urls    = $this->getClient($answers)->getConnectionStrings();

        $this->assertSame(["amqps://old"], $urls);
        $this->assertSame([self::API_URL."/instances"], $this->urls);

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

        $answers = [self::API_URL."/instances" => $this->getResponse(401, ["error" => "unauthorized"])];
        $this->getClient($answers)->getConnectionStrings();

    }//end testThrowsWhenTheApiFailsWithoutACache()


    /**
     * An instance that cannot be read is skipped, and the partial answer is
     * not cached so the next call retries it.
     *
     * @return void
     */
    public function testSkipsAFailedInstanceWithoutCaching(): void
    {
        $answers = $this->getAccount();
        unset($answers[self::API_URL."/instances/412091"]);

        $urls = $this->getClient($answers)->getConnectionStrings();

        $this->assertSame(["amqps://a:pa@one.lmq.cloudamqp.com/a"], $urls);
        $this->assertFileDoesNotExist($this->cachePath);

    }//end testSkipsAFailedInstanceWithoutCaching()
}//end class
