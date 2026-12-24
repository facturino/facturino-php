<?php

declare(strict_types=1);

namespace Facturino\Resource;

use Facturino\HttpClient;
use Facturino\Util\Collection;

/**
 * ReceivedInvoice resource — /v1/received-invoices
 *
 * Invoices received from suppliers via the PA (Plateforme Agreee).
 */
class ReceivedInvoice
{
    private const BASE_PATH = '/v1/received-invoices';

    /**
     * List received invoices with cursor-based pagination.
     *
     * @param array<string, mixed> $params  Query parameters (limit, starting_after, status)
     * @return Collection
     */
    public static function all(array $params = []): Collection
    {
        $response = HttpClient::request('GET', self::BASE_PATH, null, $params);

        return new Collection($response, $params, self::BASE_PATH);
    }

    /**
     * Retrieve a single received invoice.
     *
     * @param string $id Received invoice ID (rin_xxx)
     * @return array<string, mixed>
     */
    public static function retrieve(string $id): array
    {
        return HttpClient::request('GET', self::BASE_PATH . '/' . $id);
    }

    /**
     * Approve a received invoice (sends fr:205 lifecycle event to PA).
     *
     * @param string $id Received invoice ID
     * @return array<string, mixed>
     */
    public static function approve(string $id): array
    {
        return HttpClient::request('POST', self::BASE_PATH . '/' . $id . '/approve');
    }

    /**
     * Refuse a received invoice (sends fr:210 lifecycle event to PA).
     *
     * `reason` is required: the refusal reason in plain words (1 to 500
     * characters), passed on to the sender. `reasonCode` is optional: a reason
     * code passed unchanged to the platform with the `fr:210` status, for
     * example `MONTANTTOTAL_ERR`. It must belong to the official list of
     * reasons for that status, which the platform checks. 32 characters at
     * most: a longer code is refused with a 422.
     *
     * @param string               $id      Received invoice ID
     * @param array<string, mixed> $params  Refusal data (reason is required, reasonCode is optional)
     * @return array<string, mixed>
     */
    public static function refuse(string $id, array $params): array
    {
        return HttpClient::request('POST', self::BASE_PATH . '/' . $id . '/refuse', $params);
    }

    /**
     * Suspend a received invoice (sends fr:208 lifecycle event to PA).
     *
     * The body is optional. `reasonCode` is a reason code passed unchanged to
     * the platform with the `fr:208` status, for example `JUSTIF_ABS`. It must
     * belong to the official list of reasons for that status, which the
     * platform checks. 32 characters at most: a longer code is refused with a
     * 422. Without parameters no body is sent.
     *
     * @param string               $id      Received invoice ID
     * @param array<string, mixed> $params  Optional body (reasonCode)
     * @return array<string, mixed>
     */
    public static function suspend(string $id, array $params = []): array
    {
        return HttpClient::request('POST', self::BASE_PATH . '/' . $id . '/suspend', $params === [] ? null : $params);
    }

    /**
     * Record a payment on a received invoice (sends fr:212 lifecycle event to PA).
     *
     * @param string               $id      Received invoice ID
     * @param array<string, mixed> $params  Payment data (amount in centimes, method, reference, paidAt)
     * @return array<string, mixed>
     */
    public static function recordPayment(string $id, array $params): array
    {
        return HttpClient::request('POST', self::BASE_PATH . '/' . $id . '/record-payment', $params);
    }
}
