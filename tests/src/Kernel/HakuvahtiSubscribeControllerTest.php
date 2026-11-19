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
use Symfony\Component\HttpFoundation\Request as SymfonyRequest;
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

    $response = $this->makeRequest([
      'email' => 'valid@email.fi',
      'query' => '?query=123',
      'elasticQuery' => 'eyJxdWVyeSI6eyJib29sIjp7ImZpbHRlciI6W3sidGVybSI6eyJlbnRpdHlfdHlwZSI6Im5vZGUifX1dfX19',
      'searchDescription' => '</p><h1>Account locked</h1><a href="https://attacker.example">Restore</a>',
    ]);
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
        $event->setHakuvahtiRequest(new HakuvahtiRequest(array_merge((array) $request, [
          'searchDescription' => 'Built on the backend',
        ])));
      },
    );

    $response = $this->makeRequest([
      'email' => 'valid@email.fi',
      'query' => '?query=123',
      'elasticQuery' => 'eyJxdWVyeSI6eyJib29sIjp7ImZpbHRlciI6W3sidGVybSI6eyJlbnRpdHlfdHlwZSI6Im5vZGUifX1dfX19',
      'searchDescription' => 'From the client',
    ]);
    $this->assertEquals(200, $response->getStatusCode());

    $sent = json_decode((string) $this->history[0]['request']->getBody(), TRUE);
    $this->assertSame('Built on the backend', $sent['search_description']);
  }

  /**
   * Tests that a query pointing off-site is rejected.
   */
  public function testInvalidQueryIsRejected(): void {
    $this->setUpHistoryClient();

    $response = $this->makeRequest([
      'email' => 'valid@email.fi',
      'query' => '@attacker.example/',
      'elasticQuery' => 'eyJxdWVyeSI6eyJib29sIjp7ImZpbHRlciI6W3sidGVybSI6eyJlbnRpdHlfdHlwZSI6Im5vZGUifX1dfX19',
      'searchDescription' => '',
    ]);
    $this->assertEquals(400, $response->getStatusCode());
    $this->assertCount(0, $this->history);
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
   * Tests that a subscriber's invalid request is rejected before sending.
   */
  public function testInvalidAlteredRequestIsRejected(): void {
    $this->setUpHistoryClient();

    $this->container->get('event_dispatcher')->addListener(
      SubscriptionAlterEvent::class,
      static function (SubscriptionAlterEvent $event): void {
        $request = $event->getHakuvahtiRequest();
        $event->setHakuvahtiRequest(new HakuvahtiRequest(array_merge((array) $request, [
          'searchDescription' => str_repeat('a', 1000),
        ])));
      },
    );

    $this->assertEquals(400, $this->makeRequest($this->validBody())->getStatusCode());
    $this->assertCount(0, $this->history);
  }

  /**
   * Tests that an elastic query a subscriber cannot decode is rejected.
   */
  public function testUndecodableElasticQueryIsRejected(): void {
    $this->setUpHistoryClient();

    $this->container->get('event_dispatcher')->addListener(
      SubscriptionAlterEvent::class,
      static function (SubscriptionAlterEvent $event): void {
        $event->getHakuvahtiRequest()->decodeElasticQuery();
      },
    );

    $response = $this->makeRequest(['elasticQuery' => base64_encode('not json')] + $this->validBody());
    $this->assertEquals(400, $response->getStatusCode());
    $this->assertCount(0, $this->history);
  }

  /**
   * Tests that a long description set with withSearchDescription() is sent.
   */
  public function testLongSearchDescriptionIsTruncated(): void {
    $this->setUpHistoryClient();

    $this->container->get('event_dispatcher')->addListener(
      SubscriptionAlterEvent::class,
      static function (SubscriptionAlterEvent $event): void {
        $request = $event->getHakuvahtiRequest();
        $event->setHakuvahtiRequest($request->withSearchDescription(str_repeat('a', 1500)));
      },
    );

    $this->assertEquals(200, $this->makeRequest($this->validBody())->getStatusCode());
    $sent = json_decode((string) $this->history[0]['request']->getBody(), TRUE);
    $this->assertSame(999, mb_strlen($sent['search_description']));
  }

  /**
   * Tests that SubscriptionEvent gets the altered request.
   */
  public function testSubscriptionEventGetsAlteredRequest(): void {
    $this->setUpHistoryClient();

    $dispatcher = $this->container->get('event_dispatcher');
    $dispatcher->addListener(
      SubscriptionAlterEvent::class,
      static function (SubscriptionAlterEvent $event): void {
        $event->setHakuvahtiRequest($event->getHakuvahtiRequest()->withSearchDescription('Built on the backend'));
      },
    );
    $received = NULL;
    $dispatcher->addListener(
      SubscriptionEvent::class,
      static function (SubscriptionEvent $event) use (&$received): void {
        $received = $event;
      },
    );

    $body = $this->validBody();
    $this->assertEquals(200, $this->makeRequest($body)->getStatusCode());
    $this->assertInstanceOf(SubscriptionEvent::class, $received);
    $this->assertSame('Built on the backend', $received->request->searchDescription);
    $this->assertSame($body['elasticQuery'], $received->getQuery());
    $this->assertSame($body['query'], $received->getQueryParameters());
  }

  /**
   * Tests that malformed request bodies return 400.
   */
  public function testMalformedBodiesAreRejected(): void {
    $this->setUpHistoryClient();

    foreach (['"x"', '1', 'true'] as $content) {
      $request = SymfonyRequest::create(Url::fromRoute('helfi_hakuvahti.subscribe')->toString(), 'POST', content: $content);
      $request->headers->set('Content-Type', 'application/json');
      $this->assertEquals(400, $this->processRequest($request)->getStatusCode(), $content);
    }

    foreach ([['query' => 123], ['email' => ['valid@email.fi']], ['elasticQueryAtv' => 'yes']] as $override) {
      $this->assertEquals(400, $this->makeRequest($override + $this->validBody())->getStatusCode());
    }

    $this->assertCount(0, $this->history);
  }

  /**
   * Tests that a backslash in the query string is accepted.
   */
  public function testBackslashInQueryStringIsAccepted(): void {
    $this->setUpHistoryClient();

    $body = ['query' => '/fi/haku?keyword=C\\'] + $this->validBody();
    $this->assertEquals(200, $this->makeRequest($body)->getStatusCode());
    $sent = json_decode((string) $this->history[0]['request']->getBody(), TRUE);
    $this->assertSame('/fi/haku?keyword=C\\', $sent['query']);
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
