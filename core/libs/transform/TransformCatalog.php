<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * The versioned function catalog (Transform doc §4, §7; Transform D-005): every
 * function of the groups found in `core/libs/transform/functions/*Functions.php`,
 * so adding a group never edits a shared registry.
 *
 * Adding a function keeps VERSION; changing a function's signature or
 * behaviour bumps it, and the versions the server still evaluates are
 * KNOWN_VERSIONS.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TransformCatalog
{
    /**
     * The current catalog version, recorded by what is written against it.
     */
    public const VERSION = 1;

    /**
     * The catalog versions this server can evaluate.
     */
    public const KNOWN_VERSIONS = [1];

    /**
     * The namespace of the discovered groups.
     */
    private const GROUP_NAMESPACE = 'Gaia\\Libraries\\Transform\\Functions\\';

    /**
     * @var array<string, FunctionDefinition>
     */
    private $functions = [];

    /**
     * @var array<string, FunctionDefinition[]>
     */
    private $groups = [];

    /**
     * @param FunctionGroup[] $groups
     * @throws \LogicException When two groups share a name or define the same function
     */
    public function __construct(array $groups)
    {
        foreach ($groups as $group) {
            $this->add($group);
        }
        ksort($this->groups);
    }

    /**
     * The catalog of every group in the functions folder.
     *
     * @param string|null $folder Where the `*Functions.php` files are; the library's own by default
     * @return TransformCatalog
     */
    public static function discover(?string $folder = null): TransformCatalog
    {
        $groups = [];
        $files = glob(($folder ?? __DIR__ . '/functions') . '/*Functions.php') ?: [];
        sort($files);
        foreach ($files as $file) {
            $class = self::GROUP_NAMESPACE . basename($file, '.php');
            if (!class_exists($class)) {
                require_once $file;
            }
            if (!class_exists($class) || !is_subclass_of($class, FunctionGroup::class)) {
                throw new \LogicException(sprintf('%s must define %s implementing FunctionGroup', $file, $class));
            }
            $groups[] = new $class();
        }

        return new self($groups);
    }

    /**
     * @param int $version
     * @return bool Whether this server can evaluate expressions written against the version
     */
    public function knows(int $version): bool
    {
        return in_array($version, self::KNOWN_VERSIONS, true);
    }

    /**
     * @param string $name
     * @return FunctionDefinition|null
     */
    public function get(string $name): ?FunctionDefinition
    {
        return $this->functions[$name] ?? null;
    }

    /**
     * The catalog as the catalog files write it, by group name.
     *
     * @return array<string, array>
     */
    public function describe(): array
    {
        $described = [];
        foreach ($this->groups as $name => $definitions) {
            $described[$name] = [
                'group' => $name,
                'functions' => array_map(fn (FunctionDefinition $definition) => $definition->describe(), $definitions),
            ];
        }

        return $described;
    }

    /**
     * @param FunctionGroup $group
     * @return void
     * @throws \LogicException
     */
    private function add(FunctionGroup $group): void
    {
        $name = $group->name();
        if (isset($this->groups[$name]) || preg_match('/^[a-z][a-z0-9-]*$/D', $name) !== 1 || $name === 'core') {
            throw new \LogicException(sprintf('Transform function group "%s" is invalid or defined twice', $name));
        }
        $this->groups[$name] = [];
        foreach ($group->definitions() as $definition) {
            if (isset($this->functions[$definition->name()])) {
                throw new \LogicException(sprintf('Transform function "%s" is defined twice', $definition->name()));
            }
            $this->functions[$definition->name()] = $definition;
            $this->groups[$name][] = $definition;
        }
    }
}
