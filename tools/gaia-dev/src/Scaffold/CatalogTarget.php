<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace GaiaDev\Scaffold;

use GaiaDev\Extractor\CatalogExtractor;

/**
 * Picks the file that new cases of an api-tester catalog go to, and builds that file's text with them added.
 *
 * A directory catalog (`apis/client/`, `apis/acl/`) takes new cases in a file per resource
 * (`apis/client/<resource>.json`, created when missing), so branches adding cases for
 * different resources touch different files. A single-file catalog (`apis/live.json`)
 * takes them at its end. Case ids stay unique across all the files of a catalog.
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package GaiaDev\Scaffold
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class CatalogTarget
{
    /**
     * @var string
     */
    private $root;

    /**
     * @var string
     */
    private $catalog;

    /**
     * @param string $root repository root
     * @param string $catalog catalog name, e.g. client or acl
     * @throws ScaffoldException when there is no such catalog
     */
    public function __construct(string $root, string $catalog)
    {
        $this->root = rtrim($root, '/\\');
        $this->catalog = $catalog;
        if (!preg_match('/^[a-z][a-z-]*$/', $catalog) || $this->catalogPath() === null) {
            throw new ScaffoldException("No catalog {$catalog} under " . CatalogExtractor::SOURCE_DIR);
        }
    }

    /**
     * @param string $resource the resource the cases are for
     * @return string repository relative path of the file new cases go to
     * @throws ScaffoldException on a resource name that is not a file name
     */
    public function file(string $resource): string
    {
        $base = CatalogExtractor::SOURCE_DIR . '/' . $this->catalog;
        if (!$this->isDirectory()) {
            return $base . '.json';
        }
        $name = strtolower($resource);
        if (!preg_match('/^[a-z][a-z0-9-]*$/', $name)) {
            throw new ScaffoldException("Cannot name a case file after resource '{$resource}'");
        }

        return $base . '/' . $name . '.json';
    }

    /**
     * @param array[] $cases
     * @return string repository relative path of the one file the cases' resource maps to
     * @throws ScaffoldException when the cases span resources (name one file with named() instead)
     */
    public function fileForCases(array $cases): string
    {
        $files = array_values(array_unique(array_map(function (array $case) {
            return $this->file($this->resource($case));
        }, $cases)));
        if (count($files) !== 1) {
            throw new ScaffoldException('The cases span several resources (' . implode(', ', $files) . '); pass --file=<name> or split the cases file');
        }

        return $files[0];
    }

    /**
     * @param string $name a file name without .json, as `--file` gives it
     * @return string repository relative path of that file in a directory catalog
     * @throws ScaffoldException when the catalog is a single file or the name is not [a-z][a-z0-9-]*
     */
    public function named(string $name): string
    {
        if (!$this->isDirectory()) {
            throw new ScaffoldException("--file only applies to a directory catalog; {$this->catalog} is a single file");
        }
        if (!preg_match('/^[a-z][a-z0-9-]*$/', $name)) {
            throw new ScaffoldException("--file={$name} is not a file name: use lower-case letters, digits and dashes, starting with a letter");
        }

        return CatalogExtractor::SOURCE_DIR . '/' . $this->catalog . '/' . $name . '.json';
    }

    /**
     * @return bool whether the catalog is a directory of files
     */
    public function isDirectory(): bool
    {
        return is_dir($this->root . '/' . CatalogExtractor::SOURCE_DIR . '/' . $this->catalog);
    }

    /**
     * @param string $relative a path from file()
     * @param array[] $cases
     * @return string the file text with the cases added
     * @throws ScaffoldException on an id the catalog already has, or a layout the appender does not know
     */
    public function add(string $relative, array $cases): string
    {
        $dupes = array_values(array_intersect(array_column($cases, 'id'), $this->ids()));
        if ($dupes) {
            throw new ScaffoldException("case ids already exist in the {$this->catalog} catalog: " . implode(', ', $dupes));
        }
        $appender = new CatalogAppender();
        $path = $this->root . '/' . $relative;
        if (!is_file($path)) {
            return $appender->create($this->catalog, $cases);
        }

        return $appender->append($this->catalog, file_get_contents($path), $cases);
    }

    /**
     * @return string[] the case ids of every file of the catalog
     */
    public function ids(): array
    {
        $ids = [];
        foreach (CatalogExtractor::files($this->catalogPath()) as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            foreach (isset($data['apis']) && is_array($data['apis']) ? $data['apis'] : [] as $case) {
                if (isset($case['id'])) {
                    $ids[] = $case['id'];
                }
            }
        }

        return $ids;
    }

    /**
     * @param array $case
     * @return string the case's resource field, or else the first path segment after the API version
     */
    private function resource(array $case): string
    {
        if (!empty($case['resource'])) {
            return (string) $case['resource'];
        }
        $segments = explode('/', trim((string) preg_replace('#^/?api/v\d+#', '', (string) ($case['path'] ?? '')), '/'));

        return $segments[0];
    }

    /**
     * @return string|null the catalog's directory or file
     */
    private function catalogPath()
    {
        $base = $this->root . '/' . CatalogExtractor::SOURCE_DIR . '/' . $this->catalog;
        if (is_dir($base)) {
            return $base;
        }

        return is_file($base . '.json') ? $base . '.json' : null;
    }
}
