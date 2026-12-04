<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Docs;

use Gaia\Exception\AresRequestException;
use Gaia\Services\LLM;

/**
 * Hands a queued Docassist request to Clio in Ares and records the outcome on the row (Docs AI, D-008).
 *
 * Ares accepting it (202) moves the row to sent; Ares unavailable or refusing it moves the row to failed with the
 * reason ares_unavailable or ares_refused. Nothing generated comes back: Clio writes suggestions into the doc and
 * reports progress on the row itself.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Foundation
 * @category Library
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocassistHandoff
{
    const UNAVAILABLE = 'ares_unavailable';
    const REFUSED = 'ares_refused';

    /**
     * @var LLM|null
     */
    private $gateway;

    /**
     * @var DocassistQueue|null
     */
    private $queue;

    /**
     * @param LLM|null            $gateway the Ares gateway; the default one when null
     * @param DocassistQueue|null $queue   the row store; the default one when null
     */
    public function __construct(?LLM $gateway = null, ?DocassistQueue $queue = null)
    {
        $this->gateway = $gateway;
        $this->queue = $queue;
    }

    /**
     * The stored selection as a list; empty when the request has none.
     *
     * @param  mixed $stored JSON list or null
     * @return string[]
     */
    private static function blockIds($stored): array
    {
        $ids = is_string($stored) ? json_decode($stored, true) : $stored;
        return is_array($ids) ? array_values($ids) : [];
    }

    /**
     * Send one queued request to Ares and record what happened.
     *
     * @param  object $request the stored Docassist: id, docId, projectId, kind, prompt, agentId and requestedBy
     * @return array{accepted: bool, status: string|null, reason: string|null} accepted is true when Ares took the
     *               request (or already moved the row on); status is the row's status afterwards
     */
    public function send($request): array
    {
        $id = (string) $request->id;
        try {
            $this->gateway()->requestDocAssist([
                'requestId' => $id,
                'docId' => (string) $request->docId,
                'projectId' => (string) $request->projectId,
                'kind' => (string) $request->kind,
                'prompt' => $request->prompt ?? null,
                'blockIds' => self::blockIds($request->blockIds ?? null),
                'agentId' => (string) $request->agentId,
                'actedFor' => (string) $request->requestedBy,
            ]);
        } catch (AresRequestException $e) {
            $reason = $e->isRefused() ? self::REFUSED : self::UNAVAILABLE;
            $status = $this->queue()->leave($id, 'failed', $reason);
            // A row Ares already moved on was taken by Ares even though its answer did not reach Gaia.
            if ($status !== null && $status !== 'failed') {
                return ['accepted' => true, 'status' => $status, 'reason' => null];
            }
            return ['accepted' => false, 'status' => 'failed', 'reason' => $reason];
        }

        // Ares took it; a row that vanished meanwhile still reports sent rather than a null status.
        $status = $this->queue()->leave($id, 'sent');
        return ['accepted' => true, 'status' => $status ?? 'sent', 'reason' => null];
    }

    /**
     * @return LLM
     */
    private function gateway(): LLM
    {
        return $this->gateway ?: ($this->gateway = new LLM());
    }

    /**
     * @return DocassistQueue
     */
    private function queue(): DocassistQueue
    {
        return $this->queue ?: ($this->queue = new DocassistQueue());
    }
}
