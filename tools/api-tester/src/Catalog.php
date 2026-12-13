<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace ApiTester;

/**
 * Loads the cases of one api-tester catalog. A catalog is either one JSON file
 * (`apis/backend.json`) or a directory of them (`apis/client/`), so parallel
 * branches can each add a file instead of appending to the same one.
 *
 * A directory's files run in file-name order (byte order) as one run: runtime
 * values one file stores are visible to the files after it. Case ids are unique
 * across the whole catalog.
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package ApiTester
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class Catalog
{
    /**
     * @var string
     */
    private $path;

    /**
     * @param string $path a catalog file or directory
     */
    public function __construct($path)
    {
        $this->path = rtrim($path, '/\\');
    }

    /**
     * @return bool whether the path is a catalog file or directory
     */
    public function exists()
    {
        return is_file($this->path) || is_dir($this->path);
    }

    /**
     * The catalog's files in run order.
     *
     * @return string[]
     * @throws \RuntimeException when a directory holds no catalog file
     */
    public function files()
    {
        if (!is_dir($this->path)) {
            return [$this->path];
        }
        $files = array_values(array_filter(glob($this->path . '/*.json'), 'is_file'));
        if ($files === []) {
            throw new \RuntimeException("No catalog files (*.json) in {$this->path}");
        }
        usort($files, function ($a, $b) {
            return strcmp(basename($a), basename($b));
        });

        return $files;
    }

    /**
     * The cases of every file, in run order.
     *
     * @return array[]
     * @throws \RuntimeException when there is no catalog file, a file is not a catalog or a case id repeats
     */
    public function cases()
    {
        $cases = [];
        $seen = [];
        foreach ($this->files() as $file) {
            $doc = json_decode((string) @file_get_contents($file), true);
            if (!is_array($doc) || !isset($doc['apis']) || !is_array($doc['apis'])) {
                throw new \RuntimeException("Invalid APIs file: {$file}");
            }
            foreach ($doc['apis'] as $case) {
                if (isset($case['id'])) {
                    if (isset($seen[$case['id']])) {
                        throw new \RuntimeException("Duplicate case id {$case['id']} in {$file} (also in {$seen[$case['id']]})");
                    }
                    $seen[$case['id']] = $file;
                }
                $cases[] = $case;
            }
        }

        return $cases;
    }
}
