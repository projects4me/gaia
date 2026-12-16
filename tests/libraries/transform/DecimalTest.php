<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Transform;

use Gaia\Libraries\Transform\Decimal;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests the exact decimal arithmetic (Transform doc §3).
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DecimalTest extends TestCase
{
    /**
     * @return void
     */
    public function testPointOneAndPointTwoMakePointThreeExactly(): void
    {
        $sum = Decimal::of('0.1')->add(Decimal::of('0.2'));

        $this->assertSame('0.3', $sum->digits());
        $this->assertSame(0, $sum->compare(Decimal::of('0.3')));
    }

    /**
     * @return void
     */
    public function testScaleIsTheDigitsAfterThePoint(): void
    {
        $this->assertSame(0, Decimal::of('12')->scale());
        $this->assertSame(2, Decimal::of('-12.50')->scale());
        $this->assertSame(0, Decimal::fromInt(-7)->scale());
    }

    /**
     * @return void
     */
    public function testCompareIgnoresScale(): void
    {
        $this->assertSame(0, Decimal::of('1.0')->compare(Decimal::of('1.000')));
        $this->assertSame(-1, Decimal::of('-0.01')->compare(Decimal::of('0')));
        $this->assertSame(1, Decimal::of('10')->compare(Decimal::of('9.999')));
    }

    /**
     * @return void
     */
    public function testWholeAndZero(): void
    {
        $this->assertTrue(Decimal::of('12.00')->isWhole());
        $this->assertFalse(Decimal::of('12.01')->isWhole());
        $this->assertTrue(Decimal::of('0.00')->isZero());
        $this->assertFalse(Decimal::of('0.01')->isZero());
    }

    /**
     * @return void
     */
    public function testArithmeticScales(): void
    {
        $this->assertSame('0.50', Decimal::of('1.50')->subtract(Decimal::of('1'))->digits());
        $this->assertSame('3.750', Decimal::of('1.5')->multiply(Decimal::of('2.50'))->digits());
        $this->assertSame('0.0', Decimal::of('-1.5')->multiply(Decimal::of('0'))->digits(), 'No negative zero');
    }

    /**
     * @return void
     */
    public function testDivisionByZeroIsRefused(): void
    {
        $this->expectException(\DivisionByZeroError::class);
        Decimal::of('1')->divide(Decimal::of('0.0'), 2);
    }

    /**
     * @param string $value
     * @param string $mode
     * @param string $expected At scale 0
     * @return void
     */
    #[DataProvider('roundings')]
    public function testRoundToWholeNumbers(string $value, string $mode, string $expected): void
    {
        $this->assertSame($expected, Decimal::of($value)->round(0, $mode)->digits());
    }

    /**
     * @return array[]
     */
    public static function roundings(): array
    {
        return [
            ['0.5', 'halfUp', '1'], ['1.5', 'halfEven', '2'], ['2.5', 'halfEven', '2'],
            ['-0.5', 'halfUp', '-1'], ['-0.5', 'halfEven', '0'], ['-1.5', 'halfEven', '-2'],
            ['0.1', 'up', '1'], ['-0.1', 'up', '-1'], ['0.9', 'down', '0'], ['-0.9', 'down', '0'],
            ['0.49999', 'halfUp', '0'], ['0.50001', 'halfEven', '1'],
        ];
    }

    /**
     * @return void
     */
    public function testRoundsAtLargerScalesAndDividesHalfAwayFromZero(): void
    {
        $this->assertSame('1.24', Decimal::of('1.235')->round(2, 'halfEven')->digits());
        $this->assertSame('1.24', Decimal::of('1.245')->round(2, 'halfEven')->digits());
        $this->assertSame('-1.2', Decimal::of('-1.25')->round(1, 'halfEven')->digits());
        $this->assertSame('-1.3', Decimal::of('-1.25')->round(1, 'halfUp')->digits());
        $this->assertSame('1.3', Decimal::of('1.21')->round(1, 'up')->digits());
        $this->assertSame('-0.67', Decimal::of('-2')->divide(Decimal::of('3'), 2)->digits());
        $this->assertSame('0.5', Decimal::of('1')->divide(Decimal::of('2'), 1)->digits());
    }

    /**
     * @return void
     */
    public function testNegativeZeroAndOverlongInputAreHandled(): void
    {
        $this->assertSame('0.00', Decimal::of('-0.00')->digits());
        $this->assertFalse(Decimal::isValid(str_repeat('9', Decimal::MAX_LENGTH + 1)));
        $big = Decimal::of(str_repeat('9', 60));
        $this->expectException(\OverflowException::class);
        $big->multiply($big);
    }

    /**
     * @return void
     */
    public function testUnknownRoundingModeIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Decimal::of('1.5')->round(0, 'nearest');
    }

    /**
     * @return void
     */
    public function testWritesAsJson(): void
    {
        $this->assertSame('{"decimal":"0.30"}', json_encode(Decimal::of('0.30')));
    }
}
