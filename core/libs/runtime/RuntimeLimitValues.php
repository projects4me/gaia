<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

use Gaia\Libraries\Limits\LimitResolver;
use Gaia\Libraries\Limits\LimitScope;

/**
 * The runtime settings that are limits of the catalog (PP-013, Limits D-003): the lease, the job time budgets, the
 * retry and backoff numbers (and the most a step may set them to), and the loop item cap. Their values come from the LimitResolver, so a Settings row applies and the environment's value is the config
 * layer; config/runtime.php keeps the rest.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
final class RuntimeLimitValues
{
    /**
     * The runtime config with the limits' effective values in place of the ones config/runtime.php no longer holds.
     *
     * @param array $runtime The `runtime` config
     * @param LimitResolver $resolver
     * @return array
     */
    public static function apply(array $runtime, LimitResolver $resolver): array
    {
        $runtime['leaseSeconds'] = $resolver->effective('lease.durationSeconds');
        $runtime['defaultTimeBudgetSeconds'] = $resolver->effective('job.timeBudgetSeconds');

        $budgets = [];
        foreach (is_array($runtime['timeBudgets'] ?? null) ? $runtime['timeBudgets'] : [] as $kind => $seconds) {
            $budgets[$kind] = $resolver->effective(
                'job.timeBudgetSeconds',
                LimitScope::system()->withJobKind(['job.timeBudgetSeconds' => $seconds])
            );
        }
        $runtime['timeBudgets'] = $budgets;

        $runtime['loops'] = array_merge(
            is_array($runtime['loops'] ?? null) ? $runtime['loops'] : [],
            ['maxItems' => $resolver->effective('workflow.itemsPerRun')]
        );

        $catalog = $resolver->catalog();
        $retry = is_array($runtime['retry'] ?? null) ? $runtime['retry'] : [];
        $retry['baseSeconds'] = $resolver->effective('backoff.baseSeconds');
        $retry['factor'] = $resolver->effective('backoff.factor');
        $retry['maxBackoffSeconds'] = $resolver->effective('backoff.maxSeconds');
        $retry['maxAttempts'] = $resolver->effective('retry.maxAttempts');
        $retry['windowSeconds'] = $resolver->effective('retry.windowSeconds');
        $retry['limits'] = [
            'maxAttempts' => $catalog->get('retry.maxAttempts')->maximum(),
            'baseSeconds' => $catalog->get('backoff.baseSeconds')->maximum(),
            'maxBackoffSeconds' => $catalog->get('backoff.maxSeconds')->maximum(),
        ];
        $runtime['retry'] = $retry;

        return $runtime;
    }
}
