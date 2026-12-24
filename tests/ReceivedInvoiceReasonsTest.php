<?php

declare(strict_types=1);

namespace Facturino\Tests;

use Facturino\Exception\InvalidRequestException;
use Facturino\Facturino;
use PHPUnit\Framework\TestCase;

/** Reason codes on the refusal and suspension of a received invoice. */
final class ReceivedInvoiceReasonsTest extends TestCase
{
    private ?LoopbackServer $server = null;

    private ?SequenceServer $sequence = null;

    protected function setUp(): void
    {
        Facturino::reset();
        Facturino::setApiKey('fac_test_received');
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

    private static function failure(string $type, string $code, string $extra = ''): string
    {
        return '{"error":{"type":"' . $type . '","code":"' . $code . '","message":"refused","request_id":"req_received"' . $extra . '}}';
    }

    public function testRefuseSendsTheReasonAndTheReasonCodeUnchanged(): void
    {
        $server = $this->loopback();
        $server->respondWith(200, '{"id":"rin_1","object":"received_invoice","status":"refused"}');
        $params = ['reason' => 'Le montant total ne correspond pas à la commande.', 'reasonCode' => 'MONTANTTOTAL_ERR'];

        $result = \Facturino\ReceivedInvoice::refuse('rin_1', $params);

        $request = $server->lastRequest();
        $this->assertSame('POST', $request['method']);
        $this->assertSame('/v1/received-invoices/rin_1/refuse', $request['path']);
        $this->assertSame($params, json_decode($request['body'], true));
        $this->assertSame('refused', $result['status']);
    }

    public function testRefuseWithoutACodeKeepsTheBodyAsBefore(): void
    {
        $server = $this->loopback();
        $server->respondWith(200, '{"id":"rin_1","status":"refused"}');

        \Facturino\ReceivedInvoice::refuse('rin_1', ['reason' => 'Adressée par erreur.']);

        $this->assertSame(['reason' => 'Adressée par erreur.'], json_decode($server->lastRequest()['body'], true));
    }

    public function testRefuseAnswers422ForACodeLongerThan32Characters(): void
    {
        $this->loopback()->respondWith(422, self::failure('validation_error', 'validation_error', ',"param":"reasonCode"'));

        try {
            \Facturino\ReceivedInvoice::refuse('rin_1', ['reason' => 'Refus', 'reasonCode' => str_repeat('X', 33)]);
            $this->fail('A validation refusal was expected');
        } catch (InvalidRequestException $error) {
            $this->assertSame(422, $error->getHttpStatus());
            $this->assertSame('reasonCode', $error->getParam());
        }
    }

    public function testRefuseAnswers400WhenTheInvoiceCannotBeRefused(): void
    {
        $this->loopback()->respondWith(400, self::failure('invalid_request_error', 'invalid_status_transition'));

        try {
            \Facturino\ReceivedInvoice::refuse('rin_1', ['reason' => 'Refus', 'reasonCode' => 'JUSTIF_ABS']);
            $this->fail('A status refusal was expected');
        } catch (InvalidRequestException $error) {
            $this->assertSame('invalid_status_transition', $error->getErrorCode());
        }
    }

    public function testSuspendSendsTheReasonCodeAsTheOptionalBody(): void
    {
        $server = $this->loopback();
        $server->respondWith(200, '{"id":"rin_1","object":"received_invoice","status":"suspended"}');

        $result = \Facturino\ReceivedInvoice::suspend('rin_1', ['reasonCode' => 'JUSTIF_ABS']);

        $request = $server->lastRequest();
        $this->assertSame('/v1/received-invoices/rin_1/suspend', $request['path']);
        $this->assertSame(['reasonCode' => 'JUSTIF_ABS'], json_decode($request['body'], true));
        $this->assertSame('suspended', $result['status']);
    }

    public function testSuspendWithoutParametersStillSendsNoBody(): void
    {
        $server = $this->loopback();
        $server->respondWith(200, '{"id":"rin_1","status":"suspended"}');

        \Facturino\ReceivedInvoice::suspend('rin_1');

        $this->assertSame('', $server->lastRequest()['body']);
    }

    public function testSuspendAnswers422ForACodeLongerThan32Characters(): void
    {
        $this->loopback()->respondWith(422, self::failure('validation_error', 'validation_error', ',"param":"reasonCode"'));

        $this->expectException(InvalidRequestException::class);
        \Facturino\ReceivedInvoice::suspend('rin_1', ['reasonCode' => str_repeat('X', 33)]);
    }

    public function testSuspendRetriesATransientFailureWithTheSameKey(): void
    {
        $this->sequence = new SequenceServer([
            ['status' => 503, 'body' => self::failure('api_error', 'internal_error'), 'headers' => ['Retry-After' => '0']],
            ['status' => 200, 'body' => '{"id":"rin_1","status":"suspended"}'],
        ]);
        Facturino::setApiBase($this->sequence->baseUrl());

        \Facturino\ReceivedInvoice::suspend('rin_1', ['reasonCode' => 'JUSTIF_ABS']);

        $requests = $this->sequence->requests();
        $this->assertCount(2, $requests);
        $this->assertNotEmpty($requests[0]['headers']['Idempotency-Key']);
        $this->assertSame($requests[0]['headers']['Idempotency-Key'], $requests[1]['headers']['Idempotency-Key']);
    }
}
