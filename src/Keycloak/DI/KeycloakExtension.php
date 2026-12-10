<?php declare(strict_types=1);

namespace Drago\Keycloak\DI;

use Drago\Keycloak\Admin\AdminClient;
use Drago\Keycloak\Admin\FieldMap;
use Drago\Keycloak\Admin\UserDirectory;
use Drago\Keycloak\KeycloakSessions;
use GuzzleHttp\Client;
use Nette\DI\CompilerExtension;
use Nette\DI\Definitions\Statement;
use Nette\Http\Request;
use Nette\Http\Url;
use Nette\Schema\Expect;
use Nette\Schema\Schema;
use Stevenmaguire\OAuth2\Client\Provider\Keycloak;
use function is_string;


class KeycloakExtension extends CompilerExtension
{
	/** The fields of the directory every application has; the config may map them differently. */
	public const array DefaultFields = [
		'name' => ['firstName', 'lastName'],
		'email' => 'email',
	];


	public function getConfigSchema(): Schema
	{
		return Expect::structure([
			'authServerUrl' => Expect::string()->required(),
			'realm' => Expect::string()->required(),
			'clientId' => Expect::string()->required(),
			// a public client has no secret; without it no client_secret is sent
			'clientSecret' => Expect::string(),
			'redirectUri' => Expect::string()->required(),
			'encryptionAlgorithm' => Expect::string(),
			'encryptionKeyPath' => Expect::string(),
			'encryptionKey' => Expect::string(),
			'guzzleHttp' => Expect::array(),
			'version' => Expect::string(),

			// Admin REST API (read only): a confidential client with a service account; without it there is no
			// UserDirectory
			'admin' => Expect::anyOf(
				Expect::structure([
					'clientId' => Expect::string()->required(),
					'clientSecret' => Expect::string()->required(),
					// the realm of the client when it is not the realm above (e.g. master)
					'tokenRealm' => Expect::string(),
				]),
				null,
			)->default(null),

			// the users of the realm as the application reads them
			'directory' => Expect::structure([
				// field of the application => path of the user of Keycloak: a key (username, email, firstName,
				// lastName, ...) or attributes.<name>; a list joins the values with a space. A field replaces the one of
				// DefaultFields of the same name (added in loadDirectory(): a schema default would append the lists).
				'fields' => Expect::arrayOf(
					Expect::anyOf(Expect::string(), Expect::listOf('string')->min(1)),
					'string',
				),
				// fields searched exactly besides the full-text search (username, email, first and last name)
				'searchBy' => Expect::listOf('string'),
				'limit' => Expect::int(20)->min(1),
				'enabledOnly' => Expect::bool(true),
			]),
		]);
	}


	/** @param array<string, mixed> $config */
	public static function createKeycloak(Request $request, array $config, Client $guzzleHttp): Keycloak
	{
		$redirectUri = isset($config['redirectUri']) && is_string($config['redirectUri'])
			? $config['redirectUri']
			: '';

		$redirectUrl = new Url($redirectUri);
		if ($redirectUrl->getHostUrl() === '') {
			$config['redirectUri'] = $request->getUrl()
				->withPath($redirectUrl->getPath())
				->withQuery($redirectUrl->getQuery())
				->withFragment($redirectUrl->getFragment())
				->getAbsoluteUrl();
		}
		return new Keycloak($config, ['httpClient' => $guzzleHttp]);
	}


	public function loadConfiguration(): void
	{
		/** @var array<string, mixed> $config */
		$config = (array) $this->config;
		$builder = $this->getContainerBuilder();

		$builder->addDefinition($this->prefix('guzzleHttp'))
			->setFactory(Client::class)
			->setArguments([$config['guzzleHttp']]);

		$builder->addDefinition($this->prefix('sessions'))
			->setFactory(KeycloakSessions::class);

		// The HTTP request is autowired, so the order of extensions does not matter.
		$builder->addDefinition($this->prefix('keycloak'))
			->setFactory([self::class, 'createKeycloak'], [
				'config' => $config,
				'guzzleHttp' => '@' . $this->prefix('guzzleHttp'),
			]);

		$this->loadDirectory();
	}


	private function loadDirectory(): void
	{
		/**
		 * @var object{
		 *     authServerUrl: string,
		 *     realm: string,
		 *     admin: ?object{clientId: string, clientSecret: string, tokenRealm: ?string},
		 *     directory: object{fields: array<string, string|list<string>>, searchBy: list<string>, limit: int, enabledOnly: bool},
		 * } $config
		 */
		$config = $this->config;
		if ($config->admin === null) {
			return;
		}

		$builder = $this->getContainerBuilder();
		$builder->addDefinition($this->prefix('admin'))
			->setFactory(AdminClient::class, [
				'http' => '@' . $this->prefix('guzzleHttp'),
				'authServerUrl' => $config->authServerUrl,
				'realm' => $config->realm,
				'clientId' => $config->admin->clientId,
				'clientSecret' => $config->admin->clientSecret,
				'tokenRealm' => $config->admin->tokenRealm,
			]);

		$directory = $config->directory;
		$builder->addDefinition($this->prefix('directory'))
			->setFactory(UserDirectory::class, [
				'client' => '@' . $this->prefix('admin'),
				'fields' => new Statement(FieldMap::class, [$directory->fields + self::DefaultFields]),
				'searchBy' => $directory->searchBy,
				'limit' => $directory->limit,
				'enabledOnly' => $directory->enabledOnly,
			]);
	}
}
