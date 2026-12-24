<?php

declare(strict_types=1);

namespace Facturino\Tests;

use Facturino\Facturino;
use PHPUnit\Framework\TestCase;

/**
 * A consumer written against 2.13 keeps working against 2.14.
 *
 * 2.14 only adds optional parameters, optional fields and new members. Every
 * 2.13 call below is made exactly as 2.13 documented it, under strict_types,
 * and the reflected signatures must still accept it.
 */
final class Compat213Test extends TestCase
{
    private ?LoopbackServer $server = null;

    protected function setUp(): void
    {
        Facturino::reset();
        $this->server = new LoopbackServer();
        Facturino::setApiKey('fac_test_compat');
        Facturino::setApiBase($this->server->baseUrl());
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        Facturino::reset();
    }

    public function testThe213CallsStillRunAndSendTheSameRequests(): void
    {
        $server = $this->server;
        $this->assertNotNull($server);
        $server->respondWith(200, '{"id":"job_1","object":"job","status":"pending"}');

        \Facturino\ReceivedInvoice::refuse('rin_1', ['reason' => 'Wrong amount']);
        $refuse = $server->lastRequest();
        \Facturino\ReceivedInvoice::suspend('rin_1');
        $suspend = $server->lastRequest();
        \Facturino\Export::exportInvoices(['period_start' => '2026-01-01', 'period_end' => '2026-12-31', 'statuses' => ['paid']]);
        $archive = $server->lastRequest();
        \Facturino\Export::exportInvoices();
        $bare = $server->lastRequest();
        \Facturino\Export::generateFec(['period_start' => '2026-01-01']);
        $fec = $server->lastRequest();
        \Facturino\Export::getExportStatus('job_1');
        $status = $server->lastRequest();
        \Facturino\Export::getFecStatus('job_1');
        $fecStatus = $server->lastRequest();

        $this->assertSame(['reason' => 'Wrong amount'], json_decode($refuse['body'], true));
        $this->assertSame('', $suspend['body']);
        $this->assertSame(
            ['period_start' => '2026-01-01', 'period_end' => '2026-12-31', 'statuses' => ['paid']],
            json_decode($archive['body'], true),
        );
        $this->assertSame('{}', $bare['body']);
        $this->assertSame(['period_start' => '2026-01-01'], json_decode($fec['body'], true));
        $this->assertSame('/v1/exports/job_1', $status['path']);
        $this->assertSame('/v1/exports/fec/job_1', $fecStatus['path']);
    }

    public function testThe213SignaturesAreOnlyExtendedWithOptionalParameters(): void
    {
        $expected = [
            [\Facturino\Resource\ReceivedInvoice::class, 'refuse', ['id', 'params'], 2],
            [\Facturino\Resource\ReceivedInvoice::class, 'suspend', ['id', 'params'], 1],
            [\Facturino\Resource\Export::class, 'generateFec', ['params'], 0],
            [\Facturino\Resource\Export::class, 'getFecStatus', ['jobId'], 1],
            [\Facturino\Resource\Export::class, 'getExportStatus', ['jobId'], 1],
            [\Facturino\Resource\Export::class, 'exportInvoices', ['params'], 0],
        ];

        foreach ($expected as [$class, $method, $names, $required]) {
            $reflection = new \ReflectionMethod($class, $method);
            $this->assertTrue($reflection->isStatic(), "{$class}::{$method}() stays static");
            $this->assertSame($names, array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $reflection->getParameters()));
            $this->assertSame($required, $reflection->getNumberOfRequiredParameters(), "{$class}::{$method}() required parameters");
            $this->assertSame('array', (string) $reflection->getReturnType());
        }
    }

    public function testTheExportReadyEventDataKeepsItsFields(): void
    {
        $data = \Facturino\Model\WebhookEventData::fromArray(['id' => 'job_1', 'object' => 'export', 'count' => 3]);

        $this->assertSame('job_1', $data->id);
        $this->assertSame('export', $data->object);
        $this->assertSame(3, $data->count);
    }

    public function testTheVersionIsTheOneTheUserAgentSends(): void
    {
        $server = $this->server;
        $this->assertNotNull($server);

        \Facturino\Export::getExportStatus('job_1');

        $this->assertSame('facturino-php/' . Facturino::VERSION, $server->lastRequest()['headers']['User-Agent']);
        $this->assertSame('2.14.0', Facturino::VERSION);
        $this->assertSame('2026-09-01', Facturino::API_VERSION);
    }
}
