<?php declare(strict_types=1);

/**
 * Test: Drago\Keycloak\Tracy\KeycloakPanel
 */

use Drago\Keycloak\Admin\AdminClient;
use Drago\Keycloak\Admin\FieldMap;
use Drago\Keycloak\Admin\UserDirectory;
use Drago\Keycloak\KeycloakSessions;
use Drago\Keycloak\Tracy\KeycloakPanel;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Client\Token\AccessToken;
use Nette\Http;
use Nette\Security\IIdentity;
use Nette\Security\SimpleIdentity;
use Nette\Security\User;
use Nette\Security\UserStorage;
use Stevenmaguire\OAuth2\Client\Provider\KeycloakResourceOwner;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';


class SignedInStorage implements UserStorage
{
	public function __construct(
		private readonly ?IIdentity $identity,
	) {
	}


	public function saveAuthentication(IIdentity $identity): void
	{
	}


	public function clearAuthentication(bool $clearIdentity): void
	{
	}


	public function getState(): array
	{
		return [$this->identity !== null, $this->identity, null];
	}


	public function setExpiration(?string $expire, bool $clearIdentity): void
	{
	}
}


/** @param array<mixed> $claims */
function jwt(array $claims): string
{
	$part = fn(array $data): string => rtrim(strtr(base64_encode(json_encode($data, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
	return $part(['alg' => 'RS256']) . '.' . $part($claims) . '.signature';
}


function sessions(): KeycloakSessions
{
	$request = new Http\Request(new Http\UrlScript('https://app.example.com/'));
	$sessions = new KeycloakSessions(new Http\Session($request, new Http\Response));
	$sessions->remove(); // the tests share one PHP session
	return $sessions;
}


function directory(Response ...$responses): UserDirectory
{
	$client = new AdminClient(
		new GuzzleHttp\Client(['handler' => HandlerStack::create(new MockHandler($responses))]),
		'https://sso.example.com/',
		'Company',
		'directory',
		'secret',
	);

	return new UserDirectory($client, new FieldMap(['department' => 'attributes.department']));
}


function json(mixed $data): Response
{
	return new Response(200, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
}


test('The claims of a JWT are decoded, anything else is null', function () {
	Assert::same(['sub' => 'user-1', 'name' => 'Jiří'], KeycloakPanel::decodeClaims(jwt(['sub' => 'user-1', 'name' => 'Jiří'])));
	Assert::null(KeycloakPanel::decodeClaims('opaque-token'));
	Assert::null(KeycloakPanel::decodeClaims('a.!!!.c'));
});


test('A guest is asked to sign in', function () {
	$panel = new KeycloakPanel(new User(new SignedInStorage(null)), sessions());
	Assert::contains('Sign in to see the data of Keycloak.', $panel->getPanel());
	Assert::contains('Keycloak', $panel->getTab());
});


test('The profile, the claims of the tokens and the directory are shown, the tokens themselves are not', function () {
	$sessions = sessions();
	$sessions->addResourceOwner(new KeycloakResourceOwner(['sub' => 'user-1', 'preferred_username' => 'jiri']));
	$accessToken = jwt(['sub' => 'user-1', 'realm_access' => ['roles' => ['offline_access']]]);
	$idToken = jwt(['auth_time' => 1_700_000_000, 'acr' => '1']);
	$sessions->addAccessToken(new AccessToken([
		'access_token' => $accessToken,
		'id_token' => $idToken,
		'refresh_token' => 'refresh-secret',
		'expires_in' => 300,
		'scope' => 'openid email profile',
	]));

	$directory = directory(
		json(['access_token' => 'admin-token', 'expires_in' => 300]),
		json([
			'id' => 'user-1',
			'username' => 'jiri',
			'enabled' => true,
			'attributes' => ['department' => ['IT'], 'ronJob' => ['ENGINEER']],
		]),
	);
	$html = (new KeycloakPanel(new User(new SignedInStorage(new SimpleIdentity(1))), $sessions, $directory))->getPanel();

	Assert::contains('preferred_username', $html);
	Assert::contains('offline_access', $html);
	Assert::contains('auth_time', $html);
	Assert::contains('openid email profile', $html);
	Assert::contains('hasRefreshToken', $html);
	Assert::contains('ronJob', $html); // an attribute outside of the mapping
	Assert::notContains($accessToken, $html);
	Assert::notContains($idToken, $html);
	Assert::notContains('refresh-secret', $html);
});


test('Without the directory and without the data of the sign-in the panel says why', function () {
	$html = (new KeycloakPanel(new User(new SignedInStorage(new SimpleIdentity(1))), sessions()))->getPanel();
	Assert::contains('Not in the session: sign out and sign in again.', $html);
	Assert::contains('The directory is not configured (the admin section).', $html);
});
