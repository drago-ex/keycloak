<?php declare(strict_types=1);

namespace Drago\Keycloak\Admin;

use InvalidArgumentException;
use function is_array, is_float, is_int, is_string, strlen;


/**
 * The fields of the application mapped to the user of Keycloak (neon "directory: fields"), so the application asks for
 * "department" whatever the attribute is called in the realm. A path is a key of the user representation (id,
 * username, email, firstName, lastName, ...) or "attributes.<name>"; an attribute has a list of values and the first
 * one is used. A list of paths joins those that are set with a space (e.g. the name from firstName and lastName).
 */
final readonly class FieldMap
{
	private const string AttributePrefix = 'attributes.';

	/** Keys of the user representation that Keycloak searches exactly by a query parameter of the same name. */
	private const array ExactKeys = ['username', 'email', 'firstName', 'lastName'];


	public function __construct(
		/** @var array<string, string|list<string>> */
		private array $fields,
	) {
	}


	public function has(string $field): bool
	{
		return isset($this->fields[$field]);
	}


	/**
	 * The fields of a user representation.
	 * @param array<mixed> $user
	 * @return array<string, ?string>
	 */
	public function map(array $user): array
	{
		$values = [];
		foreach ($this->fields as $field => $paths) {
			$parts = array_filter(
				array_map(fn(string $path): ?string => self::value($user, $path), (array) $paths),
				fn(?string $part): bool => $part !== null,
			);
			$values[$field] = $parts !== [] ? implode(' ', $parts) : null;
		}

		return $values;
	}


	/**
	 * The query of Keycloak that finds the users by one field: "q" for an attribute, the parameter of the same name
	 * with "exact" for username, email, firstName and lastName. Null when the value cannot be searched exactly (an
	 * attribute value with a space breaks the format "key:value" of the parameter q).
	 * @return array<string, string|bool>|null
	 * @throws InvalidArgumentException when the field is not mapped to one path that Keycloak can search
	 */
	public function query(string $field, string $value): ?array
	{
		$path = $this->fields[$field] ?? null;
		if (!is_string($path)) {
			throw new InvalidArgumentException($path === null
				? "The field '$field' is not in the fields of the directory."
				: "The field '$field' joins several values, Keycloak cannot search by it.");
		}

		if (str_starts_with($path, self::AttributePrefix)) {
			return preg_match('~\s~', $value) === 1
				? null
				: ['q' => substr($path, strlen(self::AttributePrefix)) . ':' . $value];
		}

		if (!in_array($path, self::ExactKeys, true)) {
			throw new InvalidArgumentException("Keycloak cannot search the users by '$path' (field '$field').");
		}

		return [$path => $value, 'exact' => true];
	}


	/**
	 * The text of the full-text search of Keycloak that also finds the user of the value, when the exact query does
	 * not: with an LDAP federation without import, Keycloak asks LDAP, whose attribute behind the email may differ
	 * from the email it returns. The full-text search finds an email by the part before "@", the other keys by the
	 * whole value. Null for an attribute (not in the full-text search) or another key.
	 */
	public function searchText(string $field, string $value): ?string
	{
		$path = $this->fields[$field] ?? null;
		if (!is_string($path) || !in_array($path, self::ExactKeys, true)) {
			return null;
		}

		$text = $path === 'email' ? strstr($value, '@', true) : $value;
		return $text !== false && $text !== '' ? $text : null;
	}


	/**
	 * The value of a path of the user representation, null when it is not set or empty.
	 * @param array<mixed> $user
	 */
	public static function value(array $user, string $path): ?string
	{
		if (str_starts_with($path, self::AttributePrefix)) {
			$attributes = $user['attributes'] ?? null;
			$value = is_array($attributes) ? ($attributes[substr($path, strlen(self::AttributePrefix))] ?? null) : null;
			$value = is_array($value) ? (array_values($value)[0] ?? null) : $value;
		} else {
			$value = $user[$path] ?? null;
		}

		if (!is_string($value) && !is_int($value) && !is_float($value)) {
			return null;
		}

		$value = trim((string) $value);
		return $value !== '' ? $value : null;
	}
}
