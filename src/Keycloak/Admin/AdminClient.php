<?php declare(strict_types=1);

namespace Drago\Keycloak\Admin;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\RequestOptions;
use JsonException;
use Psr\Http\Message\ResponseInterface;
use function is_array, is_bool, is_int, is_string;


/**
 * Read-only client of the Admin REST API of Keycloak. It signs in as the service account of a confidential client
 * (grant client_credentials) and keeps the token until shortly before it expires. What it may read is given by the
 * roles of the service account in Keycloak (realm-management: view-users), not by this class.
 */
class AdminClient
{
	/** Seconds before the expiry of the token when a new one is requested. */
	private const int ExpiryMargin = 30;

	private ?string $token = null;
	private int $expiresAt = 0;


	public function __construct(
		private readonly Client $http,
		private readonly string $authServerUrl,
		private readonly string $realm,
		private readonly string $clientId,
		private readonly string $clientSecret,
		private readonly ?string $tokenRealm = null,
	) {
	}


	/**
	 * GET of a resource of the realm, e.g. "users" or "users/{id}"; the decoded JSON, null when Keycloak answers 404.
	 * @param array<string, string|int|bool> $query
	 * @throws AdminException
	 */
	public function get(string $path, array $query = []): mixed
	{
		$url = $this->url('admin/realms/' . rawurlencode($this->realm) . '/' . ltrim($path, '/'));
		$options = [
			// Keycloak reads booleans of the query as "true"/"false", not as the "1" of http_build_query
			RequestOptions::QUERY => array_map(
				fn(string|int|bool $value): string|int => is_bool($value) ? ($value ? 'true' : 'false') : $value,
				$query,
			),
		];

		$response = $this->send('GET', $url, $options + $this->authorization());
		if ($response->getStatusCode() === 401) {
			// the token was revoked or the session of the service account ended before its expiry
			$this->token = null;
			$response = $this->send('GET', $url, $options + $this->authorization());
		}

		if ($response->getStatusCode() === 404) {
			return null;
		}

		$this->check($response, 'GET ' . $path);
		return $this->decode($response);
	}


	/**
	 * @return array<string, array<string, string>>
	 * @throws AdminException
	 */
	private function authorization(): array
	{
		return [
			RequestOptions::HEADERS => [
				'Authorization' => 'Bearer ' . $this->getToken(),
				'Accept' => 'application/json',
			],
		];
	}


	/** @throws AdminException */
	private function getToken(): string
	{
		if ($this->token !== null && time() < $this->expiresAt) {
			return $this->token;
		}

		$realm = $this->tokenRealm ?? $this->realm;
		$response = $this->send('POST', $this->url('realms/' . rawurlencode($realm) . '/protocol/openid-connect/token'), [
			RequestOptions::FORM_PARAMS => [
				'grant_type' => 'client_credentials',
				'client_id' => $this->clientId,
				'client_secret' => $this->clientSecret,
			],
		]);

		$this->check($response, 'the token of the client ' . $this->clientId);
		$data = $this->decode($response);
		$token = is_array($data) ? ($data['access_token'] ?? null) : null;
		if (!is_string($token) || $token === '') {
			throw new AdminException('Keycloak returned no access token.');
		}

		$expiresIn = is_int($data['expires_in'] ?? null) ? $data['expires_in'] : 60;
		$this->token = $token;
		$this->expiresAt = time() + max(0, $expiresIn - self::ExpiryMargin);
		return $token;
	}


	/**
	 * @param array<string, mixed> $options
	 * @throws AdminException
	 */
	private function send(string $method, string $url, array $options): ResponseInterface
	{
		try {
			return $this->http->request($method, $url, $options + [RequestOptions::HTTP_ERRORS => false]);
		} catch (GuzzleException $e) {
			throw new AdminException('Keycloak is not available.', 0, $e);
		}
	}


	/** @throws AdminException */
	private function check(ResponseInterface $response, string $request): void
	{
		$status = $response->getStatusCode();
		if ($status >= 400) {
			throw new AdminException("Keycloak answered $status to $request.", $status);
		}
	}


	/** @throws AdminException */
	private function decode(ResponseInterface $response): mixed
	{
		try {
			return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw new AdminException('Keycloak returned an invalid JSON.', $response->getStatusCode(), $e);
		}
	}


	private function url(string $path): string
	{
		return rtrim($this->authServerUrl, '/') . '/' . $path;
	}
}
