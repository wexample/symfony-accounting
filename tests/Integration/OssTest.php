<?php

namespace Wexample\SymfonyAccounting\Tests\Integration;

use DateTimeImmutable;
use Wexample\SymfonyAccounting\Entity\Invoice;
use Wexample\SymfonyAccounting\Entity\Ledger;
use Wexample\SymfonyAccounting\Entity\Party;
use Wexample\SymfonyAccounting\Enum\VatKind;
use Wexample\SymfonyAccounting\Enum\VatRole;
use Wexample\SymfonyAccounting\Exception\AccountingException;
use Wexample\SymfonyAccounting\Service\Bank\AllocationAccountingService;
use Wexample\SymfonyAccounting\Service\Bank\AllocationService;
use Wexample\SymfonyAccounting\Service\Invoice\InvoiceAccountingService;
use Wexample\SymfonyAccounting\Service\Invoice\InvoiceEmissionService;
use Wexample\SymfonyAccounting\Service\Invoice\InvoiceFactory;
use Wexample\SymfonyAccounting\Service\Vat\OssService;
use Wexample\SymfonyAccounting\Service\Vat\VatReturnService;

class OssTest extends AbstractAccountingTestCase
{
    private function sell(
        Ledger $ledger,
        Party $party,
        int $price,
        string $date,
        bool $goods = true
    ): Invoice {
        $factory = $this->service(InvoiceFactory::class);
        $invoice = $factory->create($ledger, party: $party, dateInvoice: new DateTimeImmutable($date));
        $factory->addItem($invoice, $goods ? 'Lamp' : 'Advice', $price, goods: $goods);
        $this->em()->flush();

        return $this->service(InvoiceEmissionService::class)->emit($invoice);
    }

    public function testDistanceSalesMoveToTheCustomersCountryPastTheThreshold(): void
    {
        $ledger = $this->createLedger();
        $german = $this->createParty($ledger, 'Hans Müller', 'DE');
        $french = $this->createParty($ledger, 'Jeanne Dupont', 'FR');

        $first = $this->sell($ledger, $german, 500000, '2026-01-10');
        $second = $this->sell($ledger, $german, 600000, '2026-02-10');
        $advice = $this->sell($ledger, $french, 100000, '2026-03-10', goods: false);

        // Under the threshold, the seller's VAT; the sale passing it is taxed in Germany.
        $this->assertSame(VatKind::Domestic, $first->getItems()->first()->getVatKind());
        $this->assertSame(VatKind::Oss, $second->getItems()->first()->getVatKind());
        $this->assertSame(1900, $second->getItems()->first()->getPriceVat());
        $this->assertSame(600000 + 114000, $second->calcPriceFinal());
        // Services other than electronic ones stay taxed where the seller is.
        $this->assertSame(VatKind::Domestic, $advice->getItems()->first()->getVatKind());

        $from = new DateTimeImmutable('2026-01-01');
        $to = new DateTimeImmutable('2026-03-31');
        $oss = $this->service(OssService::class);

        $this->assertSame([['country' => 'DE', 'rate' => 1900, 'base' => 600000, 'vat' => 114000]], $oss->computeReturn($ledger, $from, $to));
        $this->assertSame(1100000, $oss->getDistanceSales($ledger, 2026));
        $this->assertSame("country;rate;base;vat\nDE;19.00;6000.00;1140.00\n", $oss->exportCsv($ledger, $oss->computeReturn($ledger, $from, $to)));

        // The national return leaves the OSS sale out.
        $this->assertSame(100000 + 20000, $this->service(VatReturnService::class)->compute($ledger, $from, $to)->getDue());

        $oss->settle($ledger, $from, $to);
        $this->expectException(AccountingException::class);
        $oss->settle($ledger, $from, $to);
    }

    /**
     * A period sharing days with a quarter already settled is refused: its
     * OSS VAT would be moved to what is payable a second time.
     */
    public function testAnOssPeriodOverlappingASettledOneIsNotSettledAgain(): void
    {
        $ledger = $this->createLedger(settings: ['default_vat_rate' => 2000, 'oss_registered' => true]);
        $this->sell($ledger, $this->createParty($ledger, 'Pieter de Vries', 'NL'), 10000, '2026-03-10');
        $oss = $this->service(OssService::class);
        $oss->settle($ledger, new DateTimeImmutable('2026-01-01'), new DateTimeImmutable('2026-03-31'));

        $this->expectException(AccountingException::class);
        $oss->settle($ledger, new DateTimeImmutable('2026-03-01'), new DateTimeImmutable('2026-03-31'));
    }

    /**
     * What a checkout asks: past the threshold this year or the last, once the
     * year's distance sales — net of credit notes, drafts and domestic
     * sales left out — exceed 10 000 €.
     */
    public function testTheLedgerPassesTheThresholdOnItsDistanceSales(): void
    {
        $ledger = $this->createLedger();
        $german = $this->createParty($ledger, 'Hans Müller', 'DE');
        $belgian = $this->createParty($ledger, 'Jan Peeters', 'BE');
        $oss = $this->service(OssService::class);
        $factory = $this->service(InvoiceFactory::class);

        $this->sell($ledger, $german, 600000, '2026-01-10');
        // Neither a domestic sale nor a draft counts.
        $this->sell($ledger, $belgian, 900000, '2026-01-11');
        $draft = $factory->create($ledger, party: $german, dateInvoice: new DateTimeImmutable('2026-01-12'));
        $factory->addItem($draft, 'Lamp', 900000, goods: true);
        $this->em()->flush();
        $this->assertSame(600000, $oss->getDistanceSales($ledger, 2026));
        $this->assertFalse($oss->appliesToLedger($ledger, new DateTimeImmutable('2026-06-01')));

        // Exactly the threshold is not past it.
        $this->sell($ledger, $german, 400000, '2026-02-10');
        $oss->reset();
        $this->assertSame(1000000, $oss->getDistanceSales($ledger, 2026));
        $this->assertFalse($oss->appliesToLedger($ledger, new DateTimeImmutable('2026-06-01')));

        $last = $this->sell($ledger, $german, 1, '2026-02-11');
        // Answered once a request: the sale just emitted is seen after a reset.
        $this->assertFalse($oss->appliesToLedger($ledger, new DateTimeImmutable('2026-06-01')));
        $oss->reset();
        $this->assertTrue($oss->appliesToLedger($ledger, new DateTimeImmutable('2026-06-01')));
        // The year after, on last year's sales; the year before had none.
        $this->assertTrue($oss->appliesToLedger($ledger, new DateTimeImmutable('2027-03-01')));
        $this->assertFalse($oss->appliesToLedger($ledger, new DateTimeImmutable('2025-12-31')));

        // A credit note takes its part back off the year.
        $credit = $factory->createCreditNote($last, null, 'Returned');
        $this->em()->flush();
        $this->service(InvoiceEmissionService::class)->emit($credit);
        $oss->reset();
        $this->assertSame(1000000, $oss->getDistanceSales($ledger, 2026));
        $this->assertFalse($oss->appliesToLedger($ledger, new DateTimeImmutable('2026-06-01')));
    }

    public function testARegisteredLedgerUsesTheOssFromTheFirstSaleAndElectronicServicesCount(): void
    {
        $ledger = $this->createLedger(settings: ['default_vat_rate' => 2000, 'oss_registered' => true, 'oss_electronic_services' => true]);
        $dutch = $this->createParty($ledger, 'Pieter de Vries', 'NL');

        $subscription = $this->sell($ledger, $dutch, 1000, '2026-01-10', goods: false);

        $this->assertSame('S_OSS_NL_2100', $subscription->getItems()->first()->getVatCode());
        $this->assertSame(1210, $subscription->calcPriceFinal());
    }

    public function testABusinessCustomerIsNoDistanceSale(): void
    {
        $ledger = $this->createLedger(settings: ['default_vat_rate' => 2000, 'oss_registered' => true]);
        $company = $this->createParty($ledger, 'Dutch BV', 'NL', 'NL123456789B01');

        $this->assertSame(VatKind::IntraEuGoods, $this->sell($ledger, $company, 1000, '2026-01-10')->getItems()->first()->getVatKind());
    }

    /**
     * Goods sent to an Austrian consumer and a service, both at 20 %: an OSS
     * line and a domestic one, emitted.
     */
    private function sellGoodsAndAdvice(Ledger $ledger): Invoice
    {
        $factory = $this->service(InvoiceFactory::class);
        $invoice = $factory->create($ledger, party: $this->createParty($ledger, 'Anna Gruber', 'AT'), dateInvoice: new DateTimeImmutable('2026-01-10'));
        $factory->addItem($invoice, 'Lamp', 10000, goods: true);
        $factory->addItem($invoice, 'Advice', 1000);
        $this->em()->flush();

        return $this->service(InvoiceEmissionService::class)->emit($invoice);
    }

    /**
     * @return array<string, int> the VAT an entry credits, by code
     */
    private function vatCredited(object $entry): array
    {
        $vat = [];

        foreach ($entry->getLines() as $line) {
            if (VatRole::Tax === $line->getVatRole() && $line->getCredit() > 0) {
                $vat[$line->getVatCode()] = ($vat[$line->getVatCode()] ?? 0) + $line->getCredit();
            }
        }

        return $vat;
    }

    /**
     * The document has one VAT amount for the rate the two lines share: each
     * code books its part of it, and the two returns read their own.
     */
    public function testAnOssLineAndADomesticOneAtTheSameRateEachBookTheirOwnVat(): void
    {
        $ledger = $this->createLedger(settings: ['default_vat_rate' => 2000, 'oss_registered' => true]);
        $invoice = $this->sellGoodsAndAdvice($ledger);

        $this->assertSame(
            ['S_OSS_AT_2000', 'S_DOM_2000'],
            array_values(array_map(static fn ($item) => $item->getVatCode(), $invoice->getItems()->toArray()))
        );
        $this->assertSame(13200, $invoice->calcPriceFinal());

        $entry = $this->entryOf($invoice);
        $this->assertSame(['S_OSS_AT_2000' => 2000, 'S_DOM_2000' => 200], $this->vatCredited($entry));
        // The customer, two sales accounts and two VAT accounts: nothing left over as rounding.
        $this->assertCount(5, $entry->getLines());

        $from = new DateTimeImmutable('2026-01-01');
        $to = new DateTimeImmutable('2026-03-31');
        $this->assertSame(
            [['country' => 'AT', 'rate' => 2000, 'base' => 10000, 'vat' => 2000]],
            $this->service(OssService::class)->computeReturn($ledger, $from, $to)
        );
        $this->assertSame(200, $this->service(VatReturnService::class)->compute($ledger, $from, $to)->getDue());
    }

    /**
     * With VAT on payments, the domestic line's VAT waits for the payment and
     * becomes due with it, whichever line comes first; the OSS one never waited.
     */
    public function testTheDomesticVatOfADocumentAlsoHoldingAnOssLineBecomesDueWhenPaid(): void
    {
        $ledger = $this->createLedger(settings: ['default_vat_rate' => 2000, 'oss_registered' => true]);
        $ledger->setVatOnPayments(true);
        $invoice = $this->sellGoodsAndAdvice($ledger);

        $allocation = $this->service(AllocationService::class)->allocate(
            $this->createTransaction($this->createBankAccount($ledger), 13200),
            $invoice
        );

        $this->assertSame(
            ['S_DOM_2000' => 200],
            $this->vatCredited($this->service(AllocationAccountingService::class)->findEntry($allocation))
        );
    }

    /**
     * Written off in full, such a document takes back the VAT it charged, once.
     */
    public function testADocumentHoldingBothLinesWrittenOffTakesItsVatBackOnce(): void
    {
        $ledger = $this->createLedger(settings: ['default_vat_rate' => 2000, 'oss_registered' => true]);
        $invoice = $this->sellGoodsAndAdvice($ledger);

        $entry = $this->service(InvoiceAccountingService::class)->writeOff($invoice, 13200, new DateTimeImmutable('2026-06-30'));
        $vat = 0;

        foreach ($entry->getLines() as $line) {
            $vat += VatRole::Tax === $line->getVatRole() ? $line->getDebit() : 0;
        }

        $this->assertSame(2200, $vat);
    }
}
