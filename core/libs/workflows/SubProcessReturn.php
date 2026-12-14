<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Workflows;

/**
 * Hands the end of a run a sub-process called back to its caller (Workflows D-011): the caller's waiting step is
 * resumed (WaitingStepResumer, a workflow.resume job in the caller's transaction) by `done` with the outputs the
 * called trigger declares, read against the called run's values as it ended, or by `failed` with the error
 * (`error.message`) when the called run failed, was cancelled, or its outputs could not be read. A run no
 * sub-process called is left alone. The resume is keyed by the waiting step, so a second end changes nothing.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Workflows
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SubProcessReturn
{
    /**
     * The `error.message` of a called run that failed without one.
     */
    public const FAILED_MESSAGE = 'The called workflow failed.';

    /**
     * The `error.message` of a called run that was cancelled.
     */
    public const CANCELLED_MESSAGE = 'The called workflow run was cancelled.';

    /**
     * The highest step sequence, to read a run's last answer.
     */
    private const LAST_SEQUENCE = 2147483647;

    /**
     * @var WaitingStepResumer
     */
    private $resumer;

    /**
     * @var ExpressionResolver
     */
    private $expressions;

    /**
     * @param WaitingStepResumer|null $resumer     Queues the caller's resume; a QueuedStepResumer when null.
     * @param ExpressionResolver|null $expressions
     */
    public function __construct(?WaitingStepResumer $resumer = null, ?ExpressionResolver $expressions = null)
    {
        $this->resumer = $resumer ?: new QueuedStepResumer();
        $this->expressions = $expressions ?: new ExpressionResolver((new UserSelector())->functions());
    }

    /**
     * Resumes the caller of a run that ended, when a sub-process called it.
     *
     * @param  array       $run       The ended run's row: id, inputs.
     * @param  bool        $completed Whether it completed; false when it failed or was cancelled.
     * @param  string|null $error     Why it failed.
     * @param  RunJournal  $journal   Reads what the run's last actor answered.
     * @return void
     */
    public function ended(array $run, $completed, $error, RunJournal $journal)
    {
        $payload = json_decode((string) ($run['inputs'] ?? ''), true);
        $call = is_array($payload) ? SubProcessCall::callOf($payload) : null;
        if ($call === null) {
            return;
        }
        if (!$completed) {
            $this->fail($call['stepId'], $error !== null && $error !== '' ? (string) $error : self::FAILED_MESSAGE);

            return;
        }
        $values = $payload + ['run' => ['id' => (string) $run['id']]];
        $answer = $journal->lastAnswer((string) $run['id'], self::LAST_SEQUENCE);
        if ($answer !== null) {
            $values['step'] = $answer;
        }
        $outputs = [];
        try {
            foreach ($call['outputs'] as $name => $setting) {
                $outputs[$name] = $this->expressions->resolve($setting, $values);
            }
        } catch (\Throwable $e) {
            $this->fail($call['stepId'], 'The called workflow\'s outputs could not be read: ' . $e->getMessage());

            return;
        }
        $this->resumer->resume($call['stepId'], NodeKindCatalog::SUB_PROCESS_DONE, $outputs);
    }

    /**
     * Resumes the caller of a called run that was cancelled.
     *
     * @param  array      $run     The cancelled run's row: id, inputs.
     * @param  RunJournal $journal
     * @return void
     */
    public function cancelled(array $run, RunJournal $journal)
    {
        $this->ended($run, false, self::CANCELLED_MESSAGE, $journal);
    }

    /**
     * @param  string $stepId
     * @param  string $message
     * @return void
     */
    private function fail($stepId, $message)
    {
        $this->resumer->resume($stepId, NodeKindCatalog::SUB_PROCESS_FAILED, ['error' => ['message' => $message]]);
    }
}
