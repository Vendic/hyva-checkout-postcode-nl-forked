<?php

declare(strict_types=1);

namespace Trinos\PostcodeNL\Test\Unit\Model;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Trinos\PostcodeNL\Model\Config;
use Trinos\PostcodeNL\Model\PostcodeManagement;

class PostcodeManagementTest extends TestCase
{
    private ScopeConfigInterface&Stub $scopeConfig;
    private Config&Stub $config;

    protected function setUp(): void
    {
        $this->scopeConfig = $this->createStub(ScopeConfigInterface::class);
        $this->scopeConfig->method('getValue')->willReturnMap([
            ['postcodenl_api/general/api_key', ScopeInterface::SCOPE_STORE, null, 'test-key'],
            ['postcodenl_api/general/api_secret', ScopeInterface::SCOPE_STORE, null, 'test-secret'],
        ]);

        $this->config = $this->createStub(Config::class);
    }

    #[DataProvider('validLookupProvider')]
    public function testValidInputsCallPostcodeEuApiWithNormalizedValues(
        string $postcode,
        string|int $housenumber,
        string $addition,
        string $expectedUrl
    ): void {
        $this->config->method('isEnabled')->willReturn(true);

        $expectedBody = '{"street":"Keizersgracht","city":"Amsterdam","postcode":"1015CJ","houseNumber":100}';
        $httpClient = $this->createMock(Client::class);
        $httpClient->expects(self::once())
            ->method('request')
            ->with(
                'GET',
                $expectedUrl,
                [
                    'auth' => ['test-key', 'test-secret'],
                    'timeout' => 3.0,
                ]
            )
            ->willReturn(new Response(200, [], $expectedBody));

        $subject = new PostcodeManagement($this->scopeConfig, $this->config, $httpClient);

        self::assertSame($expectedBody, $subject->getPostcodeInformation($postcode, $housenumber, $addition));
    }

    /**
     * @return array<string, array{string, string|int, string, string}>
     */
    public static function validLookupProvider(): array
    {
        return [
            'compact uppercase postcode' => [
                '7418ET',
                '10',
                '',
                'https://api.postcode.eu/nl/v1/addresses/postcode/7418ET/10/',
            ],
            'lowercase postcode with space and integer house number' => [
                ' 1015 cj ',
                100,
                ' A ',
                'https://api.postcode.eu/nl/v1/addresses/postcode/1015CJ/100/A',
            ],
            'addition with hyphen' => [
                '2011AB',
                '42',
                'A-1',
                'https://api.postcode.eu/nl/v1/addresses/postcode/2011AB/42/A-1',
            ],
            'addition with space' => [
                '3511LX',
                '5',
                '2 hoog',
                'https://api.postcode.eu/nl/v1/addresses/postcode/3511LX/5/2%20hoog',
            ],
        ];
    }

    public function testDisabledModuleReturnsEmptyJsonWithoutCallingApi(): void
    {
        $this->config->method('isEnabled')->willReturn(false);

        $httpClient = $this->createMock(Client::class);
        $httpClient->expects(self::never())->method('request');

        $subject = new PostcodeManagement($this->scopeConfig, $this->config, $httpClient);

        self::assertSame('{}', $subject->getPostcodeInformation('7418ET', '10'));
    }

    #[DataProvider('emptyInputProvider')]
    public function testEmptyInputsReturnEmptyJsonWithoutCallingApi(
        string $postcode,
        string|int $housenumber,
        string $addition
    ): void {
        $this->config->method('isEnabled')->willReturn(true);

        $httpClient = $this->createMock(Client::class);
        $httpClient->expects(self::never())->method('request');

        $subject = new PostcodeManagement($this->scopeConfig, $this->config, $httpClient);

        self::assertSame('{}', $subject->getPostcodeInformation($postcode, $housenumber, $addition));
    }

    /**
     * @return array<string, array{string, string|int, string}>
     */
    public static function emptyInputProvider(): array
    {
        return [
            'empty postcode' => ['', '10', ''],
            'whitespace postcode' => ['   ', '10', ''],
            'empty house number' => ['7418ET', '', ''],
            'whitespace house number' => ['7418ET', '   ', ''],
            'zero house number string' => ['7418ET', '0', ''],
            'zero house number int' => ['7418ET', 0, ''],
        ];
    }

    #[DataProvider('invalidPostcodeProvider')]
    public function testInvalidOrMaliciousPostcodesAreRejectedWithoutCallingApi(string $postcode): void
    {
        $this->config->method('isEnabled')->willReturn(true);

        $httpClient = $this->createMock(Client::class);
        $httpClient->expects(self::never())->method('request');

        $subject = new PostcodeManagement($this->scopeConfig, $this->config, $httpClient);
        $decoded = json_decode($subject->getPostcodeInformation($postcode, '10'), true);

        self::assertIsArray($decoded);
        self::assertSame('Postcode does not use format `1234AB`.', $decoded['exception'] ?? null);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidPostcodeProvider(): array
    {
        return [
            'dot segment' => ['..'],
            'relative path traversal' => ['../account/v1/info'],
            'postcode with slash traversal' => ['1234AB/../../account'],
            'encoded dot traversal' => ['%2e%2e'],
            'query string injection' => ['1234AB?foo=bar'],
            'fragment injection' => ['1234AB#frag'],
            'leading zero postcode' => ['0123AB'],
            'too short' => ['123AB'],
            'too long' => ['12345AB'],
            'embedded newline' => ["1234\nAB"],
            'backslash' => ['1234\\AB'],
        ];
    }

    #[DataProvider('invalidHouseNumberProvider')]
    public function testInvalidOrMaliciousHouseNumbersAreRejectedWithoutCallingApi(string $housenumber): void
    {
        $this->config->method('isEnabled')->willReturn(true);

        $httpClient = $this->createMock(Client::class);
        $httpClient->expects(self::never())->method('request');

        $subject = new PostcodeManagement($this->scopeConfig, $this->config, $httpClient);
        $decoded = json_decode($subject->getPostcodeInformation('7418ET', $housenumber), true);

        self::assertIsArray($decoded);
        self::assertSame('Housenumber must contain numbers only.', $decoded['exception'] ?? null);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidHouseNumberProvider(): array
    {
        return [
            'dot segment' => ['..'],
            'relative traversal' => ['../'],
            'slash in house number' => ['10/20'],
            'encoded traversal' => ['%2e%2e'],
            'query string' => ['10?x=1'],
            'fragment' => ['10#top'],
            'alphanumeric' => ['10A'],
            'negative number' => ['-10'],
            'excessive length' => ['12345678901'],
        ];
    }

    #[DataProvider('invalidAdditionProvider')]
    public function testInvalidOrMaliciousAdditionsAreRejectedWithoutCallingApi(string $addition): void
    {
        $this->config->method('isEnabled')->willReturn(true);

        $httpClient = $this->createMock(Client::class);
        $httpClient->expects(self::never())->method('request');

        $subject = new PostcodeManagement($this->scopeConfig, $this->config, $httpClient);
        $decoded = json_decode($subject->getPostcodeInformation('7418ET', '10', $addition), true);

        self::assertIsArray($decoded);
        self::assertSame('Combination does not exist.', $decoded['exception'] ?? null);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function invalidAdditionProvider(): array
    {
        return [
            'single dot' => ['.'],
            'double dot' => ['..'],
            'relative path traversal' => ['../account'],
            'forward slash' => ['A/B'],
            'backslash' => ['A\\B'],
            'percent encoded traversal' => ['%2e%2e'],
            'query string injection' => ['A?debug=1'],
            'fragment injection' => ['A#frag'],
            'embedded newline' => ["A\nB"],
            'excessive length' => [str_repeat('A', 21)],
        ];
    }

    public function testBadResponseExceptionReturnsTranslatedExceptionMessage(): void
    {
        $this->config->method('isEnabled')->willReturn(true);

        $request = new Request('GET', 'https://api.postcode.eu/nl/v1/addresses/postcode/7418ET/10/');
        $response = new Response(404, [], '{"exception":"Combination does not exist."}');

        $httpClient = $this->createStub(Client::class);
        $httpClient->method('request')->willThrowException(
            new BadResponseException('Not Found', $request, $response)
        );

        $subject = new PostcodeManagement($this->scopeConfig, $this->config, $httpClient);
        $decoded = json_decode($subject->getPostcodeInformation('7418ET', '10'), true);

        self::assertIsArray($decoded);
        self::assertSame('Combination does not exist.', $decoded['exception'] ?? null);
    }

    public function testConnectionErrorReturnsFriendlyExceptionMessage(): void
    {
        $this->config->method('isEnabled')->willReturn(true);

        $request = new Request('GET', 'https://api.postcode.eu/nl/v1/addresses/postcode/7418ET/10/');

        $httpClient = $this->createStub(Client::class);
        $httpClient->method('request')->willThrowException(
            new ConnectException('Connection timed out', $request)
        );

        $subject = new PostcodeManagement($this->scopeConfig, $this->config, $httpClient);
        $decoded = json_decode($subject->getPostcodeInformation('7418ET', '10'), true);

        self::assertIsArray($decoded);
        self::assertSame(
            'Could not connect to the postcode service. Please try again or enter your address manually.',
            $decoded['exception'] ?? null
        );
    }
}
