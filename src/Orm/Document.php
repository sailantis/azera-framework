<?php

namespace Azera\Orm;

use Azera\AppContext;

/**
 * Base class for MongoDB-backed entities using #[Entity(store: 'mongo')].
 *
 * The static facade methods are shared with {@see Model} through
 * {@see Concerns\EntityFacade} and use the registered store selected by the
 * #[Entity] attribute. Writes use the {@see EntityManager} persist-and-flush
 * pipeline and its request-scoped identity map.
 *
 * Hydrated documents are tracked with a baseline snapshot, which the
 * EntityManager uses to detect changes. `save()` infers the write operation
 * from tracking and identity; use `insert()` or `update()` to choose explicitly.
 */
abstract class Document
{
    use Concerns\EntityFacade;

    /**
     * Return the configured store type, defaulting to `sql` when unset.
     *
     * The value comes from the #[Entity(store: ...)] metadata and is used as
     * the key for the store registered with EntityManager::setStore().
     */
    public function store(): string
    {
        return Metadata::for(static::class)['store'] ?? 'sql';
    }

    /**
     * Insert this document, whether or not its key is set.
     *
     * Use this to explicitly insert a new document with a caller-assigned key.
     *
     * @throws \LogicException when the document is already tracked
     * @return bool True when the INSERT was executed
     */
    public function insert(): bool
    {
        $em = AppContext::instance()->entityManager();

        if ($em->contains($this)) {
            throw new \LogicException(
                'Cannot insert ' . static::class . ': it is already tracked in this request. '
                . 'insert() asserts the row is new; use update() or save() for a tracked document.'
            );
        }

        $em->persist($this);

        return $em->flushEntity($this);
    }

    /**
     * Update this document by its key fields.
     *
     * A tracked document writes fields changed since its baseline snapshot.
     * An untracked document with a complete key is adopted with an empty
     * baseline, so every set non-key field is written.
     *
     * @throws \LogicException when no key is declared or any key field is unset
     * @return bool True when an UPDATE was executed
     */
    public function update(): bool
    {
        $em       = AppContext::instance()->entityManager();
        $keyFields = Metadata::for(static::class)['pkFields'];

        if ($keyFields === []) {
            throw new \LogicException(
                'Cannot update ' . static::class . ': no primary key is defined. '
                . 'Declare one with #[Column(pk: true)] or an idFields() override.'
            );
        }

        foreach ($keyFields as $field) {
            if (!isset($this->{$field})) {
                throw new \LogicException(
                    'Cannot update ' . static::class . ": key field '$field' is not set. "
                    . 'An UPDATE addresses a row by its key; use insert() for a new row.'
                );
            }
        }

        if (!$em->contains($this)) {
            $em->adopt($this);
        }

        $em->persist($this);

        return $em->flushEntity($this);
    }

    /**
     * Save the document through the EntityManager write pipeline.
     *
     * The EntityManager determines whether to insert or update based on
     * tracking and identity, and uses the baseline snapshot to write only
     * changed fields for a tracked document.
     */
    public function save(): bool
    {
        $em = AppContext::instance()->entityManager();

        $em->persist($this);

        return $em->flushEntity($this);
    }

    /**
     * Delete this document through the {@see EntityManager}.
     *
     * The key check provides a specific error message before the
     * EntityManager processes the deletion.
     *
     * @throws \RuntimeException when no primary key is declared or a key field
     *                           is unset
     */
    public function delete(): bool
    {
        $pkFields = Metadata::for(static::class)['pkFields'];

        if ($pkFields === []) {
            throw new \RuntimeException(
                'Cannot delete ' . static::class . ': no primary key is defined. '
                . 'Declare one with #[Column(pk: true)] or an idFields() override.'
            );
        }

        foreach ($pkFields as $field) {
            if (!isset($this->{$field})) {
                throw new \RuntimeException(sprintf(
                    "Cannot delete %s: ID field '%s' not set (key fields: %s)",
                    static::class,
                    $field,
                    implode(', ', $pkFields)
                ));
            }
        }

        AppContext::instance()->entityManager()->remove($this)->flush();

        return true;
    }

    /* -------------------------------------------------------------
     *  CHANGE TRACKING
     * ------------------------------------------------------------- */

    /**
     * Whether any field differs from the baseline snapshot.
     *
     * For an untracked document, returns true when any metadata field has a
     * value.
     */
    public function hasChanged(): bool
    {
        return AppContext::instance()->entityManager()->isDirty($this);
    }

    /**
     * Return field values that differ from the baseline snapshot.
     *
     * For an untracked document, returns all set values.
     *
     * @return array<string, mixed>
     */
    public function changedData(): array
    {
        return AppContext::instance()->entityManager()->dirtyData($this);
    }

    /**
     * Restore properties from the baseline snapshot.
     *
     * This has no effect on an untracked document.
     */
    public function loadState(): static
    {
        AppContext::instance()->entityManager()->revert($this);
        return $this;
    }
    /**
     * Reload this document from storage and update the instance in place.
     *
     * Returns this instance, or null if the document no longer exists.
     * Throws for untracked documents and documents with pending writes.
     */
    public function refresh(): ?static
    {
        $found = AppContext::instance()->entityManager()->refresh($this);

        return $found instanceof static ? $found : null;
    }
}