<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\DataFixtures\APITokenFixtures;
use App\Entity\Parts\Part;
use App\Entity\Parts\PartLot;
use App\Entity\Parts\StorageLocation;
use App\Entity\Parts\Supplier;
use App\Entity\PriceInformations\Orderdetail;
use App\Entity\ProjectSystem\PartLotReservation;
use App\Entity\ProjectSystem\PlannedBuild;
use App\Entity\ProjectSystem\Project;
use App\Entity\ProjectSystem\ProjectBOMEntry;
use App\Entity\Purchasing\PurchaseOrder;
use App\Entity\Purchasing\PurchaseOrderLine;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\Uuid;

final class StagingApiControllerTest extends WebTestCase
{
    private ?KernelBrowser $client = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = self::createClient();
        $this->client->catchExceptions(false);
    }

    private function call(string $path, int $status = 200, ?array $body = null, string $token = APITokenFixtures::TOKEN_READONLY): array
    {
        $this->client->request($body === null ? 'GET' : 'POST', '/api/staging/'.$path, server: [
            'HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json',
            'HTTP_AUTHORIZATION' => 'Bearer '.$token,
        ], content: $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
        self::assertResponseStatusCodeSame($status);
        $json = json_decode($this->client->getResponse()->getContent(), true, flags: JSON_THROW_ON_ERROR);
        if ($status >= 400) {
            self::assertNotEmpty($json['error']['message']);
            self::assertStringNotContainsString('staging.error.', $json['error']['message']);
        }

        return $json;
    }

    private function write(string $path, array $body, int $status = 201): array
    {
        return $this->call($path, $status, $body, APITokenFixtures::TOKEN_EDIT);
    }

    private function transfer(): array
    {
        return [
            'request_id' => Uuid::v4()->toRfc4122(), 'source_lot_id' => '1', 'destination_location_id' => '3',
            'expected_source_amount' => 1, 'expected_source_location_id' => '1', 'quantity' => 1,
            'unit' => 'pcs', 'initiator' => 'test-user', 'work_order' => 'WO-123', 'correction_of' => null, 'reason' => '',
        ];
    }

    public function testAccessAndReadOnlyCeiling(): void
    {
        $this->client->catchExceptions(true);
        $this->client->request('GET', '/api/staging/capabilities', server: ['HTTP_ACCEPT' => 'application/json']);
        self::assertResponseStatusCodeSame(401);
        $this->client->catchExceptions(false);
        self::assertSame(['staging' => true, 'transfers' => true, 'location_writes' => true], $this->call('capabilities'));
        self::assertSame('forbidden', $this->call('transfers', 403, $this->transfer())['error']['code']);
        $this->call('locations', 403, ['name' => 'test', 'request_id' => Uuid::v4()->toRfc4122()]);
        $this->call('locations/1/parent', 403, ['parent_id' => '2']);
        self::assertSame(1, $this->call('locations/1/lots')['items'][0]['amount']);
    }

    public function testLocationLifecycleReplayAndCycle(): void
    {
        $input = ['name' => 'Kit', 'request_id' => Uuid::v4()->toRfc4122(), 'parent_id' => '1', 'comment' => 'test'];
        $kit = $this->write('locations', $input);
        self::assertSame('1', $kit['parent_id']);
        self::assertSame($kit, $this->write('locations', array_reverse($input, true)));
        self::assertSame('payload_conflict', $this->write('locations', ['name' => 'Other'] + $input, 409)['error']['code']);
        $child = $this->write('locations', ['name' => 'Child', 'request_id' => Uuid::v4()->toRfc4122(), 'parent_id' => $kit['id']]);
        $path = 'locations/'.$kit['id'].'/parent';
        $move = ['request_id' => Uuid::v4()->toRfc4122(), 'expected_parent_id' => '1', 'parent_id' => null];
        self::assertSame('cycle', $this->write($path, ['parent_id' => $child['id']] + $move, 409)['error']['code']);
        self::assertSame('stale_location', $this->write($path, ['expected_parent_id' => '3'] + $move, 409)['error']['code']);
        $moved = $this->write($path, $move, 200);
        self::assertNull($moved['parent_id']);
        self::assertSame('Kit', $moved['full_path']);
        self::assertSame($moved, $this->write($path, $move, 200));
        $this->call('transfers/'.$move['request_id'], 404);
    }

    public function testTransferIsAtomicAndNeverMergesDifferentBatches(): void
    {
        $input = $this->transfer();
        $this->call('transfers/'.$input['request_id'], 404);
        $receipt = $this->write('transfers', $input);
        self::assertSame('confirmed', $receipt['status']);
        self::assertSame('3', $receipt['part_id']);
        self::assertSame(0, $receipt['source_amount']);
        self::assertSame(1, $receipt['destination_amount']);
        self::assertSame($receipt, $this->write('transfers', $input));
        self::assertSame($receipt, $this->call('transfers/'.$input['request_id']));
        self::assertSame('payload_conflict', $this->write('transfers', ['quantity' => 2] + $input, 409)['error']['code']);
        self::assertSame(0, $this->call('locations/1/lots')['items'][0]['amount']);
        $lots = $this->call('locations/3/lots')['items'];
        self::assertSame(['2', $receipt['destination_lot_id']], array_column($lots, 'lot_id'));
        self::assertSame([0, 1], array_column($lots, 'amount'));
    }

    public function testInvalidTransfersDoNotConsumeStockOrTheRequestKey(): void
    {
        $input = $this->transfer();
        foreach ([
            ['source_lot_id' => '1x'], ['quantity' => 1.5], ['quantity' => '1'], ['quantity' => 0],
            ['unit' => 'kg'], ['expected_source_location_id' => ''], ['request_id' => 'bad'], ['reason' => []],
        ] as $bad) {
            self::assertSame('invalid_request', $this->write('transfers', $bad + $input, 400)['error']['code']);
        }
        foreach ([
            [['expected_source_location_id' => '2'], 'stale_stock'],
            [['expected_source_amount' => 2], 'stale_stock'],
            [['destination_location_id' => '1'], 'invalid_destination'],
            [['quantity' => 2], 'insufficient_stock'],
        ] as [$bad, $code]) {
            self::assertSame($code, $this->write('transfers', $bad + $input, 409)['error']['code']);
        }
        $this->call('transfers/'.$input['request_id'], 404);
        self::assertSame(1, $this->call('locations/1/lots')['items'][0]['amount']);
        $this->write('transfers', $input);
    }

    public function testReservedStockStaysOnSource(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $lot = $em->find(PartLot::class, 1);
        $lot->setAmount(3);
        $project = new Project();
        $project->setName('Fixture project');
        $entry = new ProjectBOMEntry();
        $entry->setPart($lot->getPart());
        $entry->setQuantity(1);
        $project->addBomEntry($entry);
        $plan = new PlannedBuild();
        $plan->setName('Fixture plan');
        $plan->setProject($project);
        $reservation = new PartLotReservation($plan, $entry, $lot, 1);
        $plan->addReservation($reservation);
        $entry->addReservation($reservation);
        $lot->addReservation($reservation);
        $em->persist($project);
        $em->persist($plan);
        $em->flush();
        $input = ['expected_source_amount' => 3, 'quantity' => 3] + $this->transfer();
        self::assertSame('reserved_stock', $this->write('transfers', $input, 409)['error']['code']);
        $this->write('transfers', ['quantity' => 2] + $input);
        $remaining = $this->call('locations/1/lots')['items'][0];
        self::assertSame(1, $remaining['amount']);
        self::assertSame(1, $remaining['reserved']);
        self::assertSame(0, $remaining['available']);
    }

    public function testUnknownStockAndFullLocationsFailClosed(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $em->find(StorageLocation::class, 3)->setIsFull(true);
        $em->find(PartLot::class, 2)->setAmount(null);
        $em->flush();
        $this->write('transfers', $this->transfer(), 409);
        $unknown = $this->call('locations/3/lots')['items'][0];
        self::assertTrue($unknown['instock_unknown']);
        self::assertSame(0, $unknown['available']);
        $this->write('transfers', ['source_lot_id' => '2', 'expected_source_location_id' => '3',
            'destination_location_id' => '1', 'expected_source_amount' => 0] + $this->transfer(), 400);
    }

    public function testScansReturnAllCandidatesAndDistinguishPartAndLotIds(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        foreach ([1, 2] as $id) {
            $part = $em->find(Part::class, $id);
            $part->setGtin('4006381333931');
            $order = new Orderdetail();
            $order->setSupplier($em->find(Supplier::class, 1));
            $order->setSupplierpartnr('B0TEST1234');
            $part->addOrderdetail($order);
        }
        $em->flush();
        foreach (['4006381333931', 'B0TEST1234'] as $code) {
            $ambiguous = $this->call('scan?q='.$code);
            self::assertSame('ambiguous', $ambiguous['status']);
            self::assertSame(['1', '2'], array_column($ambiguous['candidates'], 'id'));
        }
        self::assertSame('location', $this->call('scan?q=S0001')['kind']);
        self::assertSame('part', $this->call('scan?q=P0003')['kind']);
        self::assertSame('3', $this->call('scan?q=L0001')['candidates'][0]['part_id']);
        self::assertSame('3', $this->call('scan?q=lot2_vendor_barcode')['candidates'][0]['location_id']);
        self::assertSame('unknown', $this->call('scan?q=unrecognized')['status']);
        $this->call('scan?q=', 400);
    }

    public function testCatalogueAndPurchasesUseImmutableIds(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $order = new PurchaseOrder();
        $order->setNumber('PO-test');
        $line = new PurchaseOrderLine();
        $line->setPart($em->find(Part::class, 3));
        $line->setQuantity(3);
        $line->addQuantityReceived(2);
        $order->addLine($line);
        $em->persist($order);
        $em->flush();
        $part = $this->call('parts/3');
        self::assertSame('3', $part['external_id']);
        self::assertCount(2, $part['attachments']);
        self::assertStringEndsWith('/part/3', $part['canonical_link']);
        $rows = $this->call('parts/bulk', 200, ['ids' => ['3', '999999']])['items'];
        self::assertSame($part, $rows[0]);
        self::assertTrue($rows[1]['stale']);
        $this->call('parts/bulk', 400, ['ids' => array_fill(0, 51, '1')]);
        $this->call('parts/bulk', 400, ['ids' => ['1e1']]);
        self::assertSame(2, $this->call('parts/3/purchases')['items'][0]['quantity_received']);
        $this->call('parts/999999', 404);
    }
}
