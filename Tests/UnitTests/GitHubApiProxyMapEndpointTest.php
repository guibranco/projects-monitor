<?php

use GuiBranco\ProjectsMonitor\Library\GitHubApiProxy;
use GuiBranco\ProjectsMonitor\Library\GitHubApiProxyMapEndpoint;
use GuiBranco\ProjectsMonitor\Library\GitHubApiProxyRange;
use GuiBranco\ProjectsMonitor\Library\RequestException;
use PHPUnit\Framework\TestCase;

/**
 * Tests the api/v1/github-api-proxy/map endpoint logic: query parsing, the
 * SVG answer and its headers, and the reported 502 on failure.
 */
class GitHubApiProxyMapEndpointTest extends TestCase
{

    private const SVG = '<svg xmlns="http://www.w3.org/2000/svg"></svg>';

    /**
     * Arguments getFlowMap() was called with: [range key, theme].
     *
     * @var array<int, string>
     */
    private array $calledWith = [];

    /**
     * Errors reported: [message, context].
     *
     * @var array<int, array{0: string, 1: array}>
     */
    private array $reported = [];


    /**
     * An endpoint whose proxy answers with $svg, or throws $failure.
     *
     * @param \Throwable|null $failure Thrown by getFlowMap() when set.
     *
     * @return GitHubApiProxyMapEndpoint
     */
    private function endpoint(?\Throwable $failure=null): GitHubApiProxyMapEndpoint
    {
        $builder = $this->getMockBuilder(GitHubApiProxy::class);
        $builder->disableOriginalConstructor();
        $builder->onlyMethods(['getFlowMap']);
        $proxy = $builder->getMock();
        $proxy->method('getFlowMap')->willReturnCallback(
            function (GitHubApiProxyRange $range, string $theme) use ($failure): string {
                $this->calledWith = [
                                     $range->key(),
                                     $theme,
                                    ];
                if ($failure !== null) {
                    throw $failure;
                }

                return self::SVG;
            }
        );

        return new GitHubApiProxyMapEndpoint(
            static fn(): GitHubApiProxy => $proxy,
            function (string $message, array $context): void {
                $this->reported[] = [
                                     $message,
                                     $context,
                                    ];
            }
        );

    }//end endpoint()


    /**
     * The SVG is returned with its content type, cache and CSP headers.
     *
     * @return void
     */
    public function testAnswersWithTheSvg(): void
    {
        $answer = $this->endpoint()->respond(['range' => '7d', 'theme' => 'light']);

        $this->assertSame(200, $answer['status']);
        $this->assertSame(self::SVG, $answer['body']);
        $this->assertContains('Content-Type: image/svg+xml; charset=UTF-8', $answer['headers']);
        $this->assertContains('Cache-Control: private, max-age=60', $answer['headers']);
        $this->assertContains("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'", $answer['headers']);
        $this->assertSame(['7d', 'light'], $this->calledWith);
        $this->assertSame([], $this->reported);

    }//end testAnswersWithTheSvg()


    /**
     * Missing, unknown or non-string parameters fall back to 24h and dark.
     *
     * @return array<string, array{0: array}>
     */
    public static function fallbackProvider(): array
    {
        return [
                'missing'    => [[]],
                'unknown'    => [
                                 [
                                  'range' => '1y',
                                  'theme' => 'neon',
                                 ],
                                ],
                'non-string' => [
                                 [
                                  'range' => ['7d'],
                                  'theme' => ['light'],
                                 ],
                                ],
               ];

    }//end fallbackProvider()


    /**
     * @param array $query Query parameters.
     *
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('fallbackProvider')]
    public function testFallsBackTo24hAndDark(array $query): void
    {
        $this->endpoint()->respond($query);

        $this->assertSame(['24h', 'dark'], $this->calledWith);

    }//end testFallsBackTo24hAndDark()


    /**
     * A failure is reported and answered with a 502 JSON error, never 401/403.
     *
     * @return void
     */
    public function testFailureIsReportedAnd502(): void
    {
        $answer = $this->endpoint(new RequestException('proxy down'))->respond([]);

        $this->assertSame(502, $answer['status']);
        $this->assertSame(['Content-Type: application/json; charset=UTF-8'], $answer['headers']);
        $this->assertSame('{"error":"GitHub API proxy flow map unavailable"}', $answer['body']);
        $this->assertCount(1, $this->reported);
        $this->assertSame('GitHub API proxy flow map failed to load: {reason}', $this->reported[0][0]);
        $this->assertSame('proxy down', $this->reported[0][1]['reason']);

    }//end testFailureIsReportedAnd502()


    /**
     * A client that cannot even be built (missing secrets) is a 502 too.
     *
     * @return void
     */
    public function testClientConstructionFailureIs502(): void
    {
        $endpoint = new GitHubApiProxyMapEndpoint(
            static function (): GitHubApiProxy {
                throw new RuntimeException('File not found: githubApiProxy.secrets.php');
            },
            function (string $message, array $context): void {
                $this->reported[] = [
                                     $message,
                                     $context,
                                    ];
            }
        );

        $answer = $endpoint->respond([]);

        $this->assertSame(502, $answer['status']);
        $this->assertSame('File not found: githubApiProxy.secrets.php', $this->reported[0][1]['reason']);

    }//end testClientConstructionFailureIs502()


}//end class
