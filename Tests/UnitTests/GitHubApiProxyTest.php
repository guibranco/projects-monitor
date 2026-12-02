<?php

use GuiBranco\Pancake\Request;
use GuiBranco\Pancake\Response;
use GuiBranco\ProjectsMonitor\Library\Configuration;
use GuiBranco\ProjectsMonitor\Library\GitHubApiProxy;
use GuiBranco\ProjectsMonitor\Library\GitHubApiProxyRange;
use GuiBranco\ProjectsMonitor\Library\RequestException;
use PHPUnit\Framework\TestCase;

/**
 * Tests the github-api-proxy client against a mocked HTTP boundary: the
 * bearer-authenticated GETs to each stats endpoint, unwrapping of `data`,
 * and the rule that a failed or malformed answer is a load failure.
 */
class GitHubApiProxyTest extends TestCase
{
    private const API_URL = 'https://api.github-proxy.example.test/';

    /**
     * Endpoints requested through requestMap(), in call order.
     *
     * @var string[]
     */
    private array $calledEndpoints = [];


    /**
     * Builds a GitHubApiProxy whose constructor (secrets file, real Request)
     * is skipped, with the private state set through reflection.
     *
     * @param Request $request Mocked HTTP client.
     *
     * @return GitHubApiProxy
     */
    private function proxyWith(Request $request): GitHubApiProxy
    {
        $config = new Configuration();
        $config->init();

        $builder = $this->getMockBuilder(GitHubApiProxy::class);
        $builder->disableOriginalConstructor();
        $builder->onlyMethods([]);
        $proxy = $builder->getMock();

        $state = [
                  'apiUrl'  => self::API_URL,
                  'headers' => ['Authorization: Bearer test-token'],
                  'request' => $request,
                 ];
        foreach ($state as $property => $value) {
            $reflection = new ReflectionProperty(GitHubApiProxy::class, $property);
            $reflection->setValue($proxy, $value);
        }

        return $proxy;

    }//end proxyWith()


    /**
     * A stand-in Response (no HTTP) with the given status, body and message.
     *
     * @param integer $status  HTTP status, or -1 for a transport failure.
     * @param string  $body    Response body.
     * @param string  $message Transport error message.
     *
     * @return Response
     */
    private function responseWith(int $status, string $body = '', string $message = ''): Response
    {
        $builder = $this->getMockBuilder(Response::class);
        $builder->disableOriginalConstructor();
        $builder->onlyMethods(['getStatusCode', 'getBody', 'getMessage']);
        $response = $builder->getMock();
        $response->method('getStatusCode')->willReturn($status);
        $response->method('getBody')->willReturn($body);
        $response->method('getMessage')->willReturn($message);

        return $response;

    }//end responseWith()


    /**
     * A Request mock answering each URL from a map; unknown URLs fail the test.
     *
     * @param array<string, Response> $responses Endpoint (relative) => response.
     *
     * @return Request
     */
    private function requestMap(array $responses): Request
    {
        $builder = $this->getMockBuilder(Request::class);
        $builder->disableOriginalConstructor();
        $builder->onlyMethods(['get']);
        $request = $builder->getMock();

        $request->method('get')->willReturnCallback(
            function (string $url, array $headers) use ($responses): Response {
                $this->assertSame(['Authorization: Bearer test-token'], $headers);
                $endpoint = substr($url, strlen(self::API_URL));
                $this->assertArrayHasKey($endpoint, $responses, 'Unexpected call: '.$endpoint);
                $this->calledEndpoints[] = $endpoint;

                return $responses[$endpoint];
            }
        );

        return $request;

    }//end requestMap()


    /**
     * A 200 wrapping the value in the stats API's {since, data} envelope.
     *
     * @param array $value Data member.
     *
     * @return Response
     */
    private function dataResponse(array $value): Response
    {
        $body = [
                 'since' => '2026-11-17T17:30:00Z',
                 'data'  => $value,
                ];

        return $this->responseWith(200, json_encode($body));

    }//end dataResponse()


    /**
     * All endpoints the dashboard reads, answering 200.
     *
     * @return array<string, Response>
     */
    private function okResponses(): array
    {
        $summary = [
                    'requests'      => 3,
                    'client_errors' => 1,
                   ];
        $caller  = [
                    'caller'   => 'guibranco',
                    'requests' => 3,
                   ];
        $health  = [
                    'status'  => 'ok',
                    'version' => '0.2.0',
                   ];
        $route   = [
                    'method'   => 'GET',
                    'route'    => '/repos/{owner}/{repo}',
                    'requests' => 3,
                   ];
        $request = [
                    'caller'   => 'guibranco',
                    'method'   => 'GET',
                    'route'    => '/repos/{owner}/{repo}',
                    'status'   => 200,
                    'requests' => 3,
                   ];

        return [
                'api/v1/summary?period=24h'              => $this->dataResponse($summary),
                'api/v1/timeline?period=24h&bucket=hour' => $this->dataResponse([]),
                'api/v1/callers?period=24h&limit=50'     => $this->dataResponse([$caller]),
                'api/v1/rate-limits'                     => $this->dataResponse([]),
                'api/v1/routes?period=24h&limit=50'      => $this->dataResponse([$route]),
                'api/v1/route-usage?period=24h&limit=50' => $this->dataResponse([$request]),
                'health'                                 => $this->responseWith(200, json_encode($health)),
               ];

    }//end okResponses()


    /**
     * The dashboard is built from all stats endpoints and the health check.
     *
     * @return void
     */
    public function testGetDashboardCallsEveryEndpoint(): void
    {
        $proxy  = $this->proxyWith($this->requestMap($this->okResponses()));
        $result = $proxy->getDashboard();

        $this->assertSame(3, $result['summary']['requests']);
        $this->assertSame(1, $result['summary']['errors']);
        $this->assertSame('0.2.0', $result['health']['version']);
        $this->assertCount(2, $result['callers']);
        $this->assertCount(25, $result['timeline']);
        $this->assertCount(2, $result['routes']);
        $this->assertCount(2, $result['requests']);

        $expected = array_keys($this->okResponses());
        $called   = $this->calledEndpoints;
        sort($expected);
        sort($called);
        $this->assertSame($expected, $called, 'Each endpoint is called exactly once.');

    }//end testGetDashboardCallsEveryEndpoint()


    /**
     * The chosen range sets the period and timeline bucket of every stats call.
     *
     * @return void
     */
    public function testGetDashboardUsesTheRange(): void
    {
        $responses = [];
        foreach ($this->okResponses() as $endpoint => $response) {
            $endpoint = str_replace('period=24h&bucket=hour', 'period=30d&bucket=day', $endpoint);
            $responses[str_replace('period=24h', 'period=30d', $endpoint)] = $response;
        }

        $proxy  = $this->proxyWith($this->requestMap($responses));
        $result = $proxy->getDashboard(new GitHubApiProxyRange('30d'));

        $this->assertSame('30d', $result['range']['key']);
        $this->assertCount(31, $result['timeline']);

    }//end testGetDashboardUsesTheRange()


    /**
     * A non-200 answer (e.g. the allow-list's 403) is a load failure.
     *
     * @return void
     */
    public function testNon200IsALoadFailure(): void
    {
        $responses = $this->okResponses();
        $responses['api/v1/summary?period=24h'] = $this->responseWith(403, '{"message":"not allowed"}');
        $proxy = $this->proxyWith($this->requestMap($responses));

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('(403)');
        $proxy->getDashboard();

    }//end testNon200IsALoadFailure()


    /**
     * A transport failure reports the transport message.
     *
     * @return void
     */
    public function testTransportFailureReportsTheMessage(): void
    {
        $responses = $this->okResponses();
        $responses['api/v1/summary?period=24h'] = $this->responseWith(-1, '', 'Could not resolve host');
        $proxy = $this->proxyWith($this->requestMap($responses));

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('Could not resolve host');
        $proxy->getDashboard();

    }//end testTransportFailureReportsTheMessage()


    /**
     * A 200 without a data member is a load failure, never empty stats.
     *
     * @return void
     */
    public function testMissingDataIsALoadFailure(): void
    {
        $responses = $this->okResponses();
        $responses['api/v1/callers?period=24h&limit=50'] = $this->responseWith(200, '{"since":"x"}');
        $proxy = $this->proxyWith($this->requestMap($responses));

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('no data member');
        $proxy->getDashboard();

    }//end testMissingDataIsALoadFailure()


    /**
     * A Request mock answering one flow map call, recording its URL and headers.
     *
     * @param Response $response Answer.
     * @param array    $seen     Receives 'url' and 'headers'.
     *
     * @return Request
     */
    private function mapRequest(Response $response, array &$seen): Request
    {
        $builder = $this->getMockBuilder(Request::class);
        $builder->disableOriginalConstructor();
        $builder->onlyMethods(['get']);
        $request = $builder->getMock();
        $request->method('get')->willReturnCallback(
            function (string $url, array $headers) use ($response, &$seen): Response {
                $seen = [
                         'url'     => $url,
                         'headers' => $headers,
                        ];

                return $response;
            }
        );

        return $request;

    }//end mapRequest()


    /**
     * The flow map asks the proxy for the range and theme, without a
     * background, as SVG, and returns the document unchanged.
     *
     * @return void
     */
    public function testGetFlowMapReturnsTheSvg(): void
    {
        $seen  = [];
        $svg   = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"></svg>';
        $proxy = $this->proxyWith($this->mapRequest($this->responseWith(200, $svg), $seen));

        $this->assertSame($svg, $proxy->getFlowMap(new GitHubApiProxyRange('7d'), 'light'));
        $this->assertSame(self::API_URL.'api/v1/map.svg?period=7d&theme=light&transparent=true', $seen['url']);
        $this->assertSame(['Authorization: Bearer test-token', 'Accept: image/svg+xml'], $seen['headers']);

    }//end testGetFlowMapReturnsTheSvg()


    /**
     * Anything but "light" is drawn dark, the dashboard default; the range defaults to 24h.
     *
     * @return void
     */
    public function testGetFlowMapDefaultsToDarkAnd24h(): void
    {
        $seen  = [];
        $proxy = $this->proxyWith($this->mapRequest($this->responseWith(200, '<?xml version="1.0"?><svg></svg>'), $seen));

        $proxy->getFlowMap(null, 'neon');
        $this->assertSame(self::API_URL.'api/v1/map.svg?period=24h&theme=dark&transparent=true', $seen['url']);

    }//end testGetFlowMapDefaultsToDarkAnd24h()


    /**
     * A non-200 answer is a load failure carrying the status.
     *
     * @return void
     */
    public function testGetFlowMapNon200IsALoadFailure(): void
    {
        $seen  = [];
        $proxy = $this->proxyWith($this->mapRequest($this->responseWith(401, '{"error":"unauthorized"}'), $seen));

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('(401)');
        $proxy->getFlowMap();

    }//end testGetFlowMapNon200IsALoadFailure()


    /**
     * A 200 that is not an SVG document (e.g. an HTML error page) is refused.
     *
     * @return void
     */
    public function testGetFlowMapRefusesNonSvg(): void
    {
        $seen  = [];
        $proxy = $this->proxyWith($this->mapRequest($this->responseWith(200, '<html><body>oops</body></html>'), $seen));

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('not an SVG document');
        $proxy->getFlowMap();

    }//end testGetFlowMapRefusesNonSvg()


    /**
     * A flow map shaped like the proxy's output (styles, titles, ribbons,
     * animated dots) is accepted.
     *
     * @return void
     */
    public function testUnsafeSvgReasonAcceptsTheProxyMap(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" class="gapm gapm-dark" viewBox="0 0 980 400" role="img" aria-labelledby="gapm-title"><title id="gapm-title">GitHub API traffic</title><style>.gapm-ribbon{fill:none;stroke:var(--gapm-c)}</style><g class="gapm-flow"><title>node1 → bot → /repos/*/pulls: 3 requests</title><path class="gapm-ribbon" d="M1 2 C3 4 5 6 7 8" stroke-width="2"/></g><circle class="gapm-dot" r="3"><animateMotion dur="3s" begin="-1s" repeatCount="indefinite" path="M1 2 L3 4"/></circle><text x="1" y="2">&lt;script&gt;</text></svg>';

        $this->assertNull(GitHubApiProxy::unsafeSvgReason($svg));

    }//end testUnsafeSvgReasonAcceptsTheProxyMap()


    /**
     * Documents that could run script, load something or declare entities are refused.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function unsafeSvgProvider(): array
    {
        $namespace = 'xmlns="http://www.w3.org/2000/svg"';

        return [
                'script element'       => [
                                           '<svg '.$namespace.'><script>alert(1)</script></svg>',
                                           'element <script>',
                                          ],
                'foreignObject'        => [
                                           '<svg '.$namespace.'><foreignObject><div/></foreignObject></svg>',
                                           'element <foreignobject>',
                                          ],
                'event handler'        => [
                                           '<svg '.$namespace.' onload="alert(1)"></svg>',
                                           'attribute onload',
                                          ],
                'link'                 => [
                                           '<svg '.$namespace.' xmlns:xlink="http://www.w3.org/1999/xlink"><a xlink:href="javascript:x"><text>t</text></a></svg>',
                                           'element <a>',
                                          ],
                'href attribute'       => [
                                           '<svg '.$namespace.'><rect href="https://example.test"/></svg>',
                                           'attribute href',
                                          ],
                'style with url()'     => [
                                           '<svg '.$namespace.'><style>rect{fill:url(https://example.test/x)}</style></svg>',
                                           'style loads external content',
                                          ],
                'inline style @import' => [
                                           '<svg '.$namespace.'><rect style="@import \'x.css\'"/></svg>',
                                           'style loads external content',
                                          ],
                'escaped @import'      => [
                                           '<svg '.$namespace.'><style>@im\\port "https://example.test/x.css";</style></svg>',
                                           'style loads external content',
                                          ],
                '@font-face'           => [
                                           '<svg '.$namespace.'><style>@font-face{font-family:x}</style></svg>',
                                           'style loads external content',
                                          ],
                'doctype'              => [
                                           '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x "y">]><svg '.$namespace.'>&x;</svg>',
                                           'DOCTYPE or entity declarations are not allowed',
                                          ],
                'malformed'            => [
                                           '<svg '.$namespace.'><g></svg>',
                                           'not well-formed SVG',
                                          ],
                'not an svg root'      => [
                                           '<html><body/></html>',
                                           'not well-formed SVG',
                                          ],
               ];

    }//end unsafeSvgProvider()


    /**
     * @param string $svg    Document.
     * @param string $reason Expected reason.
     *
     * @return void
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('unsafeSvgProvider')]
    public function testUnsafeSvgReasonRefusesActiveContent(string $svg, string $reason): void
    {
        $this->assertSame($reason, GitHubApiProxy::unsafeSvgReason($svg));

    }//end testUnsafeSvgReasonRefusesActiveContent()


    /**
     * An SVG with active content from the proxy is a load failure, never served.
     *
     * @return void
     */
    public function testGetFlowMapRefusesActiveContent(): void
    {
        $seen  = [];
        $svg   = '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>';
        $proxy = $this->proxyWith($this->mapRequest($this->responseWith(200, $svg), $seen));

        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('flow map refused (element <script>)');
        $proxy->getFlowMap();

    }//end testGetFlowMapRefusesActiveContent()


}//end class
