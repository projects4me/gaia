<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Transform;

/**
 * Why an expression was refused or failed to evaluate (Transform D-003): a code
 * and the JSON path to the failing node, for example `concat[1].field`. The
 * path is empty for the expression as a whole. Callers turn it into a
 * non-retryable step error.
 *
 * @author  Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Transform
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TransformError extends \RuntimeException
{
    /**
     * The tree is not one of the three forms (literal, field reference, function call).
     */
    public const INVALID_EXPRESSION = 'invalid_expression';

    /**
     * A function call names a function the catalog does not have.
     */
    public const UNKNOWN_FUNCTION = 'unknown_function';

    /**
     * A function call has fewer or more arguments than its signature allows.
     */
    public const ARITY_MISMATCH = 'arity_mismatch';

    /**
     * A value is not of the type the signature asks for.
     */
    public const TYPE_MISMATCH = 'type_mismatch';

    /**
     * An argument has the right type but a value the function does not accept, e.g. a negative length.
     */
    public const INVALID_ARGUMENT = 'invalid_argument';

    /**
     * A node, step, list length or output size limit was passed.
     */
    public const LIMIT_EXCEEDED = 'limit_exceeded';

    /**
     * The expression was written against a catalog version this server does not know.
     */
    public const UNKNOWN_CATALOG_VERSION = 'unknown_catalog_version';

    /**
     * @var string
     */
    private $errorCode;

    /**
     * @var string
     */
    private $path;

    /**
     * @param string $errorCode One of the constants, or a function's own code (e.g. `division_by_zero`)
     * @param string $path      The JSON path to the failing node; empty for the whole expression
     * @param string $message   What went wrong, for logs and dry run
     */
    public function __construct(string $errorCode, string $path, string $message)
    {
        parent::__construct($message);
        $this->errorCode = $errorCode;
        $this->path = $path;
    }

    /**
     * @return string
     */
    public function errorCode(): string
    {
        return $this->errorCode;
    }

    /**
     * @return string
     */
    public function path(): string
    {
        return $this->path;
    }

    /**
     * The error as the conformance fixtures write it.
     *
     * @return array{code: string, path: string}
     */
    public function toArray(): array
    {
        return ['code' => $this->errorCode, 'path' => $this->path];
    }
}
