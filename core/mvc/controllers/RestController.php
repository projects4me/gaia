<?php

/**
 * Projects4Me Copyright (c) 2017. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Core\MVC\REST\Controllers;

use Phalcon\Http\Response;
use Phalcon\Mvc\Model\Resultset;
use Phalcon\Mvc\Model\Transaction\Manager as TransactionManager;
use Phalcon\Events\Manager as EventsManager;
use Gaia\Libraries\Utils\Util;
use Gaia\Libraries\Utils\TransactionalSave;
use Gaia\Libraries\Utils\TransactionScope;
use Phalcon\Events\ManagerInterface as EventsManagerInterface;
use Gaia\Libraries\Utils\Csv;
use Gaia\Libraries\Utils\Zip;
use Gaia\Core\MVC\Models\ResultStream;
use Gaia\Core\MVC\Models\Query\CountParam;
use Gaia\Core\MVC\Models\Query\RelationshipValidator;
use Gaia\Core\MVC\Models\Query\WhereFieldValidator;
use Gaia\Libraries\Security\AclLockoutGuard;
use Gaia\Libraries\Security\ServiceAcl;
use Gaia\Libraries\Security\ServiceClientGuard;
use Gaia\Libraries\Authorization\ServiceClients;
use Gaia\Libraries\Search\EmbeddingWrite;
use Gaia\Libraries\Search\SearchBlock;
use Gaia\Libraries\Search\SearchEmbeddings;

use function Gaia\Libraries\Utils\create_guid;

/**
 * The is the default controller used by this application. It provides the basic
 * implementation of REST function, e.g. GET, POST, PATCH, DELETE and OPTIONS.
 *
 * The default functionality support a custom implementation of HAL
 *
 * Supports only JSON, OAUTH, ACL, Mixin Implementation (Components)
 *
 * @author   Hammad Hassan <gollomer@gmail.com>
 * @package  core
 * @category REST, Controller
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class RestController extends \Phalcon\Mvc\Controller implements \Phalcon\Events\EventsAwareInterface
{
    /**
     * The `rels` value that asks for no relationships; it reads as an empty list.
     */
    const RELS_NONE = 'none';

    /**
     * Model's name is registered from controller via parameter
     *
     * @var string $modelName
     */
    protected $modelName;

    /**
     * Model object in question
     *
     * @var \Phalcon\Mvc\ModelInterface $model
     */
    protected $model;

    /**
     * Model's name of relationship model
     *
     * @var string $relationship
     */
    protected $relationship = null;

    /**
     * Relationship aliases (from `rels`/`include`) that the current user is
     * authorized to read for this request, resolved by authorize(). Null
     * means authorize() did not run the RBAC/ACL branch (e.g. authorization
     * is disabled for this controller), in which case actions fall back to
     * the raw request parameters.
     *
     * @var array|null $authorizedRels
     */
    protected $authorizedRels = null;

    /**
     * Name of controller is passed in parameter
     *
     * @var string $controllerName
     */
    protected $controllerName;

    /**
     * Name of action is passed in parameter
     *
     * @var string $actionName
     */
    protected $actionName;

    /**
     * Value of primary key field of model (passed in parameter)
     *
     * @var string $id
     */
    protected $id;

    /**
     * Parameters
     *
     * @var mixed $params
     */
    protected $params;

    /**
     * Response object
     *
     * @var Phalcon\Http\Response $response
     */
    protected $response;

    /**
     * Language's messages
     *
     * @var array $language
     */
    protected $language;

    /**
     * Authorization flag
     *
     * @var bool $authorization
     */
    protected $authorization = true;

    /**
     * Actions of this controller that run without a token (dispatcher action
     * names such as `post` or `get`). The other actions are authorized as
     * usual. See rbac decision D-066.
     *
     * @var array $anonymousActions
     */
    protected $anonymousActions = array();

    /**
     * Project authorization flag
     *
     * @var bool $projectAuthorization
     */
    protected $projectAuthorization = false;

    /**
     * Accessible projects list
     *
     * @var array $accessibleProjects
     */
    protected $accessibleProjects = array();

    /**
     * Acl Map
     *
     * Keys are dispatcher actions. Values declare the ACL action and the
     * controller method that implements it.
     *
     * @var array $aclMap
     */
    protected $aclMap = array(
        'get' => array(
            'action' => 'get',
            'controllerAction' => 'getAction',
        ),
        'list' => array(
            'action' => 'get',
            'controllerAction' => 'listAction',
        ),
        'related' => array(
            'action' => 'get',
            'controllerAction' => 'relatedAction',
        ),
        'head' => array(
            'action' => 'get',
            'controllerAction' => 'headAction',
        ),
        'post' => array(
            'action' => 'create',
            'controllerAction' => 'postAction',
        ),
        'put' => array(
            'action' => 'update',
            'controllerAction' => 'putAction',
        ),
        'patch' => array(
            'action' => 'update',
            'controllerAction' => 'patchAction',
        ),
        'patchCollection' => array(
            'action' => 'update',
            'controllerAction' => 'patchCollectionAction',
        ),
        'delete' => array(
            'action' => 'delete',
            'controllerAction' => 'deleteAction',
        ),
    );

    /**
     * System level flag
     *
     * @var bool $systemLevel
     */
    protected $systemLevel = false;

    //protected $uses = array('acl','auditable');

    /**
     * The components used by this controller
     *
     * @var array $components
     */
    protected $components = array();

    /**
     * The event manager that we are using in order to extend functionality using components
     *
     * @var EventsManager $eventsManager
     */
    protected $eventsManager;

    /**
     * Standard setter function for the event manager
     *
     * @param EventsManagerInterface $eventsManager
     */
    public function setEventsManager(EventsManagerInterface $eventsManager): void
    {
        $this->eventsManager = $eventsManager;
    }

    /**
     * Standard getter function for event manager
     *
     * @return EventsManager
     */
    public function getEventsManager(): EventsManagerInterface
    {
        return $this->eventsManager;
    }

    /**
     * This function is called by Phalcon once it is created the controller object
     * This function must not be overridden by a child controller without calling
     * it first.
     *
     * @todo Add a way that will allow us to control the controllers and actions exempted from Authorization
     */
    public function initialize()
    {
        global $logger;

        $logger->debug('Gaia.core.controllers.rest->initialize()');
        //set the language
        $this->setLanguage();

        $this->response = new Response();

        //print_r($this->dispatcher->getParams());exit;
        $this->controllerName = $this->dispatcher->getControllerName(); //controller
        $this->actionName = $this->dispatcher->getActionName(); //controller
        $modelName = (new \Phalcon\Support\Helper\Str\Camelize())($this->controllerName);
        $namespace = 'Gaia\\MVC\\Models\\';
        $this->modelName = $namespace . $modelName; //model

        $this->id = $this->dispatcher->getParam("id"); //id
        $this->relationship = $this->dispatcher->getParam("relationship"); //relationship
        if ($this->actionName != 'options') {
            $this->authorize();
        }
        $logger->debug('-Gaia.core.controllers.rest->initialize()');
    }

    /**
     * This function preloads the component classes for use later
     *
     * @return void
     */
    private function loadComponents()
    {
        global $logger;

        $logger->debug('Gaia.core.controllers.rest.loadComponents()');
        $logger->debug(
            $this->dispatcher->getControllerName() . '->' .
                $this->dispatcher->getActionName()
        );

        $this->eventsManager = new EventsManager();
        if (!isset($this->components) || empty($this->components)) {
            if (isset($this->uses) && !empty($this->uses)) {
                $logger->debug(print_r($this->uses, 1));

                foreach ($this->uses as $component) {
                    $componentClass = '\\Gaia\\MVC\\REST\\Controllers\\Components\\' . $component . 'Component';
                    $this->components[$component] = new $componentClass();
                    $this->eventsManager->attach(
                        'rest',
                        $this->components[$component]
                    );
                }
            }
        }

        $logger->debug('-Gaia.core.controllers.rest.loadComponents()');
    }

    /**
     * The event handler that allows us to call multiple mixin behaviors before
     * executing the desired action
     *
     * @param \Phalcon\Mvc\Dispatcher $dispatcher
     */
    public function beforeExecuteRoute(\Phalcon\Mvc\Dispatcher $dispatcher)
    {
        $this->loadComponents();
    }
    /**
     * The request's access token.
     *
     * @param  \OAuth2\RequestInterface $request
     * @return \Gaia\MVC\Models\Oauthaccesstoken
     * @throws \Gaia\Exception\Access When the token is unknown
     */
    private function findAccessToken($request)
    {
        $token = str_replace('Bearer ', '', $request->headers['AUTHORIZATION']);
        $oAuthAccessToken = \Gaia\MVC\Models\Oauthaccesstoken::findFirst([
            'conditions' => 'access_token = :token:',
            'bind' => ['token' => (string) $token],
        ]);
        if (!$oAuthAccessToken) {
            throw new \Gaia\Exception\Access("Invalid Token");
        }

        return $oAuthAccessToken;
    }

    /**
     * Make the token's user the global currentUser and return the Acl that
     * judges the request by the user's roles.
     *
     * @global type $currentUser
     * @param  \Gaia\MVC\Models\Oauthaccesstoken $accessToken A token with a user_id.
     * @return \Gaia\Libraries\Security\Acl
     * @throws \Gaia\Exception\UnAuthorized When the user may not sign in
     */
    private function setUser($accessToken)
    {
        global $currentUser;
        $currentUser = \Gaia\MVC\Models\User::findFirst([
            'conditions' => 'email = :email:',
            'bind' => ['email' => (string) $accessToken->user_id],
        ]);
        if (!$currentUser || !AclLockoutGuard::isAuthenticatableAccountStatus($currentUser->accountStatus)) {
            throw new \Gaia\Exception\UnAuthorized(AclLockoutGuard::ACCOUNT_INACTIVE_ERROR);
        }
        $this->trackLastActivity($currentUser->id);

        return new \Gaia\Libraries\Security\Acl($this->getDI());
    }

    /**
     * A token without a user is a service token (D-066): there is no current
     * user, the client must still be an active service client, its last use
     * is stamped, and the request is judged by the deny-by-default ServiceAcl.
     *
     * @global type $currentUser
     * @param  \Gaia\MVC\Models\Oauthaccesstoken $accessToken A token without a user_id.
     * @return ServiceAcl
     * @throws \Gaia\Exception\UnAuthorized When the client is not an active service client
     */
    private function setServiceClient($accessToken)
    {
        global $currentUser;
        $currentUser = null;

        $serviceClient = ServiceClientGuard::assertServiceTokenAllowed($accessToken);
        (new ServiceClients())->recordUse($serviceClient->clientId);

        return new ServiceAcl($this->getDI(), $serviceClient->kind, null, $serviceClient->clientId);
    }

    /**
     * Authorize the current request.
     *
     * @return void
     */
    private function authorize()
    {
        global $currentUser;
        if ($this->authorization && !in_array($this->actionName, $this->anonymousActions, true)) {
            $request = $this->getOAuthRequest();
            $oauthServer = $this->getOAuthServer($request);
            $server = $oauthServer->getServer();
            $action = $this->aclMap[$this->actionName]['action'];

            if (!$server->verifyResourceRequest($request)) {
                $response = $server->getResponse();
                $this->response->setStatusCode($response->getStatusCode(), $response->getStatusText());
                $this->response->setJsonContent($response->getParameters());
                throw new \Gaia\Exception\UnAuthorized("Invalid Token");
            }
            $accessToken = $this->findAccessToken($request);
            $acl = ((string) $accessToken->user_id === '')
                ? $this->setServiceClient($accessToken)
                : $this->setUser($accessToken);
            $modelAlias = Util::extractClassFromNamespace($this->modelName);
            $resourceName = $this->controllerName . '.' . $action;

            $acl->setTokenScope(new \Gaia\Libraries\Security\TokenScope($accessToken->scope ?? null));

            $query = $this->request->get('query', null, '');

            $acl->authorizeAction($resourceName, $currentUser->id ?? null, $modelAlias);
            $acl->authorizeClauseUsage(
                $modelAlias,
                $action,
                [
                    'query' => $query,
                    'sort' => $this->request->get('sort', null, ''),
                    'groupBy' => $this->request->get('group', null, []),
                    'having' => $this->request->get('having', null, ''),
                    'count' => $this->request->get('count', null, ''),
                ]
            );

            $this->getDI()->set('acl', $acl);

            if ($this->actionName === 'related') {
                $relation = $this->dispatcher->getParam('relation');
                $acl->authorizeRelated($modelAlias, $relation, $action);
            } else {
                $rels = $this->getRequestedRels();
                $this->authorizedRels = $acl->filterAuthorizedRelationships($modelAlias, $rels, $action);
            }
        }
    }

    /**
     * Pull the record attributes from a JSON:API or flat write body.
     *
     * Mirrors the shape handling in `postAction()` and `patchAction()`; a
     * JSON:API `data.id` is copied into the attributes. A list body may hold
     * one record only: the callers check that record before the write, so a
     * second record must not reach `patchAction()`'s loop unchecked.
     *
     * @return array
     * @throws \Gaia\Exception\Permission When the body lists several records
     */
    protected function extractRequestAttributes()
    {
        $util = new Util();
        $temp = $util->objectToArray($this->request->getJsonRawBody());
        if (!is_array($temp)) {
            return [];
        }

        if ($util->existSubArray($temp)) {
            if (isset($temp['data']['attributes']) && is_array($temp['data']['attributes'])) {
                $attributes = $temp['data']['attributes'];
                if (isset($temp['data']['id']) && $temp['data']['id'] !== '') {
                    $attributes['id'] = $temp['data']['id'];
                }
                return $attributes;
            }

            if (isset($temp[0]) && is_array($temp[0])) {
                if (count($temp) > 1) {
                    throw new \Gaia\Exception\Permission('Send one record per request.');
                }
                return $temp[0];
            }

            return $temp;
        }

        return $temp;
    }

    /**
     * The records of a `patchCollectionAction()` body.
     *
     * @return array List of record attribute arrays
     */
    protected function extractCollectionAttributes()
    {
        $util = new Util();
        $temp = $util->objectToArray($this->request->getJsonRawBody());
        if (!is_array($temp) || !isset($temp['collection']) || !is_array($temp['collection'])) {
            return [];
        }

        return array_values(array_filter($temp['collection'], 'is_array'));
    }

    /**
     * Get the requested relationships.
     * 
     * @return array
     */
    protected function getRequestedRels()
    {
        $rels = $this->request->get('rels') ? explode(',', $this->request->get('rels')) : [];

        if ($this->actionName === 'get') {
            $include = $this->request->get('include') ? explode(',', $this->request->get('include')) : [];
            $rels = array_merge($rels, $include);
        }

        $rels = array_map('trim', $rels);
        // `rels=none` asks for no relationships, which is what an empty list gives.
        $rels = array_filter($rels, function ($rel) {
            return $rel !== '' && $rel !== self::RELS_NONE;
        });
        $rels = array_values(array_unique($rels));

        if (!empty($this->modelName)) {
            (new RelationshipValidator($this->getDI()))
                ->assertKnown($rels, Util::extractClassFromNamespace($this->modelName));
        }

        return $rels;
    }

    /**
     * Reject a `count` list parameter the query cannot use (see CountParam).
     *
     * @param  mixed  $count      The `count` request parameter; empty when not given.
     * @param  mixed  $groupBy    The `group` request parameter.
     * @param  string $modelAlias Alias of the listed model.
     * @return void
     * @throws \Gaia\Exception\BadRequest
     */
    protected function assertCountParam($count, $groupBy, $modelAlias)
    {
        if ($count === '' || $count === null) {
            return;
        }

        $countParam = CountParam::parse($count);
        $countParam->assertGroupedBy($groupBy, $modelAlias);
        (new WhereFieldValidator($this->getDI()))->assertValid($countParam->getField(), $modelAlias);
    }

    /**
     * Load the validation messages of the best language the client accepts.
     * Falls back to English, and to no translation at all if no file exists.
     */
    public function setLanguage()
    {
        $codes = [];
        $languages = $this->request->getLanguages();
        if (is_array($languages)) {
            usort($languages, function ($a, $b) {
                return ($b['quality'] ?? 0) <=> ($a['quality'] ?? 0);
            });
            foreach ($languages as $row) {
                $codes[] = $row['language'] ?? '';
            }
        }
        $this->language = $this->loadMessages($codes);
    }

    /**
     * Read the messages of the first existing language file in $codes, else English.
     *
     * @param array $codes Language codes in order of preference (e.g. "en", "pt_BR")
     * @return array The messages, empty when no language file exists
     */
    protected function loadMessages(array $codes)
    {
        $dir = dirname(__DIR__, 3) . '/app/languages/';
        $codes[] = 'en';
        foreach ($codes as $code) {
            // The code comes from a request header: only plain locale names reach the filesystem
            if (!is_string($code) || !preg_match('/^[A-Za-z]{2,3}([_-][A-Za-z0-9]{2,8})*$/', $code)) {
                continue;
            }
            $base = strtolower(preg_split('/[_-]/', $code)[0]);
            foreach ([$code, $base] as $name) {
                $file = $dir . $name . '.php';
                if (is_file($file)) {
                    $messages = [];
                    include $file;
                    return is_array($messages) ? $messages : [];
                }
            }
        }
        return [];
    }

    /**
     * Method Http accept: OPTIONS
     *
     * @return JSON return list of functions available
     */
    public function optionsAction()
    {
        global $settings, $apiVersion;

        $modelName = $this->modelName;
        // only allow versioned API calls
        if (preg_match('@api/@', $this->request->getURI())) {
            $allowedMethods = (array) $settings->routes['rest']->$apiVersion->$modelName->allowedMethods;
            $this->response->setJsonContent(array('methods' => $allowedMethods));
        } else {
            $this->response->setStatusCode(400);
            $this->response->setJsonContent(array('status' => 'error', 'description' => 'Method only allowed for API'));
        }
        return $this->response;
    }


    /**
     * Method Http accept: GET
     *
     * @return \Phalcon\http\Response Retrive data by id
     * @throws \Gaia\Exception\InternalError
     */
    public function getAction()
    {
        global $logger;
        $logger->debug('Gaia.core.controllers.rest->getAction');
        $modelName = $this->modelName;

        if (!(isset($this->id) && !empty($this->id))) {
            throw new \Gaia\Exception\InternalError('Id must be set, please refer to guides.');
        }

        $query = $this->request->get('query', null, '');
        $sort = $this->request->get('sort', null, '');
        $order = $this->request->get('order', null, 'DESC');
        $fields = ($this->request->get('fields')) ? (explode(',', $this->request->get('fields'))) : array();
        $rels = $this->authorizedRels ?? $this->getRequestedRels();
        $addRelFields = filter_var($this->request->get('addRelFields', null, false), FILTER_VALIDATE_BOOLEAN);

        if (Util::extractClassFromNamespace($modelName) === 'User' && $this->id === 'me') {
            $this->id = $GLOBALS['currentUser']->id;
        }

        $params = array(
            'id' => $this->id,
            'rels' => $rels,
            'fields' => $fields,
            'where' => $query,
            'sort' => $sort,
            'order' => $order,
            'addRelFields' => $addRelFields
        );

        $modelAlias = Util::extractClassFromNamespace($modelName);
        if ($this->getDI()->has('acl')) {
            $acl = $this->getDI()->get('acl');
            $acl->assertRecordIdInScope($modelAlias, $this->id);
            $acl->applyRecordScope($modelAlias, $params);
        }

        $model = new $modelName();

        $data = $model->read($params);
        $dataArray = $this->extractData($data, $params, false, 'one');
        $this->assertRecordFound($dataArray, $modelAlias);
        $this->finalData = $this->buildHAL($dataArray);

        $logger->debug('Firing afterRead event');
        $this->eventsManager->fire('rest:afterRead', $this);

        $logger->debug('-Gaia.core.controllers.rest->getAction');
        return $this->returnResponse($this->finalData);
    }


    /**
     * A read by id that matched no record is a 404: the id doesn't exist, the
     * record is soft-deleted, or the caller's record scope hides it. Lists
     * answer an empty 200 instead and never come through here.
     *
     * @param array  $dataArray  The JSON:API document built from the read
     * @param string $modelAlias The model the id was read from
     * @return void
     * @throws \Gaia\Exception\ResourceNotFound When the document holds no record
     */
    protected function assertRecordFound(array $dataArray, string $modelAlias)
    {
        if (empty($dataArray['data'])) {
            throw new \Gaia\Exception\ResourceNotFound(ucfirst($modelAlias) . ' not found');
        }
    }

    /**
     * Method Http accept: GET
     *
     * @return JSON Retrive all data, with and without relationship
     * @throws \Gaia\Exception\InternalError
     */
    public function relatedAction()
    {
        $modelName = $this->modelName;

        if (!(isset($this->id) && !empty($this->id))) {
            throw new \Gaia\Exception\InternalError('Id must be set, please refer to guides.');
        }

        /**
         * @todo get from settings
         */
        $limit = $this->request->get('limit', null, 20);

        $requestPage = $this->request->get('page');
        $page = ($requestPage && $requestPage != 0 && $requestPage != 1) ? $requestPage : 1;
        $offset = ($page - 1) * $limit;
        $limit++;

        $query = $this->request->get('query', null, '');
        $sort = $this->request->get('sort', null, '');
        $order = $this->request->get('order', null, 'DESC');

        $fields = $this->request->get('fields', null, array());
        if (is_string($fields) && $fields !== '') {
            $fields = explode(',', $fields);
        } elseif (!is_array($fields)) {
            $fields = [];
        }
        $relation = $this->dispatcher->getParam("relation");

        $params = array(
            'id' => $this->id,
            'related' => $relation,
            'fields' => $fields,
            'where' => $query,
            'sort' => $sort,
            'order' => $order,
            'limit' => $limit,
            'offset' => $offset,
        );

        $modelAlias = Util::extractClassFromNamespace($modelName);
        if ($this->getDI()->has('acl')) {
            $acl = $this->getDI()->get('acl');
            $acl->assertRecordIdInScope($modelAlias, $this->id);
            $acl->applyRecordScope($modelAlias, $params);
        }

        $model = new $modelName();

        $data = $model->readRelated($params);

        $dataArray = $this->extractData($data, $params, false, 'all', $relation);
        $finalData = $this->buildHAL($dataArray, --$limit, $page);
        return $this->returnResponse($finalData);
    }

    /**
     * Method Http accept: GET
     *
     * @return JSON Retrive all data, with and without relationship
     */
    public function listAction()
    {
        global $logger;

        $logger->debug('Gaia.core.controllers.rest->listAction');

        $modelName = $this->modelName;

        /**
         * @todo get from settings
         */
        $limit = $this->request->get('limit', null, 20);

        $requestPage = $this->request->get('page');
        $page = ($requestPage && $requestPage != 0 && $requestPage != 1) ? $requestPage : 1;
        $offset = ($page - 1) * $limit;
        $limit++;

        $query = $this->request->get('query', null, '');
        $sort = $this->request->get('sort', null, '');
        $order = $this->request->get('order', null, 'DESC');
        $groupBy = $this->request->get('group', null, array());
        $count = $this->request->get('count', null, '');
        $having = $this->request->get('having', null, '');
        $fields = ($this->request->get('fields')) ? (explode(',', $this->request->get('fields'))) : array();
        $addRelFields = filter_var($this->request->get('addRelFields', null, false), FILTER_VALIDATE_BOOLEAN);
        $rels = $this->authorizedRels ?? $this->getRequestedRels();
        $export = filter_var($this->request->get('export', null, false), FILTER_VALIDATE_BOOLEAN);

        $params = array(
            'fields' => $fields,
            'rels' => $rels,
            'where' => $query,
            'sort' => $sort,
            'order' => $order,
            'limit' => $limit,
            'offset' => $offset,
            'groupBy' => $groupBy,
            'count' => $count,
            'having' => $having,
            'addRelFields' => $addRelFields
        );

        $modelAlias = Util::extractClassFromNamespace($modelName);
        $this->assertCountParam($count, $groupBy, $modelAlias);
        (new RelationshipValidator($this->getDI()))
            ->assertQueriedAreRequested($query, $this->getRequestedRels(), $modelAlias);

        $params = $export ? $this->updateParamsForExport($params) : $params;

        if ($this->getDI()->has('acl')) {
            $this->getDI()->get('acl')->applyRecordScope($modelAlias, $params);
        }

        $model = new $modelName();
        $data = $model->readAll($params);

        // if export is set, then we need to return the csvs.
        if ($export) {
            // An export is an upload owned by the current user; a service request has none.
            if (!isset($GLOBALS['currentUser']->id)) {
                throw new \Gaia\Exception\UnAuthorized(ServiceAcl::ACCESS_DENIED_ERROR);
            }
            return $this->exportData($data, $params, $model);
        }

        $dataArray = $this->extractData($data, $params);
        $this->finalData = $this->buildHAL($dataArray, --$limit, $page);

        $logger->debug('Firing afterRead event');
        $this->eventsManager->fire('rest:afterRead', $this);

        $logger->debug('-Gaia.core.controllers.rest->listAction');

        return $this->returnResponse($this->finalData);
    }

    /**
     * Method Http accept: PUT (update but all the fields)
     * Save/update data
     */
    public function putAction()
    {
        $data = array('error' => array('code' => 405, 'description' => 'Method not allowed'));
        return $this->returnResponse($data);
    }

    /**
     * Method Http accept: PUT (update but all the fields)
     * Save/update data
     */
    public function putCollectionAction()
    {
        $data = array('error' => array('code' => 405, 'description' => 'Method not allowed'));
        return $this->returnResponse($data);
    }

    /**
     * Apply the per-record write checks for an update: writable fields,
     * project scope and the system-record guard.
     *
     * @param  array $value Record payload including its id
     * @return array The payload with denied fields removed
     */
    protected function authorizeRecordUpdate(array $value)
    {
        if (!$this->getDI()->has('acl')) {
            return $value;
        }

        $modelAlias = Util::extractClassFromNamespace($this->modelName);
        $acl = $this->getDI()->get('acl');
        $value = $acl->authorizeWritableFields($modelAlias, $value, 'update');
        $acl->assertWriteInScope($modelAlias, $value, $value['id']);
        $acl->assertSystemRecordWrite($modelAlias, $value, $value['id']);

        return $value;
    }

    /**
     * Whether this write is the Ares service storing an embedding: a service token (no current user) on a model
     * with semantic search fields, which opens update to that service alone (D-072).
     *
     * @return bool
     */
    protected function isSearchEmbeddingWrite()
    {
        global $currentUser;

        if (isset($currentUser->id) || !$this->getDI()->has('acl') || !($this->getDI()->get('acl') instanceof ServiceAcl)) {
            return false;
        }

        $modelAlias = Util::extractClassFromNamespace($this->modelName);
        return SearchBlock::isSemantic($this->getDI()->get('metaManager')->getModelMeta($modelAlias));
    }

    /**
     * Store the embedding the Ares service made for one record, if it was made from the record's current semantic
     * text (409 otherwise). The body carries the embedding and its hash alone, and the service ACL must open both.
     *
     * @return \Phalcon\Http\Response
     * @throws \Gaia\Exception\BadRequest
     * @throws \Gaia\Exception\UnAuthorized
     * @throws \Gaia\Exception\ResourceNotFound
     * @throws \Gaia\Exception\Conflict
     */
    protected function patchSearchEmbedding()
    {
        $modelAlias = Util::extractClassFromNamespace($this->modelName);
        // A kind the model does not open is denied before its body is looked at.
        $acl = $this->getDI()->get('acl');
        foreach (SearchBlock::SERVICE_WRITES as $field) {
            if (!$acl->isFieldActionAllowed($modelAlias, $field, 'update')) {
                throw new \Gaia\Exception\UnAuthorized(ServiceAcl::ACCESS_DENIED_ERROR);
            }
        }

        $write = EmbeddingWrite::fromAttributes($this->extractRequestAttributes(), isset($this->id) ? $this->id : null);

        $modelName = $this->modelName;
        $embeddedAt = (new SearchEmbeddings())->store((new $modelName())->getSource(), $write);

        $this->response->setStatusCode(200, 'OK');
        return $this->returnResponse($this->buildHAL([
            'data' => [
                'type' => lcfirst($modelAlias),
                'id' => $write->id(),
                'attributes' => [
                    SearchBlock::ACTUAL_HASH => $write->hash(),
                    SearchBlock::EMBEDDED_AT => $embeddedAt,
                ],
            ],
        ]));
    }

    /**
     * Method Http accept: PATCH (update only the given fields)
     * Save/update data
     */
    public function patchAction()
    {
        if ($this->isSearchEmbeddingWrite()) {
            return $this->patchSearchEmbedding();
        }

        $modelName = $this->modelName;
        $model = new $modelName();

        $util = new Util();
        $data = array();

        //get data
        $temp = $util->objectToArray($this->request->getJsonRawBody());

        //verify if exist more than one element
        if ($util->existSubArray($temp)) {
            if (isset($temp['data']['attributes'])) {
                if (isset($temp['data']['id']) && !empty($temp['data']['id'])) {
                    $temp['data']['attributes']['id'] = $temp['data']['id'];
                }
                $data[] = $temp['data']['attributes'];
            } else {
                $data = $temp;
            }
        } else {
            $data[0] = $temp;
        }

        //scroll through the array data and make the action save/update
        foreach ($data as $key => $value) {

            //if have param then update
            if (isset($value['id'])) {
                $this->id = $value['id'];

                $value = $this->authorizeRecordUpdate($value);

                //if passed by url
                $model = $modelName::findFirst('id = "' . $value['id'] . '"');

                //print_r($value);
                $model->assign($value);

                // Components may hand request values that are not columns to the save (e.g. confirmLoad).
                $this->eventsManager->fire('rest:beforeUpdate', $this, $model);
                if ($this->saveInTransaction($model, $value, 'afterUpdate')) {
                    $this->eventsManager->fire('rest:afterUpdate', $this, $model);
                    $dataResponse = get_object_vars($model);
                    //update
                    $this->response->setStatusCode(200, "OK");

                    $data = $model->read(array('id' => $value['id']));

                    $dataArray = $this->extractData($data, [], false, 'one');
                    $finalData = $this->buildHAL($dataArray);
                    return $this->returnResponse($finalData);
                } else {
                    $errors = array();
                    foreach ($model->getMessages() as $message) {
                        $errors[] = !empty($this->language[$message->getMessage()]) ? $this->language[$message->getMessage()] : $message->getMessage();
                    }
                    $this->response->setStatusCode(422, "Unprocessable Entity");
                    $this->response->setJsonContent(
                        array(
                            'status' => 'ERROR',
                            'messages' => $errors
                        )
                    );
                }
            }
        } //end foreach

        return $this->response;
    }

    /**
     * Method Http accept: PATCH (update only the given fields)
     * Save/update data
     */
    public function patchCollectionAction()
    {
        // A service writes a searchable record's embedding one record at a time, never through a save (D-072).
        if ($this->isSearchEmbeddingWrite()) {
            throw new \Gaia\Exception\BadRequest(SearchEmbeddings::ONE_RECORD_ERROR);
        }

        $modelName = $this->modelName;
        //$model = new $modelName();

        //get data
        $data = $this->request->getJsonRawBody();

        if (!isset($data->collection) || !is_array($data->collection)) {
            $data = array('error' => array('code' => 400, 'description' => 'Collection missing'));
            return $this->returnResponse($data);
        }

        $transactionManager = new TransactionManager();
        $transaction = $transactionManager->get();

        foreach ($data->collection as $index => $resource) {
            $temp = (array) $resource;
            if (!isset($temp['id'])) {
                $data = array('error' => array('code' => 400, 'description' => 'Id missing for record ' . $index));
                $transaction->rollback("Id missing for record " . $index);
                return $this->returnResponse($data);
            }

            $temp = $this->authorizeRecordUpdate($temp);
            $model = $modelName::findFirst([
                'conditions' => 'id = :id:',
                'bind' => ['id' => (string) $temp['id']],
            ]);
            if (!isset($model->id)) {
                $data = array('error' => array('code' => 400, 'description' => 'Invalid record with identifier ' . $temp['id']));
                $transaction->rollback("Invalid record with identifier " . $temp['id']);
                return $this->returnResponse($data);
            }
            $updatedData = $model->cloneResult($model, $temp);
            $updatedData->setTransaction($transaction);
            try {
                $this->eventsManager->fire('rest:beforeUpdate', $this, $updatedData);
                $saved = $this->saveInTransaction($updatedData, null, 'afterUpdate');
            } catch (\Throwable $e) {
                // A listener that throws inside the batch must not leave it open.
                $transaction->rollback();
                throw $e;
            }
            if ($saved) {
                $this->eventsManager->fire('rest:afterUpdate', $this, $updatedData);
            } else {
                $data = array('error' => array('code' => 400, 'description' => 'Unable to save ' . $temp['id'] . ', all changes reverted'));
                $transaction->rollback("Patched failed for " . $temp['id']);
                return $this->returnResponse($data);
            }
        }
        $transaction->commit();
        $data = array('status' => 'Data saved successfully');
        return $this->returnResponse($data);
    }

    /**
     * Method Http accept: POST (insert) and PUT (update)
     * Save/update data
     *
     * @return \Phalcon\Http\Response
     */
    public function postAction()
    {
        global $logger;
        $logger->debug('Gaia.core.controllers.rest->postAction');

        $modelName = $this->modelName;
        $model = new $modelName();
        $logger->debug('ModelCreated');

        $util = new Util();
        $data = array();

        $requestData = $util->objectToArray($this->request->getJsonRawBody());

        //verify if exist more than one element
        if ($util->existSubArray($requestData)) {
            if (isset($requestData['data']['attributes'])) {
                $data[] = $requestData['data']['attributes'];
            } else {
                $data = $requestData;
            }
        } else {
            $data[0] = $requestData;
        }

        //scroll through the arraay data and make the action save/update
        foreach ($data as $key => $value) {
            $logger->debug('Inside ForEach');
            //verify if any value is date (CURRENT_DATE, CURRENT_DATETIME), if it was replace for current date
            // Use strict comparison: PHP loose == treats integer 0 as equal to "CURRENT_DATE".
            foreach ($value as $k => $v) {
                if ($v === "CURRENT_DATE") {
                    $now = new \DateTime();
                    $value[$k] = $now->format('Y-m-d');
                } elseif ($v === "CURRENT_DATETIME") {
                    $now = new \DateTime();
                    $value[$k] = $now->format('Y-m-d H:i:s');
                }
                $logger->debug('Setting date and time');
            }

            $modelAlias = Util::extractClassFromNamespace($modelName);
            $writeAction = isset($this->id) ? 'update' : 'create';
            if ($this->getDI()->has('acl')) {
                $acl = $this->getDI()->get('acl');
                $value = $acl->authorizeWritableFields($modelAlias, $value, $writeAction);
                if ($writeAction === 'create') {
                    $acl->assertCreateInScope($modelAlias, $value);
                } else {
                    $acl->assertWriteInScope($modelAlias, $value, $this->id);
                }
                $acl->assertSystemRecordWrite(
                    $modelAlias,
                    $value,
                    isset($this->id) ? $this->id : null
                );
                if ($writeAction === 'create') {
                    $value = $acl->stampCreate($modelAlias, $value);
                }
            }

            //if have param then update
            if (isset($this->id)) { //if passed by url
                $model = $modelName::findFirst($this->id);
            } else {
                $new_id = create_guid();
                $model->newId = $new_id;
                $value['id'] = $new_id;
            }
            $model->assign($value);

            $this->eventsManager->fire('rest:beforeCreate', $this, $model);

            $saved = $this->saveInTransaction($model, $value, 'afterCreate', function ($model) {
                $model->id = $model->newId;
            });
            if ($saved) {
                $logger->debug('Firing afterCreate Event');
                $this->eventsManager->fire('rest:afterCreate', $this, $model);
                $dataResponse = get_object_vars($model);
                //update
                if (isset($this->id)) {
                    $this->response->setJsonContent(array('status' => 'OK'));
                    $logger->debug('Status is OK');
                    //insert
                } else {
                    $dataResponse['id'] = $model->newId;
                    $this->response->setStatusCode(201, "Created");

                    $data = $model->read(array('id' => $model->newId));

                    $dataArray = $this->extractData($data, [], false, 'one');
                    $finalData = $this->buildHAL($dataArray);
                    return $this->returnResponse($finalData);
                }
            } else {
                $errors = array();
                foreach ($model->getMessages() as $message) {
                    $errors[] = !empty($this->language[$message->getMessage()]) ? $this->language[$message->getMessage()] : $message->getMessage();
                }
                $logger->error(implode("; ", $errors));
                $this->response->setStatusCode(422, "Unprocessable Entity");
                $this->response->setJsonContent(
                    array(
                        'status' => 'ERROR',
                        'messages' => $errors
                    )
                );
            }
        } //end foreach

        $logger->debug('-Gaia.core.controllers.rest->postAction');

        return $this->response;
    }

    /**
     * Saves the model; when a component of this controller listens to
     * 'rest:<event>InTransaction' (the workflow trigger events' outbox rows,
     * PP-001), the save and what the listeners do share one transaction, so
     * that work commits if and only if the save does and a listener that
     * throws rolls the save back (TransactionalSave). The 'rest:<event>' side
     * effects (live events, notifications) still fire after the commit.
     *
     * @param  \Phalcon\Mvc\ModelInterface $model
     * @param  array|null                  $value     What to save; null saves the assigned values.
     * @param  string                      $event     'afterCreate' or 'afterUpdate'.
     * @param  callable|null               $afterSave Given the saved model before the event fires.
     * @return bool Whether the model saved.
     * @throws \Throwable What the save or a listener threw, after rolling back.
     */
    protected function saveInTransaction($model, $value, string $event, ?callable $afterSave = null): bool
    {
        $listener = $event . 'InTransaction';
        if (!$this->componentsListenTo($listener)) {
            $saved = (bool) ($value === null ? $model->save() : $model->save($value));
            if ($saved && $afterSave !== null) {
                $afterSave($model);
            }

            return $saved;
        }

        return (new TransactionalSave())->save($model, $value, function ($model) use ($listener, $afterSave) {
            if ($afterSave !== null) {
                $afterSave($model);
            }
            $this->eventsManager->fire('rest:' . $listener, $this, $model);
        });
    }

    /**
     * Deletes the model; when a component of this controller listens to
     * 'rest:afterDeleteInTransaction', the delete and what the listeners do
     * share one transaction, as saveInTransaction does for saves (a job the
     * delete queues commits if and only if the delete does). 'rest:afterDelete'
     * still fires after the commit.
     *
     * @param  \Phalcon\Mvc\ModelInterface $model
     * @return bool Whether the model was deleted.
     * @throws \Throwable What the delete or a listener threw, after rolling back.
     */
    protected function deleteInTransaction($model): bool
    {
        if (!$this->componentsListenTo('afterDeleteInTransaction')) {
            return (bool) $model->delete();
        }

        return (bool) (new TransactionScope($model->getWriteConnection()))->join(function () use ($model) {
            $deleted = (bool) $model->delete();
            if ($deleted) {
                $this->eventsManager->fire('rest:afterDeleteInTransaction', $this, $model);
            }

            return $deleted;
        }, function ($deleted) {
            return $deleted;
        });
    }

    /**
     * @param  string $event The component method of a 'rest:' event.
     * @return bool Whether a component of this controller handles it.
     */
    private function componentsListenTo(string $event): bool
    {
        foreach ((array) $this->components as $component) {
            if (method_exists($component, $event)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Method Http accept: DELETE
     */
    public function deleteAction()
    {

        // need to evaluate if we need to use this function
        $modelName = $this->modelName;

        $modelAlias = Util::extractClassFromNamespace($modelName);
        if ($this->getDI()->has('acl')) {
            $this->getDI()->get('acl')->assertRecordIdInScope($modelAlias, $this->id);
            $this->getDI()->get('acl')->assertSystemRecordWrite($modelAlias, [], $this->id);
            $this->getDI()->get('acl')->assertDeleteAllowed($modelAlias, $this->id);
        }

        $model = $modelName::findFirst('id = "' . $this->id . '"');

        //delete if exists the object
        if ($model != false) {
            // Only the id is logged: deleted is not a field of every model
            // (Membership, Tagged and Vote are hard-deleted).
            $GLOBALS['logger']->debug('Deleting a record ' . $model->id);
            if ($this->deleteInTransaction($model)) {
                $this->eventsManager->fire('rest:afterDelete', $this, $model);
                $this->response->setJsonContent(array('data' => array('type' => Util::extractClassFromNamespace($modelName), "id" => $this->id)));
                $this->response->setStatusCode(200, "OK");
            } else {
                $this->response->setStatusCode(409, "Conflict");

                $errors = array();
                foreach ($model->getMessages() as $message) {
                    $errors[] = !empty($this->language[$message->getMessage()]) ? $this->language[$message->getMessage()] : $message->getMessage();
                }

                $this->response->setJsonContent(array('status' => "ERROR", 'messages' => $errors));
            }
        } else {
            $this->response->setStatusCode(409, "Conflict");
            $this->response->setJsonContent(array('status' => "ERROR", 'messages' => array("O elemento não existe")));
        }

        return $this->response;
    }

    /**
     * Method Http accept: DELETE
     */
    public function deleteCollectionAction() {}

    /**
     * This function builds the custom HAL data
     *
     * @param  array $data
     * @param  int   $limit
     * @param  int   $page
     * @return array $hal
     */
    protected function buildHAL(array $data, $limit = -1, $page = -1)
    {
        $hal = $data;
        $query = $this->request->getQuery();
        $self = $next = $prev = array();

        $endPage = true;
        if ($limit != -1) {
            if (isset($hal['data'][$limit])) {
                unset($hal['data'][$limit]);
                $endPage = false;
            }

            if ($page == -1) {
                $page = 1;
            }
            if (!isset($query['page'])) {
                $query['page'] = $page;
            }
        }

        foreach ($query as $param => $value) {
            if ($param != '_url') {
                $self[] = $param . '=' . $value;
                if (isset($limit)) {
                    if ($param == 'page') {
                        $next[] = $param . '=' . ($page + 1);
                        $prev[] = $param . '=' . ($page - 1);
                    } else {
                        $next[] = $param . '=' . $value;
                        $prev[] = $param . '=' . $value;
                    }
                }
            }
        }

        /*
         if ($limit != -1)
         {
         foreach($hal['data'] as $count => &$singleObj){
         $pageOffset = ($page-1) + $count;
         $singleObj['link']['self'] =
         }
         }
         */


        $hal['meta']['count'] = count($data['data']);

        //$hal['meta']['_links']['self']['href'] = $query['_url'];
        $hal['meta']['links']['self']['href'] = $query['_url'];
        //$hal['links']['self']['href'] = $query['_url'];
        if (!empty($self)) {
            //$hal['meta']['_links']['self']['href'] .= '?'.implode('&',$self);
            $hal['meta']['links']['self']['href'] .= '?' . implode('&', $self);
            //$hal['links']['self']['href'] .= '?'.implode('&',$self);
        }
        if (!empty($next) && !$endPage) {
            //$hal['meta']['_links']['next']['href'] = $query['_url'].'?'.  implode('&',$next);
            $hal['meta']['links']['next']['href'] = $query['_url'] . '?' . implode('&', $next);
            //$hal['links']['next']['href'] = $query['_url'].'?'.  implode('&',$next);
        }

        if (!empty($prev) && $page > 1) {
            //$hal['meta']['_links']['prev']['href'] = $query['_url'].'?'.  implode('&',$prev);
            $hal['meta']['links']['prev']['href'] = $query['_url'] . '?' . implode('&', $prev);
            //$hal['links']['prev']['href'] = $query['_url'].'?'.  implode('&',$prev);
        }

        return $hal;
    }

    /**
     * Return the response, allow the error code handling here
     *
     * @param  array $data
     * @return \Phalcon\Http\Response
     */
    protected function returnResponse(array $data)
    {
        $this->response->setJsonContent($data);
        $this->response->setContentType('text/json');

        if (isset($data['error'])) {
            $this->response->setStatusCode($data['error']['code']);
        }

        return $this->response;
    }

    /**
     * Extract collection data to json
     *
     * @param  object $data                 object collection with data.
     * @param  array  $params               User request parameters.
     * @param  $requiredScalarFields Boolean flag that represents that scalar fields are required or not.
     *                               If not required then that field will be added into the object.
     * @param  string $type                 The type of results required.
     * @param  string $relation
     * @return string $data
     * @todo   optimize the code
     * @todo   build HAL within
     */
    protected function extractData($data, $params = [], $requireScalarFields = false, $type = 'all', $relation = '')
    {
        $modelName = strtolower($this->modelName);
        if (!empty($relation)) {
            $modelName = strtolower($relation);
        }

        $result = $this->prepareData($data, $params, $requireScalarFields, $type);
        $result = $this->prepareJsonApi($result, $type);

        return $result;
    }

    /**
     * This method handles data preparation by:
     * 1. Converting Resultset objects to arrays
     * 2. Filtering fields based on specified parameters
     * 3. Applying Access Control List (ACL) permissions to restrict field access
     * 4. Flattening model data structure
     * 5. Extracting and processing many-to-many relationships
     * 6. Removing duplicate entries and password fields
     *
     * @param  mixed  $data                The data to prepare.
     * @param  array  $params              User requested parameters.
     * @param  bool   $requireScalarFields Flag indicating whether scalar fields are required.
     * @param  string $type                The type of results required.
     * @return array The prepared data.
     */
    final protected function prepareData($data, $params, $requireScalarFields = true, $type = 'all')
    {
        $result = [];
        $acl = $this->getDI()->get('acl');

        if ($data['baseModel'] instanceof Resultset || $data['baseModel'] instanceof ResultStream) {
            $data['baseModel']->setHydrateMode(Resultset::HYDRATE_ARRAYS);

            foreach ($data['baseModel'] as $values) {
                $modelAlias = Util::extractClassFromNamespace($this->modelName);
                $this->removeSecureFields($values, $modelAlias);
                if (isset($params['fields']) && !empty($params['fields'])) {
                    $values = $this->updateFields($values, $params, $requireScalarFields);
                }

                // Apply ACL on fields.
                $this->applyACL($values, $params);

                // Only fields on which user has access become part of the response.
                $values = $this->filterFieldsByACL($acl->getAllowedFields(), $values);

                $this->flattenModelData($values, $result);
            }
        } elseif (is_array($data)) {
            $result = $data;
        }

        unset($data['baseModel']);
        $this->extractManyToManyRelationships($data, $result);
        $this->removeDuplicates($result);
        return $result;
    }

    /**
     * Applies field ACL permissions to the data.
     *
     * @param  array $values
     * @param  array $params
     * @return void
     */
    private function applyACL(&$values, $params)
    {
        $acl = $this->getDI()->get('acl');
        if (empty($acl->getAllowedFields())) {
            $modelAlias = Util::extractClassFromNamespace($this->modelName);
            $acl->applyACLOnFields($values, $modelAlias, $params);
        }
    }

    /**
     * Flattens the model data for easier processing.
     *
     * @param  array $values The model data to flatten.
     * @param  array $result Reference to the result array.
     * @return void
     */
    private function flattenModelData($values, &$result)
    {
        /**
         * First check whether there is any array of the current model or not. If its array then
         * convert its values to a temp array and remove it because this array will cause error
         * while creating the JSON API included array. The current model array as a result set can
         * be caused when User gives input to columns array of queryBuilder as "CurrentModel.*".
         */
        $modelName = Util::extractClassFromNamespace($this->modelName);
        if (isset($values[$modelName])) {
            $baseModelArray = $values[$modelName];
            unset($values[$modelName]);

            foreach ($baseModelArray as $attr => $value) {
                $values[$attr] = $value;
            }
        }

        foreach ($values as $attr => $value) {
            if (!isset($result[$values['id']])) {
                $result[$values['id']] = array();
            }

            if (is_array($value)) {
                $relDef = $this->di->get('metaManager')->getRelationshipMeta(Util::extractClassFromNamespace($this->modelName), $attr);
                if ($relDef['type'] == 'hasMany' || $relDef['type'] == 'hasManyToMany') {
                    if (!empty($value['id'])) {
                        $result[$values['id']][$attr][] = $value;
                    }
                } else {
                    $result[$values['id']][$attr] = $value;
                }
            } else {
                $result[$values['id']][$attr] = $value;
            }
        }
    }

    /**
     * Prepares JSON API response.
     *
     * @param  array  $result The data to prepare JSON API response from.
     * @param  string $type   The type of results required.
     * @return array The prepared JSON API response.
     */
    private function prepareJsonApi($result, $type)
    {
        $jsonApiOrg = ['data' => []];
        $count = 0;

        if ($type == 'all') {
            $this->handleAllResults($result, $jsonApiOrg, $count);
        } else {
            $this->handleSingleResult($result, $jsonApiOrg, $count);
        }

        if (!empty($jsonApiOrg['included'])) {
            $jsonApiOrg['included'] = array_values($jsonApiOrg['included']);
        }

        return $jsonApiOrg;
    }

    /**
     * Handles processing of all (array) results for JSON API response.
     *
     * @param  array $result     The result data to process.
     * @param  array $jsonApiOrg Reference to the JSON API response.
     * @param  int   $count      Reference to the count of processed results.
     * @return void
     */
    private function handleAllResults($result, &$jsonApiOrg, &$count)
    {
        foreach ($result as $object) {
            $modelName = Util::extractClassFromNamespace($this->modelName);
            $jsonApiOrg['data'][$count]['type'] = $modelName;

            foreach ($object as $attr => $val) {
                if (!is_array($val)) {
                    // process attributes
                    if ($attr == 'id') {
                        $jsonApiOrg['data'][$count]['id'] = $val;
                    } else {
                        $jsonApiOrg['data'][$count]['attributes'][$attr] = $val;
                    }
                } else {
                    // process relationships
                    $included = array();
                    if (isset($val['id'])) {
                        $jsonApiOrg['data'][$count]['relationships'][$attr] = array();
                        $relationDefinition = $this->di->get('metaManager')->getRelationshipMeta($modelName, $attr);
                        $relatedModelKey = 'relatedModel';
                        if ($relationDefinition['type'] == 'hasManyToMany') {
                            $relatedModelKey = 'secondaryModel';
                        }
                        $included['type'] = $jsonApiOrg['data'][$count]['relationships'][$attr]['data']['type'] = strtolower(Util::extractClassFromNamespace($relationDefinition[$relatedModelKey]));
                        $id = '';
                        $included['id'] = $jsonApiOrg['data'][$count]['relationships'][$attr]['data']['id'] = $val['id'];
                        $id = $val['id'];
                        unset($val['id']);

                        $included['attributes'] = $val;

                        $jsonApiOrg['included'][($this->modelName . $id)] = $included;
                    } else {
                        foreach ($val as $idx => $object) {
                            if (isset($object['id'])) {
                                $included = array();
                                $jsonApiOrg['data'][$count]['relationships'][$attr]['data'][$idx] = array();
                                $relationDefinition = $this->di->get('metaManager')->getRelationshipMeta($modelName, $attr);
                                $relatedCount = 0;
                                $relatedModelKey = 'relatedModel';
                                if ($relationDefinition['type'] == 'hasManyToMany' && isset($relationDefinition['secondaryModel'])) {
                                    $relatedModelKey = 'secondaryModel';
                                }
                                $included['type'] = $jsonApiOrg['data'][$count]['relationships'][$attr]['data'][$idx]['type'] = strtolower(Util::extractClassFromNamespace($relationDefinition[$relatedModelKey]));
                                $id = '';
                                $included['id'] = $jsonApiOrg['data'][$count]['relationships'][$attr]['data'][$idx]['id'] = $object['id'];
                                $id = $object['id'];
                                unset($object['id']);

                                $included['attributes'] = $object;
                                $jsonApiOrg['included'][($relationDefinition[$relatedModelKey] . $id)] = $included;
                            }
                        }
                    }
                }
            }
            $count++;
        }
    }

    /**
     * Handles processing of a single result (object) for JSON API response.
     *
     * @param  array $result     The result data to process.
     * @param  array $jsonApiOrg Reference to the JSON API response.
     * @param  int   $count      Reference to the count of processed results.
     * @return void
     */
    private function handleSingleResult($result, &$jsonApiOrg, $count)
    {
        foreach ($result as $object) {
            $modelName = Util::extractClassFromNamespace($this->modelName);
            $jsonApiOrg['data']['type'] = strtolower($modelName);

            foreach ($object as $attr => $val) {
                if (!is_array($val)) {
                    // process attributes
                    if ($attr == 'id') {
                        $jsonApiOrg['data']['id'] = $val;
                    } else {
                        $jsonApiOrg['data']['attributes'][$attr] = $val;
                    }
                } else {
                    // process relationships
                    if (isset($val['id'])) {
                        $included = array();
                        $jsonApiOrg['data']['relationships'][$attr] = array();
                        $relationDefinition = $this->di->get('metaManager')->getRelationshipMeta($modelName, $attr);
                        $relatedCount = 0;
                        $relatedModelKey = 'relatedModel';
                        if ($relationDefinition['type'] == 'hasManyToMany') {
                            $relatedModelKey = 'secondaryModel';
                        }
                        $included['type'] = $jsonApiOrg['data']['relationships'][$attr]['data']['type'] = strtolower(Util::extractClassFromNamespace($relationDefinition[$relatedModelKey]));
                        $id = '';
                        $included['id'] = $jsonApiOrg['data']['relationships'][$attr]['data']['id'] = $val['id'];
                        $id = $val['id'];
                        unset($val['id']);

                        $included['attributes'] = $val;
                        $jsonApiOrg['included'][($relationDefinition[$relatedModelKey] . $id)] = $included;
                    } else {
                        foreach ($val as $idx => $object) {
                            if (isset($object['id'])) {
                                $included = array();
                                $jsonApiOrg['data']['relationships'][$attr]['data'][$idx] = array();
                                $relationDefinition = $this->di->get('metaManager')->getRelationshipMeta($modelName, $attr);
                                $relatedCount = 0;
                                $relatedModelKey = 'relatedModel';
                                if ($relationDefinition['type'] == 'hasManyToMany') {
                                    $relatedModelKey = 'secondaryModel';
                                }
                                $included['type'] = $jsonApiOrg['data']['relationships'][$attr]['data'][$idx]['type'] = strtolower(Util::extractClassFromNamespace($relationDefinition[$relatedModelKey]));
                                $id = '';
                                $included['id'] = $jsonApiOrg['data']['relationships'][$attr]['data'][$idx]['id'] = $object['id'];
                                $id = $object['id'];
                                unset($object['id']);

                                $included['attributes'] = $object;
                                $jsonApiOrg['included'][($relationDefinition[$relatedModelKey] . $id)] = $included;
                            }
                        }
                    }
                }
            }
            $count++;
        }
    }

    /**
     * This function is used to extract hasManyToMany relationships and set each of
     * related data to its base model.
     *
     * @todo  Find some other solution instead of matching Resultset type.
     * @param array $data   Array containing relationship result sets.
     * @param array $result Array of result that(currently) contains basemodel data.
     */
    private function extractManyToManyRelationships($data, &$result)
    {
        //iterate many-many relationships
        foreach ($data as $relName => $relData) {

            //now extract and merge many-to-many with base model
            $relData->setHydrateMode(Resultset::HYDRATE_ARRAYS);

            $type = explode("\\", get_class($relData));
            $type = end($type);

            // This is used when User has not requested fields related to hasManyToMany relationship.
            if ($type == "Complex") {
                $this->setAllRelatedFieldsToBaseModel($result, $relData, $relName);
            }
            // This is used when User requested fields related to hasManyToMany relationship.
            elseif ($type == "Simple") {
                $this->setSomeRelatedFieldsToBaseModel($result, $relData, $relName);
            }
        }
    }

    /**
     * This function is used to set related data to base model with all related fields.
     *
     * @param array  $result  Array of result that(currently) contains basemodel data.
     * @param array  $relData Relationship result from database.
     * @param string $relName Name of the relationship.
     */
    public function setAllRelatedFieldsToBaseModel(&$result, $relData, $relName)
    {
        $relMeta = $this->di->get('metaManager')->getRelationshipMeta(Util::extractClassFromNamespace($this->modelName), $relName);
        $relatedModelName = Util::extractClassFromNamespace($relMeta['relatedModel']);
        $secondaryModelName = Util::extractClassFromNamespace($relMeta['secondaryModel']);
        $rhsKey = $relMeta['rhsKey'];

        //iterate each relationship
        foreach ($relData as $model) {
            $modelId = $model[$relatedModelName][$rhsKey];
            if ($result[$modelId]) {
                unset($model[$relatedModelName]);
                $this->removeSecureFields($model, $secondaryModelName);
                $result[$modelId][$relName][] = $model;
            }
        }
    }

    /**
     * This function is used to set related data to base model with some requested related fields. In this
     * we'll get result set in a form of scalar field, not as a object representing model.
     *
     * @param array  $result  Array of result that(currently) contains basemodel data.
     * @param array  $relData Relationship result from database.
     * @param string $relName Name of the relationship.
     */
    public function setSomeRelatedFieldsToBaseModel(&$result, $relData, $relName)
    {
        $relatedModel = [];
        $relMeta = $this->di->get('metaManager')->getRelationshipMeta(Util::extractClassFromNamespace($this->modelName), $relName);

        foreach ($relData as $model) {
            $lhsKey = $relMeta['lhsKey'];
            $rhsKey = $relMeta['rhsKey'];

            // iterate model attributes
            foreach ($model as $key => $value) {

                //we shouldn't have to pass middle table information to user, that's why this check is created.
                ($key != $lhsKey && $key != $rhsKey) && ($relatedModel[$model['id']][$key] = $value);
            }

            if ($result[$model[$rhsKey]]) {
                $secondaryModel = $relatedModel[$model[$lhsKey]];
                $result[$model[$rhsKey]][$relName][] = $secondaryModel;
            }
        }
    }

    /**
     * If there are multiple hasMany relationships in the result of a query
     * then we run into the issue of getting more rows with duplicate data even
     * for the related entities this function is used to remove the duplicate
     * entries before they are processes further
     *
     * @param  array $array
     * @return void
     */
    private function removeDuplicates(array &$array)
    {
        foreach ($array as $id => &$obj) {
            foreach ($obj as $attr => &$data) {
                if (is_array($data) && isset($data['0'])) {
                    $temp = array();
                    foreach ($data as $relatedIndex => &$relatedData) {
                        if (isset($relatedData['id'])) {
                            $temp[$relatedData['id']] = $relatedData;
                            unset($data[$relatedIndex]);
                        }
                    }
                    $data = array_values(array_merge($data, $temp));
                }
            }
        }
    }

    /**
     * This function is called when user requested some specific fields. If a related model field is requested then by
     * default Phalcon consider it as a scalar field and we have no way to map this field into the object of related
     * model. That's why for the requested related model fields we have used alias e.g. members_username. So for that
     * purpose we map related model fields into the array with the key of relationship name. e.g. this function will
     * convert [members_username=>"Rana Nouman"] to ["members" => ["username"=> "Rana Nouman"]].
     *
     * @method updateFields
     * @param  $values               Array of values retreived against the model and/or related model from the database.
     * @param  $params               Array of user requested parameters.
     * @param  $requiredScalarFields Boolean flag that represents that scalar fields are required or not.
     *                               If not required then that field will be added into the object.
     * @return array
     */
    private function updateFields($values, $params, $requireScalarFields)
    {
        $updatedValues = [];
        $aliasRegex = '/\b\w+\sAS\s\w+\b/';
        foreach ($values as $fieldName => $value) {
            if (str_contains($fieldName, "_")) {
                list($relName, $relfieldName) = explode("_", $fieldName);

                // Check if user has given alias for the field or not, if given then use that one.
                foreach ($params['fields'] as $requestedField) {
                    if (
                        preg_match($aliasRegex, strtoupper($requestedField))
                        && str_contains($requestedField, str_replace("_", ".", $fieldName))
                    ) {
                        list(,, $alias) = explode(" ", $requestedField);
                        $relfieldName = $alias;
                    }
                }

                // If scalar fields are not required then if condition will work.
                if (in_array($relName, $params['rels']) && !$requireScalarFields) {
                    $updatedValues[$relName][$relfieldName] = $value;
                } else {
                    $updatedValues[$relfieldName] = $value;
                }
            } else {
                $updatedValues[$fieldName] = $value;
            }
        }
        return $updatedValues;
    }

    /**
     * Keep only fields the user is allowed to see. Denied attributes are omitted
     * (key absent), not nulled.
     *
     * @method filterFieldsByACL
     * @param  array $allowedFields
     * @param  array $values
     * @return array
     */
    protected function filterFieldsByACL($allowedFields, $values)
    {
        $filteredValues = [];
        $allowedLookup = [];

        foreach ($allowedFields as $key => $value) {
            if (is_int($key)) {
                $allowedLookup[$value] = true;
            } else {
                $allowedLookup[$key] = true;
                $allowedLookup[$value] = true;
            }
        }

        foreach ($values as $key => $value) {
            if (getType($value) === "array") {
                $nested = [];
                foreach ($value as $fieldName => $fieldValue) {
                    $field = "{$key}.{$fieldName}";
                    if (isset($allowedLookup[$field])) {
                        $nested[$fieldName] = $fieldValue;
                    }
                }
                if (!empty($nested)) {
                    $filteredValues[$key] = $nested;
                }
            } elseif (isset($allowedLookup[$key])) {
                $filteredValues[$key] = $value;
            } else {
                $modelName = Util::extractClassFromNamespace($this->modelName);
                $field = "{$modelName}.{$key}";
                if (isset($allowedLookup[$field])) {
                    $filteredValues[$key] = $value;
                }
                // else omit
            }
        }

        return $filteredValues;
    }

    /**
     * Returns the OAuth2 request for the current request (a sub-request's own
     * body and headers when one is running).
     *
     * @return \OAuth2\Request The OAuth2 request object.
     */
    public function getOAuthRequest()
    {
        return \Gaia\Core\MVC\Http\OAuthRequestFactory::fromHttpRequest($this->request);
    }

    /**
     * Returns an OAuth server object.
     *
     * @param  \OAuth2\Request $request The OAuth2 request object.
     * @param  array           $config  The configuration options for the OAuth server (optional).
     * @return \Gaia\Libraries\Authorization\OAuthServer The OAuth server object.
     */
    protected function getOAuthServer($request, $config = [])
    {
        return new \Gaia\Libraries\Authorization\OAuthServer($request, $config);
    }

    /**
     * Returns the controller name.
     *
     * @return string The controller name.
     */
    public function getControllerName()
    {
        return $this->controllerName;
    }

    /**
     * Exports data to CSV files and creates a ZIP archive.
     *
     * @param  array  $data   The data to be exported.
     * @param  array  $params Parameters for data preparation and export.
     * @param  object $model  The model instance related to the data.
     * @return \Phalcon\Http\Response The response containing the result of the export operation.
     */
    protected function exportData($data, $params, $model)
    {
        $data = $this->prepareData($data, $params, false);
        $moduleName = Util::extractClassFromNamespace($this->modelName);
        $metadata = $this->di->get('metaManager')->getModelMeta($moduleName);

        $csvFiles = Csv::prepareCsvFiles($moduleName, $data, $metadata, $params['rels'], $model);
        list($zipPath, $zipFileName) = Zip::createZipArchive($csvFiles, $moduleName, true);

        // Create an upload record for the zip file
        $upload = new \Gaia\MVC\Models\Upload();
        $upload->id = create_guid();
        $upload->name = $zipFileName;
        $upload->filePath = $zipPath;
        $upload->fileMime = 'application/zip';
        $upload->fileSize = filesize($zipPath);
        $upload->relatedId = 'export';
        $upload->relatedTo = 'export';
        $upload->status = 'uploaded';
        $upload->dateCreated = date('Y-m-d H:i:s');
        $upload->save();

        // Create a download token
        $downloadToken = new \Gaia\MVC\Models\Downloadtoken();
        $downloadToken->id = create_guid();
        $downloadToken->downloadToken = md5(uniqid(rand(), true));
        $downloadToken->expires = date('Y-m-d H:i:s', strtotime('+24 hours'));
        $downloadToken->createdBy = $GLOBALS['currentUser']->id;
        $downloadToken->dateCreated = date('Y-m-d H:i:s');
        $downloadToken->uploadId = $upload->id;
        $downloadToken->relatedTo = 'export';
        $downloadToken->save();

        // Generate download URL
        $baseUrl = $this->di->get('config')->application->baseUri ?? '';
        $downloadUrl = $baseUrl . '/download/get/' . $downloadToken->downloadToken;

        // Return JSON response with download URL
        $response = new Response();
        $response->setJsonContent(
            [
                'status' => 'success',
                'message' => 'Export generated successfully',
                'download_url' => $downloadUrl,
                'expires_in' => '24 hours'
            ]
        );

        return $response;
    }

    /**
     * Updates the parameters for exporting data based on the request.
     *
     * This function modifies the given parameters to include the necessary conditions
     * for exporting data. It handles two scenarios:
     * 1. Exporting all records based on a search query.
     * 2. Exporting specific records based on provided module IDs.
     *
     * @param  array $params The parameters to be updated for export.
     * @return array The updated parameters with the necessary conditions for export.
     * @throws \Gaia\Exception\Exception If the search query is missing when exporting all records,
     *                                   or if module IDs are missing when exporting specific records.
     */
    protected function updateParamsForExport($params)
    {
        $moduleIds = $this->request->get('ids') ?? array();
        $selectAll = filter_var($this->request->get('selectAll'), FILTER_VALIDATE_BOOLEAN) ?? false;
        $modelAlias = Util::extractClassFromNamespace($this->modelName);

        $additionalQuery = method_exists($this, 'getAdditionalQueryForExport') ? $this->getAdditionalQueryForExport() : null;

        // Select all records based on a search query
        if ($selectAll) {
            if (!empty($params['where'])) {
                $query = $params['where'];
                $params['where'] = isset($additionalQuery) ? "($query AND $additionalQuery)" : $query;
                return $params;
            } else {
                throw new \Gaia\Exception\Exception('Search query is required for exporting all records');
            }
        }

        // Export specific records based on provided IDs
        if (!empty($moduleIds)) {
            $moduleIds = explode(',', $moduleIds);
        } else {
            throw new \Gaia\Exception\Exception("$modelAlias ids are required for export");
        }

        // Prepare the query to export specific records
        $implodedModuleIds = implode("','", $moduleIds);
        $query = "(($modelAlias.id CONTAINS $implodedModuleIds))";
        $query = isset($additionalQuery) ? "($query AND $additionalQuery)" : $query;
        $params['where'] = $query;
        return $params;
    }

    /**
     * Masks secure fields (like passwords) with asterisks in both model fields
     * and related model fields. Also handles nested relationships.
     *
     * @param array  &$values    Reference to array of model values to process
     * @param string $modelAlias The alias/name of the current model
     *
     * @return void
     */
    private function removeSecureFields(&$values, $modelAlias)
    {
        foreach ($values as $key => $value) {
            if (!is_array($value)) {
                if ($this->isSecureField($modelAlias, $key)) {
                    $this->maskSecureField($key, $values);
                }

                if (str_contains($key, "_")) {
                    list($relName, $relField) = explode("_", $key);
                    $relatedModelName = $this->di->get('metaManager')->getRelatedModelName($modelAlias, $relName);
                    if ($this->isSecureField($relatedModelName, $relField)) {
                        $this->maskSecureField($key, $values);
                    }
                }
            } else {
                if ($modelAlias !== $key) {
                    $relatedModelName = $this->di->get('metaManager')->getRelatedModelName($modelAlias, $key);
                    foreach ($value as $relField => $relValue) {
                        if ($this->isSecureField($relatedModelName, $relField)) {
                            $this->maskSecureField($relField, $values[$key]);
                        }
                    }
                }
            }
        }
    }

    /**
     * Checks if a field is marked as secure in the model metadata.
     *
     * @param  string $modelName The name of the model to check
     * @param  string $fieldName The name of the field to check
     * @return bool Returns true if the field is marked as secure, false otherwise
     */
    private function isSecureField($modelName, $fieldName)
    {
        $modelMetadata = $this->di->get('metaManager')->getModelMeta($modelName);
        return isset($modelMetadata['fields'][$fieldName]['secure']) && $modelMetadata['fields'][$fieldName]['secure'];
    }

    /**
     * Masks a secure field value with asterisks.
     *
     * @param  string $key    The field key/name to mask
     * @param  array  &$value Reference to array containing the field value to mask
     * @return void
     */
    private function maskSecureField($key, &$value)
    {
        $value[$key] = "********";
    }

    /**
     * Records the current UTC timestamp as the user's last activity.
     *
     * @param  string $userId
     * @return void
     */
    private function trackLastActivity($userId)
    {
        $user = \Gaia\MVC\Models\User::findFirst("id = '$userId'");
        if ($user) {
            $user->lastActivityAt = gmdate('Y-m-d H:i:s');
            $user->save();
        }
    }
}
