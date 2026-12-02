<?php

use PHPUnit\Framework\TestCase;
use GuiBranco\ProjectsMonitor\Library\ErrorReporter;
use GuiBranco\ProjectsMonitor\Library\RequestException;
use GuiBranco\ProjectsMonitor\Library\WebhooksEndpoint;
use GuiBranco\ProjectsMonitor\Library\WebhooksUnavailableException;

/**
 * Tests how webhooks-backed api/v1 endpoints answer when the webhooks API is
 * temporarily unavailable (503 + warning) versus any other failure (rethrown,
 * so ErrorHandler still reports it as critical).
 */
class WebhooksEndpointTest extends TestCase
{
    /**
     * What the endpoint reads in the tests.
     */
    private const RESOURCE = "processing-state";

    /**
     * The reports received: level, message and context.
     *
     * @var array
     */
    private $reports = [];


    /**
     * Builds an endpoint whose reporter records the reports.
     *
     * @return WebhooksEndpoint The endpoint.
     */
    private function buildEndpoint(): WebhooksEndpoint
    {
        $reporter = $this->createStub(ErrorReporter::class);
        foreach (["warning", "error", "critical"] as $level) {
            $reporter->method($level)->willReturnCallback(
                function (string $message, array $context) use ($level): void {
                    $this->reports[] = compact("level", "message", "context");
                }
            );
        }

        $endpoint = new WebhooksEndpoint();
        $endpoint->setReporter($reporter);
        return $endpoint;

    }//end buildEndpoint()


    /**
     * A successful read answers 200 with the data and reports nothing.
     *
     * @return void
     */
    public function testRunReturnsDataWhenTheReadSucceeds(): void
    {
        $data = json_decode('{"NEW":{"github_pull_requests":3}}', true);

        $result = $this->buildEndpoint()->run(fn () => $data, self::RESOURCE);

        $this->assertSame(200, $result["status_code"]);
        $this->assertSame($data, $result["body"]);
        $this->assertSame([], $this->reports);

    }//end testRunReturnsDataWhenTheReadSucceeds()


    /**
     * A busy webhooks API answers 503 and is reported once as a warning.
     *
     * @return void
     */
    public function testRunAnswers503AndWarnsWhenUnavailable(): void
    {
        $load = function (): never {
            throw new WebhooksUnavailableException("Webhooks API get processing-state failed. Code: 503 - Error: 503 Service Unavailable", 503);
        };

        $result = $this->buildEndpoint()->run($load, self::RESOURCE);

        $this->assertSame(503, $result["status_code"]);
        $this->assertSame("Webhooks API unavailable", $result["body"]["error"]);
        $this->assertArrayHasKey("trace_id", $result["body"]);
        $this->assertCount(1, $this->reports);
        $this->assertSame("warning", $this->reports[0]["level"]);
        $this->assertSame(self::RESOURCE, $this->reports[0]["context"]["resource"]);
        $this->assertSame(503, $this->reports[0]["context"]["status_code"]);

    }//end testRunAnswers503AndWarnsWhenUnavailable()


    /**
     * Any other failure (e.g. a 500 or a 401 from the webhooks API) is left to ErrorHandler.
     *
     * @return void
     */
    public function testRunRethrowsOtherFailures(): void
    {
        $load = function (): never {
            throw new RequestException("Webhooks API get processing-state failed. Code: 500 - Error: boom");
        };

        $endpoint = $this->buildEndpoint();
        $this->expectException(RequestException::class);
        try {
            $endpoint->run($load, self::RESOURCE);
        } finally {
            $this->assertSame([], $this->reports);
        }

    }//end testRunRethrowsOtherFailures()


    /**
     * Respond writes the data as JSON when the read succeeds.
     *
     * @return void
     */
    public function testRespondWritesTheDataAsJson(): void
    {
        $data = json_decode('{"workers":[],"total":0}', true);

        ob_start();
        $this->buildEndpoint()->respond(fn () => $data, self::RESOURCE);
        $output = ob_get_clean();

        $this->assertSame($data, json_decode($output, true));
        $this->assertSame([], $this->reports);

    }//end testRespondWritesTheDataAsJson()


    /**
     * Respond writes the unavailable body as JSON when the webhooks API is busy.
     *
     * @return void
     */
    public function testRespondWritesTheUnavailableBody(): void
    {
        $load = function (): never {
            throw new WebhooksUnavailableException("No response", WebhooksUnavailableException::NO_RESPONSE_STATUS_CODE);
        };

        ob_start();
        $this->buildEndpoint()->respond($load, self::RESOURCE);
        $output = json_decode(ob_get_clean(), true);

        $this->assertSame("Webhooks API unavailable", $output["error"]);
        $this->assertCount(1, $this->reports);
        $this->assertSame(-1, $this->reports[0]["context"]["status_code"]);

    }//end testRespondWritesTheUnavailableBody()


    /**
     * The exception keeps the status code it was given.
     *
     * @return void
     */
    public function testExceptionKeepsTheStatusCode(): void
    {
        $exception = new WebhooksUnavailableException("No response", -1);

        $this->assertSame(-1, $exception->getStatusCode());
        $this->assertInstanceOf(RequestException::class, $exception);

    }//end testExceptionKeepsTheStatusCode()


}//end class
