<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_hakuvahti\Unit;

use Drupal\helfi_hakuvahti\Hakuvahti;
use Drupal\helfi_hakuvahti\HakuvahtiException;
use Drupal\helfi_hakuvahti\HakuvahtiRequest;
use Drupal\helfi_hakuvahti\HakuvahtiUnavailableException;
use Drupal\Tests\helfi_api_base\Traits\ApiTestTrait;
use Drupal\Tests\UnitTestCase;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the hakuvahti client.
 */
#[Group('helfi_hakuvahti')]
#[CoversClass(Hakuvahti::class)]
class HakuvahtiTest extends UnitTestCase {

  use ApiTestTrait;

  /**
   * Outgoing request history.
   *
   * @var array<int, array<string, mixed>>
   */
  private array $history = [];

  /**
   * Tests that a down service throws the unavailable exception.
   */
  #[DataProvider('unavailableProvider')]
  public function testUnavailable(Response|GuzzleException $result, int $code): void {
    try {
      $this->createClient([$result])->subscribe($this->createRequest());
      $this->fail('No exception thrown.');
    }
    catch (HakuvahtiUnavailableException $e) {
      $this->assertSame($code, $e->getCode());
      $this->assertNotNull($e->getPrevious());
    }
  }

  /**
   * Data provider for testUnavailable().
   *
   * @return array<string, array{\GuzzleHttp\Psr7\Response|\GuzzleHttp\Exception\GuzzleException, int}>
   *   The results and the expected exception code.
   */
  public static function unavailableProvider(): array {
    $request = new Request('POST', 'https://example.com/subscription');

    return [
      'search service down' => [new Response(502), 502],
      'service unavailable' => [new Response(503), 503],
      'gateway timeout' => [new Response(504), 504],
      'connection failed' => [new ConnectException('Connection refused', $request), 0],
      'connection reset' => [new RequestException('Connection reset by peer', $request), 0],
    ];
  }

  /**
   * Tests that other failures throw the generic exception.
   */
  #[DataProvider('failureProvider')]
  public function testFailure(int $status): void {
    try {
      $this->createClient([new Response($status)])->subscribe($this->createRequest());
      $this->fail('No exception thrown.');
    }
    catch (HakuvahtiException $e) {
      $this->assertNotInstanceOf(HakuvahtiUnavailableException::class, $e);
      $this->assertSame($status, $e->getCode());
    }
  }

  /**
   * Data provider for testFailure().
   *
   * @return array<string, array{int}>
   *   The response statuses.
   */
  public static function failureProvider(): array {
    return [
      'invalid request' => [400],
      'wrong api key' => [403],
      'not found' => [404],
      'server error' => [500],
    ];
  }

  /**
   * Tests that a missing base url is not reported as a down service.
   */
  public function testMissingBaseUrl(): void {
    $client = new Hakuvahti(
      new Client(['handler' => HandlerStack::create(new MockHandler([]))]),
      $this->getConfigFactoryStub(['helfi_hakuvahti.settings' => ['base_url' => '']]),
    );

    try {
      $client->subscribe($this->createRequest());
      $this->fail('No exception thrown.');
    }
    catch (HakuvahtiException $e) {
      $this->assertNotInstanceOf(HakuvahtiUnavailableException::class, $e);
    }
  }

  /**
   * Tests that the subscription waits longer than the search service check.
   */
  public function testSubscribeTimeout(): void {
    $this->createClient([new Response(200)])->subscribe($this->createRequest());

    $this->assertCount(1, $this->history);
    $this->assertSame(10, $this->history[0]['options']['timeout']);
  }

  /**
   * Creates a client with mocked responses.
   *
   * Sent requests are recorded in $this->history.
   *
   * @param \Psr\Http\Message\ResponseInterface[]|\GuzzleHttp\Exception\GuzzleException[] $results
   *   The responses or exceptions.
   */
  private function createClient(array $results): Hakuvahti {
    $this->history = [];

    return new Hakuvahti(
      $this->createMockHistoryMiddlewareHttpClient($this->history, $results),
      $this->getConfigFactoryStub([
        'helfi_hakuvahti.settings' => [
          'base_url' => 'https://example.com',
          'api_key' => '123',
        ],
      ]),
    );
  }

  /**
   * Creates a subscription request.
   */
  private function createRequest(): HakuvahtiRequest {
    return new HakuvahtiRequest([
      'lang' => 'fi',
      'siteId' => 'kymp',
      'query' => '?query=123',
      'elasticQuery' => 'eyJxdWVyeSI6eyJtYXRjaF9hbGwiOnt9fX0=',
      'email' => 'valid@email.fi',
    ], '');
  }

}
