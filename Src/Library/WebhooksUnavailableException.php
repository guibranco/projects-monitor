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
     * Status codes of the webhooks API (or its proxy) that mean "try again later".
     */
    public const TRANSIENT_STATUS_CODES = [-1, 502, 503, 504];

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
     * Whether a status code means the webhooks API is temporarily unavailable.
     *
     * @param integer $statusCode The status code (-1 when there was no response).
     *
     * @return boolean
     */
    public static function isTransient(int $statusCode): bool
    {
        return in_array($statusCode, self::TRANSIENT_STATUS_CODES, true);

    }//end isTransient()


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
