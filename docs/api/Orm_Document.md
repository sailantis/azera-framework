# Class: Document

**Full name:** [Azera\Orm\Document](../../src/Orm/Document.php)

Base class for MongoDB-backed entities using #[Entity(store: 'mongo')].

The static facade methods are shared with [`Model`](Orm_Model.md) through
`Concerns\EntityFacade` and use the registered store selected by the
#[Entity] attribute. Writes use the [`EntityManager`](Orm_EntityManager.md) persist-and-flush
pipeline and its request-scoped identity map.

Hydrated documents are tracked with a baseline snapshot, which the
EntityManager uses to detect changes. `save()` infers the write operation
from tracking and identity; use `insert()` or `update()` to choose explicitly.

## Public methods

### store() · <small>[🗎](../../src/Orm/Document.php#L29)</small>

`public function store(): string`

Return the configured store type, defaulting to `sql` when unset.

The value comes from the #[Entity(store: ...)] metadata and is used as
the key for the store registered with EntityManager::setStore().

**Return value**

- Type: `string`


---

### insert() · <small>[🗎](../../src/Orm/Document.php#L42)</small>

`public function insert(): bool`

Insert this document, whether or not its key is set.

Use this to explicitly insert a new document with a caller-assigned key.

**Return value**

- Type: `bool`
- Description: True when the INSERT was executed

**Throws**

- LogicException  when the document is already tracked


---

### update() · <small>[🗎](../../src/Orm/Document.php#L68)</small>

`public function update(): bool`

Update this document by its key fields.

A tracked document writes fields changed since its baseline snapshot.
An untracked document with a complete key is adopted with an empty
baseline, so every set non-key field is written.

**Return value**

- Type: `bool`
- Description: True when an UPDATE was executed

**Throws**

- LogicException  when no key is declared or any key field is unset


---

### save() · <small>[🗎](../../src/Orm/Document.php#L105)</small>

`public function save(): bool`

Save the document through the EntityManager write pipeline.

The EntityManager determines whether to insert or update based on
tracking and identity, and uses the baseline snapshot to write only
changed fields for a tracked document.

**Return value**

- Type: `bool`


---

### delete() · <small>[🗎](../../src/Orm/Document.php#L123)</small>

`public function delete(): bool`

Delete this document through the [`EntityManager`](Orm_EntityManager.md).

The key check provides a specific error message before the
EntityManager processes the deletion.

**Return value**

- Type: `bool`

**Throws**

- RuntimeException  when no primary key is declared or a key field
is unset


---

### hasChanged() · <small>[🗎](../../src/Orm/Document.php#L160)</small>

`public function hasChanged(): bool`

Whether any field differs from the baseline snapshot.

For an untracked document, returns true when any metadata field has a
value.

**Return value**

- Type: `bool`


---

### changedData() · <small>[🗎](../../src/Orm/Document.php#L172)</small>

`public function changedData(): array`

Return field values that differ from the baseline snapshot.

For an untracked document, returns all set values.

**Return value**

- Type: `array`


---

### loadState() · <small>[🗎](../../src/Orm/Document.php#L182)</small>

`public function loadState(): static`

Restore properties from the baseline snapshot.

This has no effect on an untracked document.

**Return value**

- Type: `static`


---

### refresh() · <small>[🗎](../../src/Orm/Document.php#L193)</small>

`public function refresh(): static|null`

Reload this document from storage and update the instance in place.

Returns this instance, or null if the document no longer exists.
Throws for untracked documents and documents with pending writes.

**Return value**

- Type: `static`|`null`


---

### find() · <small>[🗎](../../src/Orm/Concerns/EntityFacade.php#L53)</small>

`public static function find(mixed $id, bool $fresh = false): static|null`

Find by its ID(s) through the EntityManager: heap probe first, one
Store read on miss, hydration onto the shared heap. The returned
instance is identity-mapped — the same row read twice in one request
yields the same object.

$fresh=true re-reads the row and refreshes the tracked instance IN
PLACE (same object, current values) — the polling-safe variant.
Throws when the entity carries scheduled unflushed writes.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$id` | mixed | - | Single ID value, or array of ID values (numeric list<br>matching pkFields order, or field => value map for<br>composite keys) |
| `$fresh` | bool | `false` |  |

**Return value**

- Type: `static`|`null`


---

### findOrFail() · <small>[🗎](../../src/Orm/Concerns/EntityFacade.php#L69)</small>

`public static function findOrFail(mixed $id, bool $fresh = false): static`

Find by ID(s) or throw when nothing matches.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$id` | mixed | - | Single ID value or array of ID values (composite keys) |
| `$fresh` | bool | `false` | Re-read the row and refresh the tracked instance in place |

**Return value**

- Type: `static`

**Throws**

- RuntimeException  when not found


---

### findOne() · <small>[🗎](../../src/Orm/Concerns/EntityFacade.php#L88)</small>

`public static function findOne(array $conditions, bool $fresh = false): static|null`

Find the first match for the given conditions, or null. Conditions
are field => value equality, same shape the Store seam accepts.

$fresh=true refreshes already-tracked hits in place (same instance,
current values).

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$conditions` | array | - |  |
| `$fresh` | bool | `false` |  |

**Return value**

- Type: `static`|`null`


---

### findAll() · <small>[🗎](../../src/Orm/Concerns/EntityFacade.php#L104)</small>

`public static function findAll(array $conditions = [], bool $fresh = false): array`

Find all matches for the given conditions (field => value equality),
in store row order, as identity-mapped instances.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$conditions` | array | `[]` |  |
| `$fresh` | bool | `false` |  |

**Return value**

- Type: `array`


---

### create() · <small>[🗎](../../src/Orm/Concerns/EntityFacade.php#L121)</small>

`public static function create(array $values): static`

Build an instance from $values and persist it, returning it afterwards.

Flows through `save()`, so the class's own policy applies (an
auto-generated key is backfilled by the EntityManager).

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$values` | array | - | field => value |

**Return value**

- Type: `static`


---

### upsert() · <small>[🗎](../../src/Orm/Concerns/EntityFacade.php#L163)</small>

`public static function upsert(array $values, Azera\Orm\ConflictTarget|null $on = null, array|null $updateColumns = null): static`

Atomic UPSERT (INSERT ... ON CONFLICT DO UPDATE on SQL, `updateOne` with
`upsert: true` on documents): one statement, no prior SELECT — the
database resolves insert-vs-update, so there is no unique-violation
race.

By default every ID field must be present in $values, since the key is
the conflict target. Pass $on to conflict on a DIFFERENT unique key —
the form you need when the PK is database-generated or the real
uniqueness lives in a separate index:

    BillingCustomer::upsert(
        ['stripe_customer_id' => $id, 'email' => $email],
        ConflictTarget::columns(['stripe_customer_id'], 'stripe_customer_id IS NOT NULL'),
    );

On conflict, the non-target fields from $values are written — pass
$updateColumns to narrow that on a wide row. With an explicit target, a
null target value throws instead of inserting: it could never match, so
the upsert would silently duplicate the row.

With an incomplete key (and no target) this degrades to a plain insert
(there is no conflict target to promise).

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$values` | array | - | field => value (must include all ID fields when $on is null) |
| `$on` | [ConflictTarget](Orm_ConflictTarget.md)\|null | `null` | key to conflict on; null = the ID fields |
| `$updateColumns` | array\|null | `null` | fields the conflict action may write;<br>null = all non-target, [] = none |

**Return value**

- Type: `static`


---

### firstOrCreate() · <small>[🗎](../../src/Orm/Concerns/EntityFacade.php#L192)</small>

`public static function firstOrCreate(array $conditions, array $values = []): static`

Return the first match for $conditions, or create one from
$conditions merged with $values.

A read-then-write convenience, not a concurrency guarantee: two
callers racing the insert both miss and both create. Use
`upsert()` when the key is known and atomicity matters.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$conditions` | array | - | field => value to match |
| `$values` | array | `[]` | additional values for the new instance |

**Return value**

- Type: `static`


---

### updateOrCreate() · <small>[🗎](../../src/Orm/Concerns/EntityFacade.php#L212)</small>

`public static function updateOrCreate(array $conditions, array $values = []): static`

Update the first match for $conditions with $values, or create one
from $conditions merged with $values when there is no match.

Same read-then-write caveat as `firstOrCreate()`.

**Parameters**

| Name | Type | Default | Description |
|---|---|---|---|
| `$conditions` | array | - | field => value to match |
| `$values` | array | `[]` | values to assign (or merge on create) |

**Return value**

- Type: `static`



---

[Back to the Index ⤴](README.md)
