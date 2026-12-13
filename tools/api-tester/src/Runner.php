<?php

namespace ApiTester;

class Runner
{
    private $baseUri;
    private $apisPath;
    private $fixturesPath;
    private $reportPath;
    private $filter;
    private $hermesUrl;
    private $mailSink;
    private $client;
    private $fixtures;
    private $asserter;
    private $hermesObserver;
    private $token;
    private $tokens = [];
    private $hermesHealthyChecked = false;
    private $recordBodies;
    private $runId;
    private $drain;

    public function __construct($baseUri, $apisPath, $fixturesPath, $reportPath, $filter = null, $hermesUrl = null, $mailUrl = null, $recordBodies = false)
    {
        $this->recordBodies = (bool) $recordBodies;
        $this->baseUri = $baseUri;
        $this->apisPath = $apisPath;
        $this->fixturesPath = $fixturesPath;
        $this->reportPath = $reportPath;
        $this->filter = $filter;
        $this->hermesUrl = $hermesUrl ? rtrim($hermesUrl, '/') : null;
        $this->client = new HttpClient($baseUri);
        $this->fixtures = new Fixtures($fixturesPath);
        $this->asserter = new Asserter();
        $this->drain = new WorkerDrain();
        if ($this->hermesUrl) {
            $this->hermesObserver = new HermesObserver($this->hermesUrl);
        }
        if ($mailUrl) {
            $this->mailSink = new MailSink($mailUrl);
        }
    }

    public function run()
    {
        try {
            $cases = (new Catalog($this->apisPath))->cases();
        } catch (\RuntimeException $e) {
            fwrite(STDERR, $e->getMessage() . "\n");
            return 1;
        }

        // Unique per suite run so unique-constrained fields (e.g. tags.tag) survive
        // soft-deleted leftovers from prior runs without requiring DB re-seed.
        $this->runId = bin2hex(random_bytes(4));
        $this->fixtures->setValue('runId', $this->runId);

        $results = [];
        $passed = 0;
        $failed = 0;
        $skipped = 0;
        $stoppedAt = null;

        foreach ($cases as $api) {
            $id = isset($api['id']) ? $api['id'] : ($api['method'] . ' ' . $api['path']);
            if ($this->filter !== null && $this->filter !== '') {
                $haystack = $id . ' ' . (isset($api['path']) ? $api['path'] : '') . ' ' . (isset($api['resource']) ? $api['resource'] : '');
                $matched = false;
                foreach (preg_split('/\|/', $this->filter) as $term) {
                    $term = trim($term);
                    if ($term !== '' && stripos($haystack, $term) !== false) {
                        $matched = true;
                        break;
                    }
                }
                if (!$matched) {
                    continue;
                }
            }

            if (isset($api['enabled']) && $api['enabled'] === false) {
                $skipped++;
                $results[] = [
                    'id' => $id,
                    'status' => 'skipped',
                    'reason' => isset($api['skipReason']) ? $api['skipReason'] : 'disabled',
                ];
                echo "SKIP {$id}\n";
                continue;
            }

            try {
                $caseResult = $this->runCase($api);
            } catch (\Exception $e) {
                $caseResult = [
                    'id' => $id,
                    'status' => 'failed',
                    'failures' => [$e->getMessage()],
                ];
            }

            if ($caseResult['status'] === 'passed') {
                $passed++;
                echo "PASS {$id}\n";
            } elseif ($caseResult['status'] === 'skipped') {
                $skipped++;
                echo "SKIP {$id}\n";
            } else {
                $failed++;
                echo "FAIL {$id}\n";
                foreach ($caseResult['failures'] as $failure) {
                    echo "  - {$failure}\n";
                }
            }
            $results[] = $caseResult;

            // A precondition case (e.g. the service the catalog needs is up): the rest would only fail the same way
            if ($caseResult['status'] === 'failed' && !empty($api['stopOnFailure'])) {
                $stoppedAt = $id;
                echo "STOP {$id} failed: the remaining cases were not run\n";
                break;
            }
        }

        $report = [
            'generatedAt' => gmdate('c'),
            'baseUri' => $this->baseUri,
            'apisFile' => $this->apisPath,
            'fixturesFile' => $this->fixturesPath,
            'hermesUrl' => $this->hermesUrl,
            'runId' => $this->runId,
            'recordBodies' => $this->recordBodies,
            'stoppedAt' => $stoppedAt,
            'summary' => [
                'passed' => $passed,
                'failed' => $failed,
                'skipped' => $skipped,
                'totalExecuted' => $passed + $failed,
            ],
            'results' => $results,
        ];

        $dir = dirname($this->reportPath);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        // Case data and messages can carry bytes from binary responses: substitute them
        // rather than lose the whole report
        $json = json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($json === false) {
            fwrite(STDERR, "Could not encode the report: " . json_last_error_msg() . "\n");
            return 1;
        }
        file_put_contents($this->reportPath, $json . "\n");

        echo "\nSummary: {$passed} passed, {$failed} failed, {$skipped} skipped\n";
        echo "Report: {$this->reportPath}\n";

        return $failed > 0 ? 1 : 0;
    }

    private function runCase(array $api)
    {
        $id = isset($api['id']) ? $api['id'] : ($api['method'] . ' ' . $api['path']);
        $method = strtoupper($api['method']);
        $path = $this->fixtures->resolve($api['path']);

        if (strpos($path, '{') !== false) {
            return [
                'id' => $id,
                'status' => 'skipped',
                'reason' => 'Unresolved path placeholders; update fixtures values',
                'request' => ['method' => $method, 'path' => $path],
            ];
        }

        $options = [];
        if (!empty($api['query'])) {
            $options['query'] = $this->fixtures->resolve($api['query']);
        }
        if (isset($api['body'])) {
            $options['json'] = $this->fixtures->resolve($api['body']);
        } elseif (isset($api['form'])) {
            $options['form'] = $this->fixtures->resolve($api['form']);
        }

        $needsAuth = !isset($api['auth']) || $api['auth'] !== false;
        $token = null;
        if ($needsAuth) {
            $authProfile = null;
            if (isset($api['auth']) && is_string($api['auth']) && $api['auth'] !== '') {
                $authProfile = $api['auth'];
            }
            $token = $this->getToken($authProfile);
            $options['headers'] = ['Authorization' => 'Bearer ' . $token];
        }

        // Extra request headers (e.g. traceparent, Origin); Authorization stays the profile's.
        if (!empty($api['headers']) && is_array($api['headers'])) {
            $existing = isset($options['headers']) ? $options['headers'] : [];
            $extra = $this->fixtures->resolve($api['headers']);
            if (isset($existing['Authorization'])) {
                foreach (array_keys($extra) as $name) {
                    if (strcasecmp((string) $name, 'Authorization') === 0) {
                        unset($extra[$name]);
                    }
                }
            }
            $options['headers'] = $extra + $existing;
        }

        // Token endpoint special form body for oauth
        if (isset($api['resource']) && $api['resource'] === 'token' && $method === 'POST' && !isset($api['form'])) {
            $auth = $this->fixtures->authConfig();
            if ($auth['clientSecret'] === '' || $auth['email'] === '' || $auth['password'] === '') {
                return [
                    'id' => $id,
                    'status' => 'skipped',
                    'reason' => 'Missing auth env/fixtures for token request',
                ];
            }
            $options = [
                'form' => [
                    'grant_type' => 'password',
                    'client_id' => $auth['clientId'],
                    'client_secret' => $auth['clientSecret'],
                    'email' => $auth['email'],
                    'password' => $auth['password'],
                ],
            ];
        }

        $hermes = isset($api['hermes']) && is_array($api['hermes']) ? $api['hermes'] : null;
        $expectEvents = ($hermes && !empty($hermes['expect']) && is_array($hermes['expect']))
            ? $this->fixtures->resolve($hermes['expect'])
            : null;
        $absentEvents = ($hermes && !empty($hermes['absent']) && is_array($hermes['absent']))
            ? $this->fixtures->resolve($hermes['absent'])
            : [];
        if ($expectEvents === null && $absentEvents) {
            $expectEvents = [];
        }

        $observer = null;
        if ($expectEvents !== null) {
            if ($hermes && array_key_exists('requireUp', $hermes) && $hermes['requireUp'] === false) {
                throw new \RuntimeException("Case {$id}: hermes.expect cannot be used with hermes.requireUp=false");
            }
            if (!$this->hermesUrl || !$this->hermesObserver) {
                throw new \RuntimeException(
                    "Case {$id} declares hermes.expect but --hermes-url was not provided"
                );
            }
            if ($token === null) {
                throw new \RuntimeException("Case {$id}: hermes.expect requires an authenticated case");
            }
            $this->ensureHermesHealthy();
            $timeoutMs = isset($hermes['timeoutMs']) ? (int) $hermes['timeoutMs'] : 5000;
            // hermes.observer: the auth profile of the listening socket, when it
            // is not the writer (e.g. serviceRuntime on the runtimes scope).
            $observerToken = !empty($hermes['observer']) ? $this->getToken($hermes['observer']) : $token;
            $observer = $this->hermesObserver->arm($observerToken, $expectEvents, $timeoutMs, $absentEvents);
        }

        $mail = isset($api['mail']) && is_array($api['mail']) ? $this->fixtures->resolve($api['mail']) : null;
        if ($mail !== null) {
            if (!$this->mailSink) {
                throw new \RuntimeException("Case {$id} declares mail but --mail-url was not provided");
            }
            $this->mailSink->assertHealthy();
        }

        try {
            $response = $this->client->request($method, $path, $options);
            $expects = isset($api['expects']) ? $api['expects'] : ['status' => 200, 'shape' => 'json'];
            $expects = $this->fixtures->resolve($expects);
            $failures = $this->asserter->assert($expects, $response);
            // drain: lanes the runtime's worker runs after the request, before the effects are checked (Runtime D-009).
            if (empty($failures) && isset($api['drain'])) {
                $failures = $this->drain->run($api['drain']);
            }
            if (empty($failures)) {
                $this->asserter->rememberCase($id, $response);
            }

            if (empty($failures) && !empty($api['store'])) {
                $this->storeRuntimeValues($api['store'], $response);
            }

            if ($mail !== null && empty($failures)) {
                $failures = $this->assertMail($mail);
            }

            if ($observer !== null && empty($failures)) {
                try {
                    $matched = $observer['finish']();
                    $hermesFailures = $this->assertHermesEnvelopes($expectEvents, $matched);
                    $failures = array_merge($failures, $hermesFailures);
                } catch (\Exception $e) {
                    $failures[] = $e->getMessage();
                }
            } elseif ($observer !== null) {
                $observer['cancel']();
            }
        } catch (\Exception $e) {
            if ($observer !== null) {
                $observer['cancel']();
            }
            throw $e;
        }

        $result = [
            'id' => $id,
            'status' => empty($failures) ? 'passed' : 'failed',
            'request' => [
                'method' => $method,
                'url' => $response['url'],
            ],
            'response' => [
                'status' => $response['status'],
                'bodyPreview' => $this->preview($response['body']),
            ],
            'expects' => $expects,
            'failures' => $failures,
        ];
        if ($this->recordBodies) {
            // The catalog path (before placeholders are resolved) groups cases per endpoint.
            $result['endpoint'] = $method . ' ' . $api['path'];
            $result['response'] = array_merge($result['response'], ResponseRecord::fromResponse($response));
        }
        return $result;
    }

    /**
     * Check the sink received the message a case expects.
     *
     * Expectation keys: to (required), fromEmail, fromName, subject,
     * bodyContains (list, matched against the HTML and text parts), timeoutMs.
     */
    private function assertMail(array $expect)
    {
        $timeoutMs = isset($expect['timeoutMs']) ? (int) $expect['timeoutMs'] : 5000;
        $messages = $this->mailSink->messagesTo($expect['to'], isset($expect['subject']) ? $expect['subject'] : null, $timeoutMs);
        if (count($messages) !== 1) {
            return ['Mail sink holds ' . count($messages) . ' message(s) for ' . $expect['to'] . ', expected exactly 1'];
        }

        $message = $messages[0];
        $failures = [];
        $recipients = array_map(function ($to) {
            return isset($to['Address']) ? $to['Address'] : '';
        }, isset($message['To']) ? $message['To'] : []);
        if ($recipients !== [$expect['to']]) {
            $failures[] = 'Mail recipients ' . json_encode($recipients) . ' != ' . json_encode([$expect['to']]);
        }
        foreach (['fromEmail' => 'Address', 'fromName' => 'Name'] as $key => $field) {
            $actual = isset($message['From'][$field]) ? $message['From'][$field] : null;
            if (isset($expect[$key]) && $actual !== $expect[$key]) {
                $failures[] = "Mail {$key} " . json_encode($actual) . ' != ' . json_encode($expect[$key]);
            }
        }
        if (isset($expect['subject']) && (!isset($message['Subject']) || $message['Subject'] !== $expect['subject'])) {
            $failures[] = 'Mail subject ' . json_encode(isset($message['Subject']) ? $message['Subject'] : null)
                . ' != ' . json_encode($expect['subject']);
        }
        $content = (isset($message['HTML']) ? $message['HTML'] : '') . "
" . (isset($message['Text']) ? $message['Text'] : '');
        $needles = isset($expect['bodyContains']) ? $expect['bodyContains'] : [];
        foreach ($needles as $needle) {
            if (strpos($content, $needle) === false) {
                $failures[] = 'Mail body does not contain ' . json_encode($needle);
            }
        }

        return $failures;
    }

    private function ensureHermesHealthy()
    {
        if ($this->hermesHealthyChecked || !$this->hermesObserver) {
            return;
        }
        $this->hermesObserver->assertHealthy();
        $this->hermesHealthyChecked = true;
    }

    /**
     * Soft-check matched envelopes against expect entries (order-independent).
     */
    private function assertHermesEnvelopes(array $expectEvents, array $matched)
    {
        $failures = [];
        if (count($matched) < count($expectEvents)) {
            $failures[] = 'Hermes matched fewer events than expected ('
                . count($matched) . ' < ' . count($expectEvents) . ')';
            return $failures;
        }

        $remaining = $matched;
        foreach ($expectEvents as $index => $expect) {
            $foundAt = null;
            foreach ($remaining as $i => $envelope) {
                if ($this->envelopeMatchesExpect($envelope, $expect)) {
                    $foundAt = $i;
                    break;
                }
            }
            if ($foundAt === null) {
                $failures[] = 'Hermes missing expected event #' . $index . ': ' . json_encode($expect);
                continue;
            }
            unset($remaining[$foundAt]);
            $remaining = array_values($remaining);
        }

        return $failures;
    }

    private function envelopeMatchesExpect(array $envelope, array $expect)
    {
        if (isset($expect['eventName']) && (!isset($envelope['eventName']) || $envelope['eventName'] !== $expect['eventName'])) {
            return false;
        }
        if (isset($expect['projectId']) && (!isset($envelope['projectId']) || $envelope['projectId'] !== $expect['projectId'])) {
            return false;
        }
        if (isset($expect['resourceType'])) {
            $type = isset($envelope['resource']['type']) ? $envelope['resource']['type'] : null;
            if ($type !== $expect['resourceType']) {
                return false;
            }
        }
        if (isset($expect['resourceId'])) {
            $id = isset($envelope['resource']['id']) ? $envelope['resource']['id'] : null;
            if ((string) $id !== (string) $expect['resourceId']) {
                return false;
            }
        }
        return true;
    }

    /**
     * Persist values from a successful response into fixtures for later cases.
     *
     * Supported selectors:
     * - data.id
     * - data.attributes.<field>
     * - any other dotted path to a scalar, e.g. docassistId in an error body
     *
     * Example:
     *   "store": { "runtime.milestoneId": "data.id" }
     */
    private function storeRuntimeValues(array $storeMap, array $response)
    {
        $json = isset($response['json']) ? $response['json'] : null;
        if (!is_array($json)) {
            return;
        }

        foreach ($storeMap as $fixtureKey => $selector) {
            $value = $this->extractBySelector($json, $selector);
            if (is_string($value)) {
                // Some CHAR columns (e.g. savedsearch id/projectId) return padded values.
                $value = trim($value);
            }
            if ($value === null || $value === '') {
                throw new \RuntimeException(
                    "Unable to store '{$fixtureKey}' from selector '{$selector}'"
                );
            }
            $this->fixtures->setValue($fixtureKey, $value);
        }
    }

    private function extractBySelector(array $json, $selector)
    {
        if ($selector === 'data.id') {
            return isset($json['data']['id']) ? $json['data']['id'] : null;
        }
        if (strpos($selector, 'data.attributes.') === 0) {
            $field = substr($selector, strlen('data.attributes.'));
            return isset($json['data']['attributes'][$field]) ? $json['data']['attributes'][$field] : null;
        }
        // Any other dotted path into the body, e.g. "docassistId" from an error body.
        $value = $json;
        foreach (explode('.', (string) $selector) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                return null;
            }
            $value = $value[$key];
        }
        return is_scalar($value) ? $value : null;
    }

    private function getToken($profile = null)
    {
        $cacheKey = ($profile === null || $profile === '') ? '__default__' : $profile;
        if (!empty($this->tokens[$cacheKey])) {
            return $this->tokens[$cacheKey];
        }

        // Keep legacy single-token cache in sync for default profile.
        if ($cacheKey === '__default__' && !empty($this->token)) {
            $this->tokens[$cacheKey] = $this->token;
            return $this->token;
        }

        $auth = $this->fixtures->authConfig($profile);
        if ($auth['grantType'] === 'client_credentials') {
            if ($auth['clientId'] === '' || $auth['clientSecret'] === '') {
                throw new \RuntimeException("Auth profile {$profile} needs a clientId and clientSecret");
            }
            $form = [
                'grant_type' => 'client_credentials',
                'client_id' => $auth['clientId'],
                'client_secret' => $auth['clientSecret'],
            ];
        } else {
            if ($auth['clientSecret'] === '' || $auth['email'] === '' || $auth['password'] === '') {
                throw new \RuntimeException(
                    'Auth required but missing API_TEST_CLIENT_SECRET / API_TEST_EMAIL / API_TEST_PASSWORD'
                    . ($profile ? " (profile: {$profile})" : '')
                );
            }
            $form = [
                'grant_type' => 'password',
                'client_id' => $auth['clientId'],
                'client_secret' => $auth['clientSecret'],
                'email' => $auth['email'],
                'password' => $auth['password'],
            ];
        }

        $response = $this->client->request('POST', $auth['tokenPath'], ['form' => $form]);

        if ($response['status'] !== 200 || empty($response['json']['access_token'])) {
            throw new \RuntimeException(
                'Unable to acquire access token (status ' . $response['status'] . '): ' .
                $this->preview($response['body'])
            );
        }

        $this->tokens[$cacheKey] = $response['json']['access_token'];
        if ($cacheKey === '__default__') {
            $this->token = $this->tokens[$cacheKey];
        }
        return $this->tokens[$cacheKey];
    }

    private function preview($body)
    {
        $body = (string) $body;
        if (strlen($body) <= 500) {
            return $body;
        }
        return substr($body, 0, 500) . '...';
    }
}
