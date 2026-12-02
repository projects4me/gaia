<?php

/**
 * The optional collab (doc) server. An empty URL switches notifications off.
 */
$config['collab'] = array(
    'url' => getenv('COLLAB_URL') ?: '',
    'secret' => getenv('COLLAB_SECRET') ?: '',
);

return $config;
