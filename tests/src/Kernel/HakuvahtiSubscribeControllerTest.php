<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_hakuvahti\Kernel;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Url;
use Drupal\helfi_hakuvahti\Event\SubscriptionAlterEvent;
use Drupal\helfi_hakuvahti\Event\SubscriptionEvent;
use Drupal\helfi_hakuvahti\Hakuvahti;
use Drupal\helfi_hakuvahti\HakuvahtiInterface;
use Drupal\helfi_hakuvahti\HakuvahtiRequest;
use Drupal\helfi_hakuvahti\HakuvahtiUnavailableException;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\helfi_api_base\Traits\ApiTestTrait;
use Drupal\Tests\helfi_api_base\Traits\EnvironmentResolverTrait;
use Drupal\Tests\user\Traits\UserCreationTrait;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Loader\Configurator\Traits\PropertyTrait;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

/**
 * Tests for hakuvahti subscribe controller.
 */
#[Group('helfi_hakuvahti')]
#[RunTestsInSeparateProcesses]
class HakuvahtiSubscribeControllerTest extends KernelTestBase {

  use ApiTestTrait;
  use UserCreationTrait;
  use EnvironmentResolverTrait;
  use PropertyTrait;

  /**
   * Outgoing request history.
   *
   * @var array<int, array<string, mixed>>
   */
  private array $history = [];

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'user',
    'system',
    'helfi_hakuvahti',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $client = $this->setupMockHttpClient([
      new RequestException('Test error', new Request('POST', 'test'), new Response(400)),
      new Response(200),
    ]);

    $this->container->set(ClientInterface::class, $client);

    // Populate site_id in default config using entity storage.
    $this->container->get(EntityTypeManagerInterface::class)
      ->getStorage('hakuvahti_config')
      ->create([
        'id' => 'default',
        'label' => 'Foobar',
        'site_id' => 'rekry',
      ])
      ->save();
  }

  /**
   * Tests handleConfirmFormSubmission.
   */
  public function testHandleConfirmFormSubmission(): void {
    // Subscribe without permissions.
    $response = $this->makeRequest([]);
    $this->assertEquals(403, $response->getStatusCode());

    $this->setUpCurrentUser(permissions: ['access content']);

    // Subscribe with bad request.
    $response = $this->makeRequest([]);
    $this->assertEquals(400, $response->getStatusCode());

    // Missing config.
    $response = $this->makeRequest([
      'email' => 'valid@email.fi',
      'query' => '?query=123&parameters=4567',
      'elasticQuery' => 'eyJxdWVyeSI6eyJib29sIjp7ImZpbHRlciI6W3sidGVybSI6eyJlbnRpdHlfdHlwZSI6Im5vZGUifX1dfX19',
      'searchDescription' => 'This, is the query filters string, separated, by comma',
    ]);
    $this->assertEquals(500, $response->getStatusCode());

    $this->config('helfi_hakuvahti.settings')
      ->set('base_url', 'https://example.com')
      ->save();

    // Subscribe with api error.
    $response = $this->makeRequest([
      'email' => 'valid@email.fi',
      'query' => '?query=123&parameters=4567',
      'elasticQuery' => 'eyJxdWVyeSI6eyJib29sIjp7ImZpbHRlciI6W3sidGVybSI6eyJlbnRpdHlfdHlwZSI6Im5vZGUifX1dfX19',
      'searchDescription' => 'This, is the query filters string, separated, by comma',
    ]);
    $this->assertEquals(500, $response->getStatusCode());

    // Success.
    $response = $this->makeRequest([
      'email' => 'valid@email.fi',
      'query' => '?query=123&parameters=4567',
      'elasticQuery' => 'eyJxdWVyeSI6eyJib29sIjp7ImZpbHRlciI6W3sidGVybSI6eyJlbnRpdHlfdHlwZSI6Im5vZGUifX1dfX19',
      'searchDescription' => 'This, is the query filters string, separated, by comma',
    ]);
    $this->assertEquals(200, $response->getStatusCode());
  }

  /**
   * Tests flood protection on subscribe endpoint.
   */
  public function testFloodProtection(): void {
    $this->config('helfi_hakuvahti.settings')
      ->set('base_url', 'https://example.com')
      ->save();

    // Set up enough mock responses for 10 successful requests.
    $responses = [];
    for ($i = 0; $i < 10; $i++) {
      $responses[] = new Response(200);
    }

    $client = $this->createMockHttpClient($responses);
    $this->container->set(HakuvahtiInterface::class, new Hakuvahti($client, $this->container->get(ConfigFactoryInterface::class)));

    $this->setUpCurrentUser(permissions: ['access content']);

    $body = [
      'email' => 'valid@email.fi',
      'query' => '?query=123&parameters=4567',
      'elasticQuery' => 'eyJxdWVyeSI6eyJib29sIjp7ImZpbHRlciI6W3sidGVybSI6eyJlbnRpdHlfdHlwZSI6Im5vZGUifX1dfX19',
      'searchDescription' => 'This, is the query filters string, separated, by comma',
    ];

    for ($i = 0; $i < 10; $i++) {
      $response = $this->makeRequest($body);
      $this->assertEquals(200, $response->getStatusCode());
    }

    // 11th request should be rate limited.
    $response = $this->makeRequest($body);
    $this->assertEquals(429, $response->getStatusCode());
  }

  /**
   * Tests that a client-supplied search description is never sent.
   */
  public function testClientSearchDescriptionIsIgnored(): void {
    $this->setUpHistoryClient();

    $response = $this->makeRequest(['searchDescription' => '</p><h1>Account locked</h1><a href="https://attacker.example">Restore</a>'] + $this->validBody());
    $this->assertEquals(200, $response->getStatusCode());

    $this->assertCount(1, $this->history);
    $sent = json_decode((string) $this->history[0]['request']->getBody(), TRUE);
    $this->assertSame('', $sent['search_description']);
  }

  /**
   * Tests that a site can set the search description on the backend.
   */
  public function testAlterEventSetsSearchDescription(): void {
    $this->setUpHistoryClient();

    $this->container->get('event_dispatcher')->addListener(
      SubscriptionAlterEvent::class,
      static function (SubscriptionAlterEvent $event): void {
        $request = $event->getHakuvahtiRequest();
        $event->setHakuvahtiRequest(new HakuvahtiRequest((array) $request, 'Built on the backend'));
      },
    );

    $response = $this->makeRequest($this->validBody());
    $this->assertEquals(200, $response->getStatusCode());

    $sent = json_decode((string) $this->history[0]['request']->getBody(), TRUE);
    $this->assertSame('Built on the backend', $sent['search_description']);
  }

  /**
   * Tests that subscribers get the config id the client used.
   */
  public function testAlterEventHasConfigId(): void {
    $this->setUpHistoryClient([new Response(200), new Response(200)]);
    $this->container->get(EntityTypeManagerInterface::class)
      ->getStorage('hakuvahti_config')
      ->create(['id' => 'news_archive', 'label' => 'News', 'site_id' => 'etusivu'])
      ->save();

    $seen = [];
    $this->container->get('event_dispatcher')->addListener(
      SubscriptionAlterEvent::class,
      static function (SubscriptionAlterEvent $event) use (&$seen): void {
        $seen[] = [$event->getConfigId(), $event->getHakuvahtiRequest()->siteId];
      },
    );

    $this->assertEquals(200, $this->makeRequest($this->validBody(), 'news_archive')->getStatusCode());
    $this->assertEquals(200, $this->makeRequest($this->validBody())->getStatusCode());
    $this->assertSame([['news_archive', 'etusivu'], ['default', 'rekry']], $seen);
  }

  /**
   * Tests that a down service is told apart from other failures.
   */
  public function testServiceUnavailable(): void {
    $this->setUpHistoryClient([
      new Response(502, body: '{"error":"Search service unavailable. Subscription not added."}'),
      new Response(504),
    ]);

    $subscribed = FALSE;
    $this->container->get('event_dispatcher')->addListener(
      SubscriptionEvent::class,
      static function () use (&$subscribed): void {
        $subscribed = TRUE;
      },
    );

    $response = $this->makeRequest($this->validBody());
    $this->assertEquals(503, $response->getStatusCode());

    $response = $this->makeRequest($this->validBody());
    $this->assertEquals(503, $response->getStatusCode());

    $this->assertFalse($subscribed);
  }

  /**
   * Tests that alter event subscribers can stop the subscription.
   */
  public function testAlterEventFailures(): void {
    $this->setUpHistoryClient();

    $exceptions = [
      new HakuvahtiUnavailableException('Search is down.'),
      new \InvalidArgumentException('Invalid filters.'),
    ];
    $this->container->get('event_dispatcher')->addListener(
      SubscriptionAlterEvent::class,
      static function () use (&$exceptions): void {
        throw array_shift($exceptions);
      },
    );

    $this->assertEquals(503, $this->makeRequest($this->validBody())->getStatusCode());
    $this->assertEquals(400, $this->makeRequest($this->validBody())->getStatusCode());
    $this->assertCount(0, $this->history);
  }

  /**
   * Gets a valid request body.
   *
   * @return array<string, string>
   *   The request body.
   */
  private function validBody(): array {
    return [
      'email' => 'valid@email.fi',
      'query' => '?query=123',
      'elasticQuery' => 'eyJxdWVyeSI6eyJib29sIjp7ImZpbHRlciI6W3sidGVybSI6eyJlbnRpdHlfdHlwZSI6Im5vZGUifX1dfX19',
      'searchDescription' => 'From the client',
    ];
  }

  /**
   * Sets up a hakuvahti client that records requests in $this->history.
   *
   * @param \Psr\Http\Message\ResponseInterface[] $responses
   *   The responses.
   */
  private function setUpHistoryClient(array $responses = [new Response(200)]): void {
    $this->config('helfi_hakuvahti.settings')
      ->set('base_url', 'https://example.com')
      ->save();

    $this->history = [];
    $client = $this->createMockHistoryMiddlewareHttpClient($this->history, $responses);
    $this->container->set(HakuvahtiInterface::class, new Hakuvahti($client, $this->container->get(ConfigFactoryInterface::class)));
    $this->setUpCurrentUser(permissions: ['access content']);
  }

  /**
   * Process a request.
   *
   * @phpstan-param array<string, mixed> $body
   */
  private function makeRequest(array $body = [], ?string $configId = NULL): SymfonyResponse {
    $url = Url::fromRoute('helfi_hakuvahti.subscribe', options: $configId ? ['query' => ['config' => $configId]] : []);
    $request = $this->getMockedRequest($url->toString(), 'POST', document: $body);
    return $this->processRequest($request);
  }

}
