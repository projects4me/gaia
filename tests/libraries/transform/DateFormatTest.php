<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Transform;

use Gaia\Libraries\Transform\Calendar;
use Gaia\Libraries\Transform\DateFormat;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests the locale-free date pattern: its token subset, quoting, strict
 * parsing and the errors it gives (Transform D-012). The functions using it
 * are covered by the `dates` conformance fixture.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DateFormatTest extends TestCase
{
    /**
     * @return array[] pattern, epoch milliseconds, offset seconds, expected text
     */
    public static function formats(): array
    {
        $instant = Calendar::toEpochMs(['year' => 2024, 'month' => 2, 'day' => 29, 'hour' => 7, 'minute' => 5, 'second' => 9, 'millisecond' => 42]);

        return [
            'every token' => ['yyyy-MM-dd HH:mm:ss.SSS XXX', $instant, 0, '2024-02-29 07:05:09.042 Z'],
            'names' => ['EEE dd MMM yyyy', $instant, 0, 'Thu 29 Feb 2024'],
            'positive offset' => ['XXX', $instant, 19800, '+05:30'],
            'negative offset' => ['XXX', $instant, -14400, '-04:00'],
            'quoted letters' => ["yyyy'T'HH 'at' mm", $instant, 0, '2024T07 at 05'],
            'escaped quote outside quotes' => ["HH''mm", $instant, 0, "07'05"],
            'escaped quote inside quotes' => ["'it''s' yyyy", $instant, 0, "it's 2024"],
            'punctuation is literal' => ['dd/MM/yyyy, HH.mm', $instant, 0, '29/02/2024, 07.05'],
            'no tokens' => ['today', $instant, 0, null],
            'empty pattern' => ['', $instant, 0, ''],
        ];
    }

    /**
     * @param string      $pattern
     * @param int         $instant
     * @param int         $offset
     * @param string|null $expected Null when the pattern is refused
     * @return void
     */
    #[DataProvider('formats')]
    public function testFormats(string $pattern, int $instant, int $offset, ?string $expected): void
    {
        if ($expected === null) {
            $this->expectException(\InvalidArgumentException::class);
        }

        $this->assertSame($expected, DateFormat::compile($pattern)->format(Calendar::fromEpochMs($instant), $offset));
    }

    /**
     * @return array[] a pattern compile() refuses
     */
    public static function invalidPatterns(): array
    {
        return [
            'two-letter year' => ['yy'],
            'upper-case week year' => ['YYYY'],
            'single M' => ['M/d/yyyy'],
            'full month name' => ['MMMM'],
            '12-hour clock' => ['hh:mm'],
            'am/pm marker' => ['HH a'],
            'unquoted T' => ["yyyy-MM-ddTHH"],
            'offset without colon' => ['XX'],
            'unclosed quote' => ["yyyy 'at"],
        ];
    }

    /**
     * @param string $pattern
     * @return void
     */
    #[DataProvider('invalidPatterns')]
    public function testRefusesAnInvalidPattern(string $pattern): void
    {
        $this->expectException(\InvalidArgumentException::class);
        DateFormat::compile($pattern);
    }

    /**
     * @return array[] a pattern forParsing() refuses although compile() takes it
     */
    public static function unparseablePatterns(): array
    {
        return [
            'no year' => ['dd/MM'],
            'no month' => ['yyyy-dd'],
            'no day' => ['yyyy-MM'],
            'month twice' => ['yyyy-MM-dd MMM'],
            'year twice' => ['yyyy-MM-dd yyyy'],
        ];
    }

    /**
     * @param string $pattern
     * @return void
     */
    #[DataProvider('unparseablePatterns')]
    public function testForParsingNeedsEachDatePartOnce(string $pattern): void
    {
        DateFormat::compile($pattern);
        $this->expectException(\InvalidArgumentException::class);
        DateFormat::forParsing($pattern);
    }

    /**
     * @return void
     */
    public function testParsesEveryToken(): void
    {
        $fields = DateFormat::forParsing("EEE, dd MMM yyyy 'at' HH:mm:ss.SSS XXX")->parse('Thu, 29 Feb 2024 at 07:05:09.042 -03:30');

        $this->assertEquals(
            ['hour' => 7, 'minute' => 5, 'second' => 9, 'millisecond' => 42, 'offset' => -12600, 'day' => 29, 'month' => 2, 'year' => 2024],
            $fields
        );
    }

    /**
     * @return void
     */
    public function testParseDefaultsTheTimeAndHasNoOffsetWithoutXxx(): void
    {
        $fields = DateFormat::forParsing('dd.MM.yyyy')->parse('05.03.2025');

        $this->assertEquals(
            ['year' => 2025, 'month' => 3, 'day' => 5, 'hour' => 0, 'minute' => 0, 'second' => 0, 'millisecond' => 0, 'offset' => null],
            $fields
        );
        $this->assertNull($fields['offset']);
    }

    /**
     * @return array[] pattern, text parse() refuses
     */
    public static function invalidTexts(): array
    {
        return [
            'too few digits' => ['yyyy-MM-dd', '2025-3-05'],
            'sign in a number' => ['yyyy-MM-dd', '2025-+3-05'],
            'trailing text' => ['yyyy-MM-dd', '2025-03-05 '],
            'missing text' => ['yyyy-MM-dd HH', '2025-03-05'],
            'wrong literal' => ['yyyy-MM-dd', '2025/03/05'],
            'month 13' => ['yyyy-MM-dd', '2025-13-05'],
            'day 0' => ['yyyy-MM-dd', '2025-03-00'],
            '30 February' => ['yyyy-MM-dd', '2024-02-30'],
            '29 February outside a leap year' => ['yyyy-MM-dd', '1900-02-29'],
            'year 0' => ['yyyy-MM-dd', '0000-01-01'],
            'hour 24' => ['yyyy-MM-dd HH', '2025-03-05 24'],
            'minute 60' => ['yyyy-MM-dd HH:mm', '2025-03-05 10:60'],
            'lower-case month name' => ['dd MMM yyyy', '05 mar 2025'],
            'full month name' => ['dd MMM yyyy', '05 March 2025'],
            'wrong weekday' => ['EEE dd MMM yyyy', 'Mon 05 Mar 2025'],
            'lower-case z' => ['yyyy-MM-dd XXX', '2025-03-05 z'],
            'offset hour 24' => ['yyyy-MM-dd XXX', '2025-03-05 +24:00'],
            'offset without colon' => ['yyyy-MM-dd XXX', '2025-03-05 +0530'],
        ];
    }

    /**
     * @param string $pattern
     * @param string $text
     * @return void
     */
    #[DataProvider('invalidTexts')]
    public function testRefusesTextThatDoesNotMatch(string $pattern, string $text): void
    {
        $this->expectException(\UnexpectedValueException::class);
        DateFormat::forParsing($pattern)->parse($text);
    }

    /**
     * @return void
     */
    public function testParsesWhatItFormats(): void
    {
        $pattern = "EEE dd MMM yyyy 'T' HH:mm:ss.SSSXXX";
        $format = DateFormat::forParsing($pattern);
        $fields = Calendar::fromEpochMs(Calendar::toEpochMs(['year' => 1999, 'month' => 12, 'day' => 31, 'hour' => 23, 'minute' => 59, 'second' => 59, 'millisecond' => 999]));

        $parsed = $format->parse($format->format($fields, 3600));

        $this->assertSame(3600, $parsed['offset']);
        $this->assertSame([1999, 12, 31, 23, 59, 59, 999], [
            $parsed['year'], $parsed['month'], $parsed['day'], $parsed['hour'], $parsed['minute'], $parsed['second'], $parsed['millisecond'],
        ]);
    }
}
