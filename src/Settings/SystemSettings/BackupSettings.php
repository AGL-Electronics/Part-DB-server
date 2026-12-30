<?php

declare(strict_types=1);

namespace App\Settings\SystemSettings;

use App\Settings\SettingsIcon;
use Jbtronics\SettingsBundle\Settings\EmbeddedSettings;
use Jbtronics\SettingsBundle\Settings\Settings;
use Jbtronics\SettingsBundle\Settings\SettingsParameter;
use Jbtronics\SettingsBundle\Settings\SettingsTrait;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\Extension\Core\Type\UrlType;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\Translation\TranslatableMessage as TM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[Settings(label: new TM('settings.system.backup'), cacheable: false)]
#[SettingsIcon('fa-cloud-arrow-up')]
class BackupSettings
{
    use SettingsTrait;

    // APIKeyType deliberately renders the persisted key when editable. Never bind it here.
    private const WRITE_ONLY = [
        'required' => false,
        'always_empty' => true,
        'attr' => ['autocomplete' => 'new-password'],
        'getter' => [self::class, 'emptyCredential'],
        'setter' => [self::class, 'replaceCredential'],
    ];

    #[SettingsParameter(label: new TM('settings.system.backup.enabled'))]
    public bool $enabled = false;

    #[SettingsParameter(
        label: new TM('settings.system.backup.endpoint'),
        description: new TM('settings.system.backup.endpoint.help'),
        formType: UrlType::class,
        formOptions: ['required' => false, 'default_protocol' => 'https', 'empty_data' => ''],
    )]
    public string $endpoint = '';

    #[SettingsParameter(label: new TM('settings.system.backup.region'), formOptions: ['required' => false, 'empty_data' => ''])]
    public string $region = 'us-east-1';

    #[SettingsParameter(label: new TM('settings.system.backup.bucket'), formOptions: ['required' => false, 'empty_data' => ''])]
    public string $bucket = '';

    #[SettingsParameter(
        label: new TM('settings.system.backup.prefix'),
        description: new TM('settings.system.backup.prefix.help'),
        formOptions: ['required' => false, 'empty_data' => ''],
    )]
    public string $prefix = 'partdb';

    #[SettingsParameter(
        type: BackupCredentialType::class,
        label: new TM('settings.system.backup.accessKey'),
        formType: PasswordType::class,
        formOptions: self::WRITE_ONLY,
    )]
    public ?string $accessKey = null;

    #[SettingsParameter(
        type: BackupCredentialType::class,
        label: new TM('settings.system.backup.secretKey'),
        description: new TM('settings.system.backup.secretKey.help'),
        formType: PasswordType::class,
        formOptions: self::WRITE_ONLY,
    )]
    public ?string $secretKey = null;

    #[SettingsParameter(label: new TM('settings.system.backup.pathStyle'))]
    public bool $pathStyle = true;

    #[SettingsParameter(
        label: new TM('settings.system.backup.intervalHours'),
        description: new TM('settings.system.backup.intervalHours.help'),
        formOptions: ['attr' => ['min' => 0, 'max' => 168]],
    )]
    #[Assert\Range(min: 0, max: 168)]
    public int $intervalHours = 24;

    #[SettingsParameter(label: new TM('settings.system.backup.hourUtc'), formOptions: ['attr' => ['min' => 0, 'max' => 23]])]
    #[Assert\Range(min: 0, max: 23)]
    public int $hourUtc = 3;

    #[SettingsParameter(label: new TM('settings.system.backup.includeFiles'))]
    public bool $includeFiles = true;

    #[SettingsParameter(label: new TM('settings.system.backup.retentionDays'), formOptions: ['attr' => ['min' => 1, 'max' => 3650]])]
    #[Assert\Range(min: 1, max: 3650)]
    public int $retentionDays = 14;

    #[EmbeddedSettings(formOptions: ['disabled' => true])]
    public ?BackupStatusSettings $status = null;

    public static function emptyCredential(): ?string
    {
        return null;
    }

    public static function replaceCredential(self $settings, #[\SensitiveParameter] ?string $value, FormInterface $form): void
    {
        if ($value !== null && $value !== '') {
            $settings->{$form->getName()} = $value;
        }
    }

    #[Assert\Callback]
    public function validateDestination(ExecutionContextInterface $context): void
    {
        if (!$this->enabled) {
            return;
        }

        $url = parse_url($this->endpoint);
        $valid = [
            'endpoint' => filter_var($this->endpoint, FILTER_VALIDATE_URL) !== false
                && is_array($url) && in_array($url['scheme'] ?? '', ['http', 'https'], true)
                && !isset($url['user']) && !isset($url['pass']) && !isset($url['query']) && !isset($url['fragment'])
                && ($url['path'] ?? '/') === '/' && ($url['port'] ?? 1) > 0
                && ($this->pathStyle || !str_contains($url['host'] ?? '', ':')),
            'region' => preg_match('/\A[a-z0-9][a-z0-9-]{0,62}\z/', $this->region),
            'bucket' => preg_match('/\A[a-z0-9][a-z0-9.-]{1,61}[a-z0-9]\z/', $this->bucket)
                && !str_contains($this->bucket, '..') && !filter_var($this->bucket, FILTER_VALIDATE_IP),
            'prefix' => strlen($this->prefix) <= 800
                && preg_match('~\A[a-zA-Z0-9_-][a-zA-Z0-9_.-]*(?:/[a-zA-Z0-9_-][a-zA-Z0-9_.-]*)*/?\z~', $this->prefix),
            'accessKey' => preg_match('/\A[a-zA-Z0-9._-]{1,128}\z/', $this->accessKey ?? ''),
            'secretKey' => trim($this->secretKey ?? '') !== '' && !preg_match('/[\x00-\x1f\x7f]/', $this->secretKey ?? ''),
        ];
        foreach ($valid as $field => $ok) {
            if (!$ok) {
                $context->buildViolation('settings.system.backup.invalid')
                    ->setTranslationDomain('messages')->atPath($field)->setInvalidValue(null)->addViolation();
            }
        }
    }
}
