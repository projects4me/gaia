<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * The job handlers, found by convention (Runtime D-004): every `*Handler.php` file in a folder holds the class of the
 * same name in the folder's namespace, which implements JobHandler and is built without arguments. By default the
 * folder is `core/libs/runtime/handlers/`, so a new kind adds a file there and never edits a shared registry.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JobHandlers
{
    public const NAMESPACE = 'Gaia\\Libraries\\Runtime\\Handlers';

    /**
     * @var JobHandler[] by kind
     */
    private $handlers = [];

    /**
     * @param JobHandler[] $handlers
     * @throws \LogicException When two handlers claim the same kind
     */
    public function __construct(array $handlers = [])
    {
        foreach ($handlers as $handler) {
            $kind = $handler->kind();
            if (isset($this->handlers[$kind])) {
                throw new \LogicException(sprintf(
                    "The job kind '%s' has two handlers: %s and %s.",
                    $kind,
                    get_class($this->handlers[$kind]),
                    get_class($handler)
                ));
            }
            $this->handlers[$kind] = $handler;
        }
    }

    /**
     * The handlers in Gaia's handler folder.
     *
     * @return JobHandlers
     */
    public static function discover(): JobHandlers
    {
        return self::fromDirectory(__DIR__ . DIRECTORY_SEPARATOR . 'handlers', self::NAMESPACE);
    }

    /**
     * The handlers in a folder: each `<Name>Handler.php` file's class `<namespace>\<Name>Handler`. A folder that does
     * not exist has none.
     *
     * @param string $directory
     * @param string $namespace
     * @return JobHandlers
     * @throws \LogicException When a file's class is missing or is not a JobHandler, or two handlers claim one kind
     */
    public static function fromDirectory(string $directory, string $namespace): JobHandlers
    {
        $files = is_dir($directory) ? glob(rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . '*Handler.php') : [];
        sort($files);

        $handlers = [];
        foreach ($files ?: [] as $file) {
            $class = rtrim($namespace, '\\') . '\\' . basename($file, '.php');
            if (!class_exists($class)) {
                require_once $file;
            }
            if (!class_exists($class) || !is_subclass_of($class, JobHandler::class)) {
                throw new \LogicException("The handler file {$file} must hold the class {$class}, a JobHandler.");
            }
            $handlers[] = new $class();
        }

        return new self($handlers);
    }

    /**
     * @param string $kind
     * @return JobHandler|null Null when no handler runs this kind
     */
    public function forKind(string $kind): ?JobHandler
    {
        return $this->handlers[$kind] ?? null;
    }

    /**
     * @return string[] The kinds a handler runs, sorted
     */
    public function kinds(): array
    {
        $kinds = array_keys($this->handlers);
        sort($kinds);

        return $kinds;
    }
}
