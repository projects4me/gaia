<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

use Phalcon\Logger\Adapter\Stream as StreamAdapter;
use Phalcon\Logger\Logger;

/**
 * Builds Gaia's loggers for the configured target (config/logging.php):
 * stdout writes JSON lines to the container log, file keeps the plain-text files.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LoggerFactory
{
    const TARGET_STDOUT = 'stdout';
    const TARGET_FILE = 'file';

    /**
     * The stream that reaches the container log, under Apache and in the CLI.
     */
    const CONTAINER_STREAM = 'php://stderr';

    /**
     * @var string stdout or file
     */
    private $target;

    /**
     * @var string gaia-web or gaia-cli
     */
    private $service;

    /**
     * @var LogRedactor
     */
    private $redactor;

    /**
     * @var LogScope
     */
    private $scope;

    /**
     * @var string where the stdout target writes
     */
    private $stream;

    /**
     * @param string $target stdout or file; anything else is stdout
     * @param string $service gaia-web or gaia-cli
     * @param LogRedactor $redactor
     * @param LogScope $scope
     * @param string $stream where the stdout target writes
     */
    public function __construct(
        string $target,
        string $service,
        LogRedactor $redactor,
        LogScope $scope,
        string $stream = self::CONTAINER_STREAM
    ) {
        $this->target = strtolower(trim($target)) === self::TARGET_FILE ? self::TARGET_FILE : self::TARGET_STDOUT;
        $this->service = $service;
        $this->redactor = $redactor;
        $this->scope = $scope;
        $this->stream = $stream;
    }

    /**
     * The factory for this process, from config/logging.php and the model metadata.
     *
     * Read directly because the loggers exist before the DI and the settings do.
     *
     * @param string $appPath APP_PATH
     * @param string $service gaia-web or gaia-cli
     * @param TraceContext|null $trace the request's or command's trace
     * @return self
     */
    public static function forApplication(string $appPath, string $service, ?TraceContext $trace): self
    {
        $settings = self::readSettings($appPath . '/config/logging.php');
        return new self(
            (string) ($settings['target'] ?? self::TARGET_STDOUT),
            $service,
            new LogRedactor(new SecureFieldCatalog($appPath . '/app/metadata/model')),
            new LogScope($trace)
        );
    }

    /**
     * @return string stdout or file
     */
    public function target(): string
    {
        return $this->target;
    }

    /**
     * Whether the db log may carry the bound values of a query. Only the local
     * file does: on the container log they would reach Loki unredacted (a bound
     * value has no field name for the redactor to match).
     *
     * @return bool
     */
    public function logsBindValues(): bool
    {
        return $this->target === self::TARGET_FILE;
    }

    /**
     * A logger for one channel.
     *
     * @param string $channel application or db
     * @param string $file the plain-text file used by the file target
     * @param int $level the lowest level written
     * @return Logger
     */
    public function create(string $channel, string $file, int $level = Logger::DEBUG): Logger
    {
        if ($this->target === self::TARGET_FILE) {
            $adapter = new StreamAdapter($file);
        } else {
            $adapter = new StreamAdapter($this->stream);
            $adapter->setFormatter(new JsonLogFormatter($this->service, $channel, $this->redactor, $this->scope));
        }
        $logger = new Logger($channel . 'log', ['local' => $adapter]);
        $logger->setLogLevel($level);
        return $logger;
    }

    /**
     * The logging settings from the config file, in its own scope.
     *
     * @param string $file
     * @return array
     */
    private static function readSettings(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $config = (static function (string $path) {
            $config = [];
            return include $path;
        })($file);
        return is_array($config['logging'] ?? null) ? $config['logging'] : [];
    }
}
