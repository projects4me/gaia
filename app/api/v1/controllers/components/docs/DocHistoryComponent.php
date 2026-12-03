<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\MVC\REST\Controllers\Components\Docs;

use Gaia\Libraries\Docs\DocversionStore;
use Phalcon\Events\Event;

/**
 * Removes a doc's version history once the doc delete went through. The
 * event fires only after a successful delete, so a refused delete (ACL,
 * validation, locked doc) removes nothing. The history is hard-deleted, like
 * retention thinning (Docs D-010).
 *
 * @class   DocHistoryComponent
 * @package Gaia\MVC\REST\Controllers\Components\Docs
 */
class DocHistoryComponent
{
    /**
     * @var  DocversionStore
     * @type DocversionStore
     */
    protected $store;

    /**
     * @param  DocversionStore|null $store Data source of the doc history.
     * @method __construct
     * @return void
     */
    public function __construct($store = null)
    {
        $this->store = $store ?: new DocversionStore();
    }

    /**
     * Hard-deletes the doc's versions and states.
     *
     * @param  Event $event      The event object.
     * @param  mixed $controller The controller that fired the event.
     * @param  mixed $model      The deleted doc.
     * @method afterDelete
     * @return void
     */
    public function afterDelete(Event $event, $controller, $model)
    {
        if (!isset($model->id) || $model->id === '') {
            return;
        }

        // A failed cleanup must not fail the delete that already went through.
        try {
            $this->store->deleteAllForDoc((string) $model->id);
        } catch (\Throwable $e) {
            error_log('Doc history cleanup failed for doc ' . $model->id . ': ' . $e->getMessage());
        }
    }
}
