<?php

namespace GuiBranco\ProjectsMonitor\Library;

/**
 * Turns a failed webhooks API call into the exception to throw: a
 * WebhooksUnavailableException when the API should be asked again later (no
 * response or timeout, or a 502/503/504 from it or from the web server in
 * front of it), a plain RequestException otherwise.
 */
class WebhooksRequestFailure
{
    /**
     * The first status code that means "try again later".
     */
    public const FIRST_TRANSIENT_STATUS_CODE = 502;

    /**
     * The last status code that means "try again later".
     */
    public const LAST_TRANSIENT_STATUS_CODE = 504;


    /**
     * Builds the exception for a failed call.
     *
     * @param string  $message    The message.
     * @param integer $statusCode The status code received (-1 when there was no response).
     *
     * @return RequestException
     */
    public function toException(string $message, int $statusCode): RequestException
    {
        if ($this->isTransient($statusCode) === true) {
            return new WebhooksUnavailableException($message, $statusCode);
        }

        return new RequestException($message);

    }//end toException()


    /**
     * Whether a status code means the webhooks API is temporarily unavailable.
     *
     * @param integer $statusCode The status code (-1 when there was no response).
     *
     * @return boolean
     */
    public function isTransient(int $statusCode): bool
    {
        if ($statusCode === WebhooksUnavailableException::NO_RESPONSE_STATUS_CODE) {
            return true;
        }

        return $statusCode >= self::FIRST_TRANSIENT_STATUS_CODE && $statusCode <= self::LAST_TRANSIENT_STATUS_CODE;

    }//end isTransient()


}//end class
