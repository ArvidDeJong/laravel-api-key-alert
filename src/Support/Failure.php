<?php

namespace Darvis\LaravelApiKeyAlert\Support;

/**
 * A key that is currently reported as rejected.
 */
final class Failure
{
    /**
     * @param  string|null  $key  The name of the key that failed, such as "GOOGLE_KEY_PHP", when known.
     */
    public function __construct(
        public readonly string $service,
        public readonly string $reason,
        public readonly ?string $since = null,
        public readonly ?string $key = null,
    ) {}
}
