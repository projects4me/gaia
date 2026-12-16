<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

use Gaia\Libraries\Workflows\SideEffectClass;

/**
 * One typed operation of a connector (Integrations D-001): its name, the JSON schemas of its input and output, its
 * side-effect class (external_read or external_write, so its steps run on the external lane), the business outcomes it
 * may return instead of an output (such as already_exists), whether it honours an idempotency key and, for a read, a
 * sample output a dry run uses in place of calling the external system (Integrations D-010).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class OperationDescriptor
{
    /**
     * An operation, trigger or outcome name: lower case letters, digits, dots and underscores, starting with a letter.
     */
    public const NAME_PATTERN = '/^[a-z][a-z0-9._]*$/';

    /**
     * The side-effect classes an operation may have: it always reaches the external system.
     */
    public const SIDE_EFFECTS = [SideEffectClass::EXTERNAL_READ, SideEffectClass::EXTERNAL_WRITE];

    private string $name;
    private array $inputSchema;
    private array $outputSchema;
    private string $sideEffect;

    /**
     * @var string[]
     */
    private array $businessOutcomes;
    private bool $idempotent;
    private ?array $sampleOutput;

    /**
     * @param string $name
     * @param array $inputSchema JSON schema of the input, decoded
     * @param array $outputSchema JSON schema of the output, decoded
     * @param string $sideEffect One of SIDE_EFFECTS
     * @param string[] $businessOutcomes Named results that are not errors, e.g. already_exists
     * @param bool $idempotent Whether a repeat with the same idempotency key has no further effect
     * @param array|null $sampleOutput An output matching the output schema that a dry run of a read uses instead of
     *                                 calling the external system; null when the operation has none
     * @throws \InvalidArgumentException When a value is not valid
     */
    public function __construct(string $name, array $inputSchema, array $outputSchema, string $sideEffect, array $businessOutcomes = [], bool $idempotent = false, ?array $sampleOutput = null)
    {
        if (!preg_match(self::NAME_PATTERN, $name)) {
            throw new \InvalidArgumentException('Invalid operation name ' . var_export($name, true) . '.');
        }
        if (!in_array($sideEffect, self::SIDE_EFFECTS, true)) {
            throw new \InvalidArgumentException("Operation {$name} must be " . implode(' or ', self::SIDE_EFFECTS) . ', not ' . var_export($sideEffect, true) . '.');
        }
        $outcomes = NameList::of($businessOutcomes, "Operation {$name} business outcomes");
        foreach ($outcomes as $outcome) {
            if (!preg_match(self::NAME_PATTERN, $outcome)) {
                throw new \InvalidArgumentException("Operation {$name} has the invalid business outcome " . var_export($outcome, true) . '.');
            }
        }
        $this->name = $name;
        $this->inputSchema = $inputSchema;
        $this->outputSchema = $outputSchema;
        $this->sideEffect = $sideEffect;
        $this->businessOutcomes = $outcomes;
        $this->idempotent = $idempotent;
        $this->sampleOutput = $sampleOutput;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function inputSchema(): array
    {
        return $this->inputSchema;
    }

    public function outputSchema(): array
    {
        return $this->outputSchema;
    }

    /**
     * @return string A SideEffectClass constant
     */
    public function sideEffect(): string
    {
        return $this->sideEffect;
    }

    /**
     * @return string[]
     */
    public function businessOutcomes(): array
    {
        return $this->businessOutcomes;
    }

    public function declaresOutcome(string $outcome): bool
    {
        return in_array($outcome, $this->businessOutcomes, true);
    }

    public function isIdempotent(): bool
    {
        return $this->idempotent;
    }

    /**
     * @return array|null The output a dry run of this operation uses, or null when it declares none
     */
    public function sampleOutput(): ?array
    {
        return $this->sampleOutput;
    }
}
