<?php

declare(strict_types=1);

namespace AmjadIqbal\FilamentCrmSync\Support;

class Secrets
{
    /**
     * Mask anything that looks like a CRM token (and the configured tokens themselves) in a message.
     */
    public static function mask(string $text): string
    {
        foreach ((array) config('crm-sync.drivers', []) as $driver) {
            $token = is_array($driver) ? ($driver['token'] ?? null) : null;

            if (is_string($token) && strlen($token) >= 8) {
                $text = str_replace($token, '[token hidden]', $text);
            }
        }

        return (string) preg_replace(
            ['/\bpat-[a-z0-9]+-[A-Za-z0-9-]{8,}/', '/\bBearer\s+[A-Za-z0-9._~+\/=-]{8,}/i'],
            ['[token hidden]', 'Bearer [token hidden]'],
            $text,
        );
    }
}
