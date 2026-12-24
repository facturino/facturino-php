<?php

declare(strict_types=1);

namespace Facturino\Resource;

use Facturino\HttpClient;

/**
 * Export resource — /v1/exports
 *
 * CSV data exports (invoices, invoice lines, credit notes, payments), FEC
 * exports (art. A.47 A-1 LPF) and the invoices ZIP.
 */
class Export
{
    private const BASE_PATH = '/v1/exports';

    /**
     * The catalogue of data exports.
     *
     * For each export (invoices, invoice_lines, credit_notes, payments): its
     * columns (stable `key`, French `label`, `nature`, `default`), filterable
     * `statuses`, the `totals` its job carries, and what the key can do with it
     * (`available`, `columns_selectable`). `daily_limit` caps the exports the
     * company can create per day. Reads no data and does not use the quota.
     *
     * @return array<string, mixed>
     */
    public static function listTypes(): array
    {
        return HttpClient::request('GET', self::BASE_PATH . '/types');
    }

    /**
     * Export invoices, invoice lines, credit notes or payments as one CSV file.
     *
     * Asynchronous: the response is the job (`type` data_export, `status`
     * pending). When the file is ready the `export.ready` event is emitted;
     * getExportStatus() then returns `rows`, `totals` (in centimes) and `files`
     * with a signed URL per file.
     *
     * `invoices` and `credit_notes` are open to every plan on their default
     * columns. `invoice_lines`, `payments` and the choice of `columns` need a
     * paid plan (402 plan_limit_error). The company can create 3 exports per day
     * on the free plan and 50 on a paid plan, per mode and per Paris calendar
     * day (402 with code quota_exceeded beyond). An identical request over a
     * closed period whose file is less than 7 days old returns that job with
     * `reused` true, without using the quota.
     *
     * Parameters: `type` (invoices, invoice_lines, credit_notes or payments),
     * `period_start` and `period_end` (YYYY-MM-DD, at most 24 months apart) are
     * required. Optional: `statuses` (among those listTypes() lists for the
     * export; not applicable to payments), `customer_id` (cus_xxx), `columns`
     * (keys from listTypes(), in file order; paid plans) and `locale` (`fr`, the
     * default, opens in a French spreadsheet; `intl` is meant for programs).
     *
     * @param array<string, mixed> $params          The parameters above
     * @param string|null          $idempotencyKey  Idempotency key (generated when omitted)
     * @return array<string, mixed> Job object (202 Accepted)
     */
    public static function create(array $params, ?string $idempotencyKey = null): array
    {
        $headers = [];
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return HttpClient::request('POST', self::BASE_PATH, $params, null, $headers);
    }

    /**
     * Generate a FEC export (async job, Pro plan only).
     *
     * @param array<string, mixed> $params  Export parameters (period_start, period_end, send_to_accountant, accountant_email)
     * @return array<string, mixed> Job object
     */
    public static function generateFec(array $params = []): array
    {
        return HttpClient::request('POST', self::BASE_PATH . '/fec', $params);
    }

    /**
     * Get FEC export job status. Returns download_url when completed.
     *
     * @param string $jobId Job ID
     * @return array<string, mixed>
     */
    public static function getFecStatus(string $jobId): array
    {
        return HttpClient::request('GET', self::BASE_PATH . '/fec/' . $jobId);
    }

    /**
     * Get any export job status: a data export, an invoices archive or a FEC.
     *
     * A finished job carries `download_url` and `expires_in` for its first file
     * (and `truncated` for an invoice export). A data export also carries
     * `export_type`, `rows` (lines written, header excluded) and `totals` (in
     * centimes). `files` lists every file with its signed URL (valid one hour)
     * and size: one for a data export or a single archive, one per file for a
     * split archive. It is empty until the job is finished and once the files
     * are deleted, 7 days after the end of the job: call again to get fresh URLs.
     *
     * @param string $jobId Job ID
     * @return array<string, mixed>
     */
    public static function getExportStatus(string $jobId): array
    {
        return HttpClient::request('GET', self::BASE_PATH . '/' . $jobId);
    }

    /**
     * Bulk export finalized invoices as ZIP (Factur-X PDF + CII XML). All plans.
     *
     * With no params, every non-draft invoice is exported. Without `statuses`,
     * credit notes are included too (`avoirs/` folder of the ZIP). `manifest.csv`
     * lists every piece with its type, totals, due date, payment status and
     * linked invoice. The archive holds at most 5 000 pieces; beyond that the job
     * carries `truncated: true`.
     *
     * With `split` set to true the whole selection is written, never truncated,
     * as several ZIP files of at most 1 000 pieces. The period is then required
     * (24 months at most) and the request counts against the daily quota of data
     * exports (402 with code quota_exceeded beyond). The accepted job carries
     * `split` true; the finished job lists each file in `files`
     * (getExportStatus()).
     *
     * @param array<string, mixed> $params  Optional filters (period_start, period_end, statuses, split)
     * @return array<string, mixed> Job object (202 Accepted)
     */
    public static function exportInvoices(array $params = []): array
    {
        return HttpClient::request('POST', self::BASE_PATH . '/invoices', $params);
    }
}
