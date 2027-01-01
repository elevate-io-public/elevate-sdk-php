<?php

declare(strict_types=1);

namespace Elevate\Api\Model;

/**
 * Expect new codes over time.
 * - INGEST_FAILED: elevate.io could not process the file.
 * - SIZE_LIMIT_BREACHED: the file is larger than the team's plan allows. The actionUrl links to the page where the team changes plan.
 *
 * Generated from the OpenAPI specification. Do not edit it: run `composer generate`.
 */
enum IngestFailureCode: string
{
    case IngestFailed = 'INGEST_FAILED';
    case SizeLimitBreached = 'SIZE_LIMIT_BREACHED';
}
