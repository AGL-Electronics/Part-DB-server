<?php

declare(strict_types=1);

namespace App\Command;

use App\Services\System\S3BackupService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand('partdb:backup:s3')]
final class S3BackupCommand extends Command
{
    public function __construct(
        private readonly S3BackupService $backups,
        private readonly TranslatorInterface $translator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->setDescription($this->translator->trans('settings.system.backup.command'))
            ->addOption('if-due', null, InputOption::VALUE_NONE, $this->translator->trans('settings.system.backup.command.due'));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $key = $this->backups->run($input->getOption('if-due'));
        } catch (\Throwable) {
            $io->error($this->translator->trans('settings.system.backup.command.failed'));

            return Command::FAILURE;
        }
        if ($key !== null) {
            $io->success($this->translator->trans('settings.system.backup.command.success', ['%key%' => $key]));
        }

        return Command::SUCCESS;
    }
}
