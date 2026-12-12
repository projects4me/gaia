<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Docs;

/**
 * The rules a new doc link must meet (Docs D-018): a known type, two
 * different docs that both exist, and no live link with the same source,
 * target and type. Docs in different projects may be linked.
 *
 * @author Hammad Hassan <gollomer@gmail.com>
 * @package Foundation
 * @category Library
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class DocLinkRules
{
    const REFERENCES = 'references';
    const RELATES = 'relates';

    const TYPES = [self::REFERENCES, self::RELATES];

    const UNKNOWN_TYPE = 'The link type must be references or relates.';
    const SELF_LINK = 'A doc cannot be linked to itself.';
    const DOC_MISSING = 'Both linked docs must exist.';
    const DUPLICATE = 'These docs are already linked this way.';

    /**
     * @var DocLinks
     */
    private $links;

    /**
     * @param DocLinks $links
     */
    public function __construct(DocLinks $links)
    {
        $this->links = $links;
    }

    /**
     * The projects of the two docs, or the first rule the link breaks.
     *
     * @param  string $sourceDocId
     * @param  string $targetDocId
     * @param  string $type
     * @return array{error: string|null, field: string|null, projectId: string|null, targetProjectId: string|null}
     */
    public function check($sourceDocId, $targetDocId, $type)
    {
        if (!in_array((string) $type, self::TYPES, true)) {
            return self::refuse(self::UNKNOWN_TYPE, 'type');
        }
        if ((string) $sourceDocId === (string) $targetDocId) {
            return self::refuse(self::SELF_LINK, 'targetDocId');
        }

        $projectId = $this->links->projectOf($sourceDocId);
        $targetProjectId = $this->links->projectOf($targetDocId);
        if ($projectId === null || $targetProjectId === null) {
            return self::refuse(self::DOC_MISSING, $projectId === null ? 'sourceDocId' : 'targetDocId');
        }

        if ($this->links->exists($sourceDocId, $targetDocId, $type)) {
            return self::refuse(self::DUPLICATE, 'targetDocId');
        }

        return [
            'error' => null,
            'field' => null,
            'projectId' => $projectId,
            'targetProjectId' => $targetProjectId,
        ];
    }

    /**
     * @param  string $error
     * @param  string $field
     * @return array
     */
    private static function refuse($error, $field)
    {
        return ['error' => $error, 'field' => $field, 'projectId' => null, 'targetProjectId' => null];
    }
}
