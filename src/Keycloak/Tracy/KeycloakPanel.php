<?php declare(strict_types=1);

namespace Drago\Keycloak\Tracy;

use Drago\Keycloak\Admin\AdminException;
use Drago\Keycloak\Admin\DirectoryUser;
use Drago\Keycloak\Admin\UserDirectory;
use Drago\Keycloak\KeycloakSessions;
use League\OAuth2\Client\Token\AccessToken;
use League\OAuth2\Client\Token\AccessTokenInterface;
use Nette\Security\User;
use Tracy\IBarPanel;
use function count, is_array, is_string;


/**
 * Tracy bar panel with everything Keycloak gives about the signed-in user while developing: the resource owner of the
 * sign-in (userinfo), the claims of the access and ID tokens, the other values of the token response and, with the
 * directory (the `admin` section), the user of the Admin REST API with its attributes. The tokens themselves are never
 * printed, only their claims, decoded for reading without checking the signature.
 * Register it in the `tracy: bar:` section; Nette adds bar panels only in debug mode.
 */
final readonly class KeycloakPanel implements IBarPanel
{
	public function __construct(
		private User $user,
		private KeycloakSessions $keycloakSessions,
		private ?UserDirectory $directory = null,
	) {
	}


	public function getTab(): string
	{
		return '<span title="Keycloak">'
			. '<svg viewBox="0 0 16 16"><circle cx="5" cy="8" r="3.5" fill="none" stroke="#4d4d4d" stroke-width="1.6"/>'
			. '<path d="M8.5 8H15v2.5M12.5 8v2" fill="none" stroke="#4d4d4d" stroke-width="1.6"/></svg>'
			. '<span class="tracy-label">Keycloak</span></span>';
	}


	public function getPanel(): string
	{
		$signedIn = $this->user->isLoggedIn();
		$sections = $signedIn ? $this->getSections() : [];

		ob_start();
		require __DIR__ . '/KeycloakPanel.phtml';
		return (string) ob_get_clean();
	}


	/**
	 * The titles of the parts with their data, or the text shown instead when there are none.
	 * @return array<string, array<mixed>|string>
	 */
	private function getSections(): array
	{
		$items = $this->keycloakSessions->getItems();
		$owner = $items->resourceOwner;
		$token = $items->accessToken;
		$notStored = 'Not in the session: sign out and sign in again.';

		$sections = [
			'Resource owner (userinfo)' => $owner?->toArray() ?? $notStored,
			'Access token (claims)' => ($token !== null ? self::decodeClaims($token->getToken()) : null) ?? $notStored,
			'ID token (claims)' => $this->idTokenClaims($token) ?? 'None.',
			'Token response (without the tokens)' => $this->tokenValues($token) ?? $notStored,
		];

		if ($this->directory === null) {
			$sections['Directory (Admin REST API)'] = 'The directory is not configured (the admin section).';
			return $sections;
		}

		$id = $owner?->getId();
		try {
			$directoryUser = is_string($id) && $id !== '' ? $this->directory->find($id) : null;
		} catch (AdminException $e) {
			$sections['Directory (Admin REST API)'] = 'Keycloak did not answer: ' . $e->getMessage();
			return $sections;
		}

		$sections['Directory (the fields of the mapping)'] = $directoryUser?->getFields() ?? 'The user is not in the directory.';
		$sections['Directory (the user as Keycloak returns it)'] = $directoryUser instanceof DirectoryUser
			? $directoryUser->representation
			: 'The user is not in the directory.';

		return $sections;
	}


	/**
	 * The claims of a JWT: its payload, decoded only for reading (the signature is not checked); null for a token
	 * that is not a JWT.
	 * @return array<mixed>|null
	 */
	public static function decodeClaims(string $jwt): ?array
	{
		$parts = explode('.', $jwt);
		if (count($parts) !== 3) {
			return null;
		}

		$payload = base64_decode(strtr($parts[1], '-_', '+/'), true);
		$claims = $payload !== false ? json_decode($payload, true) : null;
		return is_array($claims) ? $claims : null;
	}


	/** @return array<mixed>|null */
	private function idTokenClaims(?AccessTokenInterface $token): ?array
	{
		$idToken = $token instanceof AccessToken ? ($token->getValues()['id_token'] ?? null) : null;
		return is_string($idToken) ? self::decodeClaims($idToken) : null;
	}


	/**
	 * The expiration and the other values of the token response, without the ID token itself.
	 * @return array<mixed>|null
	 */
	private function tokenValues(?AccessTokenInterface $token): ?array
	{
		if ($token === null) {
			return null;
		}

		$expires = $token->getExpires();
		$values = $token instanceof AccessToken ? $token->getValues() : [];
		unset($values['id_token']);

		return [
			'expires' => $expires !== null ? date('Y-m-d H:i:s', $expires) : null,
			'hasExpired' => $expires !== null ? $token->hasExpired() : null,
			'hasRefreshToken' => $token->getRefreshToken() !== null,
		] + $values;
	}
}
