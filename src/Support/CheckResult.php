<?php

namespace Darvis\LaravelApiKeyAlert\Support;

final class CheckResult
{
    /**
     * @param  string|null  $key  The name of the key the check was sent with, such as "GOOGLE_KEY_PHP", when known.
     */
    public function __construct(
        public readonly string $service,
        public readonly CheckStatus $status,
        public readonly ?string $detail = null,
        public readonly ?string $key = null,
    ) {}
}
