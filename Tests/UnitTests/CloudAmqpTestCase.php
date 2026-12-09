<?php

use PHPUnit\Framework\TestCase;
use GuiBranco\Pancake\Request;
use GuiBranco\Pancake\Response;
use GuiBranco\ProjectsMonitor\Library\CloudAmqp;

/**
 * Helpers of the CloudAmqp tests: a mocked HTTP client answering by URL and
 * recording each request, an account with two instances, and a cache file
 * in a temporary folder.
 */
abstract class CloudAmqpTestCase extends TestCase
{
    protected const API_KEY = "the-key";

    protected const API_URL = "https://customer.cloudamqp.com/api";

    protected const LIST_URL = self::API_URL."/instances";

    protected const FIRST_URL = self::API_URL."/instances/292846";

    protected const SECOND_URL = self::API_URL."/instances/412091";

    protected const FIRST_AMQP = "amqps://a:pa@one.example.test/a";

    protected const SECOND_AMQP = "amqps://b:pb@two.example.test/b";

    /**
     * The cache file of the test, in a folder that does not exist yet.
     *
     * @var string
     */
    protected $cachePath;

    /**
     * The URLs requested, in order.
     *
     * @var array
     */
    protected $urls = [];

    /**
     * The headers of each request, in order.
     *
     * @var array
     */
    protected $headers = [];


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
    protected function getResponse(int $statusCode, $body): Response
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
    protected function getClient(array $answers, string $apiKey): CloudAmqp
    {
        $request = $this->createMock(Request::class);
        $request->method('get')->willReturnCallback(
            function (string $url, array $headers) use ($answers): Response {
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
    protected function getAccount(): array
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
    protected function seedCache(array $urls, int $age, bool $complete, string $apiKey): void
    {
        mkdir(dirname($this->cachePath), 0700, true);

        $cache             = [];
        $cache["time"]     = (time() - $age);
        $cache["identity"] = hash("sha256", self::API_URL."|{$apiKey}");
        $cache["complete"] = $complete;
        $cache["urls"]     = $urls;

        file_put_contents($this->cachePath, json_encode($cache));

    }//end seedCache()


}//end class
