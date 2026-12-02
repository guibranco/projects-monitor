<?php

namespace GuiBranco\ProjectsMonitor\Library;

/**
 * Runs the read of an api/v1 endpoint backed by the webhooks API and turns a
 * temporarily unavailable webhooks API into a 503 answer plus a warning,
 * instead of an unhandled exception (a critical and a 500).
 *
 * The dashboard loader drops non-200 answers, so the section keeps the last
 * data it showed and the next poll (30 s later) tries again: no zeroed gauge,
 * no "Loading…" stuck on a 500. Any other failure is left to ErrorHandler.
 *
 * ```php
 * WebhooksEndpoint::respond(fn () => (new Webhooks())->getStatistics(), "processing-state");
 * ```
 */
class WebhooksEndpoint
{
    /**
     * Seconds a client should wait before asking again.
     */
    public const RETRY_AFTER_SECONDS = 30;


    /**
     * Runs the read and returns the status code and the body to answer with.
     *
     * @param callable           $load     Reads the data from the webhooks API.
     * @param string             $resource What is read, for the report (e.g. "processing-state").
     * @param ErrorReporter|null $reporter The reporter (a new one when null).
     *
     * @return array{0: int, 1: mixed} The status code and the body.
     */
    public static function run(callable $load, string $resource, ?ErrorReporter $reporter = null): array
    {
        try {
            return [200, $load()];
        } catch (WebhooksUnavailableException $e) {
            $context = [
                        "resource"    => $resource,
                        "status_code" => $e->getStatusCode(),
                        "reason"      => (new ErrorText())->summarize($e->getMessage()),
                        "exception"   => $e,
                       ];
            ($reporter ?? new ErrorReporter())->warning("Webhooks API unavailable for {resource}: {reason}", $context, "webhooks");

            $body = [
                     "error"    => "Webhooks API unavailable",
                     "trace_id" => (new LogStream())->getTraceId(),
                    ];
            return [503, $body];
        }//end try

    }//end run()


    /**
     * Runs the read and writes the JSON answer (503 with Retry-After when the
     * webhooks API is temporarily unavailable).
     *
     * @param callable $load     Reads the data from the webhooks API.
     * @param string   $resource What is read, for the report (e.g. "processing-state").
     *
     * @return void
     */
    public static function respond(callable $load, string $resource): void
    {
        [$statusCode, $body] = self::run($load, $resource);
        if ($statusCode !== 200 && headers_sent() === false) {
            http_response_code($statusCode);
            header("Content-Type: application/json; charset=UTF-8");
            header("Retry-After: " . self::RETRY_AFTER_SECONDS);
        }

        echo json_encode($body);

    }//end respond()


}//end class
