<?php

require_once __DIR__.'/CloudAmqpTestCase.php';

use GuiBranco\Pancake\Response;
use GuiBranco\ProjectsMonitor\Library\CloudAmqp;
use GuiBranco\ProjectsMonitor\Library\RequestException;

/**
 * Tests the CloudAMQP discovery through the customer API: listing the
 * instances, reading each URL, and the failures of the API.
 */
class CloudAmqpDiscoveryTest extends CloudAmqpTestCase
{
    private const TIMED_OUT = "Operation timed out";


    /**
     * Every instance is read, ordered by id, and every request carries the
     * key as the Basic auth password.
     *
     * @return void
     */
    public function testReadsTheUrlOfEveryInstance(): void
    {
        $urls = $this->getClient($this->getAccount(), self::API_KEY)->getConnectionStrings();

        $this->assertSame([self::FIRST_AMQP, self::SECOND_AMQP], $urls);
        $this->assertSame([self::LIST_URL, self::FIRST_URL, self::SECOND_URL], $this->urls);

        $authorization = "Authorization: Basic ".base64_encode(":the-key");
        foreach ($this->headers as $headers) {
            $this->assertContains($authorization, $headers);
        }

    }//end testReadsTheUrlOfEveryInstance()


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
        $this->getClient($answers, self::API_KEY)->getConnectionStrings();

    }//end testThrowsWhenTheApiFailsWithoutACache()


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
        $this->getClient($answers, self::API_KEY)->getConnectionStrings();

    }//end testRejectsAnInvalidListing()


    /**
     * A transport failure reports the cURL message.
     *
     * @return void
     */
    public function testReportsATransportFailure(): void
    {
        $this->expectException(RequestException::class);
        $this->expectExceptionMessage(self::TIMED_OUT);

        $answers = [];
        $answers[self::LIST_URL] = new Response(false, "", self::TIMED_OUT, -1, self::API_URL, []);
        $this->getClient($answers, self::API_KEY)->getConnectionStrings();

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

        $urls = $this->getClient($answers, self::API_KEY)->getConnectionStrings();

        $this->assertSame([self::FIRST_AMQP], $urls);
        $this->assertSame([self::LIST_URL, self::FIRST_URL, self::SECOND_URL], $this->urls);

        $cache = json_decode(file_get_contents($this->cachePath), true);
        $this->assertFalse($cache["complete"]);

    }//end testSkipsItemsWithoutIdOrUrl()


    /**
     * Without an injected client, requests are bounded by a timeout.
     *
     * @return void
     */
    public function testDefaultClientHasATimeout(): void
    {
        $client  = new CloudAmqp(self::API_KEY, null, $this->cachePath, self::API_URL);
        $request = (new ReflectionProperty(CloudAmqp::class, "request"))->getValue($client);

        $this->assertSame(CloudAmqp::REQUEST_TIMEOUT_SECONDS, $request->getTimeout());

    }//end testDefaultClientHasATimeout()


}//end class
