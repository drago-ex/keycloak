<?php declare(strict_types=1);

namespace Drago\Keycloak\Admin;

use InvalidArgumentException;
use function count, is_array, is_string;


/**
 * Reads the users of the Keycloak realm (employees) through the Admin REST API: search, one user by the id or by a
 * field. Read only; what a user may do in the application stays in the application.
 */
class UserDirectory
{
	/** The results of the full-text search of findBy(): a part of an email ("petr") may match many users. */
	private const int SearchFallbackMax = 100;


	public function __construct(
		private readonly AdminClient $client,
		private readonly FieldMap $fields,
		/** @var list<string> fields searched exactly besides the full-text search of Keycloak */
		private readonly array $searchBy = [],
		private readonly int $limit = 20,
		private readonly bool $enabledOnly = true,
	) {
		foreach ($searchBy as $field) {
			$fields->query($field, 'x'); // throws when Keycloak cannot search by the field
		}
	}


	/**
	 * The users whose username, email, first or last name contains the query (the search of Keycloak), the exact
	 * matches of the fields "searchBy" (e.g. the employee number) first. A query with "@" that Keycloak finds nothing
	 * for is searched by its part before "@", and only the users whose email contains the query are kept (an LDAP
	 * federation without import, see FieldMap::searchText()).
	 * @return list<DirectoryUser>
	 * @throws AdminException
	 */
	public function search(string $query, ?int $limit = null): array
	{
		$query = trim($query);
		if ($query === '') {
			return [];
		}

		$limit ??= $this->limit;
		$users = [];
		foreach ($this->searchBy as $field) {
			$params = $this->fields->query($field, $query);
			if ($params !== null) {
				$users += $this->fetch($params, $limit);
			}
		}

		$found = $this->fetch(['search' => $query], $limit);
		$local = strstr($query, '@', true);
		if ($found === [] && $local !== false && $local !== '') {
			$found = array_filter(
				$this->fetch(['search' => $local], self::SearchFallbackMax),
				fn(DirectoryUser $user): bool => str_contains(mb_strtolower((string) $user->getEmail()), mb_strtolower($query)),
			);
		}

		$users += $found;
		return array_slice(array_values($users), 0, $limit);
	}


	/**
	 * The user of the id (sub), also a disabled one (see DirectoryUser::$enabled); null when there is none.
	 * @throws AdminException
	 */
	public function find(string $id): ?DirectoryUser
	{
		$user = $this->client->get('users/' . rawurlencode($id));
		return is_array($user) ? $this->create($user) : null;
	}


	/**
	 * The user whose field has the value (case-insensitive), e.g. findBy('employeeNumber', '12345'); null when there
	 * is none, or more than one (the value does not identify a user). For username, email, firstName and lastName,
	 * when the exact query finds nobody, the full-text search is tried (see FieldMap::searchText(), an LDAP federation
	 * without import); an attribute is found only by the exact query.
	 * @throws AdminException
	 * @throws InvalidArgumentException when Keycloak cannot search by the field
	 */
	public function findBy(string $field, string $value): ?DirectoryUser
	{
		$value = trim($value);
		$params = $value !== '' ? $this->fields->query($field, $value) : null;
		if ($params === null) {
			return null;
		}

		$matches = $this->matching($this->fetch($params, 2), $field, $value);
		$text = $matches === [] ? $this->fields->searchText($field, $value) : null;
		if ($text !== null) {
			$matches = $this->matching($this->fetch(['search' => $text], self::SearchFallbackMax), $field, $value);
		}

		return count($matches) === 1 ? reset($matches) : null;
	}


	/**
	 * The users whose field has the value; Keycloak returns also partial matches (depending on the version and on the
	 * full-text search), so only the exact ones count.
	 * @param array<string, DirectoryUser> $users
	 * @return array<string, DirectoryUser>
	 */
	private function matching(array $users, string $field, string $value): array
	{
		return array_filter(
			$users,
			fn(DirectoryUser $user): bool => mb_strtolower((string) $user->get($field)) === mb_strtolower($value),
		);
	}


	/**
	 * @param array<string, string|int|bool> $params
	 * @return array<string, DirectoryUser> by the id
	 * @throws AdminException
	 */
	private function fetch(array $params, int $max): array
	{
		$params += ['max' => $max, 'briefRepresentation' => false];
		if ($this->enabledOnly) {
			$params['enabled'] = true;
		}

		$data = $this->client->get('users', $params);
		$users = [];
		foreach (is_array($data) ? $data : [] as $item) {
			$user = is_array($item) ? $this->create($item) : null;
			if ($user !== null && ($user->enabled || !$this->enabledOnly)) {
				$users[$user->id] = $user;
			}
		}

		return $users;
	}


	/** @param array<mixed> $user */
	private function create(array $user): ?DirectoryUser
	{
		$id = $user['id'] ?? null;
		$username = $user['username'] ?? null;
		if (!is_string($id) || !is_string($username)) {
			return null;
		}

		return new DirectoryUser(
			id: $id,
			username: $username,
			enabled: ($user['enabled'] ?? true) !== false,
			fields: $this->fields->map($user),
			representation: $user,
		);
	}
}
