<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Utils;

use Gaia\Core\MVC\Models\Query;
use Gaia\Libraries\Meta\Manager;
use Gaia\Libraries\Search\SearchableRegistry;
use Gaia\Libraries\Search\SearchBlock;
use Gaia\MVC\Models\Behaviors\auditBehavior;
use Phalcon\Mvc\Model\MetaData;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the search block of model metadata: its validation, the system columns and indexes it adds, and
 * the registry that looks blocks up by type and by model.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Tests
 * @category Tests
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SearchBlockTest extends TestCase
{
    const MODEL = 'Agaia4655Widget';
    const PLAIN_MODEL = 'Agaia4655Plain';
    const TWIN_MODEL = 'Agaia4655Twin';

    /**
     * Columns a block with semantic fields adds.
     *
     * @var array
     */
    const SEARCH_COLUMNS = [
        'searchVector',
        'searchSemanticText',
        'searchDesiredHash',
        'searchEmbedding',
        'searchActualHash',
        'searchEmbeddedAt',
    ];

    /**
     * @var \Phalcon\Di\FactoryDefault
     */
    private $di;

    protected function setUp(): void
    {
        if (!class_exists(\Phalcon\Di\FactoryDefault::class)) {
            $this->markTestSkipped('Phalcon is not available in this PHP runtime');
        }

        $this->di = new \Phalcon\Di\FactoryDefault();
        $this->di->set('fileHandler', new class {
            public function readFile($path)
            {
                $model = basename($path, '.php');
                $metadata = SearchBlockTest::metadata();
                if ($model === SearchBlockTest::PLAIN_MODEL) {
                    unset($metadata['search']);
                }

                return [$model => $metadata];
            }
        });
        $this->di->setShared('metaManager', new Manager($this->di));
    }

    /**
     * The fixture model's metadata, with a search block.
     *
     * @return array
     */
    public static function metadata()
    {
        return [
            'tableName' => 'agaia4655widgets',
            'fields' => [
                'id' => ['name' => 'id', 'type' => 'char', 'length' => 36, 'null' => false],
                'subject' => ['name' => 'subject', 'type' => 'varchar', 'length' => 255, 'null' => true],
                'description' => ['name' => 'description', 'type' => 'text', 'null' => true],
                'number' => ['name' => 'number', 'type' => 'int', 'null' => true],
                'internal' => ['name' => 'internal', 'type' => 'text', 'null' => true, 'system' => true],
            ],
            'indexes' => ['id' => 'primary', 'number' => 'unique'],
            'search' => [
                'type' => 'widget',
                'fts' => ['subject' => 'A', 'description' => 'B'],
                'fuzzy' => ['subject'],
                'semantic' => ['subject', 'description'],
                'exact' => ['number'],
                'display' => ['title' => 'subject', 'snippet' => 'description'],
            ],
        ];
    }

    public function testMetadataWithoutASearchBlockIsUnchanged()
    {
        $metadata = self::metadata();
        unset($metadata['search']);

        $this->assertSame($metadata, SearchBlock::apply(self::MODEL, $metadata));
    }

    public function testTheBlockAddsSystemColumnsAndTheirIndexes()
    {
        $metadata = SearchBlock::apply(self::MODEL, self::metadata());

        $this->assertSame(
            array_merge(['id', 'subject', 'description', 'number', 'internal'], self::SEARCH_COLUMNS),
            array_keys($metadata['fields'])
        );
        foreach (self::SEARCH_COLUMNS as $column) {
            $this->assertTrue($metadata['fields'][$column]['system'], "{$column} is a system field");
            $this->assertTrue($metadata['fields'][$column]['null'], "{$column} is nullable");
            $this->assertSame($column, $metadata['fields'][$column]['name']);
        }
        $this->assertSame(
            ['type' => 'tsvector', 'generated' => ['sources' => ['subject' => 'A', 'description' => 'B']]],
            array_intersect_key($metadata['fields']['searchVector'], ['type' => 1, 'generated' => 1])
        );
        $this->assertSame('text', $metadata['fields']['searchSemanticText']['type']);
        $this->assertSame(['varchar', '64'], [
            $metadata['fields']['searchDesiredHash']['type'],
            $metadata['fields']['searchDesiredHash']['length'],
        ]);
        $this->assertSame(['vector', 768], [
            $metadata['fields']['searchEmbedding']['type'],
            $metadata['fields']['searchEmbedding']['dimensions'],
        ]);
        $this->assertSame('64', $metadata['fields']['searchActualHash']['length']);
        $this->assertSame('datetime', $metadata['fields']['searchEmbeddedAt']['type']);
        $this->assertSame(
            [
                'id' => 'primary',
                'number' => 'unique',
                'searchVector' => 'gin',
                'searchEmbedding' => 'hnsw_cosine',
                'subject' => 'gin_trgm',
            ],
            $metadata['indexes']
        );
        $this->assertSame(['searchIndexBehavior'], $metadata['behaviors']);
    }

    public function testTheSemanticBehaviorIsAddedOnceAfterTheModelsOwn()
    {
        $metadata = self::metadata();
        $metadata['behaviors'] = ['auditBehavior', 'searchIndexBehavior'];
        $this->assertSame($metadata['behaviors'], SearchBlock::apply(self::MODEL, $metadata)['behaviors']);

        $metadata['behaviors'] = ['auditBehavior'];
        $this->assertSame(
            ['auditBehavior', 'searchIndexBehavior'],
            SearchBlock::apply(self::MODEL, $metadata)['behaviors']
        );
    }

    public function testSemanticFieldsOpenTheModelToTheAresService()
    {
        $metadata = self::metadata();
        $metadata['acl'] = ['groups' => ['Project']];

        $acl = SearchBlock::apply(self::MODEL, $metadata)['acl'];

        $this->assertSame(['Project'], $acl['groups']);
        $this->assertSame([
            'actions' => ['get', 'update'],
            'kinds' => ['ares'],
            'filter' => 'CAST(' . self::MODEL . '.deleted AS INTEGER) = 0',
            'fields' => ['searchEmbedding', 'searchActualHash'],
            'systemFields' => ['searchSemanticText', 'searchDesiredHash', 'searchActualHash', 'searchEmbeddedAt'],
            'ignoreGroups' => true,
        ], $acl['service']);
    }

    public function testASemanticModelKeepsItsOwnRulesForOtherKinds()
    {
        $runtime = ['actions' => ['get'], 'kinds' => ['runtime']];
        $hermes = ['actions' => ['get'], 'kinds' => ['hermes']];

        $metadata = self::metadata();
        $metadata['acl'] = ['service' => $runtime];
        $rules = SearchBlock::apply(self::MODEL, $metadata)['acl']['service'];
        $this->assertCount(2, $rules);
        $this->assertSame($runtime, $rules[0]);
        $this->assertSame(['ares'], $rules[1]['kinds']);

        $metadata['acl'] = ['service' => [$runtime, $hermes]];
        $rules = SearchBlock::apply(self::MODEL, $metadata)['acl']['service'];
        $this->assertCount(3, $rules);
        $this->assertSame([$runtime, $hermes], array_slice($rules, 0, 2));
        $this->assertSame(['ares'], $rules[2]['kinds']);
    }

    public function testASemanticModelCannotDeclareItsOwnServiceAccess()
    {
        $metadata = self::metadata();
        $metadata['acl'] = ['service' => [
            ['actions' => ['get'], 'kinds' => ['runtime']],
            ['actions' => ['get'], 'kinds' => ['ares']],
        ]];

        $this->expectException(\Gaia\Exception\Exception::class);
        $this->expectExceptionMessage('Search block of model ' . self::MODEL
            . ' has semantic fields, which open acl.service to the ares service; the model cannot declare its own rule for that kind.');

        SearchBlock::apply(self::MODEL, $metadata);
    }

    public function testASemanticModelWithAMalformedServiceFailsInsteadOfBeingOverwritten()
    {
        $metadata = self::metadata();
        $metadata['acl'] = ['service' => 'runtime'];

        $this->expectException(\Gaia\Exception\Exception::class);
        $this->expectExceptionMessage('Model ' . self::MODEL . ' has an invalid acl.service');

        SearchBlock::apply(self::MODEL, $metadata);
    }

    public function testWithoutSemanticFieldsOnlyTheTsvectorIsAdded()
    {
        $metadata = self::metadata();
        unset($metadata['search']['semantic'], $metadata['search']['fuzzy']);

        $metadata = SearchBlock::apply(self::MODEL, $metadata);

        $this->assertSame(
            ['id', 'subject', 'description', 'number', 'internal', 'searchVector'],
            array_keys($metadata['fields'])
        );
        $this->assertSame(['id' => 'primary', 'number' => 'unique', 'searchVector' => 'gin'], $metadata['indexes']);
        $this->assertSame([], $metadata['search']['semantic']);
        $this->assertSame([], $metadata['search']['fuzzy']);
        $this->assertSame(['number'], $metadata['search']['exact']);
        $this->assertArrayNotHasKey('behaviors', $metadata);
        $this->assertArrayNotHasKey('acl', $metadata);
    }

    public function testTheBlockIsNormalized()
    {
        $metadata = self::metadata();
        unset($metadata['search']['display']['snippet'], $metadata['search']['exact']);

        $block = SearchBlock::apply(self::MODEL, $metadata)['search'];

        $this->assertSame([
            'type' => 'widget',
            'fts' => ['subject' => 'A', 'description' => 'B'],
            'fuzzy' => ['subject'],
            'semantic' => ['subject', 'description'],
            'exact' => [],
            'referencePrefix' => null,
            'display' => ['title' => 'subject', 'snippet' => null],
        ], $block);
    }

    public function testAReferencePrefixIsATextFieldBeforeAnIntegerExactField()
    {
        $metadata = self::metadata();
        $metadata['search']['referencePrefix'] = 'subject';

        $block = SearchBlock::apply(self::MODEL, $metadata)['search'];

        $this->assertSame('subject', $block['referencePrefix']);
    }

    public function testANullSnippetIsAccepted()
    {
        $metadata = self::metadata();
        $metadata['search']['display']['snippet'] = null;

        $block = SearchBlock::apply(self::MODEL, $metadata)['search'];

        $this->assertSame(['title' => 'subject', 'snippet' => null], $block['display']);
    }

    /**
     * @dataProvider invalidBlocks
     */
    public function testAnInvalidBlockFailsWithAClearMessage(callable $break, $message)
    {
        $metadata = self::metadata();
        $break($metadata);

        $this->expectException(\Gaia\Exception\Exception::class);
        $this->expectExceptionMessage('Search block of model ' . self::MODEL . ' ' . $message);

        SearchBlock::apply(self::MODEL, $metadata);
    }

    public static function invalidBlocks()
    {
        return [
            'not an array' => [function (&$m) {
                $m['search'] = 'widget';
            }, 'needs an array'],
            'unknown key' => [function (&$m) {
                $m['search']['boost'] = 2;
            }, "has unknown key 'boost'"],
            'missing type' => [function (&$m) {
                unset($m['search']['type']);
            }, "needs a 'type'"],
            'upper case type' => [function (&$m) {
                $m['search']['type'] = 'Widget';
            }, "needs a 'type'"],
            'missing fts' => [function (&$m) {
                unset($m['search']['fts']);
            }, "needs 'fts' => [field => weight]"],
            'fts as a list' => [function (&$m) {
                $m['search']['fts'] = ['subject'];
            }, "needs 'fts' => [field => weight]"],
            'fts unknown field' => [function (&$m) {
                $m['search']['fts']['title'] = 'A';
            }, "names unknown field 'title' in fts"],
            'fts bad weight' => [function (&$m) {
                $m['search']['fts']['subject'] = 'E';
            }, "gives fts field 'subject' weight 'E'; use A, B, C or D"],
            'fts lower case weight' => [function (&$m) {
                $m['search']['fts']['subject'] = 'a';
            }, "gives fts field 'subject' weight 'a'"],
            'fts non-text field' => [function (&$m) {
                $m['search']['fts']['number'] = 'C';
            }, "names 'number' of type 'int' in fts; use a field of type varchar, char, text"],
            'fts system field' => [function (&$m) {
                $m['search']['fts']['internal'] = 'C';
            }, "names system field 'internal' in fts"],
            'fuzzy char field' => [function (&$m) {
                $m['search']['fuzzy'] = ['id'];
            }, "names 'id' of type 'char' in fuzzy; use a field of type varchar, text"],
            'a view' => [function (&$m) {
                $m['isView'] = true;
            }, 'is a view, which cannot hold the search columns and indexes'],
            'an index keyed searchVector' => [function (&$m) {
                $m['indexes']['searchVector'] = ['unique' => ['subject', 'number']];
            }, "declares index 'searchVector', which its search block adds"],
            'an index keyed searchEmbedding' => [function (&$m) {
                $m['indexes']['searchEmbedding'] = 'index';
            }, "declares index 'searchEmbedding', which its search block adds"],
            'fuzzy unknown field' => [function (&$m) {
                $m['search']['fuzzy'] = ['title'];
            }, "names unknown field 'title' in fuzzy"],
            'fuzzy non-text field' => [function (&$m) {
                $m['search']['fuzzy'] = ['number'];
            }, "names 'number' of type 'int' in fuzzy"],
            'fuzzy not a list' => [function (&$m) {
                $m['search']['fuzzy'] = 'subject';
            }, "needs 'fuzzy' as a list of fields"],
            'fuzzy on an indexed field' => [function (&$m) {
                $m['search']['fuzzy'] = ['number'];
                $m['fields']['number']['type'] = 'varchar';
            }, "fuzzy field 'number' already has a 'unique' index"],
            'semantic keyed' => [function (&$m) {
                $m['search']['semantic'] = ['subject' => 1];
            }, "needs 'semantic' as a list of fields"],
            'semantic unknown field' => [function (&$m) {
                $m['search']['semantic'][] = 'body';
            }, "names unknown field 'body' in semantic"],
            'semantic twice' => [function (&$m) {
                $m['search']['semantic'][] = 'subject';
            }, "lists a field twice in 'semantic'"],
            'exact mixed-type entries' => [function (&$m) {
                $m['search']['exact'] = ['0', 0];
            }, "names unknown field '0' in exact"],
            'exact unknown field' => [function (&$m) {
                $m['search']['exact'] = ['code'];
            }, "names unknown field 'code' in exact"],
            'reference prefix unknown field' => [function (&$m) {
                $m['search']['referencePrefix'] = 'code';
            }, "names unknown field 'code' in referencePrefix"],
            'reference prefix not text' => [function (&$m) {
                $m['search']['referencePrefix'] = 'number';
            }, "names 'number' of type 'int' in referencePrefix"],
            'reference prefix not a field name' => [function (&$m) {
                $m['search']['referencePrefix'] = ['subject'];
            }, "names unknown field 'array' in referencePrefix"],
            'reference prefix without an integer exact field' => [function (&$m) {
                $m['search']['referencePrefix'] = 'subject';
                $m['search']['exact'] = ['description'];
            }, "has a referencePrefix but no integer field in 'exact'"],
            'missing display' => [function (&$m) {
                unset($m['search']['display']);
            }, "needs 'display' => ['title' => field"],
            'display without title' => [function (&$m) {
                unset($m['search']['display']['title']);
            }, "needs 'display' => ['title' => field"],
            'display unknown key' => [function (&$m) {
                $m['search']['display']['icon'] = 'subject';
            }, "has unknown display key 'icon'"],
            'display unknown field' => [function (&$m) {
                $m['search']['display']['snippet'] = 'body';
            }, "names unknown field 'body' in display snippet"],
            'display snippet not text' => [function (&$m) {
                $m['search']['display']['snippet'] = 'number';
            }, "names 'number' of type 'int' in display snippet"],
            'declared search column' => [function (&$m) {
                $m['fields']['searchVector'] = ['name' => 'searchVector', 'type' => 'text', 'null' => true];
            }, "declares field 'searchVector', which its search block adds"],
        ];
    }

    public function testTheMetaManagerSeesTheSearchColumnsAsSystemFields()
    {
        $manager = $this->di->get('metaManager');
        $meta = $manager->getModelMeta(self::MODEL);

        $this->assertSame(
            array_merge(['internal'], self::SEARCH_COLUMNS),
            $manager->getSystemFields(self::MODEL)
        );
        foreach (self::SEARCH_COLUMNS as $column) {
            $this->assertContains($column, $meta[MetaData::MODELS_ATTRIBUTES]);
        }
        $this->assertSame('widget', $meta['search']['type']);
        $this->assertSame(['searchIndexBehavior'], $meta['behaviors']);
        // A record INSERT or UPDATE never writes the generated tsvector, nor the embedding, which only the indexer
        // writes: a save must not put back a stale copy.
        $skipped = [
            'searchVector' => true,
            'searchEmbedding' => true,
            'searchActualHash' => true,
            'searchEmbeddedAt' => true,
        ];
        $this->assertSame($skipped, $meta[MetaData::MODELS_AUTOMATIC_DEFAULT_INSERT]);
        $this->assertSame($skipped, $meta[MetaData::MODELS_AUTOMATIC_DEFAULT_UPDATE]);
    }

    public function testAModelWithoutABlockHasNoSearchEntry()
    {
        $meta = $this->di->get('metaManager')->getModelMeta(self::PLAIN_MODEL);

        $this->assertNull($meta['search']);
        $this->assertSame([], $meta[MetaData::MODELS_AUTOMATIC_DEFAULT_INSERT]);
    }

    public function testTheDefaultSelectLeavesTheSearchColumnsOut()
    {
        $query = new Query($this->di, self::MODEL, null);

        $this->assertSame(
            [self::MODEL . '.id', self::MODEL . '.subject', self::MODEL . '.description', self::MODEL . '.number'],
            $query->getModelFields()
        );
    }

    public function testAChangeToSearchColumnsOnlyIsNotAudited()
    {
        $model = new Agaia4655Widget($this->di, self::SEARCH_COLUMNS);

        $method = new \ReflectionMethod(auditBehavior::class, 'beforeUpdate');
        $method->invokeArgs(new auditBehavior(), [&$model]);

        $this->assertNull($model->isChanged);
        $this->assertNull($model->audit);
    }

    public function testTheRegistryFindsABlockByTypeAndByModel()
    {
        $registry = new SearchableRegistry($this->di->get('metaManager'), [self::PLAIN_MODEL, self::MODEL]);

        $this->assertSame(['widget'], $registry->types());
        $this->assertSame(self::MODEL, $registry->forType('widget')['model']);
        $this->assertSame(['subject', 'description'], $registry->forType('widget')['semantic']);
        $this->assertSame($registry->forType('widget'), $registry->forModel(self::MODEL));
        $this->assertNull($registry->forType('issue'));
        $this->assertNull($registry->forModel(self::PLAIN_MODEL));
    }

    public function testTheRegistryRejectsATypeUsedByTwoModels()
    {
        $registry = new SearchableRegistry($this->di->get('metaManager'), [self::MODEL, self::TWIN_MODEL]);

        $this->expectException(\Gaia\Exception\Exception::class);
        $this->expectExceptionMessage(
            "Search type 'widget' is used by models " . self::MODEL . ' and ' . self::TWIN_MODEL . '; it must be unique.'
        );

        $registry->types();
    }
}

/**
 * Fixture model for auditBehavior: the given fields changed from 'Old' to 'New'.
 */
class Agaia4655Widget
{
    public $isChanged;
    public $audit;
    public $searchVector = 'New';
    public $searchSemanticText = 'New';
    public $searchDesiredHash = 'New';
    public $searchEmbedding = 'New';
    public $searchActualHash = 'New';
    public $searchEmbeddedAt = 'New';
    private $di;
    private $changedFields;

    public function __construct($di, array $changedFields)
    {
        $this->di = $di;
        $this->changedFields = $changedFields;
    }

    public function getDI()
    {
        return $this->di;
    }

    public function getChangedFields()
    {
        return $this->changedFields;
    }

    public function getSnapshotData()
    {
        return array_fill_keys(SearchBlockTest::SEARCH_COLUMNS, 'Old');
    }
}
