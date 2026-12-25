<?php

namespace Wexample\SymfonyAccounting\Repository\Traits;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\OneToManyAssociationMapping;
use Doctrine\ORM\PersistentCollection;
use LogicException;

/**
 * Reads for many entities at once what each would read on its own the first
 * time it is asked: a collection, or the entity an association points at.
 *
 * The statement is the one the lazy read runs, on its one table, `IN (…)`
 * standing for `=`: the same rows, in the same order within each entity, a
 * list costing a statement where it cost one a row.
 */
trait GroupedReadRepositoryTrait
{
    /** How many entities one statement asks for: each is a parameter of it. */
    private const int GROUPED_READ_SIZE = 500;

    abstract protected function getEntityManager(): EntityManagerInterface;

    abstract protected function getClassMetadata(): ClassMetadata;

    /**
     * A one-to-many collection of these entities — of this repository's
     * class, each read already —, filled as its own read would fill it.
     * A collection already read is left as it is, and so is one holding
     * elements not saved yet: its own read knows how to keep them.
     *
     * @param iterable<object> $owners
     */
    protected function readCollections(
        iterable $owners,
        string $field
    ): void {
        $entityManager = $this->getEntityManager();
        $metadata = $this->getClassMetadata();
        $mapping = $metadata->getAssociationMapping($field);
        $pending = [];

        if (! $mapping instanceof OneToManyAssociationMapping) {
            throw new LogicException(sprintf('"%s" is not a one-to-many collection of %s.', $field, $metadata->getName()));
        }

        foreach ($owners as $owner) {
            // What is found is handed to the entity the unit of work holds:
            // another object of the same id would be handed nothing, and
            // would read as empty. It is left to read its own.
            if (! $entityManager->contains($owner) || $entityManager->isUninitializedObject($owner)) {
                continue;
            }

            $collection = $metadata->getFieldValue($owner, $field);

            if ($collection instanceof PersistentCollection && ! $collection->isInitialized() && ! $collection->isDirty()) {
                $pending[spl_object_id($owner)] = [$owner, $collection];
            }
        }

        if ([] === $pending) {
            return;
        }

        $target = $entityManager->getClassMetadata($mapping->targetEntity);
        $repository = $entityManager->getRepository($mapping->targetEntity);

        foreach (array_chunk($pending, self::GROUPED_READ_SIZE, true) as $batch) {
            $elements = $repository->findBy([$mapping->mappedBy => array_column($batch, 0)], $mapping->orderBy() ?: null);
            $placed = [];

            foreach ($elements as $element) {
                $owner = $target->getFieldValue($element, $mapping->mappedBy);

                if (! is_object($owner) || ! isset($batch[spl_object_id($owner)])) {
                    // A row no longer its owner's in memory: none of these
                    // collections is said to be read, each reads its own.
                    continue 2;
                }

                $placed[] = [$batch[spl_object_id($owner)][1], $element];
            }

            // What a collection reading itself does with each of its rows,
            // then with itself: read, and nothing in it to save.
            foreach ($placed as [$collection, $element]) {
                $collection->hydrateAdd($element);
            }

            foreach ($batch as [, $collection]) {
                $collection->setInitialized(true);
                $collection->takeSnapshot();
            }
        }
    }

    /**
     * The entities of one class that associations point at and nothing read
     * yet, read together.
     *
     * @param class-string $class
     * @param iterable<object|null> $entities
     */
    protected function readEntities(
        string $class,
        iterable $entities
    ): void {
        $entityManager = $this->getEntityManager();
        $field = $entityManager->getClassMetadata($class)->getSingleIdentifierFieldName();
        $ids = [];

        foreach ($entities as $entity) {
            if (null !== $entity && $entityManager->isUninitializedObject($entity)) {
                // Its id as the unit of work knows it: asking the entity itself could read it.
                $ids[spl_object_id($entity)] = $entityManager->getUnitOfWork()->getEntityIdentifier($entity)[$field];
            }
        }

        foreach (array_chunk($ids, self::GROUPED_READ_SIZE) as $batch) {
            $entityManager->getRepository($class)->findBy([$field => $batch]);
        }
    }
}
