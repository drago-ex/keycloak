<?php declare(strict_types=1);

/**
 * Test: Drago\Keycloak\DI\KeycloakExtension
 */

use Drago\Keycloak\Admin\FieldMap;
use Drago\Keycloak\Admin\UserDirectory;
use Drago\Keycloak\DI\KeycloakExtension;
use Drago\Keycloak\KeycloakSessions;
use Drago\Keycloak\Pkce;
use Nette\DI\Compiler;
use Nette\DI\Container;
use Nette\DI\ContainerLoader;
use Nette\Http;
use Stevenmaguire\OAuth2\Client\Provider\Keycloak;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';


function createContainer(string $config): Container
{
	$loader = new ContainerLoader(TempDir, autoRebuild: true);
	$class = $loader->load(function (Compiler $compiler) use ($config): void {
		$services = '
			services:
				- Nette\Http\Request(Nette\Http\UrlScript("https://app.example.com/admin"))
				- Nette\Http\Response
				- Nette\Http\Session
		';
		$compiler->loadConfig(Tester\FileMock::create($services, 'neon'));
		$compiler->loadConfig(Tester\FileMock::create($config, 'neon'));
		$compiler->addExtension('keycloak', new KeycloakExtension);
	}, md5($config));

	return new $class;
}


const Config = '
	keycloak:
		authServerUrl: https://sso.example.com
		realm: realm
		clientId: client
		clientSecret: secret
		redirectUri: https://example.com/callback-url
';


test('The extension registers the sessions and the Keycloak provider', function () {
	$container = createContainer(Config);

	Assert::type(KeycloakSessions::class, $container->getByType(KeycloakSessions::class));
	$keycloak = $container->getByType(Keycloak::class);
	Assert::type(Keycloak::class, $keycloak);
	Assert::contains('redirect_uri=' . urlencode('https://example.com/callback-url'), $keycloak->getAuthorizationUrl());
});


test('A relative redirect URI is completed with the host of the current request', function () {
	$keycloak = KeycloakExtension::createKeycloak(
		new Http\Request(new Http\UrlScript('https://app.example.com/admin')),
		[
			'authServerUrl' => 'https://sso.example.com',
			'realm' => 'realm',
			'clientId' => 'client',
			'clientSecret' => 'secret',
			'redirectUri' => '/sign/in?x=1',
		],
		new GuzzleHttp\Client,
	);

	Assert::contains('redirect_uri=' . urlencode('https://app.example.com/sign/in?x=1'), $keycloak->getAuthorizationUrl());
});


test('A public client works without a secret, sends no client_secret and passes PKCE to Keycloak', function () {
	$container = createContainer('
		keycloak:
			authServerUrl: https://sso.example.com
			realm: realm
			clientId: client
			redirectUri: https://example.com/callback-url
	');
	Assert::type(Keycloak::class, $container->getByType(Keycloak::class));

	$history = [];
	$handler = GuzzleHttp\HandlerStack::create(new GuzzleHttp\Handler\MockHandler([
		new GuzzleHttp\Psr7\Response(200, ['Content-Type' => 'application/json'], '{"access_token":"t","token_type":"bearer"}'),
	]));
	$handler->push(GuzzleHttp\Middleware::history($history));

	$keycloak = KeycloakExtension::createKeycloak(
		new Http\Request(new Http\UrlScript('https://app.example.com/admin')),
		[
			'authServerUrl' => 'https://sso.example.com',
			'realm' => 'realm',
			'clientId' => 'client',
			'clientSecret' => null,
			'redirectUri' => '/callback',
		],
		new GuzzleHttp\Client(['handler' => $handler]),
	);
	// what KeycloakAdapter does: the challenge goes into the authorization URL, the verifier into the token request
	parse_str((string) parse_url($keycloak->getAuthorizationUrl([
		'code_challenge' => Pkce::challenge('verifier-1'),
		'code_challenge_method' => Pkce::Method,
	]), PHP_URL_QUERY), $query);
	Assert::same(Pkce::challenge('verifier-1'), $query['code_challenge']);
	Assert::same('S256', $query['code_challenge_method']);

	$keycloak->setPkceCode('verifier-1');
	$keycloak->getAccessToken('authorization_code', ['code' => 'c1']);

	parse_str((string) $history[0]['request']->getBody(), $body);
	Assert::same('client', $body['client_id']);
	Assert::false(isset($body['client_secret']));
	Assert::same('verifier-1', $body['code_verifier']);
});


test('Without admin there is no directory', function () {
	Assert::null(createContainer(Config)->getByType(UserDirectory::class, false));
});


/** The fields of the FieldMap of the registered UserDirectory. */
function directoryFields(Container $container): mixed
{
	$directory = $container->getByType(UserDirectory::class);
	Assert::type(UserDirectory::class, $directory);
	$fields = Assert::with($directory, fn() => $this->fields);
	Assert::type(FieldMap::class, $fields);
	return Assert::with($fields, fn() => $this->fields);
}


test('The admin client registers the directory with the default fields and the configured ones', function () {
	$container = createContainer(Config . '
		admin:
			clientId: directory
			clientSecret: secret
		directory:
			fields:
				department: attributes.department
			searchBy: [department]
	');

	Assert::same([
		'department' => 'attributes.department',
		'name' => ['firstName', 'lastName'],
		'email' => 'email',
	], directoryFields($container));
});


test('A configured field replaces the default one, a list is not appended to the default list', function () {
	$container = createContainer(Config . '
		admin:
			clientId: directory
			clientSecret: secret
		directory:
			fields:
				name: [displayName]
				email: attributes.mail
	');

	Assert::same(['name' => ['displayName'], 'email' => 'attributes.mail'], directoryFields($container));
});


test('The admin client requires its secret', function () {
	Assert::exception(
		fn() => createContainer(Config . '
		admin:
			clientId: directory
		'),
		Nette\DI\InvalidConfigurationException::class,
		"The mandatory item 'keycloak%a%admin%a%clientSecret' is missing.",
	);
});


test('Required options must be configured', function () {
	Assert::exception(
		fn() => createContainer('
			keycloak:
				authServerUrl: https://sso.example.com
				realm: realm
		'),
		Nette\DI\InvalidConfigurationException::class,
		"The mandatory item 'keycloak%a%clientId' is missing.",
	);
});
