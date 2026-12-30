<?php

declare(strict_types=1);

namespace App\Settings\SystemSettings;

use Defuse\Crypto\Crypto;
use Defuse\Crypto\Exception\WrongKeyOrModifiedCiphertextException;
use Jbtronics\SettingsBundle\Metadata\ParameterMetadata;
use Jbtronics\SettingsBundle\ParameterTypes\ParameterTypeInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** The settings database is itself part of every uploaded archive. */
final readonly class BackupCredentialType implements ParameterTypeInterface
{
    public function __construct(
        #[Autowire('%kernel.secret%')]
        private string $appSecret,
    ) {
    }

    public function convertPHPToNormalized(#[\SensitiveParameter] mixed $value, ParameterMetadata $parameterMetadata): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Crypto::encryptWithPassword($value, $this->appSecret);
    }

    public function convertNormalizedToPHP(int|string|float|bool|array|null $value, ParameterMetadata $parameterMetadata): ?string
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return Crypto::decryptWithPassword($value, $this->appSecret);
        } catch (WrongKeyOrModifiedCiphertextException) {
            // After APP_SECRET rotation the admin must be able to open Settings and replace the keys.
            return null;
        }
    }
}
