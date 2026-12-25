<?php

namespace Wexample\SymfonyAccounting\Tests\Integration;

use DateTimeImmutable;
use Wexample\SymfonyAccounting\Enum\InvoiceDirection;
use Wexample\SymfonyAccounting\Enum\VatKind;
use Wexample\SymfonyAccounting\Enum\VatPeriodicity;
use Wexample\SymfonyAccounting\Exception\AccountingException;
use Wexample\SymfonyAccounting\Service\Bank\AllocationService;
use Wexample\SymfonyAccounting\Service\Invoice\InvoiceEmissionService;
use Wexample\SymfonyAccounting\Service\Invoice\InvoiceFactory;
use Wexample\SymfonyAccounting\Service\Ledger\PostingService;
use Wexample\SymfonyAccounting\Service\Report\TrialBalanceService;
use Wexample\SymfonyAccounting\Service\Vat\VatPeriodService;
use Wexample\SymfonyAccounting\Service\Vat\VatPositionService;
use Wexample\SymfonyAccounting\Service\Vat\VatReturnService;

class VatTest extends AbstractAccountingTestCase
{
    private function vat(): VatReturnService
    {
        return $this->service(VatReturnService::class);
    }

    private function purchase($ledger, $supplier, int $price, string $date, int $rate = 2000): void
    {
        $factory = $this->service(InvoiceFactory::class);
        $purchase = $factory->create($ledger, direction: InvoiceDirection::Purchase, party: $supplier, dateInvoice: new DateTimeImmutable($date))
            ->setNumber('P-'.uniqid());
        $factory->addItem($purchase, 'Purchase', $price, vatRate: $rate);
        $this->service(InvoiceEmissionService::class)->emit($purchase);
    }

    public function testPeriods(): void
    {
        $ledger = $this->createLedger();
        $ledger->setVatPeriodicity(VatPeriodicity::Quarterly);
        $periods = $this->service(VatPeriodService::class);

        [$from, $to] = $periods->getPeriodFor($ledger, new DateTimeImmutable('2026-05-17'));
        $this->assertSame(['2026-04-01', '2026-06-30'], [$from->format('Y-m-d'), $to->format('Y-m-d')]);
        $this->assertCount(4, $periods->getPeriodsOfYear($ledger, 2026));

        $ledger->setVatPeriodicity(VatPeriodicity::Monthly);
        $this->assertCount(12, $periods->getPeriodsOfYear($ledger, 2026));
    }

    public function testQuarterlyReturnAndSettlement(): void
    {
        $ledger = $this->createLedger('BE');
        $customer = $this->createParty($ledger);
        $supplier = $this->createParty($ledger, 'Supplier', customer: false, supplier: true);
        $foreignCustomer = $this->createParty($ledger, 'Dutch BV', 'NL', 'NL123456789B01');
        $foreignSupplier = $this->createParty($ledger, 'US Inc', 'US', customer: false, supplier: true);

        $this->emitSale($ledger, $customer, 100000, '2026-01-15');
        $this->emitSale($ledger, $foreignCustomer, 50000, '2026-02-15');
        $this->purchase($ledger, $supplier, 30000, '2026-02-01');
        $this->purchase($ledger, $foreignSupplier, 10000, '2026-03-01');
        // Outside the quarter.
        $this->emitSale($ledger, $customer, 999999, '2026-04-02');

        $return = $this->vat()->compute($ledger, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-03-31'));

        $domesticSales = $return->sum(InvoiceDirection::Sale, VatKind::Domestic);
        $this->assertSame(['base' => 100000, 'due' => 20000, 'deductible' => 0], array_slice($domesticSales, 0, 3));
        $this->assertSame(50000, $return->sum(InvoiceDirection::Sale, VatKind::IntraEuServices)['base']);
        // Services bought outside the EU: self-assessed, apart from those bought in the EU.
        $importedServices = $return->sum(InvoiceDirection::Purchase, VatKind::ImportedServices);
        $this->assertSame(['base' => 10000, 'due' => 2000, 'deductible' => 2000], array_slice($importedServices, 0, 3));
        $this->assertSame(0, $return->sum(InvoiceDirection::Purchase, VatKind::ReverseCharge)['base']);
        $this->assertSame(22000, $return->getDue());
        $this->assertSame(8000, $return->getDeductible());
        $this->assertSame(14000, $return->getNet());

        $entry = $this->vat()->settle($return);
        $this->assertTrue($entry->isBalanced());
        $this->assertContains('4455:0/14000', $this->describeLines($entry));

        $this->expectException(AccountingException::class);
        $this->vat()->settle($return);
    }

    /**
     * A period sharing days with one already settled is refused: their VAT
     * would be moved to what is payable a second time. Once that settlement
     * is reversed, or for a period beside it, the settlement goes through.
     */
    public function testAPeriodOverlappingASettledOneIsNotSettledAgain(): void
    {
        $ledger = $this->createLedger('BE');
        $this->emitSale($ledger, $this->createParty($ledger), 100000, '2026-03-15');
        $this->emitSale($ledger, $this->createParty($ledger, 'Client B'), 50000, '2026-04-10');
        $settle = fn (string $from, string $to) => $this->vat()->settle($this->vat()->compute($ledger, new DateTimeImmutable($from), new DateTimeImmutable($to)));
        $refused = function (string $from, string $to) use ($settle): void {
            try {
                $settle($from, $to);
                $this->fail(sprintf('%s to %s shares days with a period already settled.', $from, $to));
            } catch (AccountingException) {
            }
        };

        // March settled alone, where the quarter was meant.
        $march = $settle('2026-03-01', '2026-03-31');
        $refused('2026-01-01', '2026-03-31');

        $this->service(PostingService::class)->reverse($march);
        $settle('2026-01-01', '2026-03-31');
        $refused('2026-03-31', '2026-04-30');
        $refused('2025-01-01', '2026-12-31');

        $settle('2026-04-01', '2026-06-30');
        $this->assertSame(-30000, $this->service(TrialBalanceService::class)->build($ledger)->getBalance('4455'));
    }

    public function testCreditIsCarriedForward(): void
    {
        $ledger = $this->createLedger();
        $supplier = $this->createParty($ledger, 'Supplier', customer: false, supplier: true);
        $this->purchase($ledger, $supplier, 50000, '2026-01-10');

        $first = $this->vat()->compute($ledger, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-03-31'));
        $this->assertSame(-10000, $first->getNet());
        $this->assertContains('4453:10000/0', $this->describeLines($this->vat()->settle($first)));

        $this->emitSale($ledger, $this->createParty($ledger), 80000, '2026-04-10');
        $second = $this->vat()->compute($ledger, new DateTimeImmutable('2026-04-01'), new DateTimeImmutable('2026-06-30'));
        $this->assertSame(10000, $second->previousCredit);
        $this->assertSame(16000 - 10000, $second->getNet());
    }

    public function testVatOnPaymentsIsDueWhenPaid(): void
    {
        $ledger = $this->createLedger();
        $ledger->setVatOnPayments(true);
        $bank = $this->createBankAccount($ledger);
        $invoice = $this->emitSale($ledger, $this->createParty($ledger), 100000, '2026-03-20');

        $q1 = $this->vat()->compute($ledger, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-03-31'));
        $this->assertSame(0, $q1->getDue());

        // Half paid in April.
        $this->service(AllocationService::class)->allocate($this->createTransaction($bank, 60000, '2026-04-05'), $invoice);
        $q2 = $this->vat()->compute($ledger, new DateTimeImmutable('2026-04-01'), new DateTimeImmutable('2026-06-30'));
        $this->assertSame(10000, $q2->getDue());
        $this->assertSame(50000, $q2->sum(InvoiceDirection::Sale)['base']);
    }

    public function testDeposits(): void
    {
        $ledger = $this->createLedger();
        $ledger->setVatPeriodicity(VatPeriodicity::Annual);
        $bank = $this->createBankAccount($ledger);
        $this->emitSale($ledger, $this->createParty($ledger), 100000, '2026-03-01');
        $this->service(AllocationService::class)->allocateToAccount($this->createTransaction($bank, -5500, '2026-07-15'), '4451');

        $year = $this->vat()->compute($ledger, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-12-31'));
        $this->assertSame(5500, $year->deposits);
        $this->assertSame(20000 - 5500, $year->getNet());
    }

    /**
     * Settling empties each account of the VAT it holds: the deductible VAT
     * of fixed assets leaves the account it was booked on, the rest its own.
     */
    public function testSettlingEmptiesTheAccountOfDeductibleVatOnFixedAssets(): void
    {
        $ledger = $this->createLedger('BE');
        $supplier = $this->createParty($ledger, 'Supplier', customer: false, supplier: true);
        $factory = $this->service(InvoiceFactory::class);
        $purchase = $factory->create($ledger, direction: InvoiceDirection::Purchase, party: $supplier, dateInvoice: new DateTimeImmutable('2026-02-04'))
            ->setNumber('P-'.uniqid());
        $factory->addItem($purchase, 'Laptop', 150000, vatRate: 2000, accountNumber: '2400');
        $factory->addItem($purchase, 'Paper', 10000, vatRate: 2000);
        $this->service(InvoiceEmissionService::class)->emit($purchase);

        $entry = $this->vat()->settle($this->vat()->compute($ledger, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-03-31')));

        $this->assertSame(['4452:0/30000', '4456:0/2000', '4453:32000/0'], $this->describeLines($entry));
        $balance = $this->service(TrialBalanceService::class)->build($ledger);
        $this->assertSame(0, $balance->getBalance('4452'));
        $this->assertSame(0, $balance->getBalance('4456'));
    }

    public function testFixedAssetVatIsBookedApartAndThePositionReadsTheYear(): void
    {
        $ledger = $this->createLedger('BE');
        $ledger->setVatPeriodicity(VatPeriodicity::Quarterly);
        $supplier = $this->createParty($ledger, 'Supplier', customer: false, supplier: true);
        $this->emitSale($ledger, $this->createParty($ledger), 100000, '2026-01-15');

        $factory = $this->service(InvoiceFactory::class);
        $purchase = $factory->create($ledger, direction: InvoiceDirection::Purchase, party: $supplier, dateInvoice: new DateTimeImmutable('2026-05-04'))
            ->setNumber('P-'.uniqid());
        $factory->addItem($purchase, 'Laptop', 150000, vatRate: 2000, accountNumber: '2400');
        $factory->addItem($purchase, 'Paper', 10000, vatRate: 2000);
        $this->service(InvoiceEmissionService::class)->emit($purchase);

        $this->assertContains('4452:30000/0', $this->describeLines($this->entryOf($purchase)));

        $position = $this->service(VatPositionService::class)->build($ledger, 2026);

        $this->assertCount(4, $position->periods);
        $this->assertSame(20000, $position->periods[0]->collected);
        $this->assertSame(32000, $position->periods[1]->deductible);
        $this->assertSame(30000, $position->periods[1]->deductibleAssets);
        $this->assertSame(-12000, $position->getBalance());
    }
}
