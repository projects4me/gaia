<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Transform;

use Gaia\Libraries\Transform\Evaluator;
use Gaia\Libraries\Transform\TransformCatalog;
use Gaia\Libraries\Transform\TransformError;
use Gaia\Libraries\Transform\TransformLimits;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Runs every conformance case of every fixture file in tests/fixtures/transform
 * against the PHP library, with the discovered catalog (Transform D-006). The
 * JavaScript library runs the same files. Results are compared as canonical
 * JSON: key order is not significant.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TransformConformanceTest extends TestCase
{
    /**
     * Where the fixture files are.
     */
    public const FOLDER = APP_PATH . '/tests/fixtures/transform';

    /**
     * @return array[] group, case
     */
    public static function cases(): array
    {
        $cases = [];
        foreach (self::files() as $file) {
            $fixture = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            foreach ($fixture['cases'] as $case) {
                $cases[$fixture['group'] . ': ' . $case['name']] = [basename($file, '.json'), $fixture['group'], $case];
            }
        }

        return $cases;
    }

    /**
     * @param string $file  The fixture file's name
     * @param string $group The group the file declares
     * @param array  $case
     * @return void
     */
    #[DataProvider('cases')]
    public function testCase(string $file, string $group, array $case): void
    {
        $this->assertSame($file, $group, 'A fixture file is named after its group');
        $this->assertSame(
            ['catalogVersion', 'context', 'expression', 'name'],
            array_values(array_intersect(['catalogVersion', 'context', 'expression', 'name'], array_keys($case))),
            'A case has a name, context, expression and catalogVersion'
        );
        $this->assertTrue(
            array_key_exists('expect', $case) xor array_key_exists('error', $case),
            'A case expects either a result or an error'
        );

        $limits = (new TransformLimits())->with($case['limits'] ?? []);
        $evaluator = new Evaluator(TransformCatalog::discover(), $limits);
        try {
            $result = $evaluator->evaluate($case['expression'], $case['context'], $case['catalogVersion']);
        } catch (TransformError $error) {
            $this->assertArrayHasKey('error', $case, 'Unexpected error: ' . $error->getMessage());
            $this->assertSame($case['error'], $error->toArray(), $error->getMessage());

            return;
        }
        $this->assertArrayHasKey('expect', $case, 'Expected an error, got ' . json_encode($result));
        $this->assertSame(self::canonical($case['expect']), self::canonical($result));
    }

    /**
     * @return void
     */
    public function testFindsTheCoreFixture(): void
    {
        $this->assertContains(self::FOLDER . '/core.json', self::files());
    }

    /**
     * @return string[] Every fixture file
     */
    private static function files(): array
    {
        $files = glob(self::FOLDER . '/*.json') ?: [];
        sort($files);

        return $files;
    }

    /**
     * The value as JSON with object keys sorted.
     *
     * @param mixed $value
     * @return string
     */
    private static function canonical($value): string
    {
        $value = json_decode(json_encode($value, JSON_PRESERVE_ZERO_FRACTION), true);

        return json_encode(self::sorted($value), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private static function sorted($value)
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map([self::class, 'sorted'], $value);
    }
}
