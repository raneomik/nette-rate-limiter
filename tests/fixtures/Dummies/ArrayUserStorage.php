<?php

declare(strict_types=1);

namespace Tests\Fixtures\Dummies;

use Nette\Security\IIdentity;
use Nette\Security\UserStorage;

/**
 * In-memory user storage: a logged-in or anonymous Nette\Security\User without a session
 */
final class ArrayUserStorage implements UserStorage
{
    public function __construct(
        private ?IIdentity $identity = null,
    ) {
    }

    public function saveAuthentication(IIdentity $identity): void
    {
        $this->identity = $identity;
    }

    public function clearAuthentication(bool $clearIdentity): void
    {
        $this->identity = null;
    }

    /**
     * @return array{bool, ?IIdentity, ?int}
     */
    public function getState(): array
    {
        return [$this->identity instanceof \Nette\Security\IIdentity, $this->identity, null];
    }

    public function setExpiration(?string $expire, bool $clearIdentity): void
    {
    }
}
