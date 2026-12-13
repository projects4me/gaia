<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace  Gaia\MVC\REST\Controllers;

use Gaia\Core\MVC\REST\Controllers\RestController;
use Gaia\Libraries\Security\Acl;

/**
 * System Settings/Configurations Controller
 *
 * @author   Rana Nouman <ranamnouman@gmail.com>
 * @package  Foundation
 * @category Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class SystemsettingController extends RestController
{
    /**
     * System settings endpoints are not action-ACL managed.
     *
     * @var bool
     */
    protected $aclAllowed = false;

    /**
     * This method is used to return list of system configurations.
     *
     * @method listAction
     * @return \Phalcon\Http\Response
     */
    public function listAction()
    {
        $configPaths = [
            'aclSettings' => [
                'acl.apiOptions',
                'acl.scopedApiOptions',
                'acl.scopedResources',
                'acl.scopedResourceOptions',
                'acl.modelGroups',
                'acl.moduleActions'
            ]
        ];

        $dataArray = [
            "data" => [
                [
                    "type" => "systemsetting",
                    "attributes" => [
                        "aclSettings" => []
                    ],
                    "id" => "systemsetting_1"
                ]
            ]
        ];

        // Get all system level configurations.
        global $settings;
        $systemConfigurations = $settings['system'];

        foreach ($configPaths as $settingsModule => $paths) {
            foreach ($paths as $path) {
                list(, $type) = explode(".", $path);
                $dataArray["data"][0]["attributes"][$settingsModule][$type] = json_encode($systemConfigurations->path($path));
            }
        }

        // The Acl resolver owns the default and the validation of the mode.
        $dataArray["data"][0]["attributes"]["aclSettings"]["resolutionMode"] = json_encode(
            Acl::resolveConfiguredResolutionMode()
        );

        $this->finalData = $this->buildHAL($dataArray);
        return $this->returnResponse($this->finalData);
    }
}
