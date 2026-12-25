<?php

namespace Wexample\SymfonyAccounting\Tests\Integration;

use DateTimeImmutable;
use Wexample\SymfonyAccounting\Class\LatePenaltyPolicy;
use Wexample\SymfonyAccounting\Entity\Allocation;
use Wexample\SymfonyAccounting\Entity\Invoice;
use Wexample\SymfonyAccounting\Entity\InvoiceItem;
use Wexample\SymfonyAccounting\Entity\Ledger;
use Wexample\SymfonyAccounting\Enum\FiscalYearStatus;
use Wexample\SymfonyAccounting\Enum\InvoiceDirection;
use Wexample\SymfonyAccounting\Enum\InvoiceStatus;
use Wexample\SymfonyAccounting\Enum\InvoiceType;
use Wexample\SymfonyAccounting\Enum\VatKind;
use Wexample\SymfonyAccounting\Exception\AccountingException;
use Wexample\SymfonyAccounting\Exception\ClosedFiscalYearException;
use Wexample\SymfonyAccounting\Exception\InvoiceTransitionException;
use Wexample\SymfonyAccounting\Exception\NoFiscalYearException;
use Wexample\SymfonyAccounting\Repository\InvoiceRelationRepository;
use Wexample\SymfonyAccounting\Repository\InvoiceRepository;
use Wexample\SymfonyAccounting\Service\Bank\AllocationService;
use Wexample\SymfonyAccounting\Service\Invoice\InvoiceAccountingService;
use Wexample\SymfonyAccounting\Service\Invoice\InvoiceEmissionService;
use Wexample\SymfonyAccounting\Service\Invoice\InvoiceFactory;
use Wexample\SymfonyAccounting\Service\Invoice\InvoiceNumberingService;
use Wexample\SymfonyAccounting\Service\Invoice\InvoiceWorkflow;
use Wexample\SymfonyAccounting\Service\Invoice\LatePenaltyCalculator;
use Wexample\SymfonyAccounting\Service\Jurisdiction\JurisdictionRegistry;
use Wexample\SymfonyAccounting\Service\Ledger\FiscalYearService;
use Wexample\SymfonyCheck\Service\CheckService;
use Wexample\SymfonyMoney\Enum\PriceUnit;

class InvoiceTest extends AbstractAccountingTestCase
{
    private function factory(): InvoiceFactory
    {
        return $this->service(InvoiceFactory::class);
    }

    private function emission(): InvoiceEmissionService
    {
        return $this->service(InvoiceEmissionService::class);
    }

    public function testPricing(): void
    {
        $ledger = $this->createLedger();
        $invoice = $this->factory()->create($ledger, party: $this->createParty($ledger));
        // 26 days at 125.00.
        $this->factory()->addItem($invoice, 'Development', 12500, 2600);

        $this->assertSame(325000, $invoice->calcPriceSubTotal());
        $this->assertSame(390000, $invoice->calcPriceFinal());

        $invoice->setPriceDiscount(1000, PriceUnit::Percent);
        $this->assertSame(292500, $invoice->calcPriceNet());
        $this->assertSame(351000, $invoice->calcPriceFinal());

        $invoice->setPriceDiscount(null);
        $invoice->setPriceOverridden(11111);
        $this->assertSame(11111, $invoice->calcPriceFinal());
    }

    public function testDurations(): void
    {
        $ledger = $this->createLedger();
        $this->assertSame(21, $this->factory()->durationToQuantity($ledger, '1h30'));
        $this->assertSame(200, $this->factory()->durationToQuantity($ledger, '2j'));
        $this->assertSame(150, $this->factory()->durationToQuantity($ledger, '1d 3h30m'));
    }

    public function testNumbering(): void
    {
        $ledger = $this->createLedger();
        $ledger->setInvoicePrefix('WEE');
        $party = $this->createParty($ledger);
        $numbering = $this->service(InvoiceNumberingService::class);

        $draft = $this->factory()->create($ledger, party: $party, dateInvoice: new DateTimeImmutable('2026-02-01'));
        $this->factory()->addItem($draft, 'A', 1000);
        $this->assertNull($draft->getNumber());
        $this->assertSame('BIL-WEE2026-0001', $numbering->peek($draft));
        $this->assertSame('BIL-WEE2026-0001', $numbering->peek($draft));

        $first = $this->emission()->emit($draft);
        $second = $this->emitSale($ledger, $party);
        $this->assertSame('BIL-WEE2026-0001', $first->getNumber());
        $this->assertSame('BIL-WEE2026-0002', $second->getNumber());

        $quotation = $this->factory()->create($ledger, InvoiceType::Quotation, party: $party);
        $this->factory()->addItem($quotation, 'Q', 1000);
        $this->assertStringStartsWith('QUO-WEE', $this->emission()->emit($quotation)->getNumber());

        $nextYear = $this->factory()->create($ledger, party: $party, dateInvoice: new DateTimeImmutable('2027-01-03'));
        $this->assertSame('BIL-WEE2027-0001', $numbering->peek($nextYear));
    }

    public function testWorkflow(): void
    {
        $ledger = $this->createLedger();
        $workflow = $this->service(InvoiceWorkflow::class);
        $invoice = $this->factory()->create($ledger, party: $this->createParty($ledger));
        $this->factory()->addItem($invoice, 'A', 1000);
        $this->em()->flush();

        $this->assertTrue($workflow->submit($invoice));
        $this->assertTrue($workflow->approve($invoice));

        try {
            $workflow->transition($invoice, InvoiceStatus::Paid);
            $this->fail('Paid is set by payments only.');
        } catch (InvoiceTransitionException) {
        }

        $this->emission()->emit($invoice);
        $this->assertSame(InvoiceStatus::Emitted, $invoice->getStatus());
        $this->assertNotNull($invoice->getIssuerSnapshot());
        $this->assertSame('Client A', $invoice->getPartySnapshot()['name']);
        $this->assertSame($invoice->getDateInvoice()->modify('+30 days')->format('Y-m-d'), $invoice->getDateDue()->format('Y-m-d'));

        $this->expectException(AccountingException::class);
        $this->factory()->addItem($invoice, 'Late item', 100);
    }

    /**
     * A document booked when emitted is refused before its number is taken
     * when no open fiscal year covers its date: it stays a draft, and its
     * series keeps the number.
     */
    public function testEmissionIsRefusedBeforeTheNumberWhenNoOpenFiscalYearCoversTheDate(): void
    {
        $ledger = $this->createLedger();
        $ledger->setInvoicePrefix('WEE');
        $party = $this->createParty($ledger);
        $numbering = $this->service(InvoiceNumberingService::class);

        $early = $this->factory()->create($ledger, party: $party, dateInvoice: new DateTimeImmutable('2027-01-02'));
        $this->factory()->addItem($early, 'A', 1000);
        $this->em()->flush();

        try {
            $this->emission()->emit($early);
            $this->fail('No fiscal year covers 2027.');
        } catch (NoFiscalYearException) {
        }

        $this->assertSame(InvoiceStatus::Draft, $early->getStatus());
        $this->assertNull($early->getNumber());
        $this->assertSame('BIL-WEE2027-0001', $numbering->peek($early));

        // A closed year refuses the same way.
        $late = $this->factory()->create($ledger, party: $party, dateInvoice: new DateTimeImmutable('2026-02-01'));
        $this->factory()->addItem($late, 'B', 1000);
        $this->em()->flush();
        $this->service(FiscalYearService::class)->getForDate($ledger, new DateTimeImmutable('2026-02-01'))->setStatus(FiscalYearStatus::Closed);

        try {
            $this->emission()->emit($late);
            $this->fail('2026 is closed.');
        } catch (ClosedFiscalYearException) {
        }

        $this->assertSame(InvoiceStatus::Draft, $late->getStatus());
        $this->assertSame('BIL-WEE2026-0001', $numbering->peek($late));

        // A ledger that does not book at emission emits whatever the year.
        $ledger->setSettings(['auto_post_invoices' => false] + $ledger->getSettings());
        $this->assertSame('BIL-WEE2027-0001', $this->emission()->emit($early)->getNumber());
    }

    public function testPurchaseNeedsTheSupplierNumber(): void
    {
        $ledger = $this->createLedger();
        $supplier = $this->createParty($ledger, 'Supplier', customer: false, supplier: true);
        $purchase = $this->factory()->create($ledger, direction: InvoiceDirection::Purchase, party: $supplier);
        $this->factory()->addItem($purchase, 'Hosting', 5000);

        try {
            $this->emission()->emit($purchase);
            $this->fail('A purchase keeps its supplier number.');
        } catch (AccountingException) {
        }

        $purchase->setNumber('F-2026-77');
        $this->emission()->emit($purchase);
        $this->assertSame('F-2026-77', $purchase->getNumber());
        $this->assertSame(['61:5000/0', '4456:1000/0', '401:0/6000'], $this->describeLines($this->entryOf($purchase)));
    }

    public function testSaleBooking(): void
    {
        $ledger = $this->createLedger();
        $invoice = $this->emitSale($ledger, $this->createParty($ledger), 10000);
        $entry = $this->entryOf($invoice);

        $this->assertSame(['706:0/10000', '4457:0/2000', '411:12000/0'], $this->describeLines($entry));
        $this->assertSame('S_DOM_2000', $entry->getLines()[1]->getVatCode());
        $this->assertSame($invoice->getParty(), $entry->getLines()[2]->getParty());
        $this->assertSame($invoice->getNumber(), $entry->getPieceReference());

        // Booked once.
        $this->assertSame($entry, $this->service(InvoiceAccountingService::class)->book($invoice));
    }

    public function testMultiRateWithDiscount(): void
    {
        $ledger = $this->createLedger();
        $invoice = $this->factory()->create($ledger, party: $this->createParty($ledger));
        $this->factory()->addItem($invoice, 'Service', 10000, vatRate: 2100);
        $this->factory()->addItem($invoice, 'Book', 10000, vatRate: 600, goods: true);
        $this->factory()->addItem($invoice, 'Training', 5000, vatRate: 2100, accountNumber: '7061');
        $invoice->setPriceDiscount(5000, PriceUnit::Money);
        $this->em()->flush();
        $this->emission()->emit($invoice);

        $entry = $this->entryOf($invoice);
        $this->assertTrue($entry->isBalanced());
        $this->assertSame($invoice->calcPriceFinal(), $entry->getLines()->last()->getDebit());
        // 50.00 off spread 30/20 on the 21 % and 6 % bases.
        $this->assertSame(
            ['706:0/8000', '7061:0/4000', '707:0/8000', '4457:0/2520', '4457:0/480', '411:23000/0'],
            $this->describeLines($entry)
        );
    }

    public function testIntraEuServiceSale(): void
    {
        $ledger = $this->createLedger('BE');
        $customer = $this->createParty($ledger, 'French Co', 'FR', 'FR12345678901');
        $invoice = $this->emitSale($ledger, $customer, 10000);

        $this->assertSame(VatKind::IntraEuServices, $invoice->getItems()->first()->getVatKind());
        $this->assertSame(10000, $invoice->calcPriceFinal());
        $this->assertSame(['706:0/10000', '411:10000/0'], $this->describeLines($this->entryOf($invoice)));

        $mentions = $this->service(JurisdictionRegistry::class)->forLedger($ledger)->getInvoiceMentions($invoice);
        $this->assertSame('mention.vat.reverse_charge', $mentions[0]->key);
    }

    public function testReverseChargePurchase(): void
    {
        $ledger = $this->createLedger('BE');
        $supplier = $this->createParty($ledger, 'US Software', 'US', null, customer: false, supplier: true);
        $purchase = $this->factory()->create($ledger, direction: InvoiceDirection::Purchase, party: $supplier)->setNumber('INV-9');
        $this->factory()->addItem($purchase, 'Licence', 10000, vatRate: 2100);
        $this->emission()->emit($purchase);

        $this->assertSame(10000, $purchase->calcPriceFinal());
        $this->assertSame(
            ['61:10000/0', '4456:2100/0', '4454:0/2100', '401:0/10000'],
            $this->describeLines($this->entryOf($purchase))
        );
    }

    public function testFranchiseSale(): void
    {
        $ledger = $this->createLedger();
        $ledger->setVatSubject(false);
        $invoice = $this->emitSale($ledger, $this->createParty($ledger), 10000);

        $this->assertSame(10000, $invoice->calcPriceFinal());
        $this->assertSame(VatKind::Franchise, $invoice->getItems()->first()->getVatKind());
    }

    public function testPurchaseOfANonVatSubjectCompany(): void
    {
        $ledger = $this->createLedger();
        $ledger->setVatSubject(false);
        $supplier = $this->createParty($ledger, 'Supplier', customer: false, supplier: true);
        $purchase = $this->factory()->create($ledger, direction: InvoiceDirection::Purchase, party: $supplier)->setNumber('S-9');
        $this->factory()->addItem($purchase, 'Software', 10000, vatRate: 2100);
        $this->emission()->emit($purchase);

        // The supplier's VAT is paid, and is a cost.
        $this->assertSame(12100, $purchase->calcPriceFinal());
        $this->assertSame(['61:12100/0', '401:0/12100'], $this->describeLines($this->entryOf($purchase)));
    }

    public function testVatOnPayments(): void
    {
        $ledger = $this->createLedger();
        $ledger->setVatOnPayments(true);
        $invoice = $this->emitSale($ledger, $this->createParty($ledger));

        $this->assertSame(['706:0/10000', '4458:0/2000', '411:12000/0'], $this->describeLines($this->entryOf($invoice)));
    }

    public function testQuotationToBill(): void
    {
        $ledger = $this->createLedger();
        $party = $this->createParty($ledger);
        $quotation = $this->factory()->create($ledger, InvoiceType::Quotation, party: $party);
        $this->factory()->addItem($quotation, 'Website', 300000);
        $this->emission()->emit($quotation);
        $this->service(InvoiceWorkflow::class)->accept($quotation);

        // A quotation is not booked.
        $this->assertNull($this->entryOf($quotation));

        $bill = $this->factory()->createBillFromQuotation($quotation);
        $this->em()->flush();

        $this->assertSame(InvoiceType::Bill, $bill->getType());
        $this->assertSame(360000, $bill->calcPriceFinal());
        $this->assertCount(1, $this->service(InvoiceRelationRepository::class)->findBy(['source' => $quotation]));
    }

    public function testFullCreditNoteIsBookedReversed(): void
    {
        $ledger = $this->createLedger();
        $bill = $this->emitSale($ledger, $this->createParty($ledger));
        $credit = $this->factory()->createCreditNote($bill);
        $this->em()->flush();
        $this->emission()->emit($credit);

        $this->assertStringStartsWith('CRE-', $credit->getNumber());
        $this->assertSame(12000, $credit->calcPriceFinal());
        $this->assertSame(['706:10000/0', '4457:2000/0', '411:0/12000'], $this->describeLines($this->entryOf($credit)));
        $this->assertSame(-1, $credit->getPaymentSign());
    }

    public function testCancelingAnEmittedDocumentReversesItsEntry(): void
    {
        $ledger = $this->createLedger();
        $bill = $this->emitSale($ledger, $this->createParty($ledger));
        $this->service(InvoiceWorkflow::class)->transition($bill, InvoiceStatus::Canceled);

        $entries = $this->em()->getRepository(\Wexample\SymfonyAccounting\Entity\JournalEntry::class)->findBy(['sourceId' => (string) $bill->getId()]);
        $this->assertCount(2, $entries);
        $this->assertSame($entries[0]->getTotalDebit(), $entries[1]->getTotalCredit());
    }

    public function testLatePenalties(): void
    {
        $ledger = $this->createLedger();
        $bill = $this->emitSale($ledger, $this->createParty($ledger), 100000, '2026-01-01', vatRate: 0);
        // Due 2026-01-31, paid 45 days later.
        $paidAt = new DateTimeImmutable('2026-03-17');
        $calculator = $this->service(LatePenaltyCalculator::class);

        $annual = $calculator->calculate($bill, $paidAt, new LatePenaltyPolicy(LatePenaltyPolicy::MODE_ANNUAL, 1200, 4000));
        $this->assertSame(45, $annual->daysLate);
        // 1000.00 × 12 % × 45 / 365 = 14.79.
        $this->assertSame(1479, $annual->getInterest());
        $this->assertSame(5479, $annual->getTotal());

        $monthly = $calculator->calculate($bill, $paidAt, new LatePenaltyPolicy(LatePenaltyPolicy::MODE_MONTHLY, 1000, 4000));
        // February entirely (100.00), then 17 of 31 March days (54.84).
        $this->assertSame([100000 / 10, 5484], array_column($monthly->lines, 'amount'));

        $this->assertNull($calculator->calculate($bill, new DateTimeImmutable('2026-01-20')));

        $penalty = $calculator->createPenaltyInvoice($bill, $paidAt);
        $this->em()->flush();
        $this->emission()->emit($penalty);
        $this->assertSame(['763:0/5479', '411:5479/0'], $this->describeLines($this->entryOf($penalty)));
    }

    /**
     * Interest is rounded once: the yearly interest rounded first, then its
     * share of the days, was a cent short on 1000.04 at 12 % for 45 days.
     */
    public function testLatePenaltyIsRoundedOnce(): void
    {
        $ledger = $this->createLedger();
        $paidAt = new DateTimeImmutable('2026-03-17');
        $calculator = $this->service(LatePenaltyCalculator::class);

        $bill = $this->emitSale($ledger, $this->createParty($ledger), 100004, '2026-01-01', vatRate: 0);
        // 1000.04 × 12 % × 45 / 365 = 14.7951…, where 120.00 × 45 / 365 gave 14.79.
        $annual = $calculator->calculate($bill, $paidAt, new LatePenaltyPolicy(LatePenaltyPolicy::MODE_ANNUAL, 1200, 0));
        $this->assertSame(1480, $annual->getInterest());

        $bill = $this->emitSale($ledger, $this->createParty($ledger), 100045, '2026-01-01', vatRate: 0);
        // 1000.45 × 10 % × 17 / 31 = 54.8633…, where 100.05 × 17 / 31 gave 54.87.
        $monthly = $calculator->calculate($bill, $paidAt, new LatePenaltyPolicy(LatePenaltyPolicy::MODE_MONTHLY, 1000, 0));
        $this->assertSame([10005, 5486], array_column($monthly->lines, 'amount'));
    }

    /**
     * The monthly rule cuts the delay at each month's end, each part over the
     * days of its own month: February has 28 of them, 29 in a leap year.
     */
    public function testMonthlyLatePenaltyAroundMonthEnds(): void
    {
        $ledger = $this->createLedger();
        $calculator = $this->service(LatePenaltyCalculator::class);
        $policy = new LatePenaltyPolicy(LatePenaltyPolicy::MODE_MONTHLY, 1000, 0);
        $bill = $this->emitSale($ledger, $this->createParty($ledger), 100000, '2026-01-01', vatRate: 0);
        $this->assertSame('2026-01-31', $bill->calcDateDue()->format('Y-m-d'));

        // Paid on the last day of February: one whole month.
        $penalty = $calculator->calculate($bill, new DateTimeImmutable('2026-02-28'), $policy);
        $this->assertSame(['2026-02-01 → 2026-02-28'], array_column($penalty->lines, 'label'));
        $this->assertSame([28], array_column($penalty->lines, 'days'));
        $this->assertSame([10000], array_column($penalty->lines, 'amount'));

        // One day more opens March, a day of its 31.
        $penalty = $calculator->calculate($bill, new DateTimeImmutable('2026-03-01'), $policy);
        $this->assertSame(['2026-02-01 → 2026-02-28', '2026-03-01 → 2026-03-01'], array_column($penalty->lines, 'label'));
        $this->assertSame([10000, 323], array_column($penalty->lines, 'amount'));
        $this->assertSame(29, $penalty->daysLate);

        // Due mid-month: 13 of February's 28 days, then 14 of March's 31.
        $bill = $this->emitSale($ledger, $this->createParty($ledger), 100000, '2026-01-16', vatRate: 0);
        $this->assertSame('2026-02-15', $bill->calcDateDue()->format('Y-m-d'));
        $penalty = $calculator->calculate($bill, new DateTimeImmutable('2026-03-14'), $policy);
        $this->assertSame([13, 14], array_column($penalty->lines, 'days'));
        $this->assertSame([4643, 4516], array_column($penalty->lines, 'amount'));

        // A leap February counts 29 days: 14 of them are a little less than half.
        $ledger = $this->createLedger(fiscalYearStart: '2028-01-01');
        $bill = $this->emitSale($ledger, $this->createParty($ledger), 100000, '2028-01-01', vatRate: 0);
        $penalty = $calculator->calculate($bill, new DateTimeImmutable('2028-02-14'), $policy);
        $this->assertSame([14], array_column($penalty->lines, 'days'));
        $this->assertSame([4828], array_column($penalty->lines, 'amount'));
    }

    /**
     * A written-off sale takes its VAT back off the collected VAT, in the
     * proportion of the document's VAT, each rate its share; the rest is a
     * bad debt.
     */
    public function testWriteOffSplitsTheVatAcrossRates(): void
    {
        $ledger = $this->createLedger();
        $invoice = $this->factory()->create($ledger, party: $this->createParty($ledger));
        $this->factory()->addItem($invoice, 'Service', 10000, vatRate: 2100);
        $this->factory()->addItem($invoice, 'Book', 10000, vatRate: 600, goods: true);
        $this->em()->flush();
        $this->emission()->emit($invoice);
        $this->assertSame(22700, $invoice->calcPriceFinal());

        $accounting = $this->service(InvoiceAccountingService::class);
        // 100.00 of 227.00: 11.89 of VAT (100 × 27 / 227), 9.25 at 21 % and
        // 2.64 at 6 % — the cent left over goes to the larger remainder.
        $entry = $accounting->writeOff($invoice, 10000, new DateTimeImmutable('2026-06-30'));
        $this->assertTrue($entry->isBalanced());
        $this->assertSame(['4457:925/0', '4457:264/0', '654:8811/0', '411:0/10000'], $this->describeLines($entry));
        $this->assertSame(10000, $invoice->getPriceLoss());

        // The rest, written off too: all the VAT is back, 21.00 and 6.00.
        $rest = $accounting->writeOff($invoice, 12700, new DateTimeImmutable('2026-07-31'));
        $vatOf = static fn ($entry) => array_sum(array_map(
            static fn ($line) => '4457' === $line->getAccount()->getNumber() ? $line->getDebit() : 0,
            $entry->getLines()->toArray()
        ));
        $this->assertSame(2700, $vatOf($entry) + $vatOf($rest));

        $this->expectException(AccountingException::class);
        $accounting->writeOff($invoice, 1);
    }

    public function testChecker(): void
    {
        $ledger = $this->createLedger();
        $bill = $this->emitSale($ledger, $this->createParty($ledger), date: '2026-01-01');
        $report = $this->service(CheckService::class)->check($bill);

        $this->assertTrue($report->has('invoice.overdue'));
        $this->assertTrue($report->has('invoice.missing_document'));
        $this->assertFalse($report->has('invoice.not_booked'));
    }

    public function testModel(): void
    {
        $ledger = $this->createLedger();
        $model = $this->factory()->create($ledger, party: $this->createParty($ledger));
        $model->setPeriod(new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-01-31'));
        $this->factory()->addItem($model, 'Monthly maintenance', 50000);
        $this->em()->flush();
        $this->service(InvoiceWorkflow::class)->transition($model, InvoiceStatus::Model);

        $march = $this->factory()->createFromModel($model, new DateTimeImmutable('2026-03-05'));

        $this->assertSame($model, $march->getModel());
        $this->assertSame('2026-03-31', $march->getPeriodEnd()->format('Y-m-d'));
        $this->assertSame(60000, $march->calcPriceFinal());
    }

    public function testDepositThenFinalBill(): void
    {
        $ledger = $this->createLedger();
        $party = $this->createParty($ledger);
        $quotation = $this->factory()->create($ledger, InvoiceType::Quotation, party: $party);
        $this->factory()->addItem($quotation, 'Website', 300000);
        $this->emission()->emit($quotation);

        // 30 % deposit.
        $deposit = $this->factory()->createDepositBill($quotation, 90000);
        $this->em()->flush();
        $this->emission()->emit($deposit);
        $this->assertSame(108000, $deposit->calcPriceFinal());
        $this->assertSame(['419:0/90000', '4457:0/18000', '411:108000/0'], $this->describeLines($this->entryOf($deposit)));

        $this->service(InvoiceWorkflow::class)->accept($quotation);
        $final = $this->factory()->createBillFromQuotation($quotation);
        $this->em()->flush();
        $this->emission()->emit($final);

        $this->assertSame(252000, $final->calcPriceFinal());
        $this->assertSame(
            ['706:0/300000', '419:90000/0', '4457:0/42000', '411:252000/0'],
            $this->describeLines($this->entryOf($final))
        );
    }

    public function testCreateFromLines(): void
    {
        $ledger = $this->createLedger();
        $invoice = $this->factory()->createFromLines($ledger, $this->createParty($ledger), [
            ['title' => 'Membership', 'unitPrice' => 3000, 'vatRate' => 0],
            ['title' => 'Ticket', 'unitPrice' => 1000, 'quantity' => 2, 'vatRate' => 2100],
        ], origin: 'cart');

        $this->assertSame('cart', $invoice->getOrigin());
        $this->assertSame(3000 + 2420, $invoice->calcPriceFinal());
    }

    /**
     * The documents awaiting payment, the latest first, and what is left of
     * each: a sale less what was paid and what a credit note took back, the
     * credit note itself for what it gives back; neither a paid one nor a draft.
     */
    public function testDocumentsAwaitingPaymentKeepTheirOrderAndWhatIsLeftOfEach(): void
    {
        $ledger = $this->createLedger();
        $bank = $this->createBankAccount($ledger);
        $allocations = $this->service(AllocationService::class);
        $party = $this->createParty($ledger);

        $paidInPart = $this->emitSale($ledger, $party, 10000, '2026-03-01');
        $allocations->allocate($this->createTransaction($bank, 3000, label: 'Part'), $paidInPart, 3000);
        $credited = $this->emitSale($ledger, $party, 20000, '2026-03-02');
        $firstCredit = $this->creditInPart($credited, 5000, '2026-03-10');
        $both = $this->emitSale($ledger, $party, 30000, '2026-03-03');
        $allocations->allocate($this->createTransaction($bank, 6000, label: 'Other part'), $both, 6000);
        $secondCredit = $this->creditInPart($both, 10000, '2026-03-11');
        $paid = $this->emitSale($ledger, $party, 40000, '2026-03-04');
        $allocations->allocate($this->createTransaction($bank, 48000, label: 'All of it'), $paid);
        $this->factory()->addItem($this->factory()->create($ledger, party: $party, dateInvoice: new DateTimeImmutable('2026-03-05')), 'Draft', 50000);
        $this->em()->flush();
        $expected = [
            [(string) $secondCredit->getId(), 12000],
            [(string) $firstCredit->getId(), 6000],
            [(string) $both->getId(), 18000],
            [(string) $credited->getId(), 18000],
            [(string) $paidInPart->getId(), 9000],
        ];
        // As a request finds them: nothing read yet.
        $this->em()->clear();

        $this->assertSame($expected, array_map(
            static fn (Invoice $invoice) => [(string) $invoice->getId(), $invoice->calcRemainingAmount()],
            $this->service(InvoiceRepository::class)->findAwaitingPayment($ledger)
        ));
    }

    /**
     * Asking each document awaiting payment what is left of it, and when it
     * is due, sends the same statements whatever their number: their lines,
     * their payments and their credit notes are read for all of them.
     */
    public function testWhatIsLeftOfTheDocumentsAwaitingPaymentCostsTheSameWhateverTheirNumber(): void
    {
        $cost = function (int $count): int {
            $ledger = $this->createLedger();
            $this->salesPaidInPartAndCredited($ledger, $count);
            $this->em()->clear();

            return count($this->statementsOf(function () use ($ledger, $count) {
                $awaiting = $this->service(InvoiceRepository::class)->findAwaitingPayment($ledger);
                // Each sale and its credit note.
                $this->assertCount(2 * $count, $awaiting);

                foreach ($awaiting as $invoice) {
                    $this->assertSame($invoice->isCreditNote() ? 1200 : 8800, $invoice->calcRemainingAmount());
                    $invoice->calcDateDue();
                }
            }));
        };

        $few = $cost(2);
        $many = $cost(6);
        $this->assertSame($few, $many, sprintf('%d statements for 2 sales awaiting payment, %d for 6.', $few, $many));
    }

    /**
     * A page of documents as a page lists them — whose each is, how much, what
     * is left of it — sends the same statements whatever its length once its
     * parties and what its amounts are computed from are read together.
     */
    public function testAPageOfDocumentsReadsItsPartiesAndItsAmountsTogether(): void
    {
        $repository = $this->service(InvoiceRepository::class);
        $rows = [];
        $cost = function (int $count) use ($repository, &$rows): int {
            $ledger = $this->createLedger();
            $this->salesPaidInPartAndCredited($ledger, $count);
            $this->em()->clear();
            $documents = $repository->findBy(['ledger' => $this->em()->find(Ledger::class, $ledger->getId()), 'type' => InvoiceType::Bill], ['dateInvoice' => 'DESC']);

            return count($this->statementsOf(function () use ($repository, $documents, &$rows) {
                $repository->loadParties($documents);
                $repository->loadAmounts($documents);
                $rows = array_map(static fn (Invoice $invoice) => [$invoice->getParty()->getName(), $invoice->calcPriceBreakdown()->getFinal(), $invoice->calcRemainingAmount()], $documents);
            }));
        };

        $few = $cost(2);
        $this->assertSame([['Client 2', 12000, 8800], ['Client 1', 12000, 8800]], $rows);
        $many = $cost(6);
        $this->assertCount(6, $rows);
        $this->assertSame($few, $many, sprintf('%d statements for a page of 2 documents, %d for one of 6.', $few, $many));
    }

    /**
     * Reading a list together leaves alone what a document already holds: the
     * lines it has read, and a line added to it and not saved yet, which its
     * own read keeps beside the saved ones. A document the unit of work no
     * longer holds is left to read its own lines too.
     */
    public function testReadingAListTogetherKeepsWhatADocumentAlreadyHolds(): void
    {
        $ledger = $this->createLedger();
        $party = $this->createParty($ledger);
        $repository = $this->service(InvoiceRepository::class);
        $draft = $this->factory()->create($ledger, party: $party, dateInvoice: new DateTimeImmutable('2026-03-03'));
        $this->factory()->addItem($draft, 'Saved', 30000);
        $ids = [
            $this->emitSale($ledger, $party, 10000, '2026-03-01')->getId(),
            $this->emitSale($ledger, $party, 20000, '2026-03-02')->getId(),
            $draft->getId(),
        ];
        $this->em()->flush();
        $this->em()->clear();
        $gone = $repository->find($ids[0]);
        $this->em()->clear();

        [$read, $other, $draft] = array_map(static fn ($id) => $repository->find($id), $ids);
        $lines = $read->getItems()->toArray();
        // Behind the back of a collection that has not read itself yet.
        $draft->getItems()->add((new InvoiceItem())->setTitle('Unsaved')->setPriceRaw(5000)->setPriceVat(2000));

        $repository->loadAmounts([$read, $other, $draft, $gone]);

        $this->assertSame($lines, $read->getItems()->toArray());
        $this->assertSame(24000, $other->calcPriceFinal());
        $this->assertSame(['Saved', 'Unsaved'], $draft->getItems()->map(static fn (InvoiceItem $item) => $item->getTitle())->getValues());
        $this->assertSame(42000, $draft->calcPriceFinal());
        $this->assertSame(12000, $gone->calcPriceFinal());
    }

    /**
     * A payment pointed at another document in memory, nothing saved yet: the
     * document the books still give it to reads its payments on its own, as
     * it always did, rather than being told it has none.
     */
    public function testReadingAListTogetherLeavesWhatItCannotPlaceToItsOwnRead(): void
    {
        $ledger = $this->createLedger();
        $party = $this->createParty($ledger);
        $repository = $this->service(InvoiceRepository::class);
        $paid = $this->emitSale($ledger, $party, 10000, '2026-03-01');
        $other = $this->emitSale($ledger, $party, 20000, '2026-03-02');
        $allocation = $this->service(AllocationService::class)->allocate($this->createTransaction($this->createBankAccount($ledger), 5000), $paid, 5000);
        $ids = [$paid->getId(), $other->getId(), $allocation->getId()];
        $this->em()->clear();

        $paid = $repository->find($ids[0]);
        $this->em()->find(Allocation::class, $ids[2])->setInvoice($repository->find($ids[1]));
        $repository->loadAmounts([$paid]);

        $this->assertSame(5000, $paid->calcPaidAmount());
    }

    /**
     * Sales of a ledger, a customer each, each paid in part and credited in
     * part: 120.00, less 20.00 paid, less a credit note of 12.00.
     */
    private function salesPaidInPartAndCredited(
        Ledger $ledger,
        int $count
    ): void {
        $bank = $this->createBankAccount($ledger);

        for ($index = 1; $index <= $count; ++$index) {
            $sale = $this->emitSale($ledger, $this->createParty($ledger, 'Client '.$index), date: '2026-03-0'.$index);
            $this->service(AllocationService::class)->allocate($this->createTransaction($bank, 2000, label: 'Part of sale '.$index), $sale, 2000);
            $this->creditInPart($sale, 1000, '2026-03-2'.$index);
        }
    }

    private function creditInPart(
        Invoice $bill,
        int $amount,
        string $date
    ): Invoice {
        $credit = $this->factory()->createCreditNote($bill, $amount, dateInvoice: new DateTimeImmutable($date));
        $this->em()->flush();

        return $this->emission()->emit($credit);
    }
}
