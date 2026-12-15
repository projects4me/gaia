<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Http;

use GuzzleHttp\Psr7\StreamDecoratorTrait;
use GuzzleHttp\Psr7\Utils;
use Psr\Http\Message\StreamInterface;

/**
 * The stream a response body is written to, which refuses to grow past the size cap. The write that would pass the
 * cap throws, which makes curl abort the transfer, so an oversized body is never read in full.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Http
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class CappedSink implements StreamInterface
{
    use StreamDecoratorTrait;

    /**
     * @var StreamInterface
     */
    private $stream;

    /**
     * @var int
     */
    private $maxBytes;

    /**
     * @var int
     */
    private $written = 0;

    /**
     * @param int $maxBytes the most bytes the body may have
     */
    public function __construct(int $maxBytes)
    {
        $this->stream = Utils::streamFor(fopen('php://temp', 'r+'));
        $this->maxBytes = $maxBytes;
    }

    /**
     * {@inheritdoc}
     *
     * @throws ResponseLimitError when the body would pass the cap
     */
    public function write($string): int
    {
        $this->written += strlen($string);
        if ($this->written > $this->maxBytes) {
            throw new ResponseLimitError("The response body is larger than {$this->maxBytes} bytes.");
        }

        return $this->stream->write($string);
    }
}
