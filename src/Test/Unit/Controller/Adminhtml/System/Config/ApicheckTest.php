<?php

declare(strict_types=1);

namespace Trinos\PostcodeNL\Test\Unit\Controller\Adminhtml\System\Config;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\App\RequestInterface;
use Magento\Framework\Controller\Result\Json;
use Magento\Framework\Controller\ResultFactory;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Trinos\PostcodeNL\Controller\Adminhtml\System\Config\Apicheck;
use Trinos\PostcodeNL\Model\Config;

class ApicheckTest extends TestCase
{
    private RequestInterface&Stub $request;
    private ResultFactory&Stub $resultFactory;
    private Context&Stub $context;
    private Config&Stub $config;

    protected function setUp(): void
    {
        $this->request = $this->createStub(RequestInterface::class);
        $this->resultFactory = $this->createStub(ResultFactory::class);

        $this->context = $this->createStub(Context::class);
        $this->context->method('getRequest')->willReturn($this->request);
        $this->context->method('getResultFactory')->willReturn($this->resultFactory);

        $this->config = $this->createStub(Config::class);
    }

    public function testControllerExtendsBackendActionAndDeclaresAdminResource(): void
    {
        $controller = new Apicheck($this->context, $this->config, $this->createStub(Client::class));

        self::assertInstanceOf(Action::class, $controller);
        self::assertInstanceOf(HttpGetActionInterface::class, $controller);
        self::assertSame('Trinos_PostcodeNL::config_trinos_postcode', Apicheck::ADMIN_RESOURCE);
    }

    public function testMissingCredentialsReturnErrorWithoutCallingApi(): void
    {
        $this->request->method('getParam')->willReturnMap([
            ['apikey', null, ''],
            ['apisecret', null, 'secret'],
        ]);

        $capturedData = null;
        $jsonResult = $this->createJsonResultCapture($capturedData);
        $this->resultFactory->method('create')->willReturn($jsonResult);

        $httpClient = $this->createMock(Client::class);
        $httpClient->expects(self::never())->method('request');

        $controller = new Apicheck($this->context, $this->config, $httpClient);
        $result = $controller->execute();

        self::assertSame($jsonResult, $result);
        self::assertIsArray($capturedData);
        self::assertFalse($capturedData['success']);
        self::assertSame('Please fill in the API key and secret', (string) $capturedData['message']);
    }

    public function testValidCredentialsWithAccessReturnSuccess(): void
    {
        $this->request->method('getParam')->willReturnMap([
            ['apikey', null, 'my-key'],
            ['apisecret', null, 'my-secret'],
        ]);

        $capturedData = null;
        $jsonResult = $this->createJsonResultCapture($capturedData);
        $this->resultFactory->method('create')->willReturn($jsonResult);

        $httpClient = $this->createMock(Client::class);
        $httpClient->expects(self::once())
            ->method('request')
            ->with(
                'GET',
                'https://api.postcode.eu/account/v1/info',
                [
                    'auth' => ['my-key', 'my-secret'],
                    'timeout' => 3.0,
                ]
            )
            ->willReturn(new Response(200, [], '{"hasAccess":true}'));

        $controller = new Apicheck($this->context, $this->config, $httpClient);
        $controller->execute();

        self::assertIsArray($capturedData);
        self::assertTrue($capturedData['success']);
        self::assertSame('The API key and secret are valid', (string) $capturedData['message']);
    }

    public function testMaskedSecretUsesSavedConfigSecret(): void
    {
        $this->request->method('getParam')->willReturnMap([
            ['apikey', null, 'my-key'],
            ['apisecret', null, '******'],
        ]);
        $this->config->method('getApiSecret')->willReturn('decrypted-saved-secret');

        $capturedData = null;
        $jsonResult = $this->createJsonResultCapture($capturedData);
        $this->resultFactory->method('create')->willReturn($jsonResult);

        $httpClient = $this->createMock(Client::class);
        $httpClient->expects(self::once())
            ->method('request')
            ->with(
                'GET',
                'https://api.postcode.eu/account/v1/info',
                [
                    'auth' => ['my-key', 'decrypted-saved-secret'],
                    'timeout' => 3.0,
                ]
            )
            ->willReturn(new Response(200, [], '{"hasAccess":true}'));

        $controller = new Apicheck($this->context, $this->config, $httpClient);
        $controller->execute();

        self::assertIsArray($capturedData);
        self::assertTrue($capturedData['success']);
    }

    public function testValidCredentialsWithoutAccessReturnFailure(): void
    {
        $this->request->method('getParam')->willReturnMap([
            ['apikey', null, 'my-key'],
            ['apisecret', null, 'my-secret'],
        ]);

        $capturedData = null;
        $jsonResult = $this->createJsonResultCapture($capturedData);
        $this->resultFactory->method('create')->willReturn($jsonResult);

        $httpClient = $this->createStub(Client::class);
        $httpClient->method('request')->willReturn(new Response(200, [], '{"hasAccess":false}'));

        $controller = new Apicheck($this->context, $this->config, $httpClient);
        $controller->execute();

        self::assertIsArray($capturedData);
        self::assertFalse($capturedData['success']);
        self::assertSame(
            'The API key and secret are valid but you do not have access to the API',
            (string) $capturedData['message']
        );
    }

    public function testUpstreamHttp401ExceptionIsCaughtCleanly(): void
    {
        $this->request->method('getParam')->willReturnMap([
            ['apikey', null, 'bad-key'],
            ['apisecret', null, 'bad-secret'],
        ]);

        $capturedData = null;
        $jsonResult = $this->createJsonResultCapture($capturedData);
        $this->resultFactory->method('create')->willReturn($jsonResult);

        $request = new Request('GET', 'https://api.postcode.eu/account/v1/info');
        $response = new Response(401, [], '{"exception":"Unauthorized secret details"}');

        $httpClient = $this->createStub(Client::class);
        $httpClient->method('request')->willThrowException(
            new ClientException('401 Unauthorized', $request, $response)
        );

        $controller = new Apicheck($this->context, $this->config, $httpClient);
        $controller->execute();

        self::assertIsArray($capturedData);
        self::assertFalse($capturedData['success']);
        self::assertSame(
            'Could not validate the API key and secret. Please check your credentials and try again.',
            (string) $capturedData['message']
        );
    }

    public function testUpstreamConnectionErrorIsCaughtCleanly(): void
    {
        $this->request->method('getParam')->willReturnMap([
            ['apikey', null, 'my-key'],
            ['apisecret', null, 'my-secret'],
        ]);

        $capturedData = null;
        $jsonResult = $this->createJsonResultCapture($capturedData);
        $this->resultFactory->method('create')->willReturn($jsonResult);

        $request = new Request('GET', 'https://api.postcode.eu/account/v1/info');

        $httpClient = $this->createStub(Client::class);
        $httpClient->method('request')->willThrowException(
            new ConnectException('cURL error 28: Operation timed out', $request)
        );

        $controller = new Apicheck($this->context, $this->config, $httpClient);
        $controller->execute();

        self::assertIsArray($capturedData);
        self::assertFalse($capturedData['success']);
        self::assertSame(
            'Could not validate the API key and secret. Please check your credentials and try again.',
            (string) $capturedData['message']
        );
    }

    public function testMalformedJsonResponseReturnsFailure(): void
    {
        $this->request->method('getParam')->willReturnMap([
            ['apikey', null, 'my-key'],
            ['apisecret', null, 'my-secret'],
        ]);

        $capturedData = null;
        $jsonResult = $this->createJsonResultCapture($capturedData);
        $this->resultFactory->method('create')->willReturn($jsonResult);

        $httpClient = $this->createStub(Client::class);
        $httpClient->method('request')->willReturn(new Response(200, [], '<html>error</html>'));

        $controller = new Apicheck($this->context, $this->config, $httpClient);
        $controller->execute();

        self::assertIsArray($capturedData);
        self::assertFalse($capturedData['success']);
        self::assertSame(
            'Could not validate the API key and secret. Please check your credentials and try again.',
            (string) $capturedData['message']
        );
    }

    private function createJsonResultCapture(?array &$capturedData): Json&Stub
    {
        $jsonResult = $this->createStub(Json::class);
        $jsonResult->method('setData')->willReturnCallback(
            static function (mixed $data) use (&$capturedData, $jsonResult): Json {
                $capturedData = is_array($data) ? $data : null;
                return $jsonResult;
            }
        );

        return $jsonResult;
    }
}
