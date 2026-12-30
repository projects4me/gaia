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
 * sample output a dry run uses in place of calling the external system (Integrations D-010) and how it uses the link
 * between a Gaia record and a remote record (Integrations D-014): a creates operation also declares the business
 * outcome already_linked. An input field whose choices come from the remote carries the `x-options` marker
 * (InputFieldOptions, Integrations D-025), checked here. The default inputs the workflow editor pre-fills a step of
 * this operation with, by the record type the run is about (Integrations D-028), are checked by ConnectorDefaults.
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
    private ?OperationLink $link;

    /**
     * @var array<string, string[]> The dependsOn list of each input field marked with x-options
     */
    private array $optionFields;

    /**
     * @var array<string, array<string, mixed>> Inputs by record type
     */
    private array $defaultInputs;

    /**
     * @param string $name
     * @param array $inputSchema JSON schema of the input, decoded
     * @param array $outputSchema JSON schema of the output, decoded
     * @param string $sideEffect One of SIDE_EFFECTS
     * @param string[] $businessOutcomes Named results that are not errors, e.g. already_exists
     * @param bool $idempotent Whether a repeat with the same idempotency key has no further effect
     * @param array|null $sampleOutput An output matching the output schema that a dry run of a read uses instead of
     *                                 calling the external system; null when the operation has none
     * @param OperationLink|null $link Whether it creates or targets a linked remote record; null when it does neither
     * @param array $defaultInputs Record type => inputs (input => brace text or {"expr": tree}), e.g.
     *                             `['issue' => ['summary' => '{resource.subject}']]`
     * @throws \InvalidArgumentException When a value is not valid
     */
    public function __construct(string $name, array $inputSchema, array $outputSchema, string $sideEffect, array $businessOutcomes = [], bool $idempotent = false, ?array $sampleOutput = null, ?OperationLink $link = null, array $defaultInputs = [])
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
        if ($link !== null && $link->isCreates() && !in_array(OperationLink::ALREADY_LINKED, $outcomes, true)) {
            $outcomes[] = OperationLink::ALREADY_LINKED;
        }
        $optionFields = InputFieldOptions::of($name, $inputSchema);
        $this->name = $name;
        $this->inputSchema = $inputSchema;
        $this->outputSchema = $outputSchema;
        $this->sideEffect = $sideEffect;
        $this->businessOutcomes = $outcomes;
        $this->idempotent = $idempotent;
        $this->sampleOutput = $sampleOutput;
        $this->link = $link;
        $this->optionFields = $optionFields;
        $this->defaultInputs = DefaultMap::of($defaultInputs, "Operation {$name} defaultInputs");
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

    /**
     * @return OperationLink|null How the operation uses links; null when it neither creates nor targets a linked record
     */
    public function link(): ?OperationLink
    {
        return $this->link;
    }

    /**
     * The input fields whose choices the connector lists (ProvidesFieldOptions), with the fields each depends on.
     *
     * @return array<string, string[]> dependsOn by field, in input schema order; empty when no field is marked
     */
    public function optionFields(): array
    {
        return $this->optionFields;
    }

    /**
     * The inputs the workflow editor pre-fills a step of this operation with, by the record type the run is about.
     *
     * @return array<string, array<string, mixed>> Inputs by record type; empty when the operation declares none
     */
    public function defaultInputs(): array
    {
        return $this->defaultInputs;
    }
}
