# Drago Keycloak

Sign-in through Keycloak for Nette: a DI extension for the OAuth2 provider and a presenter trait that
handles the redirect, the state and PKCE check and the token exchange.

[![License: MIT](https://img.shields.io/badge/License-MIT-yellow.svg)](https://github.com/drago-ex/keycloak/blob/main/license)
[![PHP version](https://badge.fury.io/ph/drago-ex%2Fkeycloak.svg)](https://badge.fury.io/ph/drago-ex%2Fkeycloak)
[![Tests](https://github.com/drago-ex/keycloak/actions/workflows/tests.yml/badge.svg)](https://github.com/drago-ex/keycloak/actions/workflows/tests.yml)
[![Coding Style](https://github.com/drago-ex/keycloak/actions/workflows/coding-style.yml/badge.svg)](https://github.com/drago-ex/keycloak/actions/workflows/coding-style.yml)

## Requirements

- PHP >= 8.3, < 9
- Nette Framework
- Composer

## Installation

```
composer require drago-ex/keycloak
```

## Extension Registration

```neon
extensions:
	keycloak: Drago\Keycloak\DI\KeycloakExtension


keycloak:

	# https://github.com/stevenmaguire/oauth2-keycloak
	# required
	authServerUrl: keycloak-server-url
	realm: keycloak-realm
	clientId: keycloak-client-id

	# required; an absolute URL, or a path completed with the host of the current request
	redirectUri: https://example.com/callback-url

	# optional
	# only for a confidential client (Client authentication on); a public client has no secret
	# clientSecret: keycloak-client-secret
	# version: 21.0.1
	# encryptionAlgorithm: 'RS256'
	# encryptionKeyPath: '../key.pem'
	# encryptionKey: 'contents_of_key_or_certificate'

	# https://github.com/guzzle/guzzle
	# guzzleHttp:
```

## Usage in Presenter

Use the `KeycloakAdapter` trait in a presenter. On startup the trait:

- redirects a guest without an authorization code to Keycloak and stores the OAuth state and the PKCE code verifier
  (S256; Keycloak gets only its hash, so a stolen code cannot be exchanged, also for a public client);
- checks the returned state and the stored verifier and answers 403 when one does not match or is missing; both are
  valid for one exchange only;
- exchanges the code for an access token and loads the resource owner into `KeycloakSessions`;
- keeps the `backlink` of the first request in `KeycloakSessions`, so the presenter can return there after sign-in
  (a sign-in without a backlink clears the one of an earlier sign-in).

Errors from Keycloak end with a generic 403 message; the original exception is kept as the previous
exception for logging.

The presenter then signs the user in from the resource owner, for example with your own authenticator:

```php
use Drago\Keycloak\KeycloakAdapter;
use Drago\Keycloak\KeycloakSessions;
use Nette\Application\UI\Presenter;
use Nette\Security\AuthenticationException;
use Stevenmaguire\OAuth2\Client\Provider\Keycloak;

final class AdminPresenter extends Presenter
{
	use KeycloakAdapter;

	public function __construct(
		private readonly Keycloak $keycloak,
		private readonly KeycloakSessions $keycloakSessions,
		private readonly KeycloakAuthenticator $authenticator,
	) {
		parent::__construct();
	}


	protected function startup(): void
	{
		parent::startup();
		$keycloakUser = $this->keycloakSessions->getItems()->resourceOwner;
		if ($this->getUser()->isLoggedIn() || $keycloakUser === null) {
			return;
		}

		try {
			$this->getUser()->login($this->authenticator->authenticateOwner($keycloakUser));
			$this->restoreRequest($this->keycloakSessions->getItems()->backlink ?? '');
			$this->redirect('this');

		} catch (AuthenticationException) {
			$this->template->userLoginError = true;
			$this->signOut();
			$this->getHttpResponse()->setHeader('Refresh', '6; url=' . $this->keycloak->getLogoutUrl());
		}
	}


	private function signOut(): void
	{
		$this->getUser()->logout();
		$this->keycloakSessions->remove();
	}
}
```

`KeycloakAuthenticator` stands for your own service that maps the Keycloak user (`getId()`, `getName()`,
`getEmail()`, `toArray()`) to an identity of your application and throws `AuthenticationException` when
the user is not allowed in.

### Error message in `@layout.latte`

```latte
<body>
{ifset $userLoginError}
	<h1 class="text-danger text-center mt-5">
		The user does not have the required attributes set in Keycloak.
	</h1>
{else}
	{if $user->isLoggedIn()}
		...
	{/if}
{/ifset}
</body>
```

### Items from Keycloak

```php
// State, PKCE verifier, access token, resource owner and backlink
$items = $this->keycloakSessions->getItems();
```

## User Logout Method

```php
$this->getUser()->logout();
$this->keycloakSessions->remove();
$this->redirectUrl($this->keycloak->getLogoutUrl());
```

## Directory of Users (Admin REST API)

Optional and read only: search the users of the realm (e.g. employees) and read their names, emails and attributes,
also of those who have never signed in to the application. What they may do in the application stays in the
application.

In Keycloak create a confidential client (Client authentication on) with only Service accounts roles enabled, and
give its service account the role `view-users` of the client `realm-management`. Nothing more is needed for reading.

```neon
keycloak:
	# ... the sign-in options above

	admin:
		clientId: directory-client
		clientSecret: secret         # keep it in a config outside git
		# tokenRealm: master         # only when the client is in another realm

	directory:
		# field of the application => path of the user of Keycloak: a key (username, email, firstName, lastName,
		# id, ...) or attributes.<name> (the first value); a list joins the values with a space.
		# Merged with the defaults name: [firstName, lastName] and email: email.
		fields:
			employeeNumber: attributes.employeeNumber
			department: attributes.department

		# fields searched exactly besides the full-text search of Keycloak (username, email, first and last name)
		searchBy: [employeeNumber]

		limit: 20          # default number of results of search()
		enabledOnly: true  # search() and findBy() leave out disabled users
```

With `admin` the extension registers `Drago\Keycloak\Admin\UserDirectory`:

```php
use Drago\Keycloak\Admin\UserDirectory;

$users = $directory->search('novak');                    // list<DirectoryUser>, exact matches of searchBy first
$user = $directory->findBy('employeeNumber', '12345');   // ?DirectoryUser, only one exact match
$user = $directory->findBy('email', 'jana@example.com');
$user = $directory->find($keycloakId);                   // by the id (sub), also a disabled user

$user->id;               // the sub, the same as the id of the signed-in resource owner
$user->username;
$user->enabled;
$user->getName();        // field "name"
$user->getEmail();       // field "email"
$user->get('department');
$user->representation;   // the user as Keycloak returned it
```

`findBy()` works for a field mapped to one attribute or to `username`, `email`, `firstName`, `lastName`; an attribute
value with a space cannot be searched (the parameter `q` of Keycloak). Errors of Keycloak throw
`Drago\Keycloak\Admin\AdminException` (code = HTTP status, 0 when Keycloak is not available); `get()` of a field that is
not in `fields` throws `InvalidArgumentException`, so a typo does not read as an empty value.

## Keycloak Panel in Tracy

While developing, the Tracy bar can show everything Keycloak gives about the signed-in user, so you can see which
data you have before you map it (requires `tracy/tracy`):

```neon
tracy:
	bar:
		- Drago\Keycloak\Tracy\KeycloakPanel
```

The panel shows:

- the resource owner of the sign-in (userinfo), as `KeycloakSessions` keeps it;
- the claims of the access token and of the ID token (roles, scope, audience, the time of the sign-in…);
- the other values of the token response: the expiration, the scope, whether there is a refresh token;
- with the directory (the `admin` section), the user of the Admin REST API: the fields of the mapping and the whole
  user as Keycloak returns it, with all its attributes, so you can pick the paths for `directory: fields`.

The tokens themselves are never printed, only their claims, decoded for reading without checking the signature.
A user signed in before the session kept the data of the sign-in is asked to sign in again. Nette adds bar panels
only in debug mode, so the panel never runs in production.
