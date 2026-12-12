<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Docs;

use Gaia\MVC\Models\Doc;
use Gaia\MVC\Models\Doclink;

/**
 * Reads the stored docs and doc links that the doc link rules and the doc
 * delete cascade need (Docs D-018). Deleted rows are never returned.
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Library
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocLinks
{
    /**
     * The project of a doc that exists and is not deleted.
     *
     * @param  string $docId
     * @return string|null Null when the doc is missing or deleted
     */
    public function projectOf($docId)
    {
        $doc = Doc::findFirst([
            'conditions' => 'id = :id: AND deleted = false',
            'bind' => ['id' => (string) $docId],
            'columns' => 'projectId',
        ]);
        if (!$doc || (string) $doc->projectId === '') {
            return null;
        }

        return (string) $doc->projectId;
    }

    /**
     * Whether a live link with this source, target and type exists.
     *
     * @param  string $sourceDocId
     * @param  string $targetDocId
     * @param  string $type
     * @return bool
     */
    public function exists($sourceDocId, $targetDocId, $type)
    {
        return Doclink::count([
            'conditions' => 'sourceDocId = :source: AND targetDocId = :target: AND type = :type: AND deleted = false',
            'bind' => [
                'source' => (string) $sourceDocId,
                'target' => (string) $targetDocId,
                'type' => (string) $type,
            ],
        ]) > 0;
    }

    /**
     * The live links from or to a doc.
     *
     * @param  string $docId
     * @return \Phalcon\Mvc\Model\ResultsetInterface
     */
    public function of($docId)
    {
        return Doclink::find([
            'conditions' => '(sourceDocId = :id: OR targetDocId = :id:) AND deleted = false',
            'bind' => ['id' => (string) $docId],
        ]);
    }
}
