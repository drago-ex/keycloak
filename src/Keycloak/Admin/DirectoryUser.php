<?php declare(strict_types=1);

namespace Drago\Keycloak\Admin;

use InvalidArgumentException;
use function array_key_exists;


/**
 * A user of the Keycloak realm with the fields of the directory mapping (FieldMap). The id is the subject (sub) of the
 * tokens, the same as the id of the signed-in resource owner.
 */
final readonly class DirectoryUser
{
	public function __construct(
		public string $id,
		public string $username,
		public bool $enabled,
		/** @var array<string, ?string> */
		private array $fields,
		/** @var array<mixed> the user as Keycloak returned it */
		public array $representation,
	) {
	}


	/**
	 * A field of the mapping, null when the user has no value.
	 * @throws InvalidArgumentException when the field is not in the mapping (a typo would read as an empty value)
	 */
	public function get(string $field): ?string
	{
		if (!array_key_exists($field, $this->fields)) {
			throw new InvalidArgumentException("The field '$field' is not in the fields of the directory.");
		}

		return $this->fields[$field];
	}


	/** The field "name" (by default the first and the last name). */
	public function getName(): ?string
	{
		return $this->get('name');
	}


	/** The field "email". */
	public function getEmail(): ?string
	{
		return $this->get('email');
	}


	/** @return array<string, ?string> */
	public function getFields(): array
	{
		return $this->fields;
	}
}
