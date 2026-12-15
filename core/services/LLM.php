<?php

namespace Gaia\Services;

use Gaia\Exception\AresRequestException;
use Gaia\Libraries\Telemetry\ClientSpanMiddleware;
use Gaia\Libraries\Telemetry\CurrentTrace;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;

/**
 * This service handles communication with external LLM (Large Language Model) services
 * for AI-powered functionality. It provides methods to generate issue plans and test
 * connectivity with the LLM service endpoint.
 *
 * The service uses Guzzle HTTP client to make REST API calls to the configured
 * LLM service URL and handles various error scenarios gracefully.
 *
 * @package  Gaia\Services
 * @category Service
 * @license  http://www.gnu.org/licenses/agpl.html AGPLv3
 * @author Rana Nouman <ranamnouman@gmail.com>
 */
class LLM
{
    /**
     * HTTP client instance for making API requests
     *
     * @var Client
     */
    protected $client;

    /**
     * Base URL for the LLM service endpoint
     *
     * @var string
     */
    protected $llmServiceUrl;

    /**
     * Connect timeout in seconds for a doc assist hand-off: the user's request waits on it
     */
    const DOC_ASSIST_CONNECT_TIMEOUT = 1.0;

    /**
     * Total timeout in seconds for a doc assist hand-off
     */
    const DOC_ASSIST_TIMEOUT = 5.0;

    /**
     * The fields of a doc assist hand-off, in the order Ares documents them
     */
    const DOC_ASSIST_FIELDS = ['requestId', 'docId', 'projectId', 'kind', 'prompt', 'agentId', 'actedFor'];

    /**
     * Constructor initializes the LLM service with HTTP client and service URL
     *
     * Sets up the Guzzle HTTP client with appropriate timeout configurations
     * and retrieves the LLM service URL from environment variables with
     * a fallback to the default service endpoint.
     *
     * @param Client|null $client the HTTP client; built from the environment when null
     */
    public function __construct(?Client $client = null)
    {
        $this->llmServiceUrl = rtrim(getenv('LLM_SERVICE_URL') ?: 'http://ares:8000', '/');

        $this->client = $client ?: new Client([
            'timeout' => 120.0,
            'connect_timeout' => 5.0,
            // A client span per call, under the current request's or job's span.
            'handler' => ClientSpanMiddleware::stack('ares', true),
        ]);
    }

    /**
     * This function is used to generate an issue plan using the LLM service.
     *
     * The method sends issue details to the LLM service endpoint and processes
     * the response to generate comprehensive planning data. It handles various
     * HTTP status codes and exceptions to ensure robust error handling.
     *
     * @method generateIssuePlan
     * @param array $issueDetails Array containing issue information (projectName, issueDescription, issueSubject)
     *
     * @return array|null Returns the generated plan data as array or null on failure
     * @throws \GuzzleHttp\Exception\RequestException When HTTP request fails
     * @throws \Exception When unexpected errors occur during processing
     */
    public function generateIssuePlan($issueDetails)
    {
        try {
            $response = $this->client->post($this->llmServiceUrl . '/planissue', [
                'headers' => $this->headers(),
                'json' => [
                    'issueDetails' => $issueDetails
                ]
            ]);

            $statusCode = $response->getStatusCode();

            if ($statusCode === 200) {
                $body = json_decode($response->getBody()->getContents(), true);
                return $body;
            } else {
                error_log("LLM service returned status code: " . $statusCode);
                return null;
            }
        } catch (\GuzzleHttp\Exception\RequestException $e) {
            error_log("Error calling LLM service: " . $e->getMessage());
            return null;
        } catch (\Exception $e) {
            error_log("Unexpected error calling LLM service: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Hand an accepted Docassist request to Clio in Ares: POST /clio/requests, which answers 202 once Clio has it.
     * Clio reports progress and the end by updating the Docassist row itself; nothing comes back here but the 202.
     * The timeouts are short because the user's create waits on this call. The prompt is never logged.
     *
     * @param array $request requestId, docId, projectId, kind, prompt, blockIds (optional list), agentId and actedFor (the requesting user)
     * @return void
     * @throws AresRequestException When Ares is unavailable (no answer in time, 5xx, 408, 429) or refuses the request (any
     *                              other status than 202)
     */
    public function requestDocAssist(array $request): void
    {
        $payload = [];
        foreach (self::DOC_ASSIST_FIELDS as $field) {
            $payload[$field] = $request[$field] ?? null;
        }
        // The selection: a list of block ids, empty when the person selected nothing.
        $payload['blockIds'] = array_values((array) ($request['blockIds'] ?? []));

        try {
            $response = $this->client->post($this->llmServiceUrl . '/clio/requests', [
                'headers' => $this->headers(),
                'json' => $payload,
                'connect_timeout' => self::DOC_ASSIST_CONNECT_TIMEOUT,
                'timeout' => self::DOC_ASSIST_TIMEOUT,
                'http_errors' => false,
                'allow_redirects' => false,
            ]);
        } catch (GuzzleException | \InvalidArgumentException $e) {
            error_log('Ares doc assist ' . $payload['requestId'] . ': no response (' . get_class($e) . ')');
            throw new AresRequestException('Ares did not answer in time.', false, $e);
        }

        $status = $response->getStatusCode();
        if ($status === 202) {
            return;
        }
        error_log('Ares doc assist ' . $payload['requestId'] . ': status ' . $status);
        // 408 and 429 are transient on Ares's side, like a 5xx: unavailable, not refused.
        if ($status >= 500 || $status === 408 || $status === 429) {
            throw new AresRequestException('Ares answered status ' . $status . '.', false);
        }
        throw new AresRequestException('Ares refused the request with status ' . $status . '.', true);
    }

    /**
     * This function is used to test the connection to the LLM service.
     *
     * The method performs a simple GET request to the LLM service root endpoint
     * to verify connectivity and service availability. It returns a boolean
     * indicating whether the service is reachable and responding.
     *
     * @method testConnection
     *
     * @return bool Returns true if connection is successful, false otherwise
     * @throws \Exception When connection test fails
     */
    public function testConnection()
    {
        try {
            $response = $this->client->get($this->llmServiceUrl . '/', ['headers' => CurrentTrace::outboundHeaders()]);
            return $response->getStatusCode() === 200;
        } catch (\Exception $e) {
            error_log("LLM service connection test failed: " . $e->getMessage());
            return false;
        }
    }

    /**
     * The headers of a JSON call to Ares, with a child traceparent so Ares joins the current trace.
     *
     * @return array<string, string>
     */
    private function headers(): array
    {
        return [
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ] + CurrentTrace::outboundHeaders();
    }
}
