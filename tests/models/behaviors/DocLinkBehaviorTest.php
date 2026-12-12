<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

use Gaia\Libraries\Docs\DocLinkRules;
use Gaia\Libraries\Utils\AdvisoryLock;
use Gaia\MVC\Models\Behaviors\docLinkBehavior;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for docLinkBehavior over fake rules and a fake lock (Docs
 * D-018). The rules are covered by DocLinkRulesTest, the API by the
 * api-tester cases.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocLinkBehaviorTest extends TestCase
{
    /**
     * @var string[]
     */
    private $calls = [];

    /**
     * A passing link gets both project ids from the rules, over any sent
     * value, after the source doc's lock is taken.
     *
     * @return void
     */
    public function testCreateSetsProjectsFromDocs()
    {
        $model = DocLinkFakeModel::make([
            'sourceDocId' => 'a', 'targetDocId' => 'b', 'type' => 'references',
            'projectId' => 'sent', 'targetProjectId' => 'sent',
        ]);

        $this->assertTrue($this->notify('beforeValidationOnCreate', $model, null));
        $this->assertSame('p1', $model->projectId);
        $this->assertSame('p2', $model->targetProjectId);
        $this->assertSame(['lock doclinks:a', 'check a b references'], $this->calls);
    }

    /**
     * A broken rule cancels the save with its message on the rule's field.
     *
     * @return void
     */
    public function testCreateRefusesABrokenRule()
    {
        $model = DocLinkFakeModel::make(['sourceDocId' => 'a', 'targetDocId' => 'b', 'type' => 'relates']);

        $this->assertFalse($this->notify('beforeValidationOnCreate', $model, DocLinkRules::DUPLICATE));
        $this->assertSame([DocLinkRules::DUPLICATE], $model->texts);
        $this->assertSame(['targetDocId'], $model->messages);
        $this->assertNull($model->projectId);
    }

    /**
     * A missing value is left to required-field validation.
     *
     * @return void
     */
    public function testCreateWithoutDocsIsLeftToValidation()
    {
        $model = DocLinkFakeModel::make(['sourceDocId' => 'a', 'targetDocId' => null, 'type' => 'relates']);

        $this->assertTrue($this->notify('beforeValidationOnCreate', $model, null));
        $this->assertSame([], $this->calls);
    }

    /**
     * The type and the docs cannot change.
     *
     * @return void
     */
    public function testUpdateRefusesChangedTypeOrDocs()
    {
        $stored = ['sourceDocId' => 'a', 'targetDocId' => 'b', 'type' => 'references'];
        foreach (['type' => 'relates', 'sourceDocId' => 'c', 'targetDocId' => 'c'] as $field => $value) {
            $model = DocLinkFakeModel::make(array_merge($stored, [$field => $value]), $stored);

            $this->assertFalse($this->notify('beforeValidationOnUpdate', $model, null), $field);
            $this->assertSame([docLinkBehavior::IMMUTABLE], $model->texts);
            $this->assertSame([$field], $model->messages);
        }
    }

    /**
     * Other updates keep the stored project ids.
     *
     * @return void
     */
    public function testUpdateKeepsStoredProjects()
    {
        $stored = [
            'sourceDocId' => 'a', 'targetDocId' => 'b', 'type' => 'references',
            'projectId' => 'p1', 'targetProjectId' => 'p2',
        ];
        $model = DocLinkFakeModel::make(array_merge($stored, ['projectId' => 'x', 'targetProjectId' => 'y']), $stored);

        $this->assertTrue($this->notify('beforeValidationOnUpdate', $model, null));
        $this->assertSame('p1', $model->projectId);
        $this->assertSame('p2', $model->targetProjectId);
        $this->assertSame([], $this->calls);
    }

    /**
     * @param  string           $event
     * @param  DocLinkFakeModel $model
     * @param  string|null      $error What the rules answer
     * @return mixed
     */
    private function notify($event, $model, $error)
    {
        $calls = &$this->calls;
        $rules = new class ($error, $calls) extends DocLinkRules {
            private $error;

            private $calls;

            public function __construct($error, &$calls)
            {
                $this->error = $error;
                $this->calls = &$calls;
            }

            public function check($sourceDocId, $targetDocId, $type)
            {
                $this->calls[] = 'check ' . $sourceDocId . ' ' . $targetDocId . ' ' . $type;
                return $this->error === null
                    ? ['error' => null, 'field' => null, 'projectId' => 'p1', 'targetProjectId' => 'p2']
                    : ['error' => $this->error, 'field' => 'targetDocId', 'projectId' => null, 'targetProjectId' => null];
            }
        };
        $lock = new class ($calls) extends AdvisoryLock {
            private $calls;

            public function __construct(&$calls)
            {
                $this->calls = &$calls;
            }

            public function lock($name)
            {
                $this->calls[] = 'lock ' . $name;
            }
        };

        return (new docLinkBehavior([], $rules, $lock))->notify($event, $model);
    }
}

/**
 * The fake doc link model, keeping the message fields and texts.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocLinkFakeModel extends \Phalcon\Mvc\Model
{
    public $sourceDocId;

    public $targetDocId;

    public $type;

    public $projectId;

    public $targetProjectId;

    /**
     * @var string[]
     */
    public $messages = [];

    /**
     * @var string[]
     */
    public $texts = [];

    /**
     * @var array
     */
    private $fakeSnapshot = [];

    /**
     * A model without the ORM's constructor (no DI or metadata needed).
     *
     * @param  array $attributes
     * @param  array $snapshot
     * @return self
     */
    public static function make(array $attributes, array $snapshot = [])
    {
        $model = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        foreach ($attributes as $name => $value) {
            $model->$name = $value;
        }
        $model->fakeSnapshot = $snapshot;
        return $model;
    }

    /**
     * @param  string $attribute
     * @return mixed
     */
    public function readAttribute(string $attribute)
    {
        return $this->$attribute;
    }

    /**
     * @param  string $attribute
     * @param  mixed  $value
     * @return void
     */
    public function writeAttribute(string $attribute, $value): void
    {
        $this->$attribute = $value;
    }

    /**
     * @param  \Phalcon\Messages\MessageInterface $message
     * @return \Phalcon\Mvc\ModelInterface
     */
    public function appendMessage(\Phalcon\Messages\MessageInterface $message): \Phalcon\Mvc\ModelInterface
    {
        $this->messages[] = $message->getField();
        $this->texts[] = $message->getMessage();
        return $this;
    }

    /**
     * @return array
     */
    public function getSnapshotData(): array
    {
        return $this->fakeSnapshot;
    }
}
