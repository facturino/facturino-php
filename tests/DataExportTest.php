<?php

declare(strict_types=1);

namespace Facturino\Tests;

use Facturino\Exception\ApiException;
use Facturino\Exception\ConflictException;
use Facturino\Exception\InvalidRequestException;
use Facturino\Exception\RateLimitException;
use Facturino\Facturino;
use Facturino\Model\WebhookEventData;
use PHPUnit\Framework\TestCase;

/**
 * Data exports (CSV), split invoice archives and the export.ready event data.
 * The tests assert the exact path, headers and JSON the SDK produces against a
 * loopback recorder: nothing leaves the machine.
 */
final class DataExportTest extends TestCase
{
    private ?LoopbackServer $server = null;

    private ?SequenceServer $sequence = null;

    protected function setUp(): void
    {
        Facturino::reset();
        Facturino::setApiKey('fac_test_exports');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        $this->sequence?->stop();
        Facturino::reset();
    }

    private function loopback(): LoopbackServer
    {
        $this->server = new LoopbackServer();
        Facturino::setApiBase($this->server->baseUrl());

        return $this->server;
    }

    /** @param list<array{status: int, body: string, headers?: array<string, string>}> $responses */
    private function sequence(array $responses): SequenceServer
    {
        $this->sequence = new SequenceServer($responses);
        Facturino::setApiBase($this->sequence->baseUrl());

        return $this->sequence;
    }

    /** @return array<string, mixed> */
    private static function fixture(string $name): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/fixtures/contract/' . $name . '.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    private static function json(mixed $value): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR);
    }

    private static function failure(string $type, string $code, string $extra = ''): string
    {
        return '{"error":{"type":"' . $type . '","code":"' . $code . '","message":"refused","request_id":"req_export"' . $extra . '}}';
    }

    /** @return array<string, string> */
    private static function request(): array
    {
        return ['type' => 'invoices', 'period_start' => '2026-01-01', 'period_end' => '2026-12-31'];
    }

    public function testResourceIsExposedOnBothClasses(): void
    {
        foreach (['listTypes', 'create', 'exportInvoices', 'getExportStatus', 'generateFec', 'getFecStatus'] as $method) {
            $this->assertTrue(method_exists(\Facturino\Export::class, $method), "\\Facturino\\Export::{$method}()");
            $this->assertTrue(method_exists(\Facturino\Resource\Export::class, $method), "\\Facturino\\Resource\\Export::{$method}()");
        }
    }

    public function testListTypesReadsTheCatalogueWithoutABody(): void
    {
        $catalogue = self::fixture('export-types');
        $server = $this->loopback();
        $server->respondWith(200, self::json($catalogue));

        $result = \Facturino\Export::listTypes();

        $request = $server->lastRequest();
        $this->assertSame('GET', $request['method']);
        $this->assertSame('/v1/exports/types', $request['path']);
        $this->assertSame('', $request['body']);
        $this->assertSame($catalogue, $result);
        $this->assertSame(50, $result['daily_limit']);
        $this->assertSame(['invoices', 'invoice_lines', 'credit_notes', 'payments'], array_column($result['data'], 'type'));
        $payments = $result['data'][3];
        $this->assertNull($payments['statuses']);
        $this->assertSame(['amount'], $payments['totals']);
    }

    public function testCreateRequestsAnExportAndReturnsThePendingJob(): void
    {
        $created = self::fixture('data-export-job');
        $server = $this->loopback();
        $server->respondWith(202, self::json($created));

        $job = \Facturino\Export::create(self::request());

        $request = $server->lastRequest();
        $this->assertSame('POST', $request['method']);
        $this->assertSame('/v1/exports', $request['path']);
        $this->assertSame(self::request(), json_decode($request['body'], true));
        $this->assertNotEmpty($request['headers']['Idempotency-Key']);
        $this->assertSame($created, $job);
        $this->assertSame('data_export', $job['type']);
        $this->assertSame('pending', $job['status']);
    }

    public function testCreateSendsStatusesCustomerColumnsLocaleAndAKey(): void
    {
        $server = $this->loopback();
        $server->respondWith(202, self::json(self::fixture('data-export-job')));
        $full = [
            'type' => 'payments', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30',
            'customer_id' => 'cus_abc123',
            'columns' => ['payment_date', 'amount', 'method', 'invoice_number'],
            'locale' => 'intl',
        ];
        $withStatuses = self::request() + ['statuses' => ['paid', 'partially_paid']];

        \Facturino\Export::create($full, 'export-nov');
        $first = $server->lastRequest();
        \Facturino\Export::create($withStatuses);
        $second = $server->lastRequest();

        $this->assertSame('export-nov', $first['headers']['Idempotency-Key']);
        $this->assertSame($full, json_decode($first['body'], true));
        $this->assertSame($withStatuses, json_decode($second['body'], true));
    }

    public function testCreateReadsAReusedJobCompletedWithRowsAndTotals(): void
    {
        $this->loopback()->respondWith(202, self::json(self::fixture('data-export-job-reused')));

        $job = \Facturino\Export::create(['type' => 'payments', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30']);

        $this->assertTrue($job['reused']);
        $this->assertSame('completed', $job['status']);
        $this->assertSame(212, $job['rows']);
        $this->assertSame(['amount' => 4873050], $job['totals']);
    }

    public function testCreateAnswers402WhenThePlanDoesNotOpenTheExport(): void
    {
        $this->loopback()->respondWith(402, self::failure('plan_limit_error', 'plan_limit_exceeded'));

        try {
            \Facturino\Export::create(['type' => 'invoice_lines'] + self::request());
            $this->fail('A plan limit was expected');
        } catch (InvalidRequestException $error) {
            $this->assertSame(402, $error->getHttpStatus());
            $this->assertSame('plan_limit_error', $error->getErrorType());
        }
    }

    public function testCreateAnswers402QuotaExceededAndDoesNotRetry(): void
    {
        $server = $this->loopback();
        $server->respondWith(402, self::failure('plan_limit_error', 'quota_exceeded'));

        try {
            \Facturino\Export::create(self::request());
            $this->fail('A quota refusal was expected');
        } catch (InvalidRequestException $error) {
            $this->assertSame(402, $error->getHttpStatus());
            $this->assertSame('quota_exceeded', $error->getErrorCode());
        }
        $this->assertCount(1, $server->requests());
    }

    /** @return array<string, array{string}> */
    public static function refusedFields(): array
    {
        return array_combine(
            ['type', 'period_end', 'columns', 'statuses', 'customer_id', 'locale'],
            array_map(static fn (string $field): array => [$field], ['type', 'period_end', 'columns', 'statuses', 'customer_id', 'locale']),
        );
    }

    /** @dataProvider refusedFields */
    public function testCreateAnswers422NamingTheField(string $param): void
    {
        $this->loopback()->respondWith(422, self::failure('validation_error', 'validation_error', ',"param":"' . $param . '"'));

        try {
            \Facturino\Export::create(self::request());
            $this->fail('A validation refusal was expected');
        } catch (InvalidRequestException $error) {
            $this->assertSame(422, $error->getHttpStatus());
            $this->assertSame($param, $error->getParam());
        }
    }

    public function testCreateAnswers409WhenAKeyIsReusedWithAnotherBody(): void
    {
        $this->loopback()->respondWith(409, self::failure('conflict_error', 'conflict'));

        $this->expectException(ConflictException::class);
        \Facturino\Export::create(self::request(), 'same-key');
    }

    public function testCreateRetries429ThenServerErrorWithOneKeyAndOpensOneJob(): void
    {
        $created = self::fixture('data-export-job');
        $sequence = $this->sequence([
            ['status' => 429, 'body' => self::failure('rate_limit_error', 'rate_limit_exceeded'), 'headers' => ['Retry-After' => '0']],
            ['status' => 503, 'body' => self::failure('api_error', 'internal_error'), 'headers' => ['Retry-After' => '0']],
            ['status' => 202, 'body' => self::json($created)],
        ]);

        $job = \Facturino\Export::create(self::request());

        $this->assertSame($created, $job);
        $requests = $sequence->requests();
        $this->assertCount(3, $requests);
        $keys = array_unique(array_map(static fn (array $request): string => $request['headers']['Idempotency-Key'], $requests));
        $this->assertCount(1, $keys);
    }

    public function testCreateGivesUpWithTheRateLimitErrorOnceRetriesAreSpent(): void
    {
        $sequence = $this->sequence([
            ['status' => 429, 'body' => self::failure('rate_limit_error', 'rate_limit_exceeded'), 'headers' => ['Retry-After' => '0']],
        ]);

        try {
            \Facturino\Export::create(self::request());
            $this->fail('A rate limit was expected');
        } catch (RateLimitException $error) {
            $this->assertSame(429, $error->getHttpStatus());
        }
        $this->assertCount(4, $sequence->requests());
    }

    public function testGetExportStatusReadsRowsTotalsAndFiles(): void
    {
        $finished = self::fixture('export-status');
        $server = $this->loopback();
        $server->respondWith(200, self::json($finished));

        $job = \Facturino\Export::getExportStatus($finished['id']);

        $this->assertSame('/v1/exports/' . $finished['id'], $server->lastRequest()['path']);
        $this->assertSame($finished, $job);
        $this->assertSame('invoices', $job['export_type']);
        $this->assertSame(15000, $job['rows']);
        $this->assertSame(['totalHT' => 100000010, 'totalVAT' => 20000002, 'totalTTC' => 120000012], $job['totals']);
        $this->assertSame('factures-2026-01-01_2026-12-31.csv', $job['files'][0]['name']);
        $this->assertSame(2048, $job['files'][0]['size']);
    }

    public function testGetExportStatusListsEveryFileOfASplitArchive(): void
    {
        $split = self::fixture('export-status-split');
        $this->loopback()->respondWith(200, self::json($split));

        $job = \Facturino\Export::getExportStatus($split['id']);

        $this->assertSame('invoice_export', $job['type']);
        $this->assertFalse($job['truncated']);
        $this->assertSame(
            ['factures-2025-01-01_2026-12-31-partie-001.zip', 'factures-2025-01-01_2026-12-31-partie-002.zip'],
            array_column($job['files'], 'name'),
        );
    }

    public function testFollowAJobFromProcessingToCompleted(): void
    {
        $finished = self::fixture('export-status');
        $this->sequence([
            ['status' => 200, 'body' => self::json(['id' => $finished['id'], 'object' => 'job', 'type' => 'data_export', 'status' => 'processing'])],
            ['status' => 200, 'body' => self::json($finished)],
        ]);

        $first = \Facturino\Export::getExportStatus($finished['id']);
        $second = \Facturino\Export::getExportStatus($finished['id']);

        $this->assertArrayNotHasKey('files', $first);
        $this->assertSame('completed', $second['status']);
        $this->assertCount(1, $second['files']);
    }

    public function testExportInvoicesSplitSendsThePeriodAndReadsTheSplitJob(): void
    {
        $server = $this->loopback();
        $server->respondWith(202, self::json(['id' => 'job_2', 'object' => 'job', 'type' => 'invoice_export', 'status' => 'pending', 'split' => true]));
        $params = ['period_start' => '2025-01-01', 'period_end' => '2026-12-31', 'statuses' => ['paid'], 'split' => true];

        $job = \Facturino\Export::exportInvoices($params);

        $request = $server->lastRequest();
        $this->assertSame('/v1/exports/invoices', $request['path']);
        $this->assertSame($params, json_decode($request['body'], true));
        $this->assertTrue($job['split']);
    }

    public function testExportInvoicesWithoutSplitKeepsTheBodyUnchanged(): void
    {
        $server = $this->loopback();
        $server->respondWith(202, self::json(['id' => 'job_1', 'object' => 'job', 'type' => 'invoice_export', 'status' => 'pending']));

        \Facturino\Export::exportInvoices(['period_start' => '2026-01-01']);

        $this->assertSame(['period_start' => '2026-01-01'], json_decode($server->lastRequest()['body'], true));
    }

    public function testExportInvoicesSplitAnswers402QuotaAnd422Period(): void
    {
        $this->sequence([
            ['status' => 402, 'body' => self::failure('plan_limit_error', 'quota_exceeded')],
            ['status' => 422, 'body' => self::failure('validation_error', 'validation_error', ',"param":"period_start"')],
        ]);

        try {
            \Facturino\Export::exportInvoices(['period_start' => '2025-01-01', 'period_end' => '2026-12-31', 'split' => true]);
            $this->fail('A quota refusal was expected');
        } catch (InvalidRequestException $error) {
            $this->assertSame(402, $error->getHttpStatus());
            $this->assertSame('quota_exceeded', $error->getErrorCode());
        }
        try {
            \Facturino\Export::exportInvoices(['split' => true]);
            $this->fail('A period refusal was expected');
        } catch (InvalidRequestException $error) {
            $this->assertSame(422, $error->getHttpStatus());
            $this->assertSame('period_start', $error->getParam());
        }
    }

    public function testExportReadyEventDataTypesTheExportFields(): void
    {
        $data = WebhookEventData::fromArray([
            'id' => 'job_1', 'object' => 'export', 'count' => 15000,
            'export_type' => 'invoices', 'rows' => 15000,
            'totals' => ['totalHT' => 100, 'totalVAT' => 20, 'totalTTC' => 120],
        ]);
        $split = WebhookEventData::fromArray(['id' => 'job_3', 'object' => 'export', 'count' => 2300, 'parts' => 3]);
        $historical = WebhookEventData::fromArray(['id' => 'job_4', 'object' => 'export', 'count' => 10]);

        $this->assertSame('invoices', $data->export_type);
        $this->assertSame(15000, $data->rows);
        $this->assertSame(120, $data->totals['totalTTC']);
        $this->assertNull($data->parts);
        $this->assertSame(3, $split->parts);
        $this->assertNull($historical->export_type);
        $this->assertNull($historical->rows);
        $this->assertNull($historical->totals);
        $this->assertSame(10, $historical->count);
        $this->assertSame(['id' => 'job_4', 'object' => 'export', 'count' => 10], $historical->jsonSerialize());
    }
}
