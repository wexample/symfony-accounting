<?php

namespace Wexample\SymfonyAccounting\Tests\Integration;

use DateTimeImmutable;
use Wexample\SymfonyAccounting\Entity\Ledger;
use Wexample\SymfonyAccounting\Entity\Party;
use Wexample\SymfonyAccounting\Service\Ledger\LedgerService;
use Wexample\SymfonyAccounting\Service\Ledger\PartyService;
use Wexample\SymfonyOrganization\Entity\Organization;
use Wexample\SymfonyOrganization\Service\OrganizationService;

/**
 * Ledgers and parties are organizations of the directory: one organization,
 * whatever the number of books it appears in.
 */
class OrganizationDirectoryTest extends AbstractAccountingTestCase
{
    public function testAnOrganizationIsOnePartyInEachLedger(): void
    {
        $wexample = $this->createLedger('FR');
        $weegerBe = $this->createLedger('BE');
        $client = $this->service(OrganizationService::class)->create('The Photo Academy SA', $this->country('BE'), vatNumber: 'BE0417497106');

        $parties = $this->service(PartyService::class);
        $inWexample = $parties->findOrCreate($wexample, $client);
        $inWeegerBe = $parties->findOrCreate($weegerBe, $client);

        $this->assertNotSame($inWexample, $inWeegerBe);
        $this->assertSame($client, $inWexample->getOrganization());
        $this->assertSame($client, $inWeegerBe->getOrganization());
        $this->assertSame($inWexample, $parties->findOrCreate($wexample, $client), 'Found again, not created twice.');

        // Each ledger has its own codes and terms…
        $this->assertNotNull($inWexample->getCustomerCode());
        $inWexample->setPaymentTermDays(15);
        $this->assertNull($inWeegerBe->getPaymentTermDays());

        // …and one identity, changed once.
        $client->setName('TPA SA')->setAddress($this->address(city: 'Bruxelles', countryCode: 'BE'));
        $this->assertSame('TPA SA', $inWexample->getName());
        $this->assertSame('Bruxelles', $inWeegerBe->getAddress()->getCity());
        $this->assertSame(1, $this->em()->getRepository(Organization::class)->count(['vatNumber' => 'BE0417497106']));
    }

    public function testAPartyGainsTheSideItLacked(): void
    {
        $ledger = $this->createLedger();
        $party = $this->createParty($ledger, 'Globex SA', supplier: false);

        $again = $this->service(PartyService::class)->findOrCreate($ledger, $party->getOrganization(), customer: false, supplier: true);

        $this->assertSame($party, $again);
        $this->assertTrue($again->isCustomer());
        $this->assertTrue($again->isSupplier());
        $this->assertNotNull($again->getSupplierCode());
    }

    /**
     * A party takes a code made of its name — "C" for its customer side, "F"
     * for its supplier one —, numbered when the code is taken: by either side
     * of any party of its ledger, as it is written, the first number free.
     */
    public function testAPartyTakesACodeOfItsNameUniqueInItsLedger(): void
    {
        $ledger = $this->createLedger();
        $parties = $this->service(PartyService::class);
        $codes = static fn (Party $party) => [$party->getCustomerCode(), $party->getSupplierCode()];

        $first = $this->createParty($ledger, 'Dupont');
        $this->assertSame(['CDUPONT', null], $codes($first));
        // A code that only starts alike is another code.
        $this->assertSame(['CDUPONTEL', null], $codes($this->createParty($ledger, 'Dupontel')));
        $this->assertSame(['CDUPONT2', null], $codes($this->createParty($ledger, 'Dupont')));
        $this->assertSame(['CDUPONT3', 'FDUPONT'], $codes($this->createParty($ledger, 'Dupont', supplier: true)));
        // The side it lacked, numbered after the supplier already there.
        $this->assertSame(['CDUPONT', 'FDUPONT2'], $codes($parties->findOrCreate($ledger, $first->getOrganization(), customer: false, supplier: true)));

        // The first number free, not the one after the highest.
        $this->createParty($ledger, 'Other')->setCustomerCode('CDUPONT5');
        $this->em()->flush();
        $this->assertSame('CDUPONT4', $this->createParty($ledger, 'Dupont')->getCustomerCode());
        $this->assertSame('CDUPONT6', $this->createParty($ledger, 'Dupont')->getCustomerCode());

        // Letters and digits only, twelve of them.
        $this->assertSame('CSMITHSONSLTD', $this->createParty($ledger, 'Smith & Sons Ltd.')->getCustomerCode());
        $this->assertSame('CINTERNATIONA', $this->createParty($ledger, 'International Business Machines')->getCustomerCode());
        $this->assertSame('CINTERNATIONA2', $this->createParty($ledger, 'International Trade')->getCustomerCode());
        $this->assertSame('CPARTY', $this->createParty($ledger, '***')->getCustomerCode());
        $this->assertSame($parties->buildCode('C', 'Société Générale', []), $this->createParty($ledger, 'Société Générale')->getCustomerCode());

        // Taken whichever side holds it, and as it is written.
        $this->createParty($ledger, 'Supplier', customer: false, supplier: true)->setSupplierCode('CMARTIN');
        $this->createParty($ledger, 'Whisper')->setCustomerCode('cdurand');
        $this->em()->flush();
        $this->assertSame('CMARTIN2', $this->createParty($ledger, 'Martin')->getCustomerCode());
        $this->assertSame('CDURAND', $this->createParty($ledger, 'Durand')->getCustomerCode());

        // Another ledger has its own codes.
        $this->assertSame('CDUPONT', $this->createParty($this->createLedger(), 'Dupont')->getCustomerCode());
    }

    /**
     * Giving a party its code reads the parties whose code starts as its own
     * will, not every party of the ledger.
     */
    public function testGivingAPartyItsCodeReadsThePartiesWhoseCodeStartsAlikeOnly(): void
    {
        $ledger = $this->createLedger();

        foreach (['Alpha', 'Beta', 'Gamma', 'Delta', 'Dupont', 'Dupont'] as $name) {
            $this->createParty($ledger, $name);
        }

        // As a request finds them: nothing read yet.
        $this->em()->clear();
        $party = $this->service(PartyService::class)->create($this->em()->find(Ledger::class, $ledger->getId()), 'Dupont');

        $this->assertSame('CDUPONT3', $party->getCustomerCode());
        // The two of that name and the newcomer.
        $this->assertCount(3, $this->em()->getUnitOfWork()->getIdentityMap()[Party::class]);
    }

    public function testTheDirectoryFindsAnOrganizationRatherThanAddingIt(): void
    {
        $directory = $this->service(OrganizationService::class);
        $belgium = $this->country('BE');
        $acme = $directory->create('Acme SRL', $belgium, '0123.456.749', 'BE 0123.456.749');
        $this->em()->flush();

        $this->assertSame('0123456749', $acme->getLegalIdentifier(), 'Stored as the country normalizes it.');
        $this->assertSame($acme, $directory->find(vatNumber: 'be0123456749'));
        $this->assertSame($acme, $directory->find($belgium, '0123456749'));
        $this->assertSame($acme, $directory->findOrCreate('ACME', $belgium, 'BE 0123.456.749'));
        $this->assertNull($directory->find($this->country('FR'), '0123456749'), 'An identifier is a country\'s.');
        $this->assertNotSame($acme, $directory->findOrCreate('Other SRL', $belgium));
    }

    public function testBooksOpenOnAnOrganizationAlreadyKnown(): void
    {
        $seller = $this->createLedger();
        $client = $this->createParty($seller, 'Client SA', 'BE', 'BE0417497106');

        $books = $this->service(LedgerService::class)->create($client->getOrganization(), fiscalYearStart: new DateTimeImmutable('2026-01-01'));

        $this->assertSame($client->getOrganization(), $books->getOrganization());
        $this->assertSame('BE', $books->getCountry()->getIsoAlpha2Code());
        $this->assertSame('BE0417497106', $books->getVatNumber());
    }
}
