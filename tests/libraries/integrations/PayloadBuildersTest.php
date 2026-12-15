<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Libraries\Integrations;

use Gaia\Libraries\Integrations\IssuePayloadBuilder;
use Gaia\Libraries\Integrations\MilestonePayloadBuilder;
use Gaia\Libraries\Integrations\PayloadBuilder;
use Gaia\Libraries\Integrations\PayloadBuilders;
use Gaia\Libraries\Workflows\ModelFieldTypes;
use PHPUnit\Framework\TestCase;

/**
 * The integration payload builders (Integrations D-002): pinned field lists,
 * no secure field, and payloads that ignore columns not on the allowlist.
 *
 * @author  Hammad Hassan <gollomer@gmail.com>
 * @package Gaia\Tests\Libraries\Integrations
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class PayloadBuildersTest extends TestCase
{
    /**
     * Pins the milestone payload: a field is only ever added (with a new schemaVersion), never removed.
     *
     * @return void
     */
    public function testTheMilestonePayloadFieldsArePinned()
    {
        $builder = new MilestonePayloadBuilder();

        $this->assertSame(1, $builder->schemaVersion());
        $this->assertSame(
            ['id', 'name', 'description', 'status', 'milestoneType', 'startDate', 'endDate', 'projectId',
                'dateCreated', 'dateModified'],
            $builder->fields()
        );
        $this->assertSame([], $builder->retiredFields());
    }

    /**
     * Pins the issue payload: a field is only ever added (with a new schemaVersion), never removed.
     *
     * @return void
     */
    public function testTheIssuePayloadFieldsArePinned()
    {
        $builder = new IssuePayloadBuilder();

        $this->assertSame(1, $builder->schemaVersion());
        $this->assertSame(
            ['id', 'issueNumber', 'subject', 'description', 'status', 'priority', 'typeId', 'projectId',
                'milestoneId', 'parentId', 'assignee', 'owner', 'reportedUser', 'startDate', 'endDate',
                'dateCreated', 'dateModified'],
            $builder->fields()
        );
        $this->assertSame([], $builder->retiredFields());
    }

    /**
     * No builder allowlists a field its model marks secure, and every allowlisted field is a column of the model.
     *
     * @return void
     */
    public function testNoAllowlistHasASecureOrUnknownField()
    {
        $types = new ModelFieldTypes();
        $builders = (new PayloadBuilders())->all();
        $this->assertNotEmpty($builders);
        foreach ($builders as $builder) {
            $model = $builder->resourceType();
            $this->assertSame(
                [],
                array_values(array_intersect($builder->fields(), $types->secure($model))),
                "{$model}'s payload allowlists a secure field"
            );
            $columns = array_keys($this->metadataFields($model));
            $this->assertSame(
                [],
                array_values(array_diff($builder->fields(), $columns)),
                "{$model}'s payload allowlists a field the model does not have; retire it instead"
            );
            $this->assertSame([], array_values(array_intersect($builder->fields(), $builder->retiredFields())));
        }
    }

    /**
     * Acceptance: the payload is the allowlisted fields plus schemaVersion; a new column does not change it.
     *
     * @return void
     */
    public function testANewColumnDoesNotChangeThePayload()
    {
        $builder = new MilestonePayloadBuilder();
        $record = ['id' => 'm-1', 'name' => 'v1', 'status' => 'completed', 'projectId' => 'p-1', 'deleted' => 0];

        $payload = $builder->build($record);
        $withColumn = $builder->build($record + ['newColumn' => 'secret plan']);

        $this->assertSame($payload, $withColumn);
        $this->assertSame(
            array_merge([PayloadBuilder::SCHEMA_VERSION_KEY], MilestonePayloadBuilder::FIELDS),
            array_keys($payload)
        );
        $this->assertSame(1, $payload['schemaVersion']);
        $this->assertSame('completed', $payload['status']);
        $this->assertNull($payload['description'], 'an allowlisted field the record lacks is null');
    }

    /**
     * A retired field is still sent, as null; changes of fields off the allowlist are dropped.
     *
     * @return void
     */
    public function testARetiredFieldIsNullAndChangesAreAllowlisted()
    {
        $builder = new class extends PayloadBuilder {
            public function resourceType(): string
            {
                return 'Milestone';
            }

            public function schemaVersion(): int
            {
                return 2;
            }

            public function fields(): array
            {
                return ['id', 'status'];
            }

            public function retiredFields(): array
            {
                return ['oldName'];
            }
        };

        $this->assertSame(
            ['schemaVersion' => 2, 'id' => 'm-1', 'status' => 'open', 'oldName' => null],
            $builder->build(['id' => 'm-1', 'status' => 'open', 'oldName' => 'still stored'])
        );
        $this->assertSame(
            ['status' => ['before' => 'open', 'after' => 'completed']],
            $builder->changes([
                'status' => ['before' => 'open', 'after' => 'completed'],
                'newColumn' => ['before' => null, 'after' => 'x'],
            ])
        );
    }

    /**
     * The three events of this phase have builders, for their own model only.
     *
     * @return void
     */
    public function testBuildersAreFoundByEventAndModel()
    {
        $builders = new PayloadBuilders();

        $this->assertInstanceOf(MilestonePayloadBuilder::class, $builders->forEvent('milestone.completed', 'Milestone'));
        $this->assertInstanceOf(IssuePayloadBuilder::class, $builders->forEvent('issue.created', 'Issue'));
        $this->assertInstanceOf(IssuePayloadBuilder::class, $builders->forEvent('issue.modified', 'Issue'));
        $this->assertNull($builders->forEvent('issue.created', 'Milestone'));
        $this->assertNull($builders->forEvent('comment.added', 'Comment'));
    }

    /**
     * @param  string $model
     * @return array
     */
    private function metadataFields(string $model): array
    {
        $models = [];
        $loaded = include APP_PATH . '/app/metadata/model/' . $model . '.php';
        $metadata = is_array($loaded) ? $loaded : $models;

        return $metadata[$model]['fields'] ?? [];
    }
}
