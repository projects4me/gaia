<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Runtime;

/**
 * A third party's 429: the job is retried when its Retry-After says, and the attempt does not count as a failure
 * (Runtime D-003). Retry-After is seconds or an HTTP date (RFC 9110 10.2.3: IMF-fixdate, or the obsolete RFC 850 and
 * asctime forms).
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Runtime
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RateLimitedJobError extends JobError
{
    /**
     * The most seconds a Retry-After is taken to say.
     */
    private const MAX_SECONDS = 315360000;

    /**
     * The HTTP date forms Retry-After may take.
     */
    private const HTTP_DATE_FORMATS = ['D, d M Y H:i:s \G\M\T', 'l, d-M-y H:i:s \G\M\T', 'D M j H:i:s Y'];

    /**
     * @var string
     */
    private $retryAfter;

    /**
     * @param string $message
     * @param string $retryAfter The Retry-After header: seconds, or an HTTP date
     * @param int $code
     * @param \Throwable|null $previous
     */
    public function __construct(string $message, string $retryAfter, int $code = 429, ?\Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
        $this->retryAfter = trim($retryAfter);
    }

    /**
     * {@inheritdoc}
     */
    public function errorClass(): string
    {
        return self::RATE_LIMITED;
    }

    /**
     * @return string The Retry-After header as given
     */
    public function retryAfter(): string
    {
        return $this->retryAfter;
    }

    /**
     * When the job may run again: now plus the seconds, or the date (now when the date has passed).
     *
     * @param \DateTimeImmutable $now
     * @return \DateTimeImmutable|null Null when Retry-After is neither seconds nor an HTTP date
     */
    public function retryAt(\DateTimeImmutable $now): ?\DateTimeImmutable
    {
        if (ctype_digit($this->retryAfter)) {
            // Ten years at most, far past any retry window, so a huge number cannot overflow the date.
            return $now->modify('+' . min((int) $this->retryAfter, self::MAX_SECONDS) . ' seconds');
        }
        $utc = new \DateTimeZone('UTC');
        // asctime pads a one-digit day with a second space.
        $value = (string) preg_replace('/\s+/', ' ', $this->retryAfter);
        foreach (self::HTTP_DATE_FORMATS as $format) {
            $date = \DateTimeImmutable::createFromFormat('!' . $format, $value, $utc);
            $errors = \DateTimeImmutable::getLastErrors();
            if ($date !== false && (!$errors || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                return $date > $now ? $date : $now;
            }
        }

        return null;
    }
}
