<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations;

/**
 * The connectors Gaia ships, by key and version (Integrations D-001), read from app/metadata/integrations.php:
 * `key => [version => Connector class]`. A connection pins its connector version, so several versions of one
 * connector may be registered side by side. A connector is built once (no constructor arguments) and checked when it
 * is first resolved: it must implement Connector, describe itself with the key and version it is registered under and
 * declare each operation and trigger once, and implement ProvidesFieldOptions when an operation marks an input field
 * with x-options (D-025), mark a trigger's payload fields with x-options only to name an operation input so marked
 * (D-030), and declare default mappings and inputs that ConnectorDefaults accepts (D-028). An unknown
 * key, version or operation is a ConnectorNotFound.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ConnectorRegistry
{
    /**
     * The registry file, relative to APP_PATH.
     */
    public const FILE = '/app/metadata/integrations.php';

    /**
     * The DI service that holds the app's registry (IntegrationsServiceProvider registers it).
     */
    public const SERVICE = 'connectorRegistry';

    /**
     * @var array<string, array<string, string>> Connector class by version by key, versions oldest first
     */
    private array $classes = [];

    /**
     * @var array<string, Connector> Resolved connectors by "key@version"
     */
    private array $connectors = [];

    /**
     * @var array<string, array<string, OperationDescriptor>> Operations by name by "key@version"
     */
    private array $operations = [];

    /**
     * @var array<string, array<string, TriggerDescriptor>> Triggers by event type by "key@version"
     */
    private array $triggers = [];

    /**
     * @var ConnectorDefaults Checks each resolved connector's default mappings and inputs (D-028)
     */
    private ConnectorDefaults $defaults;

    /**
     * @param array $entries `key => [version => Connector class]`
     * @param ConnectorDefaults|null $defaults The defaults check; a new ConnectorDefaults when null
     * @throws \InvalidArgumentException When an entry is not of that shape
     */
    public function __construct(array $entries, ?ConnectorDefaults $defaults = null)
    {
        $this->defaults = $defaults ?? new ConnectorDefaults();
        foreach ($entries as $key => $versions) {
            if (!is_string($key) || !preg_match(ConnectorDescription::KEY_PATTERN, $key)) {
                throw new \InvalidArgumentException('Invalid connector key ' . var_export($key, true) . ' in the integrations registry.');
            }
            if (!is_array($versions) || $versions === []) {
                throw new \InvalidArgumentException("Connector {$key} in the integrations registry must map versions to classes.");
            }
            foreach ($versions as $version => $class) {
                if (trim((string) $version) === '' || !is_string($class) || $class === '') {
                    throw new \InvalidArgumentException("Connector {$key} in the integrations registry has an entry without a version or class.");
                }
                foreach (array_keys($this->classes[$key] ?? []) as $known) {
                    if (version_compare((string) $known, (string) $version) === 0) {
                        throw new \InvalidArgumentException("Connector {$key} in the integrations registry lists version {$version} twice.");
                    }
                }
                $this->classes[$key][(string) $version] = $class;
            }
            uksort($this->classes[$key], static fn($a, $b): int => version_compare((string) $a, (string) $b));
        }
    }

    /**
     * The registry of the app's registry file, or of another file.
     *
     * @param string|null $file
     * @return ConnectorRegistry
     */
    public static function fromFile(?string $file = null): ConnectorRegistry
    {
        $entries = require($file ?? APP_PATH . self::FILE);

        return new self(is_array($entries) ? $entries : []);
    }

    /**
     * @return string[] The registered connector keys
     */
    public function keys(): array
    {
        return array_keys($this->classes);
    }

    /**
     * @param string $key
     * @return string[] The connector's registered versions, oldest first
     * @throws ConnectorNotFound When the key is unknown
     */
    public function versions(string $key): array
    {
        return array_map('strval', array_keys($this->classesOf($key)));
    }

    /**
     * @param string $key
     * @param string|null $version
     * @return bool Whether the key (and version, when given) is registered
     */
    public function has(string $key, ?string $version = null): bool
    {
        return $version === null ? isset($this->classes[$key]) : isset($this->classes[$key][$version]);
    }

    /**
     * The connector of a key and version.
     *
     * @param string $key
     * @param string|null $version Null for the newest registered version
     * @return Connector
     * @throws ConnectorNotFound When the key or version is not registered
     * @throws \LogicException When the registered class is not a valid connector for its entry
     */
    public function get(string $key, ?string $version = null): Connector
    {
        $classes = $this->classesOf($key);
        if ($version === null) {
            $version = (string) array_key_last($classes);
        } elseif (!isset($classes[$version])) {
            throw new ConnectorNotFound("Connector {$key} has no version {$version}; registered: " . implode(', ', array_keys($classes)) . '.');
        }
        $id = "{$key}@{$version}";
        if (!isset($this->connectors[$id])) {
            $this->resolve($id, $key, $version, $classes[$version]);
        }

        return $this->connectors[$id];
    }

    /**
     * An operation of a connector version.
     *
     * @param string $key
     * @param string $version
     * @param string $name
     * @return OperationDescriptor
     * @throws ConnectorNotFound When the connector, version or operation is unknown
     */
    public function operation(string $key, string $version, string $name): OperationDescriptor
    {
        $this->get($key, $version);
        $operation = $this->operations["{$key}@{$version}"][$name] ?? null;
        if ($operation === null) {
            throw new ConnectorNotFound("Connector {$key} {$version} has no operation {$name}.");
        }

        return $operation;
    }

    /**
     * The trigger a connector version declares for a webhook event type, or null when it declares none (such a
     * delivery is acknowledged and dropped, PP-009).
     *
     * @param string $key
     * @param string $version
     * @param string $eventType
     * @return TriggerDescriptor|null
     * @throws ConnectorNotFound When the connector or version is unknown
     */
    public function trigger(string $key, string $version, string $eventType): ?TriggerDescriptor
    {
        $this->get($key, $version);

        return $this->triggers["{$key}@{$version}"][$eventType] ?? null;
    }

    /**
     * @param string $key
     * @return array<string, string>
     * @throws ConnectorNotFound When the key is unknown
     */
    private function classesOf(string $key): array
    {
        if (!isset($this->classes[$key])) {
            throw new ConnectorNotFound("Unknown connector {$key}.");
        }

        return $this->classes[$key];
    }

    /**
     * Build and check a registered connector, and index its descriptors.
     *
     * @param string $id
     * @param string $key
     * @param string $version
     * @param string $class
     * @return void
     * @throws \LogicException When the class is not a valid connector for its entry
     */
    private function resolve(string $id, string $key, string $version, string $class): void
    {
        if (!class_exists($class) || !is_subclass_of($class, Connector::class)) {
            throw new \LogicException("Connector {$id} is registered as {$class}, which is not a Connector class.");
        }
        $reflection = new \ReflectionClass($class);
        $constructor = $reflection->getConstructor();
        if (!$reflection->isInstantiable() || ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0)) {
            throw new \LogicException("Connector {$id} is registered as {$class}, which cannot be built without arguments.");
        }
        $connector = new $class();
        $description = $connector->describe();
        if ($description->key() !== $key || $description->version() !== $version) {
            throw new \LogicException("{$class} describes itself as {$description->key()}@{$description->version()}, but is registered as {$id}.");
        }
        $operations = [];
        foreach ($connector->operations() as $operation) {
            if (!$operation instanceof OperationDescriptor || isset($operations[$operation->name()])) {
                throw new \LogicException("Connector {$id} must declare each operation once, as an OperationDescriptor.");
            }
            $problem = $operation->link() === null ? null : $operation->link()->problem($operation);
            if ($problem !== null) {
                throw new \LogicException("Connector {$id}: {$problem}");
            }
            if ($operation->optionFields() !== [] && !$connector instanceof ProvidesFieldOptions) {
                throw new \LogicException("Connector {$id}: operation {$operation->name()} marks input fields with " . InputFieldOptions::MARKER . ', so the connector must implement ProvidesFieldOptions.');
            }
            $problem = $this->defaults->operationProblem($operation);
            if ($problem !== null) {
                throw new \LogicException("Connector {$id}: {$problem}");
            }
            $operations[$operation->name()] = $operation;
        }
        $triggers = [];
        foreach ($connector->triggers() as $trigger) {
            if (!$trigger instanceof TriggerDescriptor || isset($triggers[$trigger->eventType()])) {
                throw new \LogicException("Connector {$id} must declare each trigger once, as a TriggerDescriptor.");
            }
            $problem = $this->defaults->triggerProblem($trigger) ?? self::payloadOptionsProblem($trigger, $operations);
            if ($problem !== null) {
                throw new \LogicException("Connector {$id}: {$problem}");
            }
            $triggers[$trigger->eventType()] = $trigger;
        }
        $this->operations[$id] = $operations;
        $this->triggers[$id] = $triggers;
        $this->connectors[$id] = $connector;
    }

    /**
     * The first payload field marked with x-options whose operation input the connector does not declare as listing
     * choices.
     *
     * @param TriggerDescriptor $trigger
     * @param array<string, OperationDescriptor> $operations The connector's operations by name
     * @return string|null The problem, or null when every marker names a marked input
     */
    private static function payloadOptionsProblem(TriggerDescriptor $trigger, array $operations): ?string
    {
        foreach ($trigger->optionFields() as $path => $input) {
            $where = "trigger {$trigger->eventType()} payload field {$path}: " . InputFieldOptions::MARKER;
            $operation = $operations[$input[PayloadFieldOptions::OPERATION]] ?? null;
            if ($operation === null) {
                return "{$where} names the operation {$input[PayloadFieldOptions::OPERATION]}, which the connector does not declare.";
            }
            if (!array_key_exists($input[PayloadFieldOptions::FIELD], $operation->optionFields())) {
                return "{$where} names the input {$input[PayloadFieldOptions::FIELD]} of the operation {$operation->name()}, which is not marked with " . InputFieldOptions::MARKER . '.';
            }
        }

        return null;
    }
}
