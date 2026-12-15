<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Transform;

use Gaia\Libraries\Transform\FunctionDefinition;
use Gaia\Libraries\Transform\TransformCatalog;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests that the PHP catalog equals the catalog files the JavaScript library
 * reads (Transform D-005, D-007), and that function definitions are checked.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class TransformCatalogTest extends TestCase
{
    /**
     * Where the catalog files are.
     */
    private const FOLDER = APP_PATH . '/tests/fixtures/transform/catalog';

    /**
     * @return void
     */
    public function testVersionFileHasTheCatalogVersion(): void
    {
        $this->assertSame(['version' => TransformCatalog::VERSION], self::read(self::FOLDER . '/version.json'));
        $this->assertContains(TransformCatalog::VERSION, TransformCatalog::KNOWN_VERSIONS);
    }

    /**
     * @return void
     */
    public function testCatalogEqualsTheCatalogFiles(): void
    {
        $files = [];
        foreach (glob(self::FOLDER . '/*.json') ?: [] as $file) {
            if (basename($file) !== 'version.json') {
                $files[basename($file, '.json')] = self::read($file);
            }
        }
        ksort($files);

        $this->assertSame($files, TransformCatalog::discover()->describe());
    }

    /**
     * @return void
     */
    public function testEveryGroupHasConformanceCases(): void
    {
        foreach (array_keys(TransformCatalog::discover()->describe()) as $group) {
            $this->assertFileExists(dirname(self::FOLDER) . '/' . $group . '.json');
        }
        $this->addToAssertionCount(1);
    }

    /**
     * @return void
     */
    public function testKnowsOnlyItsVersions(): void
    {
        $catalog = new TransformCatalog([]);

        $this->assertTrue($catalog->knows(1));
        $this->assertFalse($catalog->knows(0));
        $this->assertFalse($catalog->knows(2));
    }

    /**
     * @return array[] arguments to FunctionDefinition beyond the implementation
     */
    public static function invalidDefinitions(): array
    {
        return [
            'reserved name' => ['field', ['any'], 'any', 'handle', 1],
            'name with a dot' => ['a.b', ['any'], 'any', 'handle', 1],
            'unknown parameter type' => ['f', ['text'], 'any', 'handle', 1],
            'unknown return type' => ['f', ['any'], 'float', 'handle', 1],
            'unknown null behaviour' => ['f', ['any'], 'any', 'ignore', 1],
            'weight below one' => ['f', ['any'], 'any', 'handle', 0],
            'more required than parameters' => ['f', ['any'], 'any', 'handle', 1, false, 2],
            'variadic without parameters' => ['f', [], 'any', 'handle', 1, true],
        ];
    }

    /**
     * @param string   $name
     * @param string[] $params
     * @param string   $returns
     * @param string   $nullBehaviour
     * @param int      $weight
     * @param bool     $variadic
     * @param int|null $minArgs
     * @return void
     */
    #[DataProvider('invalidDefinitions')]
    public function testRefusesAnInvalidDefinition(
        string $name,
        array $params,
        string $returns,
        string $nullBehaviour,
        int $weight,
        bool $variadic = false,
        ?int $minArgs = null
    ): void {
        $this->expectException(\LogicException::class);
        new FunctionDefinition($name, $params, $returns, $nullBehaviour, $weight, fn () => null, $variadic, $minArgs);
    }

    /**
     * @param string $file
     * @return array
     */
    private static function read(string $file): array
    {
        return json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
    }
}
