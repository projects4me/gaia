<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * What a connector's test() found (Integrations D-001): whether the credentials work, the scopes they lack and a
 * message for the workspace admin. The connection passes only when the credentials work and no scope is missing.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class ConnectionTestResult
{
    private bool $credentialsValid;

    /**
     * @var string[]
     */
    private array $missingScopes;
    private string $message;

    /**
     * @param bool $credentialsValid
     * @param string[] $missingScopes
     * @param string $message
     */
    public function __construct(bool $credentialsValid, array $missingScopes = [], string $message = '')
    {
        $this->credentialsValid = $credentialsValid;
        $this->missingScopes = NameList::of($missingScopes, 'Missing scopes');
        $this->message = $message;
    }

    public function passed(): bool
    {
        return $this->credentialsValid && $this->missingScopes === [];
    }

    public function credentialsValid(): bool
    {
        return $this->credentialsValid;
    }

    /**
     * @return string[]
     */
    public function missingScopes(): array
    {
        return $this->missingScopes;
    }

    public function message(): string
    {
        return $this->message;
    }
}
