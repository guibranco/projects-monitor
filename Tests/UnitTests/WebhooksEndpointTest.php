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
     * The reports received: level, message and context.
     *
     * @var array
     */
    private $reports = [];


    /**
     * Builds a reporter that records the reports.
     *
     * @return ErrorReporter The reporter.
     */
    private function buildReporter(): ErrorReporter
    {
        $reporter = $this->createStub(ErrorReporter::class);
        foreach (["warning", "error", "critical"] as $level) {
            $reporter->method($level)->willReturnCallback(
                function (string $message, array $context) use ($level): void {
                    $this->reports[] = compact("level", "message", "context");
                }
            );
        }

        return $reporter;

    }//end buildReporter()


    /**
     * A successful read answers 200 with the data and reports nothing.
     *
     * @return void
     */
    public function testRunReturnsDataWhenTheReadSucceeds(): void
    {
        [$statusCode, $body] = WebhooksEndpoint::run(fn () => ["NEW" => ["github_pull_requests" => 3]], "processing-state", $this->buildReporter());

        $this->assertSame(200, $statusCode);
        $this->assertSame(["NEW" => ["github_pull_requests" => 3]], $body);
        $this->assertSame([], $this->reports);

    }//end testRunReturnsDataWhenTheReadSucceeds()


    /**
     * A busy webhooks API answers 503 and is reported once as a warning.
     *
     * @return void
     */
    public function testRunAnswers503AndWarnsWhenTheWebhooksApiIsUnavailable(): void
    {
        $load = function (): never {
            throw new WebhooksUnavailableException("Webhooks API get processing-state failed. Code: 503 - Error: 503 Service Unavailable", 503);
        };

        [$statusCode, $body] = WebhooksEndpoint::run($load, "processing-state", $this->buildReporter());

        $this->assertSame(503, $statusCode);
        $this->assertSame("Webhooks API unavailable", $body["error"]);
        $this->assertArrayHasKey("trace_id", $body);
        $this->assertCount(1, $this->reports);
        $this->assertSame("warning", $this->reports[0]["level"]);
        $this->assertSame("processing-state", $this->reports[0]["context"]["resource"]);
        $this->assertSame(503, $this->reports[0]["context"]["status_code"]);

    }//end testRunAnswers503AndWarnsWhenTheWebhooksApiIsUnavailable()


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

        $this->expectException(RequestException::class);
        try {
            WebhooksEndpoint::run($load, "processing-state", $this->buildReporter());
        } finally {
            $this->assertSame([], $this->reports);
        }

    }//end testRunRethrowsOtherFailures()


    /**
     * Only "try again later" statuses are transient.
     *
     * @return void
     */
    public function testIsTransient(): void
    {
        foreach ([-1, 502, 503, 504] as $statusCode) {
            $this->assertTrue(WebhooksUnavailableException::isTransient($statusCode), (string) $statusCode);
        }

        foreach ([200, 400, 401, 403, 404, 422, 500] as $statusCode) {
            $this->assertFalse(WebhooksUnavailableException::isTransient($statusCode), (string) $statusCode);
        }

    }//end testIsTransient()


}//end class
