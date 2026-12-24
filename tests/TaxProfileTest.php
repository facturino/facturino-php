<?php

declare(strict_types=1);

namespace Facturino\Tests;

use Facturino\Exception\ApiException;
use Facturino\Exception\ConflictException;
use Facturino\Exception\InvalidRequestException;
use Facturino\Facturino;
use PHPUnit\Framework\TestCase;

/**
 * Seller tax profile revisions: /v1/companies/{id}/tax-profiles. The tests
 * assert the exact path, headers and JSON the SDK produces against a loopback
 * recorder: nothing leaves the machine.
 */
final class TaxProfileTest extends TestCase
{
    private const COMPANY = 'comp_a1b2c3d4e5f60718293a4b5c6d7e8f90';

    private ?LoopbackServer $server = null;

    private ?SequenceServer $sequence = null;

    protected function setUp(): void
    {
        Facturino::reset();
        Facturino::setApiKey('fac_test_profiles');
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

    /** @return array<string, mixed> */
    private static function declaration(): array
    {
        return [
            'vatRegime' => 'normal_monthly',
            'sizeCategory' => 'sme',
            'supportedSupplyCategories' => ['goods', 'services'],
            'priceMode' => 'tax_exclusive',
            'effectiveFrom' => '2026-12-01',
        ];
    }

    private static function failure(string $type, string $code, string $extra = ''): string
    {
        return '{"error":{"type":"' . $type . '","code":"' . $code . '","message":"refused","request_id":"req_profile"' . $extra . '}}';
    }

    public function testResourceIsExposedOnBothClasses(): void
    {
        foreach (['create', 'all', 'retrieve'] as $method) {
            $this->assertTrue(method_exists(\Facturino\TaxProfile::class, $method), "\\Facturino\\TaxProfile::{$method}()");
            $this->assertTrue(method_exists(\Facturino\Resource\TaxProfile::class, $method), "\\Facturino\\Resource\\TaxProfile::{$method}()");
        }
    }

    public function testCreateDeclaresARevisionAndReturnsItComplete(): void
    {
        $revision = self::fixture('tax-profile');
        $server = $this->loopback();
        $server->respondWith(201, json_encode($revision, JSON_THROW_ON_ERROR));

        $created = \Facturino\TaxProfile::create(self::COMPANY, self::declaration());

        $request = $server->lastRequest();
        $this->assertSame('POST', $request['method']);
        $this->assertSame('/v1/companies/' . self::COMPANY . '/tax-profiles', $request['path']);
        $this->assertSame(self::declaration(), json_decode($request['body'], true));
        $this->assertSame('2026-09-01', $request['headers']['Facturino-Version']);
        $this->assertNotEmpty($request['headers']['Idempotency-Key']);
        $this->assertSame($revision, $created);
        $this->assertSame('declared', $created['origin']);
        $this->assertNull($created['euB2cDestination']);
        $this->assertSame([], $created['localTaxRegistrations']);
    }

    public function testCreateSendsEveryOptionalDeclarationAndAnExplicitKey(): void
    {
        $server = $this->loopback();
        $server->respondWith(201, json_encode(self::fixture('tax-profile'), JSON_THROW_ON_ERROR));
        $full = self::declaration() + [
            'establishment' => ['country' => 'FR', 'postalCode' => '75002'],
            'additionalEstablishments' => [['country' => 'DE', 'postalCode' => null]],
            'franchiseEnBase' => false,
            'vatOnDebits' => true,
            'euB2cDestination' => [
                'destinationOption' => ['effectiveFrom' => '2026-12-01', 'effectiveTo' => null, 'declaredAt' => '2026-11-20'],
                'ossRegistrations' => [[
                    'scheme' => 'union', 'memberStateOfIdentification' => 'FR', 'reference' => null,
                    'effectiveFrom' => '2026-12-01', 'effectiveTo' => null,
                ]],
                'localVatRegistrations' => [[
                    'memberState' => 'DE', 'reference' => 'DE811128135', 'effectiveFrom' => '2026-12-01', 'effectiveTo' => null,
                ]],
                'declaredAt' => '2026-11-20',
            ],
            'localTaxRegistrations' => [['territory' => 'MF', 'reference' => 'MF-123', 'effectiveFrom' => '2026-12-01', 'effectiveTo' => null]],
            'voluntaryEarlyAdoption' => true,
            'effectiveTo' => null,
            'closePreviousOpenRevision' => true,
        ];

        \Facturino\TaxProfile::create(self::COMPANY, $full, 'declare-2026-12');

        $request = $server->lastRequest();
        $this->assertSame('declare-2026-12', $request['headers']['Idempotency-Key']);
        $this->assertSame($full, json_decode($request['body'], true));
    }

    public function testCreateAnswers409AsAConflictWithTheExactRefusal(): void
    {
        $this->loopback()->respondWith(409, self::failure(
            'conflict_error',
            'conflict',
            ',"issues":[{"code":"overlapping_revision","param":"effectiveFrom","message":"Already covered."}]'
        ));

        try {
            \Facturino\TaxProfile::create(self::COMPANY, self::declaration());
            $this->fail('A conflict was expected');
        } catch (ConflictException $error) {
            $this->assertSame(409, $error->getHttpStatus());
            $this->assertSame('overlapping_revision', $error->getIssues()[0]['code']);
        }
    }

    /** @return array<string, array{string, string}> */
    public static function refusals(): array
    {
        return [
            'incoherent' => ['incoherent_declaration', 'franchiseEnBase'],
            'period' => ['invalid_effective_period', 'effectiveTo'],
            'ruleset' => ['unsupported_ruleset', 'effectiveFrom'],
            'used' => ['revision_already_used', 'effectiveFrom'],
        ];
    }

    /** @dataProvider refusals */
    public function testCreateAnswers422WithTheRefusalAndTheField(string $code, string $param): void
    {
        $this->loopback()->respondWith(422, self::failure(
            'validation_error',
            'validation_error',
            ',"param":"' . $param . '","issues":[{"code":"' . $code . '","param":"' . $param . '","message":"refused"}]'
        ));

        try {
            \Facturino\TaxProfile::create(self::COMPANY, self::declaration());
            $this->fail('A validation refusal was expected');
        } catch (InvalidRequestException $error) {
            $this->assertNotInstanceOf(ConflictException::class, $error);
            $this->assertSame(422, $error->getHttpStatus());
            $this->assertSame($param, $error->getParam());
            $this->assertSame($code, $error->getIssues()[0]['code']);
        }
    }

    public function testCreateAnswers403ForARestrictedKeyAndDoesNotRetry(): void
    {
        $server = $this->loopback();
        $server->respondWith(403, self::failure('permission_error', 'forbidden'));

        try {
            \Facturino\TaxProfile::create(self::COMPANY, self::declaration());
            $this->fail('A permission refusal was expected');
        } catch (InvalidRequestException $error) {
            $this->assertSame(403, $error->getHttpStatus());
        }
        $this->assertCount(1, $server->requests());
    }

    public function testCreateRetriesATransientFailureWithOneIdempotencyKey(): void
    {
        $revision = json_encode(self::fixture('tax-profile'), JSON_THROW_ON_ERROR);
        $sequence = $this->sequence([
            ['status' => 503, 'body' => self::failure('api_error', 'internal_error'), 'headers' => ['Retry-After' => '0']],
            ['status' => 429, 'body' => self::failure('rate_limit_error', 'rate_limit_exceeded'), 'headers' => ['Retry-After' => '0']],
            ['status' => 201, 'body' => $revision],
        ]);

        $created = \Facturino\TaxProfile::create(self::COMPANY, self::declaration());

        $this->assertSame('declared', $created['origin']);
        $requests = $sequence->requests();
        $this->assertCount(3, $requests);
        $keys = array_unique(array_map(static fn (array $request): string => $request['headers']['Idempotency-Key'], $requests));
        $this->assertCount(1, $keys);
    }

    public function testCreateWithoutAKeyIsNotRetried(): void
    {
        Facturino::setAutoIdempotency(false);
        $sequence = $this->sequence([
            ['status' => 503, 'body' => self::failure('api_error', 'internal_error'), 'headers' => ['Retry-After' => '0']],
            ['status' => 201, 'body' => '{}'],
        ]);

        try {
            \Facturino\TaxProfile::create(self::COMPANY, self::declaration());
            $this->fail('A server error was expected');
        } catch (ApiException $error) {
            $this->assertSame(503, $error->getHttpStatus());
        }
        $this->assertCount(1, $sequence->requests());
    }

    public function testAllReturnsTheFirstPageWithTheUsualCursorParameters(): void
    {
        $page = self::fixture('tax-profiles');
        $server = $this->loopback();
        $server->respondWith(200, json_encode($page, JSON_THROW_ON_ERROR));

        $collection = \Facturino\TaxProfile::all(self::COMPANY, ['limit' => 2, 'starting_after' => 'stp_previous']);

        $request = $server->lastRequest();
        $this->assertSame('GET', $request['method']);
        $this->assertSame('/v1/companies/' . self::COMPANY . '/tax-profiles', $request['path']);
        parse_str((string) $request['query'], $query);
        $this->assertSame(['limit' => '2', 'starting_after' => 'stp_previous'], $query);
        $this->assertSame([2, 1], array_column($collection->getData(), 'revision'));
        $this->assertSame('2027-01-01', $collection->getData()[1]['effectiveTo']);
        $this->assertFalse($collection->hasMore());
    }

    public function testAllWalksEveryPageByIteration(): void
    {
        $page = self::fixture('tax-profiles');
        [$newest, $oldest] = $page['data'];
        $sequence = $this->sequence([
            ['status' => 200, 'body' => json_encode([...$page, 'data' => [$newest], 'has_more' => true, 'next_cursor' => $newest['id']], JSON_THROW_ON_ERROR)],
            ['status' => 200, 'body' => json_encode([...$page, 'data' => [$oldest], 'has_more' => false, 'next_cursor' => null], JSON_THROW_ON_ERROR)],
        ]);

        $seen = [];
        foreach (\Facturino\TaxProfile::all(self::COMPANY, ['limit' => 1]) as $revision) {
            $seen[] = $revision['id'];
        }

        $this->assertSame([$newest['id'], $oldest['id']], $seen);
        $requests = $sequence->requests();
        $this->assertCount(2, $requests);
        parse_str((string) $requests[1]['query'], $query);
        $this->assertSame($newest['id'], $query['starting_after']);
    }

    public function testAllReadsTheFictitiousTestDefaultAsSandboxDefault(): void
    {
        $page = self::fixture('tax-profiles');
        $sandbox = ['id' => 'stp_sandbox_default', 'origin' => 'sandbox_default'] + $page['data'][0];
        $this->loopback()->respondWith(200, json_encode([...$page, 'data' => [$sandbox]], JSON_THROW_ON_ERROR));

        $collection = \Facturino\TaxProfile::all(self::COMPANY);

        $this->assertSame('sandbox_default', $collection->getData()[0]['origin']);
    }

    public function testAllAnswers400ForACursorOutsideTheList(): void
    {
        $this->loopback()->respondWith(400, self::failure('invalid_request_error', 'invalid_field_value', ',"param":"starting_after"'));

        try {
            \Facturino\TaxProfile::all(self::COMPANY, ['starting_after' => 'stp_unknown']);
            $this->fail('A 400 was expected');
        } catch (InvalidRequestException $error) {
            $this->assertSame(400, $error->getHttpStatus());
            $this->assertSame('starting_after', $error->getParam());
        }
    }

    public function testRetrieveReadsOneRevision(): void
    {
        $revision = self::fixture('tax-profile');
        $server = $this->loopback();
        $server->respondWith(200, json_encode($revision, JSON_THROW_ON_ERROR));

        $result = \Facturino\TaxProfile::retrieve(self::COMPANY, $revision['id']);

        $request = $server->lastRequest();
        $this->assertSame('GET', $request['method']);
        $this->assertSame('/v1/companies/' . self::COMPANY . '/tax-profiles/' . $revision['id'], $request['path']);
        $this->assertSame($revision, $result);
    }

    public function testRetrieveAnswers404ForARevisionOfTheOtherMode(): void
    {
        $this->loopback()->respondWith(404, self::failure('not_found_error', 'not_found'));

        try {
            \Facturino\TaxProfile::retrieve(self::COMPANY, 'stp_live_only');
            $this->fail('A 404 was expected');
        } catch (InvalidRequestException $error) {
            $this->assertSame(404, $error->getHttpStatus());
        }
    }
}
