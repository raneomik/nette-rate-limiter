<?php

declare(strict_types=1);

namespace Raneomik\NetteRateLimiter;

/**
 * What one counter is shared by: a client (IP), a logged-in user (falls back to the client), or everyone
 */
enum KeyType: string
{
    case Client = 'client';
    case User = 'user';
    case Global = 'global';
}
