<?php

require_once __DIR__.'/CloudAmqpTestCase.php';

use GuiBranco\ProjectsMonitor\Library\CloudAmqp;

/**
 * Tests the cache of the CloudAMQP connection strings: freshness, the
 * API key it belongs to, stale and partial fallbacks, and the file itself.
 */
class CloudAmqpCacheTest extends CloudAmqpTestCase
{
    private const STALE_AGE = (CloudAmqp::CACHE_TTL_SECONDS + 1);


    /**
     * A fresh cache spares the API and serves exactly what was discovered.
     *
     * @return void
     */
    public function testServesTheCacheWhileFresh(): void
    {
        $this->getClient($this->getAccount(), self::API_KEY)->getConnectionStrings();
        $this->urls = [];

        $urls = $this->getClient([], self::API_KEY)->getConnectionStrings();

        $this->assertSame([self::FIRST_AMQP, self::SECOND_AMQP], $urls);
        $this->assertSame([], $this->urls);

    }//end testServesTheCacheWhileFresh()


    /**
     * The cache of another API key is ignored.
     *
     * @return void
     */
    public function testIgnoresTheCacheOfAnotherKey(): void
    {
        $this->seedCache(["amqps://other-account"], 0, true, "another-key");

        $urls = $this->getClient($this->getAccount(), self::API_KEY)->getConnectionStrings();

        $this->assertSame([self::FIRST_AMQP, self::SECOND_AMQP], $urls);
        $this->assertContains(self::LIST_URL, $this->urls);

    }//end testIgnoresTheCacheOfAnotherKey()


    /**
     * A stale cache is served when the API cannot be listed.
     *
     * @return void
     */
    public function testFallsBackToAStaleCacheWhenTheApiFails(): void
    {
        $this->seedCache(["amqps://old"], self::STALE_AGE, true, self::API_KEY);

        $answers = [];
        $answers[self::LIST_URL] = $this->getResponse(500, ["error" => "down"]);
        $urls = $this->getClient($answers, self::API_KEY)->getConnectionStrings();

        $this->assertSame(["amqps://old"], $urls);
        $this->assertSame([self::LIST_URL], $this->urls);

    }//end testFallsBackToAStaleCacheWhenTheApiFails()


    /**
     * When an instance cannot be read, the previous list is kept.
     *
     * @return void
     */
    public function testKeepsThePreviousListWhenAnInstanceFails(): void
    {
        $this->seedCache([self::FIRST_AMQP, self::SECOND_AMQP], self::STALE_AGE, true, self::API_KEY);

        $answers = $this->getAccount();
        unset($answers[self::SECOND_URL]);

        $urls = $this->getClient($answers, self::API_KEY)->getConnectionStrings();

        $this->assertSame([self::FIRST_AMQP, self::SECOND_AMQP], $urls);

    }//end testKeepsThePreviousListWhenAnInstanceFails()


    /**
     * Without a previous list, the instances that answered are served, and
     * the failed one is retried once the short partial TTL is over.
     *
     * @return void
     */
    public function testRetriesAFailedInstanceAfterThePartialTtl(): void
    {
        $answers = $this->getAccount();
        unset($answers[self::SECOND_URL]);
        $client = $this->getClient($answers, self::API_KEY);

        $this->assertSame([self::FIRST_AMQP], $client->getConnectionStrings());

        // Within the partial TTL: served from the cache.
        $this->urls = [];
        $client->getConnectionStrings();
        $this->assertSame([], $this->urls);

        // Past it: discovered again, the failed instance included.
        $cache         = json_decode(file_get_contents($this->cachePath), true);
        $cache["time"] = (time() - CloudAmqp::PARTIAL_TTL_SECONDS - 1);
        file_put_contents($this->cachePath, json_encode($cache));

        $client->getConnectionStrings();
        $this->assertContains(self::SECOND_URL, $this->urls);

    }//end testRetriesAFailedInstanceAfterThePartialTtl()


    /**
     * A corrupt cache file is ignored.
     *
     * @return void
     */
    public function testIgnoresACorruptCache(): void
    {
        mkdir(dirname($this->cachePath), 0700, true);
        file_put_contents($this->cachePath, "{broken");

        $urls = $this->getClient($this->getAccount(), self::API_KEY)->getConnectionStrings();

        $this->assertSame([self::FIRST_AMQP, self::SECOND_AMQP], $urls);

    }//end testIgnoresACorruptCache()


    /**
     * When the cache folder cannot be created, the URLs are still served.
     *
     * @return void
     */
    public function testServesTheUrlsWhenTheCacheCannotBeWritten(): void
    {
        // A file where the cache folder should be makes mkdir fail.
        mkdir(dirname(dirname($this->cachePath)), 0700, true);
        touch(dirname($this->cachePath));

        $previous = error_reporting(0);
        try {
            $urls = $this->getClient($this->getAccount(), self::API_KEY)->getConnectionStrings();
        } finally {
            error_reporting($previous);
            unlink(dirname($this->cachePath));
        }

        $this->assertSame([self::FIRST_AMQP, self::SECOND_AMQP], $urls);
        $this->assertFileDoesNotExist($this->cachePath);

    }//end testServesTheUrlsWhenTheCacheCannotBeWritten()


    /**
     * The cache file holding the passwords is readable only by its owner.
     *
     * @return void
     */
    public function testWritesAPrivateCacheFile(): void
    {
        $this->getClient($this->getAccount(), self::API_KEY)->getConnectionStrings();

        $this->assertSame(0600, (fileperms($this->cachePath) & 0777));

    }//end testWritesAPrivateCacheFile()


}//end class
