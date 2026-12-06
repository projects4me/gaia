<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Docs;

use Gaia\MVC\Models\Docaioptout;
use Gaia\MVC\Models\Membership;

/**
 * Decides who may start a Docassist run of a kind on a doc, in the doc's AI mode, and for whom (Docs D-008, D-014).
 *
 * Ask and review are a person's requests: the project's acting agent may not make them, the doc's mode must not be
 * off, and the run is for the caller. A proactive run is Clio acting on its own: only the acting agent's user makes
 * it, the doc's mode must be mine or everywhere, and the run is for the person whose edit triggered it (requestedBy,
 * sent by Clio), who must be a member of the project and not opted out of proactive AI on the doc (Docaioptout).
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Docs
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocassistRunPolicy
{
    const PROACTIVE = 'proactive';

    /**
     * The doc AI modes in which Clio may act on its own.
     */
    const PROACTIVE_MODES = ['mine', 'everywhere'];

    /**
     * The doc AI modes in which a person may ask or review; any other mode (off, or one not known) refuses.
     */
    const ASK_MODES = ['asked', 'mine', 'everywhere'];

    /**
     * The mode of a doc stored before modes existed.
     */
    const DEFAULT_MODE = 'asked';

    /**
     * The doc's AI mode, the default for a doc without one.
     *
     * @param  mixed $mode Doc.aiMode
     * @return string
     */
    public static function modeOf($mode)
    {
        return is_string($mode) && $mode !== '' ? $mode : self::DEFAULT_MODE;
    }

    /**
     * The user the run is for, or the refusal.
     *
     * @param  string      $kind        ask, review or proactive
     * @param  string      $mode        The doc's AI mode (modeOf)
     * @param  string      $callerId    The signed-in user
     * @param  string      $agentUserId The user of the project's acting agent
     * @param  mixed       $requestedBy The payload's requestedBy (read only for proactive)
     * @param  string      $projectId
     * @param  string      $docId
     * @return array ['requestedBy' => user id] or ['field' => name, 'message' => text]
     */
    public function decide($kind, $mode, $callerId, $agentUserId, $requestedBy, $projectId, $docId)
    {
        $byAgent = $callerId === $agentUserId;
        if ($kind !== self::PROACTIVE) {
            if ($byAgent) {
                return $this->refuse('kind', 'The project\'s acting agent cannot ask or review; it logs proactive runs.');
            }
            if (!in_array($mode, self::ASK_MODES, true)) {
                return $this->refuse('docId', 'ai_mode_off: AI is off for this doc.');
            }
            return ['requestedBy' => $callerId];
        }

        if (!$byAgent) {
            return $this->refuse('kind', 'Only the project\'s acting agent can log a proactive run.');
        }
        if (!in_array($mode, self::PROACTIVE_MODES, true)) {
            return $this->refuse('docId', 'ai_mode: the doc\'s AI mode does not allow proactive runs.');
        }
        if (!is_string($requestedBy) || $requestedBy === '') {
            return $this->refuse('requestedBy', 'requestedBy is required for a proactive run: the person whose edit triggered it.');
        }
        if (!$this->isMember($projectId, $requestedBy)) {
            return $this->refuse('requestedBy', 'requestedBy must be a member of the project of the doc.');
        }
        if ($this->hasOptedOut($docId, $requestedBy)) {
            return $this->refuse('requestedBy', 'opted_out: the person has opted out of proactive AI on this doc.');
        }
        return ['requestedBy' => $requestedBy];
    }

    /**
     * @param  string $projectId
     * @param  string $userId
     * @return bool
     */
    protected function isMember($projectId, $userId)
    {
        return Membership::findFirst([
            'conditions' => 'projectId = :projectId: AND userId = :userId:',
            'bind' => ['projectId' => (string) $projectId, 'userId' => (string) $userId],
        ]) ? true : false;
    }

    /**
     * @param  string $docId
     * @param  string $userId
     * @return bool
     */
    protected function hasOptedOut($docId, $userId)
    {
        return Docaioptout::findFirst([
            'conditions' => 'docId = :docId: AND userId = :userId: AND deleted = false',
            'bind' => ['docId' => (string) $docId, 'userId' => (string) $userId],
        ]) ? true : false;
    }

    /**
     * @param  string $field
     * @param  string $message
     * @return array
     */
    private function refuse($field, $message)
    {
        return ['field' => $field, 'message' => $message];
    }
}
