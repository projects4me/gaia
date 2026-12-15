<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * Evaluates a transform expression against an input context (Transform doc §2,
 * §5, §7): it refuses a catalog version it does not know, validates the tree,
 * evaluates it within the limits and checks the result's size as JSON. The
 * result is a JSON value, with decimals as Decimal (written `{"decimal": ...}`).
 * The context is all an expression reads; `now` is one of its roots.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Evaluator
{
    /**
     * How results are measured: as both PHP and JavaScript write JSON.
     */
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION;

    /**
     * @var TransformCatalog
     */
    private $catalog;

    /**
     * @var TransformLimits
     */
    private $limits;

    /**
     * @param TransformCatalog $catalog
     * @param TransformLimits  $limits
     */
    public function __construct(TransformCatalog $catalog, TransformLimits $limits)
    {
        $this->catalog = $catalog;
        $this->limits = $limits;
    }

    /**
     * The evaluator with the discovered catalog and the configured limits.
     *
     * @return Evaluator
     */
    public static function fromSettings(): Evaluator
    {
        return new self(TransformCatalog::discover(), TransformLimits::fromSettings());
    }

    /**
     * @param mixed $expression     The decoded JSON tree (objects as associative arrays)
     * @param array $context        The input context (Transform doc §2.1)
     * @param int   $catalogVersion The catalog version the expression was written against
     * @return mixed
     * @throws TransformError
     */
    public function evaluate($expression, array $context, int $catalogVersion)
    {
        $node = (new ExpressionValidator($this->catalog, $this->limits))->validate($expression, $catalogVersion);
        $result = (new Evaluation($context, $this->limits))->evaluate($node);
        $json = json_encode($result, self::JSON_FLAGS);
        if ($json === false) {
            throw new TransformError(TransformError::TYPE_MISMATCH, '', 'The result cannot be written as JSON');
        }
        if (strlen($json) > $this->limits->maxOutputBytes()) {
            throw new TransformError(
                TransformError::LIMIT_EXCEEDED,
                '',
                sprintf('The result is larger than %d bytes', $this->limits->maxOutputBytes())
            );
        }

        return $result;
    }
}
