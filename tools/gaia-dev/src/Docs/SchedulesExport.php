<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace GaiaDev\Docs;

/**
 * The schedule registry (app/metadata/schedules.php) as docs/generated/schedules.json: a list sorted by name of
 * {name, interval, description}, so Hermes can check its schedule allowlist against it in CI (Schedules D-001).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package GaiaDev\Docs
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SchedulesExport
{
    public const PATH = 'schedules.json';

    /**
     * The registry file, relative to the repository root.
     */
    public const REGISTRY_PATH = 'app/metadata/schedules.php';

    /**
     * @var string repository root
     */
    private $root;

    /**
     * @param string $root repository root
     */
    public function __construct(string $root)
    {
        $this->root = rtrim($root, '/\\');
    }

    /**
     * @return string[] path relative to docs/generated => content (none without a registry)
     */
    public function build(): array
    {
        $file = $this->root . '/' . self::REGISTRY_PATH;
        if (!is_file($file)) {
            return [];
        }
        $registry = require $file;
        $schedules = [];
        foreach (is_array($registry) ? $registry : [] as $name => $entry) {
            $schedules[] = [
                'name' => (string) $name,
                'interval' => (int) ($entry['interval'] ?? 0),
                'description' => (string) ($entry['description'] ?? ''),
            ];
        }
        usort($schedules, function ($a, $b) {
            return strcmp($a['name'], $b['name']);
        });

        return [self::PATH => json_encode($schedules, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"];
    }
}
