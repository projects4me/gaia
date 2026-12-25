<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Api\Controllers\Components;

use Gaia\MVC\REST\Controllers\Components\LoadConfirmationComponent;
use Phalcon\Events\Event;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for LoadConfirmationComponent: `confirmLoad: true` in the body (JSON:API attributes, a flat body, or the
 * collection resource with the model's id) reaches the model; anything else is no confirmation.
 *
 * @author   Agent Odysseus <agent.odysseus@projects4.me>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class LoadConfirmationComponentTest extends TestCase
{
    /**
     * @dataProvider bodies
     */
    public function testTheConfirmationIsReadFromTheBody(string $hook, string $body, bool $expected)
    {
        $model = new \stdClass();
        $model->id = 'wf-1';

        (new LoadConfirmationComponent())->{$hook}(new Event('rest:' . $hook, $this), $this->controller($body), $model);

        $this->assertSame($expected, $model->confirmLoad);
    }

    public static function bodies()
    {
        return [
            'attributes' => ['beforeCreate', '{"data":{"attributes":{"workflowId":"wf-1","confirmLoad":true}}}', true],
            'flat' => ['beforeUpdate', '{"id":"wf-1","status":"Active","confirmLoad":true}', true],
            'not sent' => ['beforeCreate', '{"data":{"attributes":{"workflowId":"wf-1"}}}', false],
            'not a boolean' => ['beforeUpdate', '{"data":{"attributes":{"status":"Active","confirmLoad":"true"}}}', false],
            'collection, this resource' => ['beforeUpdate', '{"collection":[{"id":"wf-2"},{"id":"wf-1","confirmLoad":true}]}', true],
            'collection, another resource' => ['beforeUpdate', '{"collection":[{"id":"wf-2","confirmLoad":true},{"id":"wf-1"}]}', false],
            'no body' => ['beforeUpdate', '', false],
        ];
    }

    /**
     * @param  string $body The raw JSON body
     * @return object
     */
    private function controller(string $body)
    {
        $controller = new \stdClass();
        $controller->request = new class ($body) {
            private $body;

            public function __construct(string $body)
            {
                $this->body = $body;
            }

            public function getJsonRawBody()
            {
                return json_decode($this->body);
            }
        };

        return $controller;
    }
}
