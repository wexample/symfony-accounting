<?php

namespace Wexample\SymfonyAccounting\Repository;

use DateTimeInterface;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Wexample\SymfonyAccounting\Entity\Invoice;
use Wexample\SymfonyAccounting\Entity\Ledger;
use Wexample\SymfonyAccounting\Entity\Party;
use Wexample\SymfonyAccounting\Enum\InvoiceDirection;
use Wexample\SymfonyAccounting\Enum\InvoiceRelationType;
use Wexample\SymfonyAccounting\Enum\InvoiceStatus;
use Wexample\SymfonyAccounting\Enum\InvoiceType;
use Wexample\SymfonyAccounting\Repository\Traits\GroupedReadRepositoryTrait;
use Wexample\SymfonyHelpers\Repository\AbstractRepository;
use Wexample\SymfonyOrganization\Entity\Organization;
use Wexample\SymfonyPayment\Entity\Payment;

/**
 * @method Invoice|null find($id, $lockMode = null, $lockVersion = null)
 * @method Invoice|null findOneBy(array $criteria, array $orderBy = null)
 * @method Invoice[]    findBy(array $criteria, array $orderBy = null, $limit = null, $offset = null)
 */
class InvoiceRepository extends AbstractRepository
{
    use GroupedReadRepositoryTrait;

    public static function getEntityClassName(): string
    {
        return Invoice::class;
    }

    /**
     * Emitted documents still expecting a payment, with what is left of each
     * read for all of them (loadAmounts()): every reader asks it.
     *
     * @return Invoice[]
     */
    public function findAwaitingPayment(
        Ledger $ledger,
        ?DateTimeInterface $from = null,
        ?DateTimeInterface $to = null
    ): array {
        $builder = $this->createQueryBuilder('i')
            ->where('i.ledger = :ledger')
            ->andWhere('i.status IN (:statuses)')
            ->setParameter('ledger', $ledger->getId(), UuidType::NAME)
            ->setParameter('statuses', [InvoiceStatus::Emitted->value, InvoiceStatus::PartiallyPaid->value])
            ->orderBy('i.dateInvoice', self::SORT_DESC);

        if ($from) {
            $builder->andWhere('i.dateInvoice >= :from')->setParameter('from', \DateTimeImmutable::createFromInterface($from)->setTime(0, 0), 'date_immutable');
        }

        if ($to) {
            $builder->andWhere('i.dateInvoice <= :to')->setParameter('to', \DateTimeImmutable::createFromInterface($to)->setTime(0, 0), 'date_immutable');
        }

        $invoices = array_values(array_filter(
            $builder->getQuery()->getResult(),
            fn (Invoice $invoice) => $invoice->getType()->isPayable() || $invoice->isCreditNote()
        ));
        $this->loadAmounts($invoices);

        return $invoices;
    }

    /**
     * Reads together whose these documents are: the party of each and the
     * organization it is, where a list printing their names would read them
     * one document after the other.
     *
     * @param iterable<Invoice> $invoices
     */
    public function loadParties(iterable $invoices): void
    {
        $parties = [];

        foreach ($invoices as $invoice) {
            $parties[] = $invoice->getParty();
        }

        $this->readEntities(Party::class, $parties);
        $this->readEntities(Organization::class, array_map(static fn (?Party $party) => $party?->getOrganization(), $parties));
    }

    /**
     * Reads together the lines of these documents, where each would read its
     * own the first time it is asked for them.
     *
     * @param iterable<Invoice> $invoices
     */
    public function loadItems(iterable $invoices): void
    {
        $this->readCollections($invoices, 'items');
    }

    /**
     * Reads together what the amounts of these documents are computed from —
     * their lines, the payments allocated to them, the credit notes taking
     * part of them back and the lines of those —, where each document would
     * read them on its own the first time it is asked its total or what is
     * left of it. Nothing is computed here: the documents do, as before.
     *
     * @param iterable<Invoice> $invoices
     */
    public function loadAmounts(iterable $invoices): void
    {
        $invoices = [...$invoices];
        $this->loadItems($invoices);
        $this->readCollections($invoices, 'allocations');
        $this->readCollections($invoices, 'outgoingRelations');
        $credits = [];

        foreach ($invoices as $invoice) {
            foreach ($invoice->getOutgoingRelations() as $relation) {
                if (InvoiceRelationType::Credit === $relation->getType()) {
                    $credits[] = $relation->getTarget();
                }
            }
        }

        $this->readEntities(Invoice::class, $credits);
        // Only an emitted credit note takes anything back: the others are not asked their total.
        $this->loadItems(array_filter($credits, static fn (Invoice $credit) => $credit->getStatus()->isEmitted()));
    }

    /**
     * Reads together the documents linked to these, both ways — the links,
     * and the document at the other end of each —, as a list shows them
     * beside each document.
     *
     * @param iterable<Invoice> $invoices
     */
    public function loadLinks(iterable $invoices): void
    {
        $invoices = [...$invoices];
        $this->readCollections($invoices, 'outgoingRelations');
        $this->readCollections($invoices, 'incomingRelations');
        $linked = [];

        foreach ($invoices as $invoice) {
            foreach ($invoice->getOutgoingRelations() as $relation) {
                $linked[] = $relation->getTarget();
            }

            foreach ($invoice->getIncomingRelations() as $relation) {
                $linked[] = $relation->getSource();
            }
        }

        $this->readEntities(Invoice::class, $linked);
    }

    /**
     * Emitted sale documents of a period of the given types, their party with
     * them: what counts toward a sales total, without hydrating the purchases,
     * drafts and quotations of the period.
     *
     * @param list<InvoiceType> $types
     * @return Invoice[]
     */
    public function findEmittedSalesForPeriod(
        Ledger $ledger,
        DateTimeInterface $from,
        DateTimeInterface $to,
        array $types
    ): array {
        $emitted = array_values(array_filter(InvoiceStatus::cases(), static fn (InvoiceStatus $status) => $status->isEmitted()));

        return $this->createQueryBuilder('i')
            ->addSelect('p')
            ->leftJoin('i.party', 'p')
            ->where('i.ledger = :ledger')
            ->andWhere('i.dateInvoice >= :from')
            ->andWhere('i.dateInvoice <= :to')
            ->andWhere('i.direction = :sale')
            ->andWhere('i.status IN (:statuses)')
            ->andWhere('i.type IN (:types)')
            ->setParameter('ledger', $ledger->getId(), UuidType::NAME)
            ->setParameter('from', \DateTimeImmutable::createFromInterface($from)->setTime(0, 0), 'date_immutable')
            ->setParameter('to', \DateTimeImmutable::createFromInterface($to)->setTime(0, 0), 'date_immutable')
            ->setParameter('sale', InvoiceDirection::Sale->value)
            ->setParameter('statuses', array_map(static fn (InvoiceStatus $status) => $status->value, $emitted))
            ->setParameter('types', array_map(static fn (InvoiceType $type) => $type->value, $types))
            ->orderBy('i.dateInvoice', self::SORT_ASC)
            ->getQuery()
            ->getResult();
    }

    /**
     * Emitted sale documents of a period of the given types that can be sales
     * to a consumer of another country: those whose party's organization is of
     * one of $countryCodes, not of the ledger's own country, and has no VAT
     * number or is a person. Their party, its organization and its country
     * come with them, and their lines are read for all of them.
     *
     * The database answers on the organizations as they are saved; whoever
     * counts these sales still tests each one, on what its party is by then.
     * The sales of $party are returned whatever is saved of it: the one being
     * billed may have been changed in the same breath.
     *
     * @param list<InvoiceType> $types
     * @param list<string> $countryCodes ISO alpha-2, upper case.
     * @return Invoice[]
     */
    public function findEmittedSalesToConsumersAbroadForPeriod(
        Ledger $ledger,
        DateTimeInterface $from,
        DateTimeInterface $to,
        array $types,
        array $countryCodes,
        ?Party $party = null
    ): array {
        $emitted = array_values(array_filter(InvoiceStatus::cases(), static fn (InvoiceStatus $status) => $status->isEmitted()));
        $abroad = "UPPER(c.isoAlpha2Code) IN (:countries) AND (o.vatNumber IS NULL OR o.vatNumber = '' OR o.individual = true)";

        $builder = $this->createQueryBuilder('i')
            ->addSelect('p', 'o', 'c')
            ->join('i.party', 'p')
            ->join('p.organization', 'o')
            ->leftJoin('o.country', 'c')
            ->where('i.ledger = :ledger')
            ->andWhere('i.dateInvoice >= :from')
            ->andWhere('i.dateInvoice <= :to')
            ->andWhere('i.direction = :sale')
            ->andWhere('i.status IN (:statuses)')
            ->andWhere('i.type IN (:types)')
            ->setParameter('ledger', $ledger->getId(), UuidType::NAME)
            ->setParameter('from', \DateTimeImmutable::createFromInterface($from)->setTime(0, 0), 'date_immutable')
            ->setParameter('to', \DateTimeImmutable::createFromInterface($to)->setTime(0, 0), 'date_immutable')
            ->setParameter('sale', InvoiceDirection::Sale->value)
            ->setParameter('statuses', array_map(static fn (InvoiceStatus $status) => $status->value, $emitted))
            ->setParameter('types', array_map(static fn (InvoiceType $type) => $type->value, $types))
            ->setParameter('countries', $countryCodes)
            ->orderBy('i.dateInvoice', self::SORT_ASC);

        if ($home = $ledger->getCountry()) {
            // Told by the row of the country rather than by its code: what is
            // left out is of the ledger's own row, and so of its code for sure.
            $abroad .= ' AND o.country <> :home';
            $builder->setParameter('home', $home->getId(), UuidType::NAME);
        }

        if ($party) {
            $builder->andWhere('('.$abroad.') OR i.party = :party')->setParameter('party', $party->getId(), UuidType::NAME);
        } else {
            $builder->andWhere($abroad);
        }

        $sales = $builder->getQuery()->getResult();
        $this->loadItems($sales);

        return $sales;
    }

    /**
     * Whether a document was already made from the model in the month of $date.
     */
    public function hasFromModelInMonth(
        Invoice $model,
        DateTimeInterface $date
    ): bool {
        $day = \DateTimeImmutable::createFromInterface($date)->setTime(0, 0);

        return (int) $this->createQueryBuilder('i')
            ->select('COUNT(i.id)')
            ->where('i.model = :model')
            ->andWhere('i.dateInvoice >= :from')
            ->andWhere('i.dateInvoice <= :to')
            ->setParameter('model', $model->getId(), UuidType::NAME)
            ->setParameter('from', $day->modify('first day of this month'), 'date_immutable')
            ->setParameter('to', $day->modify('last day of this month'), 'date_immutable')
            ->getQuery()
            ->getSingleScalarResult() > 0;
    }

    public function findOneByNumber(
        Ledger $ledger,
        string $number
    ): ?Invoice {
        return $this->findOneBy(['ledger' => $ledger, 'number' => $number]);
    }

    /**
     * The bill a paid payable was invoiced with: none when it was not, or when
     * the payable is a document itself.
     */
    public function findBillForPayment(Payment $payment): ?Invoice
    {
        return $this->findOneBy(['payment' => $payment, 'type' => InvoiceType::Bill]);
    }

    public function findOneByPaymentReference(
        Ledger $ledger,
        string $reference
    ): ?Invoice {
        return $this->findOneBy(['ledger' => $ledger, 'paymentReference' => $reference]);
    }

    /**
     * @return Invoice[]
     */
    public function findForPeriod(
        Ledger $ledger,
        DateTimeInterface $from,
        DateTimeInterface $to
    ): array {
        return $this->createQueryBuilder('i')
            ->where('i.ledger = :ledger')
            ->andWhere('i.dateInvoice >= :from')
            ->andWhere('i.dateInvoice <= :to')
            ->setParameter('ledger', $ledger->getId(), UuidType::NAME)
            ->setParameter('from', \DateTimeImmutable::createFromInterface($from)->setTime(0, 0), 'date_immutable')
            ->setParameter('to', \DateTimeImmutable::createFromInterface($to)->setTime(0, 0), 'date_immutable')
            ->orderBy('i.dateInvoice', self::SORT_ASC)
            ->getQuery()
            ->getResult();
    }
}
