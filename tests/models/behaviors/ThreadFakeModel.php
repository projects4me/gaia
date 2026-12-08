<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Tests\Models\Behaviors;

/**
 * A model stand-in for the thread behaviour tests: attributes, a snapshot
 * and the messages appended.
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  Gaia\Tests
 * @category Tests
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class ThreadFakeModel extends \Phalcon\Mvc\Model
{
    public $roomType;

    public $subject;

    public $projectId;

    public $createdUser;

    public $directUserId;

    public $directKey;

    public $conversationRoomId;

    public $userId;

    public $messages = [];

    public $texts = [];

    private $fakeSnapshot = [];

    public static function make(array $attributes, array $snapshot = [])
    {
        $model = (new \ReflectionClass(self::class))->newInstanceWithoutConstructor();
        foreach ($attributes as $name => $value) {
            $model->$name = $value;
        }
        $model->fakeSnapshot = $snapshot;
        return $model;
    }

    public function readAttribute(string $attribute)
    {
        return $this->$attribute;
    }

    public function writeAttribute(string $attribute, $value): void
    {
        $this->$attribute = $value;
    }

    public function appendMessage(\Phalcon\Messages\MessageInterface $message): \Phalcon\Mvc\ModelInterface
    {
        $this->messages[] = $message->getField();
        $this->texts[] = $message->getMessage();
        return $this;
    }

    public function getSnapshotData(): array
    {
        return $this->fakeSnapshot;
    }
}
