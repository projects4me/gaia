<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

/**
 * Agent blocks (Agent runtime D-002): the rules that give a reported block its class when the runtime sent none
 * (BlockClassifier), ported from Talos' classifier (dev-tools/talos/lib/agamemnon/classifier.py, RULES).
 *
 * - rules: checked in order. A block's reason that equals one of a rule's `reasons` (a runtime's structured hand-back
 *   reason, such as base_test_failed) picks that rule before any pattern is read; otherwise the first rule with a
 *   pattern found in the reason, the signature or the detail wins. A block no rule matches is `other` (retried like
 *   `broken`). Patterns are PCRE bodies without delimiters, matched case-insensitively and per line (`^`/`$`).
 * - class: contention (the machine was busy: retry soon), service_down (a service the agent needs was down: retry
 *   when it is back) or broken (the agent's environment or the base is broken: needs a fix first).
 * - retry: who is expected to act on a blocked issue, and the status an escalated issue moves to (BlockRetryRules).
 */
$config['agentBlocks'] = array(
    // Retries (Agent runtime D-004; the timings are the agent.retry.* limits): a block is not retried while a person
    // is expected to act on its issue, that is while the issue's status is one of waitingStatuses (compared without
    // case) or the issue is not assigned to the agent's user. An escalated block's issue moves to escalationStatus.
    'retry' => array(
        'waitingStatuses' => array('feedback', 'pending'),
        'escalationStatus' => 'feedback',
    ),
    'rules' => array(
        array(
            'name' => 'docker_down',
            'class' => 'service_down',
            'reasons' => array(),
            'patterns' => array(
                'cannot connect to the docker daemon',
                'docker daemon is not running',
                'error during connect',
                'docker desktop is (starting|stopped|not running|unable to start)',
                'docker desktop.{0,20}(starting|stopped)',
                'docker_engine.*(not found|cannot find)',
                '(pipe|socket).{0,60}(not found|cannot find|no such file|does not exist)',
                'dockerdesktoplinuxengine',
                'docker\.sock.{0,40}(no such file|not found)',
                'is the docker daemon running',
            ),
        ),
        array(
            'name' => 'gaia_5xx',
            'class' => 'service_down',
            'reasons' => array(),
            'patterns' => array(
                '\bgaia\b.{0,80}\b50[0-4]\b',
                '\b50[0-4] (internal server error|bad gateway|service unavailable|gateway time-?out)\b',
                '\bhttp/[\d.]+ 50[0-4]\b',
            ),
        ),
        array(
            'name' => 'postgres_down',
            'class' => 'service_down',
            'reasons' => array(),
            'patterns' => array(
                'could not connect to server',
                'connection to server at .{0,120} failed',
                'sqlstate\[08006\]',
                'postgres(ql)?.{0,40}(is down|not running|connection refused|unavailable)',
                'the database system is (starting up|shutting down|in recovery mode)',
            ),
        ),
        array(
            'name' => 'runtime_restart',
            'class' => 'service_down',
            'reasons' => array('runtime_restart'),
            'patterns' => array(
                '\b(runtime|talos) (was |is )?(restart(ed|ing)|shutting down|shut down)\b',
                '\binterrupted by (a |the )?(runtime |talos )?restart\b',
            ),
        ),
        array(
            'name' => 'docker_pressure',
            'class' => 'contention',
            'reasons' => array(),
            'patterns' => array(
                'out of memory',
                'oom[- ]?kill',
                'oomkilled',
                'exit(ed)?( with)? (status |code )?137\b',
                '^\s*killed\s*$',
                '\bkilled\s+(npm|node|ember|php|phpunit|pytest|python)',
                'cannot allocate memory',
                'no space left on device',
            ),
        ),
        array(
            'name' => 'test_contention',
            'class' => 'contention',
            'reasons' => array(),
            'patterns' => array(
                'tree changed',
                'logs? (were|was|got) overwritten',
                'runner (is )?hung',
                'no free (test )?slot',
            ),
        ),
        array(
            'name' => 'suite_timeout',
            'class' => 'contention',
            'reasons' => array('suite_timeout'),
            'patterns' => array(
                '\b(suite|test run|tests|phpunit|ember test|api-tester) (has |have )?timed out\b',
                '\bstall timeout\b',
                '\btimed out after \d+ ?(s|sec|secs|seconds|m|min|mins|minutes)\b',
            ),
        ),
        array(
            'name' => 'bad_worktree',
            'class' => 'broken',
            'reasons' => array(),
            'patterns' => array(
                'not a git repository',
                '\bworktree\b.{0,40}\b(missing|broken|corrupt|locked|not found|does not exist)\b',
                'is already checked out at',
                'is already used by worktree',
            ),
        ),
        array(
            'name' => 'missing_tool',
            'class' => 'broken',
            'reasons' => array(),
            'patterns' => array(
                'command not found',
                ':\s*not found\s*$',
                'no module named',
                'cannot find module',
                'module not found',
                '\bpackage\b.{0,60}\b(is )?not installed\b',
                'vendor/autoload\.php.{0,60}(no such file|failed to open)',
            ),
        ),
        array(
            'name' => 'stale_runtime',
            'class' => 'broken',
            'reasons' => array(),
            'patterns' => array(
                'stale runtime',
                'runtime copy (is )?(stale|out of date|behind)',
                'p4m runtime update',
            ),
        ),
        array(
            'name' => 'migration_needed',
            'class' => 'broken',
            'reasons' => array(),
            'patterns' => array(
                '\bmigrations? (is |are )?(needed|required|pending)\b',
                '\bpending migrations?\b',
                'seeded before a migration',
                '\b(column|relation) "?[\w.]+"? does not exist\b',
                '\bundefined (column|table)\b',
            ),
        ),
        array(
            'name' => 'dirty_generated',
            'class' => 'broken',
            'reasons' => array(),
            'patterns' => array(
                'generated files? (are |is )?modified',
            ),
        ),
        array(
            'name' => 'base_test_failed',
            'class' => 'broken',
            'reasons' => array('base_test_failed'),
            'patterns' => array(
                '(outside|not in|not touched by|not caused by|unrelated to) (the|its|this|my) (diff|change)',
                '(diff|change) (does|did) not (touch|cause)',
                '\b(fails?|failing|failed) (on|in) (the )?(base|dev|main)( branch)? (too|as well)\b',
                '\balso (fails?|failing|failed) (on|in) (the )?(base|dev|main)\b',
                '\b(on|in) (the )?(base|dev|main)( branch)? (itself|as well)\b',
                '\b(the )?(base|dev|main)( branch)? is (broken|red|failing)\b',
            ),
        ),
        array(
            'name' => 'permission_refused',
            'class' => 'broken',
            'reasons' => array('permission_refused', 'permission_denied'),
            'patterns' => array(
                'permission denied',
                'permission (was )?refused',
                'operation not permitted',
                '\b(tool|command) (call |use )?(was )?(denied|refused)\b',
                '\bdenied by (the )?(hook|policy|user|permission mode)\b',
            ),
        ),
    ),
);

return $config;
