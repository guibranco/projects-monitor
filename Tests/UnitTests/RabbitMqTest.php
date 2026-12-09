<?php

use PHPUnit\Framework\TestCase;
use GuiBranco\Pancake\ShieldsIo;
use GuiBranco\ProjectsMonitor\Library\CloudAmqp;
use GuiBranco\ProjectsMonitor\Library\ErrorReporter;
use GuiBranco\ProjectsMonitor\Library\RabbitMq;
use GuiBranco\ProjectsMonitor\Library\RequestException;

/**
 * Tests how RabbitMq builds its broker list: the fixed connection strings of
 * the secrets file merged with the CloudAMQP instances discovered through the
 * API, and what happens when that discovery fails.
 */
class RabbitMqTest extends TestCase
{
    private const FIXED = "amqp://guest:guest@queue:5672/";

    private const DISCOVERED = "amqps://u:p%40@broker.example.test/vhost";


    /**
     * A RabbitMq with its constructor skipped and the given properties set.
     *
     * @param array $properties The values of the private properties, by name.
     *
     * @return RabbitMq
     */
    private function getRabbitMq(array $properties): RabbitMq
    {
        $reflection = new ReflectionClass(RabbitMq::class);
        $rabbitMq   = $reflection->newInstanceWithoutConstructor();

        foreach ($properties as $name => $value) {
            $property = new ReflectionProperty(RabbitMq::class, $name);
            $property->setValue($rabbitMq, $value);
        }

        return $rabbitMq;

    }//end getRabbitMq()


    /**
     * Calls a private method.
     *
     * @param RabbitMq $rabbitMq  The instance.
     * @param string   $method    The method name.
     * @param array    $arguments The arguments.
     *
     * @return mixed
     */
    private function invoke(RabbitMq $rabbitMq, string $method, array $arguments): mixed
    {
        $reflection = new ReflectionMethod(RabbitMq::class, $method);

        return $reflection->invokeArgs($rabbitMq, $arguments);

    }//end invoke()


    /**
     * Reads a private property.
     *
     * @param object $object   The instance.
     * @param string $property The property name.
     *
     * @return mixed
     */
    private function property(object $object, string $property): mixed
    {
        $reflection = new ReflectionProperty($object, $property);

        return $reflection->getValue($object);

    }//end property()


    /**
     * An API key turns on the CloudAMQP discovery, on the default API URL
     * unless one is given; non-string fixed URLs are dropped.
     *
     * @return void
     */
    public function testConfigureWithAnApiKey(): void
    {
        $rabbitMq = $this->getRabbitMq([]);

        $this->invoke($rabbitMq, "configure", [[self::FIXED, 42], "key", ""]);

        $this->assertSame([self::FIXED], $this->property($rabbitMq, "fixedUrls"));
        $cloudAmqp = $this->property($rabbitMq, "cloudAmqp");
        $this->assertInstanceOf(CloudAmqp::class, $cloudAmqp);
        $this->assertSame(CloudAmqp::API_URL, $this->property($cloudAmqp, "apiUrl"));

        $this->invoke($rabbitMq, "configure", [null, "key", "https://api.example.test/"]);

        $this->assertSame([], $this->property($rabbitMq, "fixedUrls"));
        $this->assertSame("https://api.example.test", $this->property($this->property($rabbitMq, "cloudAmqp"), "apiUrl"));

    }//end testConfigureWithAnApiKey()


    /**
     * Without an API key there is no discovery.
     *
     * @return void
     */
    public function testConfigureWithoutAnApiKey(): void
    {
        $rabbitMq = $this->getRabbitMq([]);

        $this->invoke($rabbitMq, "configure", [[self::FIXED], null, null]);

        $this->assertNull($this->property($rabbitMq, "cloudAmqp"));
        $this->assertSame([self::FIXED], $this->property($rabbitMq, "fixedUrls"));

    }//end testConfigureWithoutAnApiKey()


    /**
     * The secrets file is read in its own scope, every time.
     *
     * @return void
     */
    public function testReadsTheVariablesOfTheSecretsFile(): void
    {
        $secretsFile = tempnam(sys_get_temp_dir(), "rabbitmq-secrets");
        file_put_contents($secretsFile, "<?php\n\$rabbitMqConnectionStrings[] = 'amqp://local';\n\$cloudAmqpApiKey = 'key';\n");

        try {
            $method = new ReflectionMethod(RabbitMq::class, "readSecrets");
            $first  = $method->invoke(null, $secretsFile);
            $second = $method->invoke(null, $secretsFile);
        } finally {
            unlink($secretsFile);
        }

        $this->assertSame(["amqp://local"], $first["rabbitMqConnectionStrings"]);
        $this->assertSame("key", $first["cloudAmqpApiKey"]);
        $this->assertSame($first["rabbitMqConnectionStrings"], $second["rabbitMqConnectionStrings"]);

    }//end testReadsTheVariablesOfTheSecretsFile()


    /**
     * The fixed and discovered brokers are merged without duplicates, the
     * credentials URL-decoded, and the discovery runs once per instance.
     *
     * @return void
     */
    public function testMergesFixedAndDiscoveredBrokers(): void
    {
        $cloudAmqp = $this->createMock(CloudAmqp::class);
        $cloudAmqp->expects($this->once())->method("getConnectionStrings")->willReturn([self::DISCOVERED, self::FIXED]);

        $properties              = [];
        $properties["fixedUrls"] = [self::FIXED];
        $properties["cloudAmqp"] = $cloudAmqp;
        $rabbitMq = $this->getRabbitMq($properties);

        $servers = $this->invoke($rabbitMq, "getServers", []);
        $this->invoke($rabbitMq, "getServers", []);

        $this->assertCount(2, $servers);
        $this->assertSame("queue", $servers[0]["host"]);
        $this->assertSame("broker.example.test", $servers[1]["host"]);
        $this->assertSame("u", $servers[1]["user"]);
        $this->assertSame("p@", $servers[1]["password"]);
        $this->assertSame("vhost", $servers[1]["vhost"]);

    }//end testMergesFixedAndDiscoveredBrokers()


    /**
     * A failed discovery is reported and the fixed brokers are still served.
     *
     * @return void
     */
    public function testReportsAFailedDiscoveryAndKeepsTheFixedBrokers(): void
    {
        $cloudAmqp = $this->createMock(CloudAmqp::class);
        $cloudAmqp->method("getConnectionStrings")->willThrowException(new RequestException("Code: 500"));

        $reporter = $this->createMock(ErrorReporter::class);
        $reporter->expects($this->once())->method("warning")->with(
            $this->stringContains("CloudAMQP instance discovery failed"),
            $this->callback(fn (array $context): bool => $context["reason"] === "Code: 500"),
            "rabbitmq"
        );

        $properties              = [];
        $properties["fixedUrls"] = [self::FIXED];
        $properties["cloudAmqp"] = $cloudAmqp;
        $properties["reporter"]  = $reporter;
        $rabbitMq = $this->getRabbitMq($properties);

        $this->assertSame([self::FIXED], $this->invoke($rabbitMq, "getConnectionStrings", []));

    }//end testReportsAFailedDiscoveryAndKeepsTheFixedBrokers()


    /**
     * A reporter that fails does not break the queue tile.
     *
     * @return void
     */
    public function testSurvivesAFailingReporter(): void
    {
        $cloudAmqp = $this->createMock(CloudAmqp::class);
        $cloudAmqp->method("getConnectionStrings")->willThrowException(new RequestException("down"));

        $reporter = $this->createMock(ErrorReporter::class);
        $reporter->method("warning")->willThrowException(new RuntimeException("sink down"));

        $properties              = [];
        $properties["fixedUrls"] = [self::FIXED];
        $properties["cloudAmqp"] = $cloudAmqp;
        $properties["reporter"]  = $reporter;
        $rabbitMq = $this->getRabbitMq($properties);

        $previous = ini_set("error_log", "/dev/null");
        try {
            $this->assertSame([self::FIXED], $this->invoke($rabbitMq, "getConnectionStrings", []));
        } finally {
            ini_set("error_log", (string) $previous);
        }

    }//end testSurvivesAFailingReporter()


    /**
     * The queue name is escaped in the purge button's aria-label.
     *
     * @return void
     */
    public function testEscapesTheQueueNameInThePurgeButton(): void
    {
        $queue              = [];
        $queue["name"]      = "q\" onfocus=\"alert(1)";
        $queue["messages"]  = 3;
        $queue["consumers"] = 1;

        $result = $this->invoke($this->getRabbitMq([]), "parseQueue", ["one.lmq.cloudamqp.com", "vhost", $queue, new ShieldsIo()]);
        $button = $result["item"][3];

        $this->assertStringContainsString("aria-label=\"Purge q&quot; onfocus=&quot;alert(1)\"", $button);
        $this->assertStringNotContainsString("onfocus=\"alert", $button);
        $this->assertSame("one", $result["item"][0]);

    }//end testEscapesTheQueueNameInThePurgeButton()


}//end class
