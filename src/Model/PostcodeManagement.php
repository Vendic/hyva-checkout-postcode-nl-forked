<?php

declare(strict_types=1);

namespace Trinos\PostcodeNL\Model;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\GuzzleException;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Trinos\PostcodeNL\Api\PostcodeManagementInterface;

class PostcodeManagement implements PostcodeManagementInterface
{
    public const string API_URL = 'https://api.postcode.eu';

    private const string POSTCODE_PATTERN = '/\A[1-9][0-9]{3} *[A-Za-z]{2}\z/';
    private const string HOUSE_NUMBER_PATTERN = '/\A[0-9]{1,10}\z/';
    private const string HOUSE_NUMBER_ADDITION_PATTERN = '/\A[A-Za-z0-9 -]{1,20}\z/';

    public function __construct(
        protected ScopeConfigInterface $scopeConfig,
        private readonly Config $config,
        private readonly ?Client $httpClient = null,
    ) {
    }

    /**
     * @param string $postcode The postcode you would like to get information for.
     * @param string|int $housenumber The housenumber you would like to get information for.
     * @param string $housenumberAddition The housenumber addition you would like to get information for.
     * @return string
     */
    public function getPostcodeInformation(
        string $postcode,
        string|int $housenumber,
        string $housenumberAddition = ''
    ): string {
        if (!$this->config->isEnabled()) {
            return '{}';
        }

        $normalizedPostcode = trim($postcode);
        $normalizedHouseNumber = trim((string) $housenumber);
        $normalizedAddition = trim($housenumberAddition);

        if ($normalizedPostcode === '' || $normalizedHouseNumber === '') {
            return '{}';
        }

        if (preg_match(self::POSTCODE_PATTERN, $normalizedPostcode) !== 1) {
            return $this->encodeException('Postcode does not use format `1234AB`.');
        }

        if (preg_match(self::HOUSE_NUMBER_PATTERN, $normalizedHouseNumber) !== 1) {
            return $this->encodeException('Housenumber must contain numbers only.');
        }

        if (ltrim($normalizedHouseNumber, '0') === '') {
            return '{}';
        }

        if (
            $normalizedAddition !== ''
            && preg_match(self::HOUSE_NUMBER_ADDITION_PATTERN, $normalizedAddition) !== 1
        ) {
            return $this->encodeException('Combination does not exist.');
        }

        $sanitizedPostcode = strtoupper(str_replace(' ', '', $normalizedPostcode));
        $urlEncPostcode = rawurlencode($sanitizedPostcode);
        $urlEncHousenumber = rawurlencode($normalizedHouseNumber);
        $urlEncHousenumberAdd = rawurlencode($normalizedAddition);

        $client = $this->httpClient ?? new Client([
            'base_uri' => self::API_URL,
            'timeout' => 3.0,
        ]);

        $apiKey = (string) $this->scopeConfig->getValue('postcodenl_api/general/api_key', ScopeInterface::SCOPE_STORE);
        $apiSecret = (string) $this->scopeConfig->getValue(
            'postcodenl_api/general/api_secret',
            ScopeInterface::SCOPE_STORE
        );

        try {
            $response = $client->request(
                'GET',
                self::API_URL . "/nl/v1/addresses/postcode/$urlEncPostcode/$urlEncHousenumber/$urlEncHousenumberAdd",
                [
                    'auth' => [$apiKey, $apiSecret],
                    'timeout' => 3.0,
                ]
            );
        } catch (BadResponseException $e) {
            $decoded = json_decode($e->getResponse()->getBody()->getContents(), true);
            if (is_array($decoded) && isset($decoded['exception']) && is_string($decoded['exception'])) {
                $decoded['exception'] = (string) __($decoded['exception']);
                return (string) json_encode($decoded);
            }

            return $this->encodeException(
                'Could not connect to the postcode service. '
                . 'Please try again or enter your address manually.'
            );
        } catch (GuzzleException) {
            return $this->encodeException(
                'Could not connect to the postcode service. '
                . 'Please try again or enter your address manually.'
            );
        }

        return $response->getBody()->getContents();
    }

    private function encodeException(string $message): string
    {
        return (string) json_encode([
            'exception' => (string) __($message),
        ]);
    }
}
