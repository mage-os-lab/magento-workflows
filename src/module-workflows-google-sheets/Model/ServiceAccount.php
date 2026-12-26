<?php
/**
 * Copyright (c) Mage-OS. Licensed under OSL-3.0.
 * See LICENSE.txt for license details.
 */
declare(strict_types=1);

namespace MageOS\WorkflowsGoogleSheets\Model;

use Magento\Framework\Exception\LocalizedException;

/**
 * The key file of a Google service account
 */
class ServiceAccount
{
    private function __construct(
        public readonly string $email,
        private readonly \OpenSSLAsymmetricKey $privateKey,
        private readonly string $keyId
    ) {
    }

    /**
     * @throws LocalizedException
     */
    public static function fromJson(string $json): self
    {
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new LocalizedException(
                __('This is not a key file. Choose the JSON file that Google downloaded when you created the key.')
            );
        }
        $email = $data['client_email'] ?? null;
        $privateKey = $data['private_key'] ?? null;
        if (($data['type'] ?? '') !== 'service_account' || !is_string($email) || !is_string($privateKey)) {
            throw new LocalizedException(
                __('This file is for something else. Create the key inside a service account, under "Keys".')
            );
        }
        // OpenSSL also takes the path of a file on this server
        $key = str_starts_with(ltrim($privateKey), '-----BEGIN') ? openssl_pkey_get_private($privateKey) : false;
        if ($key === false) {
            throw new LocalizedException(__('The key in this file is damaged. Create a new one.'));
        }
        return new self($email, $key, (string) ($data['private_key_id'] ?? ''));
    }

    /**
     * A signed request for access, see https://developers.google.com/identity/protocols/oauth2/service-account
     *
     * @throws LocalizedException
     */
    public function sign(string $scope, string $audience, int $time): string
    {
        $header = ['alg' => 'RS256', 'typ' => 'JWT', 'kid' => $this->keyId];
        $claims = [
            'iss' => $this->email,
            'scope' => $scope,
            'aud' => $audience,
            'exp' => $time + 3600,
            'iat' => $time,
        ];
        $text = self::encode((string) json_encode($header, JSON_UNESCAPED_SLASHES))
            . '.' . self::encode((string) json_encode($claims, JSON_UNESCAPED_SLASHES));
        if (!openssl_sign($text, $signature, $this->privateKey, OPENSSL_ALGO_SHA256)) {
            throw new LocalizedException(__('The key in this file is damaged. Create a new one.'));
        }
        return $text . '.' . self::encode($signature);
    }

    private static function encode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
