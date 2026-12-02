<?php

namespace GuiBranco\ProjectsMonitor\Library;

/**
 * The webhooks API could not answer right now: no connection or timeout
 * (status -1), or a 502/503/504 from it or from the web server in front of it
 * (e.g. LiteSpeed's "The server is temporarily busy, try again later!").
 *
 * Unlike other RequestExceptions it is transient: the next poll usually works,
 * so callers answer "unavailable" and report a warning instead of a critical.
 */
class WebhooksUnavailableException extends RequestException
{
    /**
     * The status code of a request that got no response (connection failure or timeout).
     */
    public const NO_RESPONSE_STATUS_CODE = -1;

    /**
     * The status code received (-1 when there was no response).
     *
     * @var integer
     */
    private $statusCode;


    /**
     * Creates the exception.
     *
     * @param string  $message    The message.
     * @param integer $statusCode The status code received (-1 when there was no response).
     */
    public function __construct(string $message, int $statusCode)
    {
        parent::__construct($message);
        $this->statusCode = $statusCode;

    }//end __construct()


    /**
     * The status code received (-1 when there was no response).
     *
     * @return integer
     */
    public function getStatusCode(): int
    {
        return $this->statusCode;

    }//end getStatusCode()


}//end class
