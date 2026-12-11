<?php

namespace App\Services;

final class SamlRedeemOutcome
{
    public const OK = 'ok';

    public const NOT_FOUND = 'not_found';

    public const EXPIRED = 'expired';

    public const STATE_MISMATCH = 'state_mismatch';

    public const CLIENT_MISMATCH = 'client_mismatch';

    public const INVALID_PAYLOAD = 'invalid_payload';

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function __construct(
        public readonly string $status,
        public readonly array $attributes = [],
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public static function ok(array $attributes): self
    {
        return new self(self::OK, $attributes);
    }

    public static function rejected(string $status): self
    {
        return new self($status);
    }

    public function successful(): bool
    {
        return $this->status === self::OK;
    }
}
