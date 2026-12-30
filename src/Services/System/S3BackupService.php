<?php

declare(strict_types=1);

namespace App\Services\System;

use App\Settings\SystemSettings\BackupSettings;
use App\Settings\SystemSettings\BackupStatusSettings;
use Jbtronics\SettingsBundle\Manager\SettingsManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final readonly class S3BackupService
{
    public function __construct(
        private SettingsManagerInterface $settingsManager,
        private ValidatorInterface $validator,
        private S3Client $s3,
        private Filesystem $filesystem,
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
    ) {
    }

    public function due(?\DateTimeImmutable $now = null): bool
    {
        $settings = $this->settingsManager->get(BackupSettings::class);
        if (!$settings->enabled || count($this->validator->validate($settings)) !== 0) {
            return false;
        }

        return $this->scheduleDue($settings, $now ?? new \DateTimeImmutable());
    }

    private function scheduleDue(BackupSettings $settings, \DateTimeImmutable $now): bool
    {
        $utc = new \DateTimeZone('UTC');
        $now = $now->setTimezone($utc);
        $last = \DateTimeImmutable::createFromFormat(DATE_ATOM, $settings->status->lastSuccessAt ?? '');
        if ($settings->intervalHours > 0) {
            return !$last || $now->getTimestamp() - $last->getTimestamp() >= $settings->intervalHours * 3600;
        }

        return (int) $now->format('G') >= $settings->hourUtc
            && (!$last || $last->setTimezone($utc)->format('Y-m-d') < $now->format('Y-m-d'));
    }

    /** A null result means a scheduled check had no work to do. */
    public function run(bool $ifDue = false): ?string
    {
        $lock = fopen($this->projectDir.'/var/s3-backup.lock', 'c');
        if ($lock === false) {
            throw new \RuntimeException('Cannot open backup lock.');
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                if ($ifDue) {
                    return null;
                }
                throw new \RuntimeException('Backup already in progress.');
            }

            $settings = $this->settingsManager->get(BackupSettings::class);
            if ($ifDue && !$settings->enabled) {
                return null;
            }
            if (!$settings->enabled || !$settings->status || count($this->validator->validate($settings)) !== 0) {
                throw new \RuntimeException('Invalid or disabled backup configuration.');
            }
            if ($ifDue && !$this->scheduleDue($settings, new \DateTimeImmutable())) {
                return null;
            }

            return $this->upload($settings, $settings->status);
        } finally {
            fclose($lock);
        }
    }

    private function upload(BackupSettings $settings, BackupStatusSettings $status): string
    {
        if ($status->owner === '') {
            $status->owner = bin2hex(random_bytes(16));
            $this->settingsManager->save($status);
        }
        $prefix = rtrim($settings->prefix, '/').'/'.$status->owner.'/';
        $base = $prefix.'partdb-'.gmdate('Y-m-d\TH-i-s').'-'.bin2hex(random_bytes(8));
        $archive = $base.'.zip';
        $manifest = $base.'.manifest.json';
        $stage = BackupStatusSettings::DUMP_FAILED;
        $tmp = sys_get_temp_dir().'/partdb-s3-'.bin2hex(random_bytes(16));

        try {
            if (!mkdir($tmp, 0700)) {
                throw new \RuntimeException('Cannot create backup directory.');
            }
            try {
                // Keep the SQL dumper's intermediate files and any partial ZIP inside the private directory.
                $file = $tmp.'/backup.zip';
                // --full includes .env.local, which can contain the key protecting these credentials.
                $command = [PHP_BINARY, 'bin/console', 'partdb:backup', '--no-interaction', '--database'];
                if ($settings->includeFiles) {
                    $command[] = '--attachments';
                }
                $command[] = $file;
                $process = new Process($command, $this->projectDir, ['TMPDIR' => $tmp, 'TEMP' => $tmp, 'TMP' => $tmp], null, 1800);
                $process->disableOutput();
                if ($process->run() !== 0 || !is_file($file) || !filesize($file)) {
                    throw new \RuntimeException('Backup creation failed.');
                }

                $stage = BackupStatusSettings::UPLOAD_FAILED;
                $hash = $this->s3->putFile($settings, $archive, $file);
                $this->s3->putManifest($settings, $manifest, [
                    'created_at' => gmdate(DATE_ATOM),
                    'archive' => $archive,
                    'include_files' => $settings->includeFiles,
                    'bytes' => filesize($file),
                    'sha256' => $hash,
                ]);
            } finally {
                $this->filesystem->remove($tmp);
            }

            // A failed cleanup must not cause a fresh upload every time the scheduler polls.
            $status->lastSuccessAt = gmdate(DATE_ATOM);
            $status->lastObject = $archive;
            $status->lastManifest = $manifest;
            $stage = BackupStatusSettings::RETENTION_FAILED;
            $this->prune($settings, $status);
            $status->lastError = null;
        } catch (\Throwable) {
            // Never persist subprocess output, server responses or exception messages.
            $status->lastError = $stage;
            throw new \RuntimeException('S3 backup failed: '.$stage);
        } finally {
            $this->settingsManager->save($status);
        }

        return $archive;
    }

    public function prune(BackupSettings $settings, BackupStatusSettings $status): void
    {
        if (!$settings->enabled || $settings->retentionDays < 1 || trim($settings->prefix, '/') === ''
            || !preg_match('/\A[a-f0-9]{32}\z/', $status->owner)) {
            return;
        }
        $prefix = rtrim($settings->prefix, '/').'/'.$status->owner.'/partdb-';
        $pattern = '~\A'.preg_quote($prefix, '~').'\d{4}-\d\d-\d\dT\d\d-\d\d-\d\d-[a-f0-9]{16}\.(?:zip|manifest\.json)\z~';
        $cutoff = time() - $settings->retentionDays * 86400;
        foreach ($this->s3->listObjects($settings, $prefix) as $key => $modified) {
            if ($modified->getTimestamp() < $cutoff && $key !== $status->lastObject && $key !== $status->lastManifest
                && preg_match($pattern, $key)) {
                $this->s3->deleteObject($settings, $key);
            }
        }
    }
}
