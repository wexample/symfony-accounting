<?php

namespace Wexample\SymfonyAccounting\Tests\Integration;

use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Wexample\SymfonyAccounting\Entity\Invoice;
use Wexample\SymfonyAccounting\Entity\Ledger;
use Wexample\SymfonyAccounting\Enum\InvoiceDirection;
use Wexample\SymfonyAccounting\Enum\InvoiceRelationType;
use Wexample\SymfonyAccounting\Service\Bank\AllocationService;
use Wexample\SymfonyAccounting\Service\Invoice\InvoiceEmissionService;
use Wexample\SymfonyAccounting\Service\Invoice\InvoiceFactory;
use Wexample\SymfonyAccounting\Tests\Fixtures\App\Access\FirmGroup;
use Wexample\SymfonyAccounting\Tests\Fixtures\App\Access\FirmGroupResolver;
use Wexample\SymfonyApi\Helper\ApiResponseNormHelper;
use Wexample\SymfonyRemoteDocumentReader\Service\DocumentReaderClient;
use Wexample\SymfonyRemotePeppol\Class\FakeAccessPoint;
use Wexample\SymfonyRemotePeppol\Class\PeppolParticipant;

/**
 * The endpoints of the books, called as a front-end calls them: signed in,
 * the answers held to the API norm, the ledgers out of reach not existing.
 */
class ApiTest extends AbstractAccountingTestCase
{
    private KernelBrowser $client;

    private Ledger $acme;

    private Ledger $globex;

    protected function setUp(): void
    {
        parent::setUp();

        FirmGroupResolver::$groups = [
            'firm:acme' => new FirmGroup('acme', [
                'anna' => ['accountant', 'client'],
                'chris' => ['client'],
            ]),
        ];

        $this->acme = $this->createLedger()->setExternalReference('firm:acme');
        $this->globex = $this->createLedger()->setExternalReference('firm:globex');
        $this->em()->flush();

        $this->client = static::getContainer()->get('test.client');
        // The schema lives in this kernel's in-memory database: keep it between requests.
        $this->client->disableReboot();
    }

    public function testAReaderSeesTheLedgersTheirGroupsHold(): void
    {
        $this->signIn('root');
        $this->assertCount(2, $this->get('_api/ledger/list')['data']['items']);

        $this->signIn('anna');
        $items = $this->get('_api/ledger/list')['data']['items'];
        $this->assertSame([(string) $this->acme->getId()], array_column(array_column($items, 'entity'), 'id'));

        $this->get('_api/invoice/list?ledger='.$this->globex->getId(), 404);
        $this->get('_api/ledger/show/'.$this->globex->getId(), 404);
    }

    public function testADocumentIsDraftedFilledEmittedAndCredited(): void
    {
        $this->signIn('anna');
        $party = $this->createParty($this->acme, 'Client SA');

        $draft = $this->post('_api/invoice/create', [
            'ledger' => (string) $this->acme->getId(),
            'party' => (string) $party->getId(),
            'title' => 'Website',
            'dateInvoice' => '2026-03-01',
        ])['data'];
        $id = $draft['entity']['id'];
        $this->assertSame('draft', $draft['entity']['status']);
        $this->assertSame('Client SA', $draft['relationships'][$draft['entity']['party']]['entity']['name']);

        $line = $this->post('_api/invoice-item/create', ['invoice' => $id, 'title' => 'Design', 'priceRaw' => 50000, 'quantity' => 200])['data'];
        $this->assertSame([50000, 100000], [$line['entity']['priceRaw'], $line['metadata']['priceNet']]);
        $filled = $this->get('_api/invoice/show/'.$id)['data'];
        $this->assertSame(100000, $filled['metadata']['amountNet']);
        $this->assertCount(1, $filled['entity']['items']);

        $emitted = $this->post('_api/invoice/emit/'.$id)['data']['entity'];
        $this->assertNotNull($emitted['number']);
        $this->assertSame(120000, $this->get('_api/invoice/show/'.$id)['data']['metadata']['amountDue']);

        $this->post('_api/invoice-item/create', ['invoice' => $id, 'title' => 'Late', 'priceRaw' => 100], 400);

        $credit = $this->post('_api/invoice/credit-note/'.$id, ['amount' => 20000])['data'];
        $this->assertSame('credit_note', $credit['entity']['type']);
        $this->assertSame([[$id, 'credit', 'from']], array_map(fn (array $related) => [$related['id'], $related['relation'], $related['way']], $credit['metadata']['related']));
        $this->assertSame([[$credit['entity']['id'], 'credit', 'to']], array_map(fn (array $related) => [$related['id'], $related['relation'], $related['way']], $this->get('_api/invoice/show/'.$id)['data']['metadata']['related']));
        $this->assertSame(96000, $this->get('_api/invoice/show/'.$id)['data']['metadata']['amountDue']);

        $page = $this->get('_api/invoice/list?ledger='.$this->acme->getId().'&year=2026&type=bill')['data'];
        $this->assertSame(1, $page['pagination']['total']);
        $this->assertSame($id, $page['items'][0]['entity']['id']);
    }

    /**
     * Documents are found by words of their number, of their title or of the
     * name of their party — which is its organization's.
     */
    public function testDocumentsAreSearchedByNumberTitleOrPartyName(): void
    {
        $this->signIn('anna');
        $sale = $this->emitSale($this->acme, $this->createParty($this->acme, 'Atelier Dupont'));
        $this->emitSale($this->acme, $this->createParty($this->acme, 'Globex SA'));
        $list = '_api/invoice/list?ledger='.$this->acme->getId().'&year=2026&search=';

        $found = $this->get($list.'dupont')['data'];
        $this->assertSame(1, $found['pagination']['total']);
        $this->assertSame((string) $sale->getId(), $found['items'][0]['entity']['id']);
        $this->assertSame(1, $this->get($list.urlencode($sale->getNumber()))['data']['pagination']['total']);

        // A draft without a party yet is found by its title.
        $this->post('_api/invoice/create', ['ledger' => (string) $this->acme->getId(), 'title' => 'Website redesign', 'dateInvoice' => '2026-03-01']);
        $this->assertSame(1, $this->get($list.'redesign')['data']['pagination']['total']);
        $this->assertSame(0, $this->get($list.'nothing-of-the-kind')['data']['pagination']['total']);
    }

    /**
     * A page of documents sends the same statements whatever its length: what
     * each document is listed with — its party, its lines, its payments, the
     * documents linked to it — is read for the page, not document by document.
     */
    public function testAPageOfDocumentsCostsTheSameWhateverItsLength(): void
    {
        $this->signIn('anna');
        $this->billsPaidInPartAndCredited(9);
        $list = '_api/invoice/list?ledger='.$this->acme->getId().'&year=2026&type=bill&length=';
        $page = [];
        // As a request finds it: nothing read yet.
        $this->em()->clear();

        $short = $this->statementsOf(function () use ($list, &$page) {
            $page = $this->get($list.'3')['data']['items'];
        });
        $this->assertCount(3, $page);

        $long = $this->statementsOf(function () use ($list, &$page) {
            $page = $this->get($list.'9')['data']['items'];
        });
        $this->assertCount(9, $page);
        $this->assertSame([84000, 12000, 20000, 52000], [$page[0]['metadata']['amountTotal'], $page[0]['metadata']['amountCredited'], $page[0]['metadata']['amountPaid'], $page[0]['metadata']['amountDue']]);

        $this->assertSame(count($short), count($long), sprintf('%d statements for 3 documents, %d for 9.', count($short), count($long)));
    }

    /**
     * A document reads in a list as on its own: its lines in their order, its
     * amounts, the documents linked to it in theirs, its party.
     */
    public function testADocumentReadsInAListAsOnItsOwn(): void
    {
        $this->signIn('anna');
        $factory = $this->service(InvoiceFactory::class);
        $emission = $this->service(InvoiceEmissionService::class);
        $allocations = $this->service(AllocationService::class);
        $bank = $this->createBankAccount($this->acme);

        $bill = $factory->create($this->acme, party: $this->createParty($this->acme, 'Client SA'), dateInvoice: new DateTimeImmutable('2026-03-10'));
        // Lines follow their position, not the order they were written in.
        $factory->addItem($bill, 'Design', 50000)->setPosition(1);
        $factory->addItem($bill, 'Hosting', 10000, 200)->setPosition(0);
        $this->em()->flush();
        $emission->emit($bill);

        $allocations->allocate($this->createTransaction($bank, 20000, label: 'First part'), $bill, 20000);
        $allocations->allocate($this->createTransaction($bank, 5000, label: 'Second part'), $bill, 5000);

        $credits = [];
        foreach ([10000, 2000] as $amount) {
            $credit = $factory->createCreditNote($bill, $amount, dateInvoice: new DateTimeImmutable('2026-03-20'));
            $this->em()->flush();
            $credits[] = (string) $emission->emit($credit)->getId();
        }

        $purchase = $factory->create($this->acme, direction: InvoiceDirection::Purchase, party: $this->createParty($this->acme, 'Supplier SA', customer: false, supplier: true), dateInvoice: new DateTimeImmutable('2026-03-05'));
        $factory->addItem($purchase, 'Printing', 3000);
        $factory->relate($purchase, $bill, InvoiceRelationType::Rebill);
        // Neither a party nor a line yet.
        $factory->create($this->acme, dateInvoice: new DateTimeImmutable('2026-03-01'));
        $this->em()->flush();
        $billId = (string) $bill->getId();
        $purchaseId = (string) $purchase->getId();
        // As a request finds it: nothing read yet.
        $this->em()->clear();

        $page = $this->get('_api/invoice/list?ledger='.$this->acme->getId().'&year=2026&length=50')['data']['items'];
        $this->assertCount(5, $page);

        $listed = [];
        foreach ($page as $item) {
            $this->assertSame($this->get('_api/invoice/show/'.$item['entity']['id'])['data'], $item);
            $listed = $billId === $item['entity']['id'] ? $item : $listed;
        }

        $this->assertSame(['Hosting', 'Design'], array_map(fn (string $id) => $listed['relationships'][$id]['entity']['title'], $listed['entity']['items']));
        $this->assertSame('Client SA', $listed['relationships'][$listed['entity']['party']]['entity']['name']);
        $this->assertSame(
            ['amountNet' => 70000, 'amountVat' => 14000, 'amountTotal' => 84000, 'amountCredited' => 14400, 'amountPaid' => 25000, 'amountDue' => 44600],
            array_intersect_key($listed['metadata'], ['amountNet' => 0, 'amountVat' => 0, 'amountTotal' => 0, 'amountCredited' => 0, 'amountPaid' => 0, 'amountDue' => 0])
        );
        $this->assertSame(
            [[$credits[0], 'credit', 'to'], [$credits[1], 'credit', 'to'], [$purchaseId, 'rebill', 'from']],
            array_map(fn (array $related) => [$related['id'], $related['relation'], $related['way']], $listed['metadata']['related'])
        );
    }

    public function testAPaymentIsAllocatedThenTakenBack(): void
    {
        $this->signIn('anna');
        $invoice = $this->emitSale($this->acme, $this->createParty($this->acme));
        $bank = $this->createBankAccount($this->acme);
        $line = $this->createTransaction($bank, $invoice->calcRemainingAmount());

        $lines = $this->get('_api/bank-transaction/list?ledger='.$this->acme->getId().'&year=2026&unallocated=1')['data'];
        $this->assertSame(1, $lines['pagination']['total']);

        $allocation = $this->post('_api/allocation/create', ['transaction' => (string) $line->getId(), 'invoice' => (string) $invoice->getId()])['data'];
        $this->assertSame('validated', $allocation['entity']['status']);
        $this->assertSame('paid', $this->get('_api/invoice/show/'.$invoice->getId())['data']['entity']['status']);
        $this->assertSame(0, $this->get('_api/bank-transaction/list?ledger='.$this->acme->getId().'&year=2026&unallocated=1')['data']['pagination']['total']);

        $this->request('DELETE', '_api/allocation/delete/'.$allocation['entity']['id']);
        $this->assertSame('emitted', $this->get('_api/invoice/show/'.$invoice->getId())['data']['entity']['status']);
    }

    /**
     * A line going out, once explained, is no longer listed among those
     * still to explain; the one beside it, which nothing explains, is.
     */
    public function testALineGoingOutOnceExplainedIsNoLongerToExplain(): void
    {
        $this->signIn('anna');
        $bank = $this->createBankAccount($this->acme);
        $explained = $this->createTransaction($bank, -1210, label: 'PARKING');
        $waiting = $this->createTransaction($bank, -5000, label: 'UNKNOWN');
        $this->service(AllocationService::class)->allocateToAccount($explained, '6251');

        $lines = $this->get('_api/bank-transaction/list?ledger='.$this->acme->getId().'&year=2026&unallocated=1')['data'];
        $this->assertSame([(string) $waiting->getId()], array_map(fn (array $item) => $item['entity']['id'], $lines['items']));
    }

    /**
     * Bills as a list meets them: two lines, a customer of their own, a part
     * paid, a part taken back by a credit note.
     */
    private function billsPaidInPartAndCredited(int $count): void
    {
        $factory = $this->service(InvoiceFactory::class);
        $emission = $this->service(InvoiceEmissionService::class);
        $bank = $this->createBankAccount($this->acme);

        for ($index = 1; $index <= $count; ++$index) {
            $bill = $factory->create($this->acme, party: $this->createParty($this->acme, 'Client '.$index), dateInvoice: new DateTimeImmutable('2026-03-'.(10 + $index)));
            $factory->addItem($bill, 'Design', 50000);
            $factory->addItem($bill, 'Hosting', 10000, 200);
            $this->em()->flush();
            $emission->emit($bill);

            $this->service(AllocationService::class)->allocate($this->createTransaction($bank, 20000, label: 'Part of bill '.$index), $bill, 20000);
            $credit = $factory->createCreditNote($bill, 10000, dateInvoice: new DateTimeImmutable('2026-03-25'));
            $this->em()->flush();
            $emission->emit($credit);
        }
    }

    public function testAClientReadsButDoesNotWrite(): void
    {
        $this->signIn('chris');

        $this->get('_api/party/list?ledger='.$this->acme->getId());
        $this->post('_api/invoice/create', ['ledger' => (string) $this->acme->getId()], 404);
    }

    public function testTheBooksAreReadAsTheyStand(): void
    {
        $this->signIn('anna');
        $this->emitSale($this->acme, $this->createParty($this->acme));

        $this->assertGreaterThan(0, $this->get('_api/account/list?ledger='.$this->acme->getId().'&search=7')['data']['pagination']['total']);
        $this->assertSame(1, $this->get('_api/journal-entry/list?ledger='.$this->acme->getId().'&year=2026')['data']['pagination']['total']);

        $balance = $this->get('_api/trial-balance/show?ledger='.$this->acme->getId().'&year=2026')['data'];
        $this->assertTrue($balance['balanced']);
        $this->assertSame($balance['totalDebit'], $balance['totalCredit']);
    }

    public function testPartiesAreWrittenFieldByField(): void
    {
        $this->signIn('anna');
        $france = $this->country('FR');

        $party = $this->post('_api/party/create', [
            'ledger' => (string) $this->acme->getId(),
            'name' => 'Atelier SA',
            'email' => 'hello@atelier.example',
            'country' => (string) $france->getId(),
        ])['data']['entity'];
        $this->assertSame('Atelier SA', $party['name']);
        $this->assertNotNull($party['customerCode']);

        $updated = $this->post('_api/party/update/'.$party['id'], ['phone' => '01 23 45 67 89', 'email' => null])['data']['entity'];
        $this->assertSame('Atelier SA', $updated['name'], 'A field left out is kept.');
        $this->assertSame('01 23 45 67 89', $updated['phone']);
        $this->assertNull($updated['email'], 'A field sent as null is emptied.');
    }

    public function testAQuotationBecomesABillAndADraftChanges(): void
    {
        $this->signIn('anna');
        // Written before the requests: each request resets the entity manager the test holds.
        $emitted = $this->emitSale($this->acme, $this->createParty($this->acme));
        $quotation = $this->post('_api/invoice/create', ['ledger' => (string) $this->acme->getId(), 'party' => (string) $this->createParty($this->acme)->getId(), 'type' => 'quotation', 'dateInvoice' => '2026-03-01'])['data']['entity'];
        $this->post('_api/invoice-item/create', ['invoice' => $quotation['id'], 'title' => 'Design', 'priceRaw' => 10000]);

        $draft = $this->post('_api/invoice/update/'.$quotation['id'], ['title' => 'Website v2', 'note' => 'Two weeks'])['data']['entity'];
        $this->assertSame('Website v2', $draft['title']);

        $this->post('_api/invoice/emit/'.$quotation['id']);
        $bill = $this->post('_api/invoice/bill/'.$quotation['id'])['data']['entity'];
        $this->assertSame('bill', $bill['type']);
        $this->assertSame('draft', $bill['status']);
        $this->assertCount(1, $bill['items']);

        $copy = $this->post('_api/invoice/duplicate/'.$bill['id'])['data']['entity'];
        $this->assertNotSame($bill['id'], $copy['id']);
        $this->post('_api/invoice/update/'.$emitted->getId(), ['title' => 'Too late'], 400);
    }

    public function testStatementsAreImportedAndTransfersLinked(): void
    {
        $this->signIn('anna');
        $main = $this->createBankAccount($this->acme)->setIban('BE68539007547034');
        $savings = $this->createBankAccount($this->acme, 'Savings', '5122');
        $this->em()->flush();

        $this->client->request('POST', '/_api/bank-transaction/import?bankAccount='.$main->getId(), files: [
            'file' => new UploadedFile(__DIR__.'/../Fixtures/Bank/camt053.xml', 'camt053.xml', test: true),
        ]);
        $this->assertSame(200, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent());
        $this->assertSame(2, json_decode($this->client->getResponse()->getContent(), true)['data']['created']);

        $out = $this->createTransaction($main, -5000, label: 'To savings');
        $in = $this->createTransaction($savings, 5000, label: 'From main');
        $this->post('_api/bank-transaction/link-transfer', ['transaction' => (string) $out->getId(), 'peer' => (string) $in->getId()]);
        $this->assertTrue($this->get('_api/bank-transaction/list?ledger='.$this->acme->getId().'&year=2026&search=savings')['data']['items'][0]['metadata']['transfer']);
        $this->post('_api/bank-transaction/unlink-transfer/'.$out->getId());

        $this->assertIsArray($this->get('_api/bank-transaction/proposals/'.$in->getId())['data']);
        $this->assertArrayHasKey('matched', $this->post('_api/bank-transaction/match?ledger='.$this->acme->getId())['data']);
    }

    public function testTheLedgerIsWrittenLetteredReportedAndClosed(): void
    {
        $this->signIn('anna');
        $invoice = $this->emitSale($this->acme, $this->createParty($this->acme));
        $line = $this->createTransaction($this->createBankAccount($this->acme), $invoice->calcRemainingAmount());
        $this->post('_api/allocation/create', ['transaction' => (string) $line->getId(), 'invoice' => (string) $invoice->getId()]);

        $entry = $this->post('_api/journal-entry/create', [
            'ledger' => (string) $this->acme->getId(),
            'journal' => 'OD',
            'date' => '2026-03-20',
            'label' => 'Bank fees',
            'lines' => [['account' => '627', 'debit' => 500], ['account' => '5121', 'credit' => 500]],
        ])['data'];
        $this->assertSame(500, $entry['relationships'][$entry['entity']['lines'][0]]['entity']['debit']);
        $this->assertSame('OD', $entry['relationships'][$entry['entity']['journal']]['entity']['code']);
        $entry = $entry['entity'];
        $this->post('_api/journal-entry/create', ['ledger' => (string) $this->acme->getId(), 'journal' => 'OD', 'date' => '2026-03-20', 'label' => 'Unbalanced', 'lines' => [['account' => '627', 'debit' => 500], ['account' => '5121', 'credit' => 400]]], 400);
        $this->post('_api/journal-entry/reverse/'.$entry['id'].'?date=2026-03-21');

        // The lines of each entry and their accounts, found beside it.
        $customers = [];
        foreach ($this->get('_api/journal-entry/list?ledger='.$this->acme->getId().'&year=2026&length=50')['data']['items'] as $item) {
            foreach ($item['entity']['lines'] as $lineId) {
                $entryLine = $item['relationships'][$lineId]['entity'];

                if ('411' === $item['relationships'][$entryLine['account']]['entity']['number']) {
                    $customers[] = $entryLine;
                }
            }
        }
        $this->assertCount(2, $customers);
        $letter = $this->post('_api/entry-line/letter', ['lines' => array_column($customers, 'id')])['data']['letter'];
        $this->assertNotEmpty($letter);
        $this->post('_api/entry-line/unletter/'.$customers[0]['id']);

        $fiscalYear = $this->get('_api/fiscal-year/list?ledger='.$this->acme->getId())['data']['items'][0]['entity'];
        $this->assertArrayHasKey('findings', $this->get('_api/fiscal-year/check/'.$fiscalYear['id'])['data']);
        $this->post('_api/fiscal-year/close/'.$fiscalYear['id'], status: 404);

        $this->assertArrayHasKey('net', $this->get('_api/vat-return/show?ledger='.$this->acme->getId().'&from=2026-01-01&to=2026-03-31')['data']);
        $this->assertSame('balance_sheet', $this->get('_api/accounting-report/statement?fiscalYear='.$fiscalYear['id'].'&key=balance_sheet')['data']['key']);
        $this->assertNotEmpty($this->get('_api/accounting-report/general-ledger?fiscalYear='.$fiscalYear['id'].'&account=411')['data']);
        $this->assertArrayHasKey('csv_entries', $this->get('_api/accounting-report/export?fiscalYear='.$fiscalYear['id'])['data']);

        $this->client->request('GET', '/_api/accounting-report/export?fiscalYear='.$fiscalYear['id'].'&format=csv_entries');
        $this->assertStringContainsString('attachment', (string) $this->client->getResponse()->headers->get('Content-Disposition'));
    }

    public function testAnInvoiceLeavesAndArrivesAsAnElectronicInvoice(): void
    {
        $this->signIn('root');
        $party = $this->createParty($this->acme, 'Globex SA', vatNumber: 'BE0417497106');
        $sale = $this->emitSale($this->acme, $party, 50000);

        $this->client->request('GET', '/_api/invoice/electronic/'.$sale->getId());
        $ubl = $this->client->getResponse()->getContent();
        $this->assertSame(200, $this->client->getResponse()->getStatusCode(), $ubl);
        $this->assertStringContainsString('<Invoice', $ubl);

        $this->client->request('GET', '/_api/invoice/electronic/'.$sale->getId().'?format=cii');
        $this->assertStringContainsString('<rsm:CrossIndustryInvoice', $this->client->getResponse()->getContent());

        $this->client->request('GET', '/_api/invoice/electronic/'.$sale->getId().'?format=pdf');
        $this->assertSame(400, $this->client->getResponse()->getStatusCode());

        $file = tempnam(sys_get_temp_dir(), 'ubl');
        file_put_contents($file, $ubl);
        $this->client->request('POST', '/_api/invoice/receive?ledger='.$this->globex->getId(), files: [
            'file' => new UploadedFile($file, 'invoice.xml', test: true),
        ]);
        $this->assertSame(200, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent());
        $received = json_decode($this->client->getResponse()->getContent(), true)['data'];

        $this->assertSame([], $received['warnings']);
        $this->assertTrue($received['partyCreated']);
        $this->assertSame('purchase', $received['invoice']['entity']['direction']);
        $this->assertSame('draft', $received['invoice']['entity']['status']);
        $this->assertSame($sale->getNumber(), $received['invoice']['entity']['number']);

        file_put_contents($file, 'hello');
        $this->client->request('POST', '/_api/invoice/receive?ledger='.$this->globex->getId(), files: [
            'file' => new UploadedFile($file, 'invoice.txt', test: true),
        ]);
        $this->assertSame(400, $this->client->getResponse()->getStatusCode());
    }

    public function testAnInvoiceIsSentOverPeppol(): void
    {
        $this->signIn('anna');
        $this->acme->getOrganization()->setLegalIdentifier('0123456749');
        $party = $this->createParty($this->acme, 'Client SA', 'BE', 'BE0417497106');
        $party->getOrganization()->setLegalIdentifier('0417497106');
        $sale = $this->emitSale($this->acme, $party, 50000);

        $this->assertFalse($this->get('_api/invoice/peppol/'.$sale->getId())['data']['reachable']);
        $this->post('_api/invoice/peppol/'.$sale->getId(), status: 400);

        static::getContainer()->get(FakeAccessPoint::class)->register(PeppolParticipant::fromString('0208:0417497106'));
        $sent = $this->post('_api/invoice/peppol/'.$sale->getId())['data']['entity'];
        $this->assertSame('queued', $sent['status']);
        $this->assertSame('0208:0417497106', $sent['receiver']);

        $status = $this->get('_api/invoice/peppol/'.$sale->getId())['data'];
        $this->assertTrue($status['reachable']);
        $this->assertSame([$sent['reference']], array_column(array_column($status['items'], 'entity'), 'reference'));
    }

    public function testALineIsChangedInPlace(): void
    {
        $this->signIn('anna');
        $party = $this->createParty($this->acme);
        $draft = $this->post('_api/invoice/create', ['ledger' => (string) $this->acme->getId(), 'party' => (string) $party->getId(), 'dateInvoice' => '2026-03-01'])['data'];
        $id = $draft['entity']['id'];
        $this->assertNull($draft['entity']['paymentTermDays']);
        $this->assertSame(30, $draft['metadata']['paymentTermDaysDefault']);

        $this->post('_api/invoice-item/create', ['invoice' => $id, 'title' => 'Design', 'priceRaw' => 50000]);
        $works = $this->post('_api/invoice-item/create', ['invoice' => $id, 'title' => 'Works', 'priceRaw' => 10000, 'domesticReverseCharge' => true])['data']['entity'];
        $this->assertTrue($works['domesticReverseCharge']);

        $line = $this->post('_api/invoice-item/update/'.$works['id'], ['title' => 'Building works', 'quantity' => 300, 'domesticReverseCharge' => false])['data']['entity'];
        $this->assertSame([1, 'Building works', false], [$line['position'], $line['title'], $line['domesticReverseCharge']]);
        $this->assertSame(80000, $this->get('_api/invoice/show/'.$id)['data']['metadata']['amountNet']);

        $lines = $this->get('_api/invoice-item/list?invoice='.$id.'&length=0')['data'];
        $this->assertSame(['Design', 'Building works'], array_map(fn (array $item) => $item['entity']['title'], $lines['items']));

        $this->post('_api/invoice-item/update/'.$works['id'], ['title' => null], 400);
        $this->assertSame(15, $this->post('_api/invoice/update/'.$id, ['paymentTermDays' => 15])['data']['entity']['paymentTermDays']);

        $this->post('_api/invoice/emit/'.$id);
        $this->post('_api/invoice-item/update/'.$works['id'], ['title' => 'Late'], 400);
    }

    /**
     * A line removed takes its amount off the total the document stores to
     * be queried.
     */
    public function testALineRemovedLeavesTheStoredTotalOfItsDocument(): void
    {
        $this->signIn('anna');
        $id = $this->post('_api/invoice/create', ['ledger' => (string) $this->acme->getId(), 'dateInvoice' => '2026-03-01'])['data']['entity']['id'];
        $this->post('_api/invoice-item/create', ['invoice' => $id, 'title' => 'Design', 'priceRaw' => 50000]);
        $works = $this->post('_api/invoice-item/create', ['invoice' => $id, 'title' => 'Works', 'priceRaw' => 10000])['data']['entity'];

        $this->request('DELETE', '_api/invoice-item/delete/'.$works['id']);

        // Read back from the database: what a query on the column sees.
        $this->em()->clear();
        $invoice = $this->em()->find(Invoice::class, $id);
        $this->assertCount(1, $invoice->getItems());
        $this->assertSame(60000, $invoice->calcPriceTotal());
        $this->assertSame(60000, $invoice->getPriceTotal());
    }

    public function testDocumentsAreLinkedByHand(): void
    {
        $this->signIn('anna');
        $create = fn (string $direction, mixed $ledger) => $this->post('_api/invoice/create', ['ledger' => (string) $ledger->getId(), 'direction' => $direction, 'dateInvoice' => '2026-03-01'])['data']['entity']['id'];
        $purchase = $create('purchase', $this->acme);
        $sale = $create('sale', $this->acme);

        $linked = $this->post('_api/invoice/relate/'.$sale, ['other' => $purchase, 'type' => 'rebill', 'way' => 'from'])['data']['metadata'];
        $this->assertSame([[$purchase, 'rebill', 'from', true]], array_map(fn (array $related) => [$related['id'], $related['relation'], $related['way'], $related['manual']], $linked['related']));
        $this->assertSame($sale, $this->get('_api/invoice/show/'.$purchase)['data']['metadata']['related'][0]['id']);

        $this->post('_api/invoice/relate/'.$sale, ['other' => $purchase, 'type' => 'rebill'], 400);
        $this->post('_api/invoice/relate/'.$sale, ['other' => $purchase, 'type' => 'credit', 'way' => 'from'], 400);

        $this->assertSame([], $this->request('DELETE', '_api/invoice/unrelate/'.$sale.'/'.$linked['related'][0]['relationId'])['data']['metadata']['related']);
        $this->assertSame([], $this->get('_api/invoice/show/'.$purchase)['data']['metadata']['related']);
    }

    public function testLinesWithoutRateTakeTheDefaultOne(): void
    {
        $this->signIn('anna');
        $this->acme->setSettings([]);
        $this->em()->flush();
        $draft = $this->post('_api/invoice/create', ['ledger' => (string) $this->acme->getId(), 'dateInvoice' => '2026-03-01'])['data'];

        $line = $this->post('_api/invoice-item/create', ['invoice' => $draft['entity']['id'], 'title' => 'Design', 'priceRaw' => 10000])['data'];
        $this->assertSame(2000, $line['entity']['priceVat']);
    }

    public function testLinesComeFromATable(): void
    {
        $this->signIn('anna');
        $draft = $this->post('_api/invoice/create', ['ledger' => (string) $this->acme->getId(), 'dateInvoice' => '2026-03-01'])['data'];

        $id = $draft['entity']['id'];
        $lines = $this->post('_api/invoice-item/import', ['entities' => [
            ['invoice' => $id, 'title' => 'Design', 'quantity' => 200, 'priceRaw' => 50000],
            ['invoice' => $id, 'title' => 'Printing', 'priceRaw' => 5000],
        ]])['data'];
        $this->assertSame(['Design', 'Printing'], array_map(fn (array $item) => $item['entity']['title'], $lines['items']));
        $this->assertSame(105000, $this->get('_api/invoice/show/'.$id)['data']['metadata']['amountNet']);

        // One bad line, and none is added.
        $this->post('_api/invoice-item/import', ['entities' => [
            ['invoice' => $id, 'title' => 'Binding', 'priceRaw' => 1000],
            ['invoice' => $id, 'title' => '', 'priceRaw' => 5000],
        ]], 400);
        $this->assertCount(2, $this->get('_api/invoice/show/'.$id)['data']['entity']['items']);

        $sent = null;
        $cell = fn (string $text) => ['type' => 'tableCell', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]]];
        static::getContainer()->set(DocumentReaderClient::class, new DocumentReaderClient(new MockHttpClient(function (string $method, string $url) use (&$sent, $cell) {
            $sent = $url;

            return new MockResponse(json_encode(['ok' => true, 'document' => ['type' => 'doc', 'content' => [
                ['type' => 'table', 'content' => [['type' => 'tableRow', 'content' => [$cell('Title'), $cell('Price')]], ['type' => 'tableRow', 'content' => [$cell('Design'), $cell('500')]]]],
            ]], 'unmapped' => ['file' => [], 'attachments' => [], 'content' => []]]));
        }), 'http://reader'));

        $file = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($file, 'PK');
        $this->client->request('POST', '/_api/invoice-item/read-table?ledger='.$this->acme->getId(), files: [
            'file' => new UploadedFile($file, 'Lignes été.XLSX', test: true),
        ]);
        $this->assertSame(200, $this->client->getResponse()->getStatusCode(), $this->client->getResponse()->getContent());
        $this->assertSame([[['Title', 'Price'], ['Design', '500']]], json_decode($this->client->getResponse()->getContent(), true)['data']['tables']);
        $this->assertStringContainsString('name=table.xlsx', $sent);
    }

    public function testOnlyAnAdministratorSetsTheBooksUp(): void
    {
        $this->signIn('anna');
        $this->post('_api/ledger/update/'.$this->acme->getId(), ['invoicePrefix' => 'ACM'], 404);

        $this->signIn('root');
        $ledger = $this->post('_api/ledger/update/'.$this->acme->getId(), ['invoicePrefix' => 'ACM', 'settings' => ['default_vat_rate' => 2100]])['data']['entity'];
        $this->assertSame('ACM', $ledger['invoicePrefix']);
    }

    /**
     * As the firewall's provider knows them (config.yaml): a user it cannot
     * refresh would be signed out at the first request.
     */
    private function signIn(string $identifier): void
    {
        $this->client->loginUser(
            static::getContainer()->get('security.user.provider.concrete.memory')->loadUserByIdentifier($identifier),
            'main'
        );
    }

    private function get(
        string $path,
        int $status = 200
    ): ?array {
        return $this->request('GET', $path, status: $status);
    }

    private function post(
        string $path,
        array $body = [],
        int $status = 200
    ): ?array {
        return $this->request('POST', $path, $body, $status);
    }

    private function request(
        string $method,
        string $path,
        array $body = [],
        int $status = 200
    ): ?array {
        $this->client->request($method, '/'.$path, server: ['CONTENT_TYPE' => 'application/json'], content: json_encode($body ?: new \stdClass()));
        $response = $this->client->getResponse();

        $this->assertSame($status, $response->getStatusCode(), $method.' '.$path.': '.$response->getContent());

        if (200 !== $status) {
            return null;
        }

        $data = json_decode($response->getContent(), true);
        $this->assertSame([], ApiResponseNormHelper::problems($data), $method.' '.$path);

        return $data;
    }
}
