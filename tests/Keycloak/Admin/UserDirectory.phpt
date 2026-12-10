<?php declare(strict_types=1);

/**
 * Test: Drago\Keycloak\Admin\UserDirectory, AdminClient, FieldMap
 */

use Drago\Keycloak\Admin\AdminClient;
use Drago\Keycloak\Admin\AdminException;
use Drago\Keycloak\Admin\DirectoryUser;
use Drago\Keycloak\Admin\FieldMap;
use Drago\Keycloak\Admin\UserDirectory;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;
use Tester\Assert;

require __DIR__ . '/../../bootstrap.php';


const Fields = [
	'name' => ['firstName', 'lastName'],
	'email' => 'email',
	'employeeNumber' => 'attributes.employeeNumber',
	'department' => 'attributes.department',
];


function json(mixed $data, int $status = 200): Response
{
	return new Response($status, ['Content-Type' => 'application/json'], json_encode($data, JSON_THROW_ON_ERROR));
}


function token(int $expiresIn = 300): Response
{
	return json(['access_token' => 'token-1', 'expires_in' => $expiresIn]);
}


/** @return array<string, mixed> */
function kcUser(string $id, string $first, string $last, string $number, bool $enabled = true): array
{
	return [
		'id' => $id,
		'username' => strtolower($first),
		'firstName' => $first,
		'lastName' => $last,
		'email' => strtolower($first) . '@example.com',
		'enabled' => $enabled,
		'attributes' => ['employeeNumber' => [$number], 'department' => ['FIN', 'HR']],
	];
}


/**
 * @param list<Response> $responses
 * @param list<array{request: RequestInterface}> $history
 * @param list<string> $searchBy
 */
function directory(array $responses, ?array &$history, array $searchBy = ['employeeNumber'], bool $enabledOnly = true): UserDirectory
{
	$history = [];
	$stack = HandlerStack::create(new MockHandler($responses));
	$stack->push(Middleware::history($history));
	$client = new AdminClient(
		new GuzzleHttp\Client(['handler' => $stack]),
		'https://sso.example.com/',
		'Company',
		'directory',
		'secret',
	);

	return new UserDirectory($client, new FieldMap(Fields), $searchBy, 20, $enabledOnly);
}


/** @return array<string, string> */
function query(RequestInterface $request): array
{
	parse_str($request->getUri()->getQuery(), $query);
	/** @var array<string, string> $query */
	return $query;
}


test('The fields are mapped from the keys and the attributes of the user', function () {
	$map = new FieldMap(Fields + ['missing' => 'attributes.none', 'login' => ['username']]);
	Assert::same([
		'name' => 'Jana Nováková',
		'email' => 'jana@example.com',
		'employeeNumber' => '123',
		'department' => 'FIN',
		'missing' => null,
		'login' => 'jana',
	], $map->map(kcUser('u1', 'Jana', 'Nováková', '123')));
	Assert::same('Jana', $map->map(['firstName' => 'Jana', 'lastName' => ' '])['name']);
});


test('The service account signs in once, search sends the exact field first and the full-text search', function () {
	$directory = directory([
		token(),
		json([kcUser('u2', 'Petr', 'Novák', '123')]),
		json([kcUser('u1', 'Jana', 'Nováková', '9'), kcUser('u2', 'Petr', 'Novák', '123'), kcUser('u3', 'Off', 'User', '7', false)]),
	], $history);

	$users = $directory->search(' 123 ');
	Assert::same(['u2', 'u1'], array_map(fn($user) => $user->id, $users));
	Assert::same('Petr Novák', $users[0]->getName());
	Assert::same('FIN', $users[0]->get('department'));

	Assert::count(3, $history);
	[$tokenRequest, $exact, $search] = array_column($history, 'request');
	Assert::same('https://sso.example.com/realms/Company/protocol/openid-connect/token', (string) $tokenRequest->getUri());
	parse_str((string) $tokenRequest->getBody(), $body);
	Assert::same(['grant_type' => 'client_credentials', 'client_id' => 'directory', 'client_secret' => 'secret'], $body);

	Assert::same('/admin/realms/Company/users', $exact->getUri()->getPath());
	Assert::same('Bearer token-1', $exact->getHeaderLine('Authorization'));
	Assert::same(['q' => 'employeeNumber:123', 'max' => '20', 'briefRepresentation' => 'false', 'enabled' => 'true'], query($exact));
	Assert::same(['search' => '123', 'max' => '20', 'briefRepresentation' => 'false', 'enabled' => 'true'], query($search));
	Assert::same('Bearer token-1', $search->getHeaderLine('Authorization'));
});


test('A query with a space is not searched by an attribute, an empty one sends nothing', function () {
	$directory = directory([token(), json([])], $history);
	Assert::same([], $directory->search(''));
	Assert::same([], $directory->search('Jana Nováková'));
	Assert::count(2, $history);
	Assert::same('Jana Nováková', query($history[1]['request'])['search']);
});


test('findBy returns only one exact match', function () {
	$directory = directory([
		token(),
		json([kcUser('u1', 'Jana', 'Nováková', '1234')]),
		json([kcUser('u2', 'Petr', 'Novák', '123')]),
		json([kcUser('u2', 'Petr', 'Novák', '123'), kcUser('u4', 'Eva', 'Malá', '123')]),
		json([kcUser('u1', 'Jana', 'Nováková', '9')]),
	], $history);

	Assert::null($directory->findBy('employeeNumber', '123'));
	$user = $directory->findBy('employeeNumber', '123');
	Assert::type(DirectoryUser::class, $user);
	Assert::same('u2', $user->id);
	Assert::null($directory->findBy('employeeNumber', '123'));
	$user = $directory->findBy('email', 'JANA@example.com');
	Assert::type(DirectoryUser::class, $user);
	Assert::same('u1', $user->id);
	Assert::same(
		['email' => 'JANA@example.com', 'exact' => 'true', 'max' => '2', 'briefRepresentation' => 'false', 'enabled' => 'true'],
		query($history[4]['request']),
	);
	Assert::null($directory->findBy('employeeNumber', ''));

	Assert::exception(
		fn() => $directory->findBy('name', 'Jana'),
		InvalidArgumentException::class,
		"The field 'name' joins several values, Keycloak cannot search by it.",
	);
	Assert::exception(
		fn() => $directory->findBy('unknown', 'x'),
		InvalidArgumentException::class,
		"The field 'unknown' is not in the fields of the directory.",
	);
});


test('find returns also a disabled user and null for an unknown id', function () {
	$directory = directory([
		token(),
		json(kcUser('u3', 'Off', 'User', '7', false)),
		json(['error' => 'User not found'], 404),
	], $history);

	$user = $directory->find('u3');
	Assert::type(DirectoryUser::class, $user);
	Assert::false($user->enabled);
	Assert::same('Off User', $user->getName());
	Assert::same('/admin/realms/Company/users/u3', $history[1]['request']->getUri()->getPath());
	Assert::null($directory->find('a/b'));
	Assert::same('/admin/realms/Company/users/a%2Fb', $history[2]['request']->getUri()->getPath());
});


test('The token is requested again when it expires or Keycloak refuses it', function () {
	$directory = directory([
		token(10), json([]), // expires within the margin, so the next call signs in again
		token(), json([], 401), token(), json([]),
	], $history, []);

	$directory->search('a');
	$directory->search('b');
	$paths = array_map(fn($item) => $item['request']->getUri()->getPath(), $history);
	Assert::same([
		'/realms/Company/protocol/openid-connect/token',
		'/admin/realms/Company/users',
		'/realms/Company/protocol/openid-connect/token',
		'/admin/realms/Company/users',
		'/realms/Company/protocol/openid-connect/token',
		'/admin/realms/Company/users',
	], $paths);
});


test('Errors of Keycloak are AdminException with the status', function () {
	$directory = directory([json(['error' => 'unauthorized_client'], 401)], $history);
	Assert::exception(
		fn() => $directory->search('a'),
		AdminException::class,
		'Keycloak answered 401 to the token of the client directory.',
		401,
	);

	$directory = directory([token(), json([], 403)], $history);
	Assert::exception(fn() => $directory->search('a'), AdminException::class, 'Keycloak answered 403 to GET users.', 403);

	$directory = directory([new GuzzleHttp\Exception\ConnectException('down', new GuzzleHttp\Psr7\Request('POST', 'x'))], $history);
	Assert::exception(fn() => $directory->search('a'), AdminException::class, 'Keycloak is not available.');
});


test('A field of searchBy must be searchable', function () {
	Assert::exception(
		fn() => directory([], $history, ['name']),
		InvalidArgumentException::class,
		"The field 'name' joins several values, Keycloak cannot search by it.",
	);
	Assert::exception(
		fn() => directory([], $history, ['nope']),
		InvalidArgumentException::class,
		"The field 'nope' is not in the fields of the directory.",
	);
});


test('enabledOnly: false keeps the disabled users and does not filter in Keycloak', function () {
	$directory = directory([token(), json([kcUser('u3', 'Off', 'User', '7', false)])], $history, [], false);
	Assert::same(['u3'], array_map(fn($user) => $user->id, $directory->search('off')));
	Assert::false(isset(query($history[1]['request'])['enabled']));
});


test('findBy email falls back to the full-text search of the part before @ (LDAP without import)', function () {
	$directory = directory([
		token(),
		json([]),
		json([kcUser('u1', 'Jana', 'Nováková', '1'), kcUser('u5', 'Janabeth', 'Malá', '2')]),
	], $history, []);

	$user = $directory->findBy('email', 'jana@example.com');
	Assert::type(DirectoryUser::class, $user);
	Assert::same('u1', $user->id);
	Assert::same(
		['email' => 'jana@example.com', 'exact' => 'true', 'max' => '2', 'briefRepresentation' => 'false', 'enabled' => 'true'],
		query($history[1]['request']),
	);
	Assert::same(
		['search' => 'jana', 'max' => '100', 'briefRepresentation' => 'false', 'enabled' => 'true'],
		query($history[2]['request']),
	);
});


test('The full-text search text: the part of an email before @, the whole value of another key, none for an attribute', function () {
	$map = new FieldMap(Fields + ['login' => 'username', 'surname' => 'lastName', 'id' => 'id']);
	Assert::same('jana', $map->searchText('email', 'jana@example.com'));
	Assert::null($map->searchText('email', '@example.com'));
	Assert::same('jana.n', $map->searchText('login', 'jana.n'));
	Assert::same('Nováková', $map->searchText('surname', 'Nováková'));
	Assert::null($map->searchText('employeeNumber', '123'));
	Assert::null($map->searchText('name', 'Jana Nováková'));
	Assert::null($map->searchText('id', 'u1'));
	Assert::null($map->searchText('unknown', 'x'));
});


test('findBy an attribute does not fall back to the full-text search', function () {
	$directory = directory([token(), json([])], $history, []);
	Assert::null($directory->findBy('employeeNumber', '123'));
	Assert::count(2, $history);
});


test('search with @ that finds nothing is searched by the part before @, only matching emails stay', function () {
	$directory = directory([
		token(),
		json([]),
		json([kcUser('u1', 'Jana', 'Nováková', '1'), kcUser('u6', 'Jan', 'Malý', '2')]),
	], $history, []);

	Assert::same(['u1'], array_map(fn($user) => $user->id, $directory->search('jana@exa')));
	Assert::same(
		['search' => 'jana', 'max' => '100', 'briefRepresentation' => 'false', 'enabled' => 'true'],
		query($history[2]['request']),
	);
});
