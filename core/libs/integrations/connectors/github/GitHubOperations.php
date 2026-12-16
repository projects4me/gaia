<?php

/**
 * Projects4Me Copyright (c) 2026. Licensing : http://legal.projects4.me/LICENSE.txt. Do not remove this line
 */

namespace Gaia\Libraries\Integrations\Connectors\GitHub;

use Gaia\Libraries\Integrations\ConnectorConnection;
use Gaia\Libraries\Integrations\ConnectorError;
use Gaia\Libraries\Integrations\OperationResult;

/**
 * Runs the GitHub connector's operations against a repository with the connection's installation token: create a
 * release, create a (lightweight) tag, comment on an issue or pull request. Each operation's call is built once by
 * request(), which both running it and previewing it use (Integrations D-010). The repository is the input's
 * owner/repository, else the connection's default. A release or tag that already exists is the already_exists
 * business outcome, with the existing record where GitHub returns it.
 *
 * @author Agent Odysseus <agent.odysseus@projects4.me>
 * @package Gaia\Libraries\Integrations\Connectors\GitHub
 * @license http://www.gnu.org/licenses/agpl.html AGPLv3
 */
class GitHubOperations
{
    public const ALREADY_EXISTS = 'already_exists';

    /**
     * An owner or repository name: letters, digits, dots, dashes and underscores (keeps the path unbroken).
     */
    private const NAME_PATTERN = '/^[A-Za-z0-9_.-]+\z/D';

    private GitHubApi $api;
    private GitHubAppAuth $auth;

    public function __construct(GitHubApi $api, GitHubAppAuth $auth)
    {
        $this->api = $api;
        $this->auth = $auth;
    }

    /**
     * The call an operation makes, built and checked from its input without any network I/O: what execute sends and
     * preview shows.
     *
     * @param string $operation One of GitHubConnector's OP_ constants
     * @param array $input
     * @param ConnectorConnection $connection
     * @return GitHubRequest
     * @throws ConnectorError Non-retryable when the operation is unknown or the input is not valid
     */
    public function request(string $operation, array $input, ConnectorConnection $connection): GitHubRequest
    {
        switch ($operation) {
            case GitHubConnector::OP_CREATE_RELEASE:
                return $this->releaseRequest($input, $connection);
            case GitHubConnector::OP_CREATE_TAG:
                return $this->tagRequest($input, $connection);
            case GitHubConnector::OP_CREATE_ISSUE_COMMENT:
                return $this->issueCommentRequest($input, $connection);
            default:
                throw ConnectorError::nonRetryable('The GitHub connector has no operation ' . var_export($operation, true) . '.');
        }
    }

    /**
     * POST /repos/{owner}/{repo}/releases.
     *
     * @param array $input tag_name, and optionally name, body, target_commitish, draft, prerelease,
     *                     generate_release_notes, owner, repository
     * @param ConnectorConnection $connection
     * @return OperationResult {id, tag_name, html_url}, or already_exists with the existing release when found
     * @throws ConnectorError
     */
    public function createRelease(array $input, ConnectorConnection $connection): OperationResult
    {
        $request = $this->releaseRequest($input, $connection);
        $repo = $this->repositoryPath($input, $connection);
        $tag = $request->body()['tag_name'];

        $token = $this->auth->installationToken($connection);
        $response = $this->api->sendRequest($request, $token);
        if ($response->saysAlreadyExists()) {
            $existing = $this->api->send('GET', "{$repo}/releases/tags/" . rawurlencode($tag), $token);

            return OperationResult::outcome(self::ALREADY_EXISTS, $existing->isSuccess() ? self::release($existing->body()) : ['tag_name' => $tag]);
        }
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Creating the release {$tag}");
        }

        return OperationResult::success(self::release($response->body()));
    }

    /**
     * POST /repos/{owner}/{repo}/git/refs with refs/tags/{tag}: a lightweight tag on a commit.
     *
     * @param array $input tag, sha, and optionally owner, repository
     * @param ConnectorConnection $connection
     * @return OperationResult {ref, sha}, or already_exists with {ref}
     * @throws ConnectorError
     */
    public function createTag(array $input, ConnectorConnection $connection): OperationResult
    {
        $request = $this->tagRequest($input, $connection);
        $repo = $this->repositoryPath($input, $connection);
        $tag = $input['tag'];
        $sha = $input['sha'];
        $ref = 'refs/tags/' . $tag;

        $token = $this->auth->installationToken($connection);
        $response = $this->api->sendRequest($request, $token);
        if ($response->saysAlreadyExists()) {
            return $this->existingTag($repo, $tag, $sha, $token);
        }
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Creating the tag {$tag}");
        }
        $body = $response->body();

        return OperationResult::success([
            'ref' => (string) ($body['ref'] ?? $ref),
            'sha' => (string) ($body['object']['sha'] ?? $sha),
        ]);
    }

    /**
     * The already_exists outcome for a tag, refused when the tag points at another commit: a workflow asking for the
     * tag on one commit must not carry on as if it got it.
     *
     * @throws ConnectorError
     */
    private function existingTag(string $repo, string $tag, string $sha, string $token): OperationResult
    {
        $ref = 'refs/tags/' . $tag;
        $path = implode('/', array_map('rawurlencode', explode('/', $tag)));
        $existing = $this->api->send('GET', "{$repo}/git/ref/tags/{$path}", $token);
        if (!$existing->isSuccess()) {
            return OperationResult::outcome(self::ALREADY_EXISTS, ['ref' => $ref]);
        }
        $object = (array) ($existing->body()['object'] ?? []);
        $existingSha = (string) ($object['sha'] ?? '');
        if (($object['type'] ?? 'commit') === 'commit' && $existingSha !== '' && strcasecmp($existingSha, $sha) !== 0) {
            throw ConnectorError::nonRetryable("create_tag: the tag {$tag} already exists at another commit ({$existingSha}).");
        }

        return OperationResult::outcome(self::ALREADY_EXISTS, ['ref' => $ref, 'sha' => $existingSha]);
    }

    /**
     * POST /repos/{owner}/{repo}/issues/{issue_number}/comments (issues and pull requests alike).
     *
     * @param array $input issue_number, body, and optionally owner, repository
     * @param ConnectorConnection $connection
     * @return OperationResult {id, html_url}
     * @throws ConnectorError
     */
    public function createIssueComment(array $input, ConnectorConnection $connection): OperationResult
    {
        $request = $this->issueCommentRequest($input, $connection);
        $number = $input['issue_number'];

        $response = $this->api->sendRequest($request, $this->auth->installationToken($connection));
        if (!$response->isSuccess()) {
            throw $this->api->failure($response, "Commenting on issue {$number}");
        }
        $comment = $response->body();

        return OperationResult::success([
            'id' => (int) ($comment['id'] ?? 0),
            'html_url' => (string) ($comment['html_url'] ?? ''),
        ]);
    }

    /**
     * @throws ConnectorError Non-retryable when the input is not valid
     */
    private function releaseRequest(array $input, ConnectorConnection $connection): GitHubRequest
    {
        $repo = $this->repositoryPath($input, $connection);
        $payload = ['tag_name' => $this->tagName($input, 'tag_name')];
        foreach (['name', 'body', 'target_commitish'] as $field) {
            if (isset($input[$field])) {
                $payload[$field] = $this->optionalString($input, $field);
            }
        }
        foreach (['draft', 'prerelease', 'generate_release_notes'] as $field) {
            if (isset($input[$field])) {
                if (!is_bool($input[$field])) {
                    throw ConnectorError::nonRetryable("create_release: {$field} must be true or false.");
                }
                $payload[$field] = $input[$field];
            }
        }

        return new GitHubRequest('POST', "{$repo}/releases", $payload);
    }

    /**
     * @throws ConnectorError Non-retryable when the input is not valid
     */
    private function tagRequest(array $input, ConnectorConnection $connection): GitHubRequest
    {
        $repo = $this->repositoryPath($input, $connection);
        $tag = $this->tagName($input, 'tag');
        $sha = $this->requiredString($input, 'sha');
        if (!preg_match('/^[0-9a-f]{40}([0-9a-f]{24})?$/i', $sha)) {
            throw ConnectorError::nonRetryable('create_tag: sha must be a full commit SHA.');
        }

        return new GitHubRequest('POST', "{$repo}/git/refs", ['ref' => 'refs/tags/' . $tag, 'sha' => $sha]);
    }

    /**
     * @throws ConnectorError Non-retryable when the input is not valid
     */
    private function issueCommentRequest(array $input, ConnectorConnection $connection): GitHubRequest
    {
        $repo = $this->repositoryPath($input, $connection);
        $number = $input['issue_number'] ?? null;
        if (!is_int($number) || $number < 1) {
            throw ConnectorError::nonRetryable('create_issue_comment: issue_number must be a positive integer.');
        }

        return new GitHubRequest('POST', "{$repo}/issues/{$number}/comments", ['body' => $this->requiredString($input, 'body')]);
    }

    /**
     * /repos/{owner}/{repo} of the input's repository, else the connection's default.
     *
     * @param array $input
     * @param ConnectorConnection $connection
     * @return string
     * @throws ConnectorError Non-retryable when there is no repository or its name is not valid
     */
    public function repositoryPath(array $input, ConnectorConnection $connection): string
    {
        $owner = $input['owner'] ?? $connection->config(GitHubConnector::FIELD_OWNER);
        $repository = $input['repository'] ?? $connection->config(GitHubConnector::FIELD_REPOSITORY);
        foreach (['owner' => $owner, 'repository' => $repository] as $what => $name) {
            if (!is_string($name) || !preg_match(self::NAME_PATTERN, $name) || trim($name, '.') === '') {
                throw ConnectorError::nonRetryable("No valid GitHub repository {$what}: set it in the input or as the connection's default.");
            }
        }

        return "/repos/{$owner}/{$repository}";
    }

    private static function release(array $body): array
    {
        return [
            'id' => (int) ($body['id'] ?? 0),
            'tag_name' => (string) ($body['tag_name'] ?? ''),
            'html_url' => (string) ($body['html_url'] ?? ''),
        ];
    }

    private function requiredString(array $input, string $field): string
    {
        $value = $input[$field] ?? null;
        if (!is_string($value) || trim($value) === '') {
            throw ConnectorError::nonRetryable("{$field} is required and must be a non-empty string.");
        }

        return $value;
    }

    /**
     * A tag name: no whitespace or control characters, no "..", not starting with "/" or "-" (git's ref-name rules,
     * so bad input fails here rather than as a 422).
     */
    private function tagName(array $input, string $field): string
    {
        $tag = $this->requiredString($input, $field);
        if (!preg_match('#^(?!/|-)[^\x00-\x20\x7f~^:?*\[\\\\]+\z#D', $tag) || str_contains($tag, '..')
            || str_ends_with($tag, '/') || str_ends_with($tag, '.lock') || str_contains($tag, '@{')) {
            throw ConnectorError::nonRetryable("{$field} is not a valid tag name.");
        }

        return $tag;
    }

    private function optionalString(array $input, string $field): string
    {
        if (!is_string($input[$field])) {
            throw ConnectorError::nonRetryable("{$field} must be a string.");
        }

        return $input[$field];
    }
}
