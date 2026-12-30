<?php

declare(strict_types=1);

namespace App\Tests\Services\System;

use App\Services\System\S3BackupService;
use App\Services\System\S3Client;
use App\Settings\AppSettings;
use App\Settings\SystemSettings\BackupSettings;
use App\Settings\SystemSettings\BackupStatusSettings;
use Jbtronics\SettingsBundle\Form\SettingsFormFactoryInterface;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[Group('DB')]
final class S3BackupDueTest extends KernelTestCase
{
    private SettingsManagerInterface $manager;
    private BackupSettings $settings;

    protected static function getKernelClass(): string
    {
        return \App\Kernel::class;
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->manager = self::getContainer()->get(SettingsManagerInterface::class);
        $app = $this->manager->get(AppSettings::class);
        self::assertInstanceOf(BackupSettings::class, $app->system?->backup);
        $this->settings = $app->system->backup;
        self::assertInstanceOf(BackupStatusSettings::class, $this->settings->status);
    }

    private function configuredService(?MockHttpClient $http = null): S3BackupService
    {
        $this->settings->enabled = true;
        $this->settings->endpoint = 'http://minio:9000';
        $this->settings->bucket = 'backups';
        $this->settings->accessKey = 'fixture-id';
        $this->settings->secretKey = 'fixture-value';

        return new S3BackupService(
            $this->manager,
            self::getContainer()->get(ValidatorInterface::class),
            new S3Client($http ?? new MockHttpClient([])),
            new Filesystem(),
            self::getContainer()->getParameter('kernel.project_dir'),
        );
    }

    public function testDisabledAndInvalidSettingsNeverBecomeDue(): void
    {
        self::assertFalse($this->settings->enabled);
        self::assertTrue($this->settings->includeFiles);
        self::assertSame(24, $this->settings->intervalHours);
        $service = $this->configuredService();
        $this->settings->enabled = false;
        self::assertFalse($service->due());
        $this->settings->enabled = true;
        foreach ([
            'endpoint' => ['file:///tmp', 'https://user@example.org', 'https://example.org/path', 'https://example.org?x=1'],
            'bucket' => ['', 'wrong/path'],
            'prefix' => ['', '/', 'backups/../other'],
            'accessKey' => [null, "line\nbreak"],
            'secretKey' => [null, '  '],
            'region' => [''],
            'intervalHours' => [-1, 169],
            'hourUtc' => [24],
            'retentionDays' => [0, 3651],
        ] as $field => $values) {
            $original = $this->settings->{$field};
            foreach ($values as $value) {
                $this->settings->{$field} = $value;
                self::assertFalse($service->due(), $field);
            }
            $this->settings->{$field} = $original;
        }
        self::assertTrue($service->due());
    }

    public function testIntervalBoundaryAndDailyUtcSchedule(): void
    {
        $service = $this->configuredService();
        $this->settings->intervalHours = 2;
        $this->settings->status->lastSuccessAt = '2026-01-02T01:00:00+00:00';
        self::assertFalse($service->due(new \DateTimeImmutable('2026-01-02T02:59:59Z')));
        self::assertTrue($service->due(new \DateTimeImmutable('2026-01-02T03:00:00Z')));

        $this->settings->intervalHours = 0;
        $this->settings->hourUtc = 3;
        self::assertFalse($service->due(new \DateTimeImmutable('2026-01-02T15:00:00Z')));
        self::assertFalse($service->due(new \DateTimeImmutable('2026-01-03T04:59:59+02:00')));
        self::assertTrue($service->due(new \DateTimeImmutable('2026-01-03T05:00:00+02:00')));
    }

    public function testInvalidDestinationIsRejectedByTheEmbeddedForm(): void
    {
        $copy = $this->manager->createTemporaryCopy(AppSettings::class);
        $factory = self::getContainer()->get(SettingsFormFactoryInterface::class);
        $form = $factory->createSettingsFormBuilder($copy, formOptions: ['csrf_protection' => false])->getForm();
        $form->submit(['system' => ['backup' => ['enabled' => '1', 'secretKey' => 'replacement-fixture']]], false);
        self::assertFalse($form->isValid());
        $backup = $form->get('system')->get('backup');
        self::assertNotEmpty($backup->get('endpoint')->getErrors());
        self::assertSame('', $backup->get('secretKey')->createView()->vars['value']);
    }

    public function testFormNeverEchoesKeysAndBlankPreservesSavedValues(): void
    {
        $this->configuredService();
        $factory = self::getContainer()->get(SettingsFormFactoryInterface::class);
        $copy = $this->manager->createTemporaryCopy(BackupSettings::class);
        $form = $factory->createSettingsFormBuilder($copy, formOptions: ['csrf_protection' => false])->getForm();
        foreach (['accessKey', 'secretKey'] as $name) {
            self::assertNull($form->get($name)->getData());
            self::assertSame('', $form->get($name)->createView()->vars['value']);
        }
        $form->submit(['accessKey' => '', 'secretKey' => '', 'status' => ['lastObject' => 'forged']], false);
        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame('fixture-id', $copy->accessKey);
        self::assertSame('fixture-value', $copy->secretKey);
        self::assertSame('', $copy->status->lastObject);

        $form = $factory->createSettingsFormBuilder($copy, formOptions: ['csrf_protection' => false])->getForm();
        $form->submit(['secretKey' => 'replacement-fixture'], false);
        self::assertTrue($form->isValid(), (string) $form->getErrors(true));
        self::assertSame('', $form->get('secretKey')->createView()->vars['value']);
        $this->manager->mergeTemporaryCopy($copy);
        $this->manager->save($this->settings);
        $this->manager->reload($this->settings);
        self::assertSame('replacement-fixture', $this->settings->secretKey);
    }

    public function testPruningOnlyDeletesExpiredOwnedNamesAcrossPages(): void
    {
        $status = $this->settings->status;
        $status->owner = str_repeat('a', 32);
        $base = 'partdb/'.$status->owner.'/partdb-2020-01-01T00-00-00-0123456789abcdef';
        $status->lastObject = $base.'.zip';
        $old = str_replace('2020', '2019', $base);
        $xml = static fn (string $key, string $year = '2019'): string =>
            "<Contents><Key>$key</Key><LastModified>$year-01-01T00:00:00.000Z</LastModified></Contents>";
        $first = '<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            .$xml($old.'.zip').$xml($old.'.zip.bak').$xml($old.'/file.zip')
            .$xml('partdb-neighbor/'.basename($old).'.zip').$xml($status->lastObject)
            .$xml(str_replace($status->owner, str_repeat('b', 32), $old).'.zip')
            .$xml($base.'.manifest.json', '2099')
            .'<IsTruncated>true</IsTruncated><NextContinuationToken>a+/=</NextContinuationToken></ListBucketResult>';
        $second = '<ListBucketResult>'.$xml($old.'.manifest.json').'</ListBucketResult>';
        $requests = [];
        $http = new MockHttpClient(static function (string $method, string $url, array $options) use (&$requests, $first, $second): MockResponse {
            self::assertSame(0, $options['max_redirects']);
            $requests[] = [$method, $url];
            if ($method === 'GET') {
                return new MockResponse(str_contains($url, 'continuation-token=') ? $second : $first);
            }

            return new MockResponse('', ['http_code' => 204]);
        });
        $this->configuredService($http)->prune($this->settings, $status);
        self::assertCount(4, $requests);
        self::assertSame(['DELETE', 'http://minio:9000/backups/'.$old.'.zip'], $requests[1]);
        self::assertStringContainsString('continuation-token=a%2B%2F%3D', $requests[2][1]);
        self::assertSame(['DELETE', 'http://minio:9000/backups/'.$old.'.manifest.json'], $requests[3]);
    }

    public function testS3ResponseBodyIsNotExposed(): void
    {
        $this->configuredService();
        $client = new S3Client(new MockHttpClient(new MockResponse('private-response', ['http_code' => 403])));
        try {
            $client->putManifest($this->settings, 'test.json', []);
            self::fail('Expected upload failure.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('403', $e->getMessage());
            self::assertStringNotContainsString('private-response', $e->getMessage());
            self::assertStringNotContainsString('fixture-value', $e->getMessage());
        }
    }
}
