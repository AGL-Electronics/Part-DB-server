<?php

declare(strict_types=1);

namespace App\Settings\SystemSettings;

use Jbtronics\SettingsBundle\Settings\Settings;
use Jbtronics\SettingsBundle\Settings\SettingsParameter;
use Jbtronics\SettingsBundle\Settings\SettingsTrait;
use Symfony\Component\Form\Extension\Core\Type\ChoiceType;
use Symfony\Component\Form\Extension\Core\Type\HiddenType;
use Symfony\Component\Translation\TranslatableMessage as TM;

/** Save only this record after a long upload, never a stale copy of the administrator's settings. */
#[Settings(label: new TM('settings.system.backup.status'), cacheable: false)]
class BackupStatusSettings
{
    use SettingsTrait;

    public const DUMP_FAILED = 'dump';
    public const UPLOAD_FAILED = 'upload';
    public const RETENTION_FAILED = 'retention';

    #[SettingsParameter(formType: HiddenType::class, formOptions: ['mapped' => false])]
    public string $owner = '';

    #[SettingsParameter(label: new TM('settings.system.backup.lastSuccessAt'), formOptions: ['required' => false])]
    public string $lastSuccessAt = '';

    #[SettingsParameter(label: new TM('settings.system.backup.lastObject'), formOptions: ['required' => false])]
    public string $lastObject = '';

    #[SettingsParameter(label: new TM('settings.system.backup.lastManifest'), formOptions: ['required' => false])]
    public string $lastManifest = '';

    #[SettingsParameter(
        label: new TM('settings.system.backup.lastError'),
        formType: ChoiceType::class,
        formOptions: ['required' => false, 'choices' => [
            'settings.system.backup.error.dump' => self::DUMP_FAILED,
            'settings.system.backup.error.upload' => self::UPLOAD_FAILED,
            'settings.system.backup.error.retention' => self::RETENTION_FAILED,
        ]],
    )]
    public ?string $lastError = null;
}
