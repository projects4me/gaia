<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Telemetry;

use Phalcon\Logger\Formatter\FormatterInterface;
use Phalcon\Logger\Item;

/**
 * Formats a log entry as one JSON object on one line, for the OpenTelemetry
 * Collector to ship to Loki.
 *
 * Fields: ts (RFC 3339, UTC), level, msg, service, logger, correlation_id and
 * user_id when known, workspace_id and project_id when the caller passes them,
 * then the rest of the caller's context, redacted. The fixed fields win over
 * context keys of the same name.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Telemetry
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class JsonLogFormatter implements FormatterInterface
{
    /**
     * Caller context keys lifted next to the fixed fields, in this order.
     */
    const SCOPE_KEYS = ['workspace_id', 'project_id', 'user_id'];

    /**
     * @var string gaia-web or gaia-cli
     */
    private $service;

    /**
     * @var string the logger's channel, e.g. application or db
     */
    private $channel;

    /**
     * @var LogRedactor
     */
    private $redactor;

    /**
     * @var LogScope
     */
    private $scope;

    /**
     * @param string $service gaia-web or gaia-cli
     * @param string $channel the logger's channel (application, db)
     * @param LogRedactor $redactor masks secrets in the context
     * @param LogScope $scope gives the correlation id and the user
     */
    public function __construct(string $service, string $channel, LogRedactor $redactor, LogScope $scope)
    {
        $this->service = $service;
        $this->channel = $channel;
        $this->redactor = $redactor;
        $this->scope = $scope;
    }

    /**
     * @param Item $item
     * @return string one JSON object, without the trailing newline
     */
    public function format(Item $item): string
    {
        return $this->encode($this->entry($item));
    }

    /**
     * The entry's fields, in output order.
     *
     * @param Item $item
     * @return array
     */
    public function entry(Item $item): array
    {
        $entry = [
            'ts' => self::timestamp($item->getDateTime()),
            'level' => strtolower($item->getLevelName()),
            'msg' => $this->redactor->redactText($item->getMessage()),
            'service' => $this->service,
            'logger' => $this->channel,
        ];
        $entry += $this->scope->fields();

        $context = $this->redactor->redact($item->getContext());
        foreach (self::SCOPE_KEYS as $key) {
            if (isset($context[$key]) && is_scalar($context[$key]) && !isset($entry[$key])) {
                $entry[$key] = $context[$key];
            }
            unset($context[$key]);
        }
        return $entry + $context;
    }

    /**
     * RFC 3339 in UTC with milliseconds, e.g. 2026-12-13T10:15:00.123Z.
     *
     * @param \DateTimeInterface $time
     * @return string
     */
    public static function timestamp(\DateTimeInterface $time): string
    {
        $utc = \DateTimeImmutable::createFromInterface($time)->setTimezone(new \DateTimeZone('UTC'));
        return $utc->format('Y-m-d\TH:i:s.v\Z');
    }

    /**
     * @param array $entry
     * @return string
     */
    private function encode(array $entry): string
    {
        $json = json_encode(
            $entry,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
            | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION
        );
        if ($json === false) {
            $json = json_encode(['ts' => $entry['ts'], 'level' => $entry['level'], 'msg' => 'unencodable log entry',
                'service' => $this->service, 'logger' => $this->channel]);
        }
        return (string) $json;
    }
}
