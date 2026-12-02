<?php

use GuiBranco\ProjectsMonitor\Library\SvgSafety;
use PHPUnit\Framework\TestCase;

/**
 * Tests the SVG safety check used for the github-api-proxy flow map: the
 * proxy's own map is accepted, and documents that could run script, load
 * something or declare entities are refused with a reason.
 */
class SvgSafetyTest extends TestCase
{


    /**
     * A flow map shaped like the proxy's output (styles, titles, ribbons,
     * animated dots) is accepted.
     *
     * @return void
     */
    public function testAcceptsTheProxyMap(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" class="gapm gapm-dark" viewBox="0 0 980 400" role="img" aria-labelledby="gapm-title"><title id="gapm-title">GitHub API traffic</title><style>.gapm-ribbon{fill:none;stroke:var(--gapm-c)}</style><g class="gapm-flow"><title>node1 → bot → /repos/*/pulls: 3 requests</title><path class="gapm-ribbon" d="M1 2 C3 4 5 6 7 8" stroke-width="2"/></g><circle class="gapm-dot" r="3"><animateMotion dur="3s" begin="-1s" repeatCount="indefinite" path="M1 2 L3 4"/></circle><text x="1" y="2">&lt;script&gt;</text></svg>';

        $this->assertNull((new SvgSafety())->refusalReason($svg));

    }//end testAcceptsTheProxyMap()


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
    public function testRefusesActiveContent(string $svg, string $reason): void
    {
        $this->assertSame($reason, (new SvgSafety())->refusalReason($svg));

    }//end testRefusesActiveContent()


}//end class
