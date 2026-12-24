<?php

namespace App\Profiles;

/** Stable code for DB/logs; message never contains the body. */
final readonly class ParseFailure
{
    public const TRANSPORT_ERROR = 'transport_error';

    public const RATE_LIMITED = 'rate_limited';

    public const SERVER_ERROR = 'server_error';

    public const ACCOUNT_ERROR = 'account_error';

    public const NOT_FOUND = 'not_found';

    public const CLIENT_ERROR = 'client_error';

    public const UNEXPECTED_STATUS = 'unexpected_status';

    public const INVALID_RESPONSE = 'invalid_response';

    /** Upstream id or username differs from the stored profile. Permanent: retrying returns the same identity. */
    public const IDENTITY_MISMATCH = 'identity_mismatch';

    public function __construct(
        public string $code,
        public string $message,
        public ?int $httpStatus = null,
    ) {}
}
