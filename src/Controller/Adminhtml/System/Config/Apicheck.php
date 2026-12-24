<?php

declare(strict_types=1);

namespace Trinos\PostcodeNL\Controller\Adminhtml\System\Config;

use GuzzleHttp\Client;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use Magento\Framework\Controller\ResultInterface;
use Trinos\PostcodeNL\Model\Config;

class Apicheck extends Action implements HttpGetActionInterface
{
    public const string ADMIN_RESOURCE = 'Trinos_PostcodeNL::config_trinos_postcode';

    private const string API_URL = 'https://api.postcode.eu';

    public function __construct(
        Context $context,
        private readonly Config $config,
        private readonly ?Client $httpClient = null,
    ) {
        parent::__construct($context);
    }

    /**
     * Execute action based on request and return result
     *
     * @return ResultInterface
     */
    public function execute(): ResultInterface
    {
        $apiKey = trim((string) $this->getRequest()->getParam('apikey'));
        $apiSecret = trim((string) $this->getRequest()->getParam('apisecret'));
        // The secret field shows asterisks for a saved secret: check the saved one then.
        if (preg_match('/^\*+$/', $apiSecret) === 1) {
            $apiSecret = $this->config->getApiSecret();
        }

        /** @var Json $result */
        $result = $this->resultFactory->create(ResultFactory::TYPE_JSON);

        if ($apiKey === '' || $apiSecret === '') {
            return $result->setData([
                'success' => false,
                'message' => __('Please fill in the API key and secret'),
            ]);
        }

        try {
            $accountInfo = json_decode($this->getAccountInfo($apiKey, $apiSecret), true);
        } catch (\Throwable) {
            return $this->createValidationErrorResponse($result);
        }

        if (!is_array($accountInfo) || !array_key_exists('hasAccess', $accountInfo)) {
            return $this->createValidationErrorResponse($result);
        }

        if (!$accountInfo['hasAccess']) {
            return $result->setData([
                'success' => false,
                'message' => __('The API key and secret are valid but you do not have access to the API'),
            ]);
        }

        return $result->setData([
            'success' => true,
            'message' => __('The API key and secret are valid'),
        ]);
    }

    private function createValidationErrorResponse(Json $result): Json
    {
        return $result->setData([
            'success' => false,
            'message' => __(
                'Could not validate the API key and secret. '
                . 'Please check your credentials and try again.'
            ),
        ]);
    }

    private function getAccountInfo(string $apiKey, string $apiSecret): string
    {
        $client = $this->httpClient ?? new Client([
            'base_uri' => self::API_URL,
            'timeout' => 3.0,
        ]);

        $response = $client->request('GET', self::API_URL . '/account/v1/info', [
            'auth' => [$apiKey, $apiSecret],
            'timeout' => 3.0,
        ]);

        return $response->getBody()->getContents();
    }
}
