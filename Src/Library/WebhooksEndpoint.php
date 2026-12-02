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
 * (new WebhooksEndpoint())->respond(fn () => (new Webhooks())->getStatistics(), "processing-state");
 * ```
 */
class WebhooksEndpoint
{
    /**
     * Seconds a client should wait before asking again.
     */
    public const RETRY_AFTER_SECONDS = 30;

    /**
     * The reporter, created on first use when none was set.
     *
     * @var ErrorReporter|null
     */
    private $reporter;


    /**
     * Replaces the reporter.
     *
     * @param ErrorReporter $reporter The reporter.
     *
     * @return void
     */
    public function setReporter(ErrorReporter $reporter): void
    {
        $this->reporter = $reporter;

    }//end setReporter()


    /**
     * Runs the read and returns the status code and the body to answer with.
     *
     * @param callable $load     Reads the data from the webhooks API.
     * @param string   $resource What is read, for the report (e.g. "processing-state").
     *
     * @return array The status code (key "status_code") and the body (key "body").
     */
    public function run(callable $load, string $resource): array
    {
        try {
            $result = [];
            $result["status_code"] = 200;
            $result["body"]        = $load();
            return $result;
        } catch (WebhooksUnavailableException $e) {
            return $this->unavailable($e, $resource);
        }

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
    public function respond(callable $load, string $resource): void
    {
        $result = $this->run($load, $resource);
        if ($result["status_code"] !== 200 && headers_sent() === false) {
            http_response_code($result["status_code"]);
            header("Content-Type: application/json; charset=UTF-8");
            header(sprintf("Retry-After: %d", self::RETRY_AFTER_SECONDS));
        }

        echo json_encode($result["body"]);

    }//end respond()


    /**
     * Reports the unavailable webhooks API as a warning and builds the 503 answer.
     *
     * @param WebhooksUnavailableException $exception The failure.
     * @param string                       $resource  What was read.
     *
     * @return array The status code (key "status_code") and the body (key "body").
     */
    private function unavailable(WebhooksUnavailableException $exception, string $resource): array
    {
        $context = [];
        $context["resource"]    = $resource;
        $context["status_code"] = $exception->getStatusCode();
        $context["reason"]      = (new ErrorText())->summarize($exception->getMessage());
        $context["exception"]   = $exception;
        $this->getReporter()->warning("Webhooks API unavailable for {resource}: {reason}", $context, "webhooks");

        $body = [];
        $body["error"]    = "Webhooks API unavailable";
        $body["trace_id"] = (new LogStream())->getTraceId();

        $result = [];
        $result["status_code"] = 503;
        $result["body"]        = $body;
        return $result;

    }//end unavailable()


    /**
     * The reporter, created on first use when none was set.
     *
     * @return ErrorReporter
     */
    private function getReporter(): ErrorReporter
    {
        if ($this->reporter === null) {
            $this->reporter = new ErrorReporter();
        }

        return $this->reporter;

    }//end getReporter()


}//end class
