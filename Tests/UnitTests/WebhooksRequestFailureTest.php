<?php

use PHPUnit\Framework\TestCase;
use GuiBranco\ProjectsMonitor\Library\RequestException;
use GuiBranco\ProjectsMonitor\Library\WebhooksRequestFailure;
use GuiBranco\ProjectsMonitor\Library\WebhooksUnavailableException;

/**
 * Tests which failed webhooks API calls are transient (WebhooksUnavailableException)
 * and which are not (plain RequestException).
 */
class WebhooksRequestFailureTest extends TestCase
{
    /**
     * The message of the failures built in the tests.
     */
    private const MESSAGE = "Webhooks API get processing-state failed. Code: 503 - Error: busy";


    /**
     * No response and 502/503/504 give a WebhooksUnavailableException with the status code.
     *
     * @return void
     */
    public function testTransientStatusCodesGiveUnavailable(): void
    {
        $failure = new WebhooksRequestFailure();
        foreach ([-1, 502, 503, 504] as $statusCode) {
            $exception = $failure->toException(self::MESSAGE, $statusCode);

            $this->assertInstanceOf(WebhooksUnavailableException::class, $exception, (string) $statusCode);
            $this->assertSame($statusCode, $exception->getStatusCode());
            $this->assertSame(self::MESSAGE, $exception->getMessage());
        }

    }//end testTransientStatusCodesGiveUnavailable()


    /**
     * Any other status code gives a plain RequestException.
     *
     * @return void
     */
    public function testOtherStatusCodesGiveRequestException(): void
    {
        $failure = new WebhooksRequestFailure();
        foreach ([200, 400, 401, 403, 404, 422, 500, 501, 505] as $statusCode) {
            $exception = $failure->toException(self::MESSAGE, $statusCode);

            $this->assertSame(RequestException::class, get_class($exception), (string) $statusCode);
            $this->assertFalse($failure->isTransient($statusCode), (string) $statusCode);
        }

    }//end testOtherStatusCodesGiveRequestException()


}//end class
