<?php

/**
 * Transform language limits (Transform doc §5, PP-013). An unset or invalid
 * value falls back to the doc's default in TransformLimits.
 *
 * - maxNodes: the most nodes one expression may have (500).
 * - maxSteps: the most node evaluations one evaluation may run (10,000).
 * - maxListLength: the most items any list in an evaluation may have (1,000).
 * - maxOutputBytes: the most bytes the result as JSON, or any string, may have (256 KB).
 */
$config['transform'] = array(
    'maxNodes' => getenv('TRANSFORM_MAX_NODES'),
    'maxSteps' => getenv('TRANSFORM_MAX_STEPS'),
    'maxListLength' => getenv('TRANSFORM_MAX_LIST_LENGTH'),
    'maxOutputBytes' => getenv('TRANSFORM_MAX_OUTPUT_BYTES'),
);

return $config;
