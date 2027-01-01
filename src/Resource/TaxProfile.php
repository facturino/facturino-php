<?php

declare(strict_types=1);

namespace Facturino\Resource;

use Facturino\HttpClient;
use Facturino\Util\Collection;

/**
 * Seller tax profile — /v1/companies/{id}/tax-profiles
 *
 * The seller tax profile is the fiscal situation every tax decision rests on:
 * VAT regime, size, what the company invoices and its price policy. It is a
 * series of dated, immutable revisions. A change is a NEW revision: PATCH, PUT
 * and DELETE on a revision answer 405. To replace the open revision, create the
 * new one with `closePreviousOpenRevision` set to true.
 *
 * The key must not be restricted (403) and `$companyId` must be the company of
 * the key (404 otherwise).
 *
 * With a test key, a company that declared no revision is not blocked: the
 * first tax decision writes a fictitious revision with `origin`
 * `sandbox_default`. It is not the seller's real situation. A live key without
 * a declared revision gets `422 tax_profile_missing`.
 */
class TaxProfile
{
    private const BASE_PATH = '/v1/companies';

    /**
     * Declare a new revision of the seller's tax profile.
     *
     * Five declarations are required, because only the seller can make them:
     * `vatRegime` (normal_monthly, normal_quarterly, simplified or franchise;
     * `simplified` is at end of life, the regime being removed on 2027-01-01,
     * and is still accepted),
     * `sizeCategory` (micro, sme, mid_cap or large), `supportedSupplyCategories`
     * (1 to 5 of goods, services, electronically_supplied_services, deposit,
     * ancillary_costs), `priceMode` (tax_exclusive or tax_inclusive) and
     * `effectiveFrom` (YYYY-MM-DD, from 2021-07-01).
     *
     * Every other field is optional and, omitted, takes the value of a settings
     * screen left as it is: `establishment`, `additionalEstablishments`,
     * `franchiseEnBase`, `vatOnDebits`, `euB2cDestination`,
     * `localTaxRegistrations`, `voluntaryEarlyAdoption`, `effectiveTo` and
     * `closePreviousOpenRevision`. The response is the COMPLETE revision.
     *
     * A period already covered by another revision raises a ConflictException
     * (409, `issues[0].code` is `overlapping_revision`). The other refusals
     * answer 422 (`invalid_effective_period`, `incoherent_declaration`,
     * `unsupported_ruleset`, `revision_already_used`), with the field to correct
     * in `param`. Nothing is written on a refusal.
     *
     * @param string               $companyId       Company of the key (comp_xxx)
     * @param array<string, mixed> $params          The declarations above
     * @param string|null          $idempotencyKey  Idempotency key (generated when omitted)
     * @return array<string, mixed>
     */
    public static function create(string $companyId, array $params, ?string $idempotencyKey = null): array
    {
        $headers = [];
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }

        return HttpClient::request('POST', self::path($companyId), $params, null, $headers);
    }

    /**
     * List the revisions of the company in the mode of the key, most recently
     * created first. Iterating the collection walks every page.
     *
     * @param string               $companyId  Company of the key
     * @param array<string, mixed> $params     Query parameters (limit, starting_after)
     * @return Collection
     */
    public static function all(string $companyId, array $params = []): Collection
    {
        $path = self::path($companyId);
        $response = HttpClient::request('GET', $path, null, $params);

        return new Collection($response, $params, $path);
    }

    /**
     * Retrieve one revision. A revision of the other mode answers 404.
     *
     * @param string $companyId  Company of the key
     * @param string $profileId  Revision ID (stp_xxx)
     * @return array<string, mixed>
     */
    public static function retrieve(string $companyId, string $profileId): array
    {
        return HttpClient::request('GET', self::path($companyId) . '/' . $profileId);
    }

    private static function path(string $companyId): string
    {
        return self::BASE_PATH . '/' . $companyId . '/tax-profiles';
    }
}
