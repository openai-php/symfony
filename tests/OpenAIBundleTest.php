<?php

declare(strict_types=1);

namespace OpenAI\Symfony\Tests;

use OpenAI\Client;
use OpenAI\Contracts\ClientContract;
use OpenAI\Factory;
use OpenAI\Symfony\OpenAIBundle;
use PHPUnit\Framework\Attributes\DoesNotPerformAssertions;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\ErrorHandler\ErrorHandler;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\Kernel;

use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

final class OpenAIBundleTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        ErrorHandler::register(null, false);
    }

    #[DoesNotPerformAssertions]
    public function test_defaults(): void
    {
        $kernel = new class('test', true) extends Kernel
        {
            use MicroKernelTrait;

            public function registerBundles(): iterable
            {
                yield new FrameworkBundle;
                yield new OpenAIBundle;
            }

            protected function configureContainer(ContainerConfigurator $container): void
            {
                $container->extension('framework', [
                    'secret' => 'S0ME_SECRET',
                    'http_method_override' => false,
                    'handle_all_throwables' => true,
                    'php_errors' => ['log' => true],
                ]);
            }
        };

        $kernel->boot();
    }

    public function test_service(): void
    {
        $kernel = new class('test', true) extends Kernel
        {
            use MicroKernelTrait;

            public function registerBundles(): iterable
            {
                yield new FrameworkBundle;
                yield new OpenAIBundle;
            }

            protected function configureContainer(ContainerConfigurator $container): void
            {
                $container->extension('framework', [
                    'secret' => 'S0ME_SECRET',
                    'http_method_override' => false,
                    'handle_all_throwables' => true,
                    'php_errors' => ['log' => true],
                ]);

                $container->extension('openai', [
                    'api_key' => 'pk-123456789',
                    'organization' => 'org-123456789',
                ]);

                $container->services()
                    ->set('http_client', MockHttpClient::class)
                    ->public()

                    ->set('tested_services', \ArrayObject::class)
                    ->args([[
                        'openai' => service('openai'),
                        Client::class => service(Client::class),
                        ClientContract::class => service(ClientContract::class),
                    ]])
                    ->public();
            }
        };

        // Using a mock to test the service configuration
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options = []): MockResponse {
            self::assertSame('DELETE', $method);
            self::assertSame('https://api.openai.com/v1/files/file.txt', $url);
            self::assertIsArray($options['headers']);
            self::assertContains('Authorization: Bearer pk-123456789', $options['headers']);

            return new MockResponse('{"id":"file.txt","object":"file","deleted":true}', [
                'http_code' => 200,
                'response_headers' => [
                    'content-type' => 'application/json',
                    'x-request-id' => '0123456789abcdef0123456789abcdef',
                ],
            ]);
        });

        $kernel->boot();
        $container = $kernel->getContainer();
        $container->set('http_client', $httpClient);

        $testedServices = $container->get('tested_services');
        assert($testedServices instanceof \ArrayObject);
        $openai = $testedServices['openai'];
        self::assertInstanceOf(Client::class, $openai);
        self::assertSame($openai, $testedServices[Client::class]);
        self::assertSame($openai, $testedServices[ClientContract::class]);

        $response = $openai->files()->delete('file.txt');
        self::assertSame('file.txt', $response->id);
    }

    public function test_optional_configuration(): void
    {
        $calls = $this->factoryCalls([
            'project' => 'proj-123456789',
            'base_uri' => 'example.com/v1',
        ]);

        self::assertContains(['withProject', ['proj-123456789']], $calls);
        self::assertContains(['withBaseUri', ['example.com/v1']], $calls);
    }

    public function test_optional_configuration_is_left_out_by_default(): void
    {
        $methods = array_column($this->factoryCalls([]), 0);

        self::assertContains('withApiKey', $methods);
        self::assertNotContains('withProject', $methods);
        self::assertNotContains('withBaseUri', $methods);
    }

    /**
     * @param  array<string, string>  $config
     * @return array<array-key, mixed>
     */
    private function factoryCalls(array $config): array
    {
        $container = new ContainerBuilder(new ParameterBag([
            'kernel.environment' => 'test',
            'kernel.build_dir' => sys_get_temp_dir(),
        ]));

        $extension = (new OpenAIBundle)->getContainerExtension();
        self::assertNotNull($extension);
        $extension->load([$config], $container);

        return $container->getDefinition(Factory::class)->getMethodCalls();
    }
}
