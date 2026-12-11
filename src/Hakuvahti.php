<?php

declare(strict_types=1);

namespace Drupal\helfi_hakuvahti;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Config\ConfigFactoryInterface;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\BadResponseException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\RequestOptions;
use Psr\Http\Message\ResponseInterface;

/**
 * Hakuvahti API client.
 */
final readonly class Hakuvahti implements HakuvahtiInterface {

  /**
   * Response statuses that mean a service is down.
   */
  private const array UNAVAILABLE_STATUSES = [502, 503, 504];

  public function __construct(
    private ClientInterface $client,
    private ConfigFactoryInterface $configFactory,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function subscribe(HakuvahtiRequest $request): void {
    $this->makeRequest('POST', "/subscription", [
      RequestOptions::JSON => $request->getServiceRequestData(),
      // Hakuvahti checks the query against the search service (4 s timeout)
      // and stores the subscription before it answers. Giving up earlier would
      // report a failure for a subscription that was still created.
      RequestOptions::TIMEOUT => 10,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function confirm(string $subscriptionHash, string $subscriptionId): void {
    try {
      $this->makeRequest('POST', "/subscription/confirm/{$subscriptionId}/{$subscriptionHash}");
    }
    catch (HakuvahtiException $e) {
      $previous = $e->getPrevious();

      // Rewrite the exception type if the subscription is already confirmed.
      if ($previous instanceof BadResponseException) {
        if ($previous->getResponse()->getStatusCode() === 409) {
          throw new HakuvahtiAlreadyConfirmedException("Hakuvahti already confirmed", $e->getCode(), previous: $e);
        }
      }

      throw $e;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function renew(string $subscriptionHash, string $subscriptionId): void {
    $this->makeRequest('POST', "/subscription/renew/{$subscriptionId}/{$subscriptionHash}");
  }

  /**
   * {@inheritdoc}
   */
  public function unsubscribe(string $subscriptionHash, string $subscriptionId): void {
    $this->makeRequest('DELETE', "/subscription/delete/{$subscriptionId}/{$subscriptionHash}");
  }

  /**
   * {@inheritdoc}
   */
  public function confirmSms(string $subscriptionId, string $code): void {
    try {
      $this->makeRequest('POST', "/subscription/sms/confirm/$subscriptionId", [
        RequestOptions::JSON => [
          'code' => $code,
        ],
      ]);
    }
    catch (HakuvahtiException $e) {
      $previous = $e->getPrevious();

      // Rewrite the exception type if the subscription is already confirmed.
      if ($previous instanceof BadResponseException) {
        if ($previous->getResponse()->getStatusCode() === 409) {
          throw new HakuvahtiAlreadyConfirmedException("Hakuvahti already confirmed", $e->getCode(), previous: $e);
        }
      }

      throw $e;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function renewSms(string $subscriptionId): void {
    $this->makeRequest('POST', "/subscription/sms/renew/$subscriptionId");
  }

  /**
   * {@inheritdoc}
   */
  public function deleteSms(string $subscriptionId): void {
    $this->makeRequest('DELETE', "/subscription/sms/delete/$subscriptionId");
  }

  /**
   * {@inheritdoc}
   */
  public function broadcast(BroadcastRequest $request, #[\SensitiveParameter] string $accessToken): void {
    $this->makeRequest('POST', '/broadcast', [
      RequestOptions::JSON => $request->getServiceRequestData(),
      // The api key says the request comes from this site, the access token
      // says which user is behind it.
      RequestOptions::HEADERS => ['X-Access-Token' => $accessToken],
      // Broadcasts get a longer timeout than the other requests.
      RequestOptions::TIMEOUT => 10,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function stats(string $siteId, string $interval = 'month', ?\DateTimeImmutable $from = NULL, ?\DateTimeImmutable $to = NULL): array {
    $response = $this->makeRequest('GET', "/stats/$siteId", [
      // An empty date is not the same as an omitted one: hakuvahti only applies
      // its own default range for a parameter that is not sent at all.
      RequestOptions::QUERY => array_filter([
        'interval' => $interval,
        'from' => $from?->format('Y-m-d'),
        'to' => $to?->format('Y-m-d'),
      ]),
      RequestOptions::TIMEOUT => 10,
    ]);

    try {
      $data = json_decode((string) $response->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $exception) {
      throw new HakuvahtiException('Hakuvahti returned an unreadable statistics response.', previous: $exception);
    }

    if (!is_array($data)) {
      throw new HakuvahtiException('Hakuvahti returned an unexpected statistics response.');
    }

    return $data;
  }

  /**
   * Make hakuvahti request.
   *
   * @param string $method
   *   HTTP method.
   * @param string $url
   *   Endpoint path.
   * @param array<string, mixed> $options
   *   Guzzle options.
   *
   * @return \Psr\Http\Message\ResponseInterface
   *   The response. Only the endpoints that read something use it.
   *
   * @throws \Drupal\helfi_hakuvahti\HakuvahtiException
   */
  private function makeRequest(string $method, string $url, array $options = []): ResponseInterface {
    $settings = $this->configFactory->get('helfi_hakuvahti.settings');
    if (!$baseUrl = $settings->get('base_url')) {
      throw new HakuvahtiException('Hakuvahti base url is not configured.');
    }

    $apiKey = $settings->get('api_key');

    try {
      return $this->client->request($method, "$baseUrl$url", NestedArray::mergeDeep([
        RequestOptions::HEADERS => [
          'Authorization' => "api-key $apiKey",
        ],
        RequestOptions::TIMEOUT => 5,
      ], $options));
    }
    catch (GuzzleException $exception) {
      $class = self::isUnavailable($exception) ? HakuvahtiUnavailableException::class : HakuvahtiException::class;

      throw new $class(
        sprintf('Hakuvahti %s %s request failed: %s', $method, $url, $exception->getMessage()),
        $exception->getCode(),
        previous: $exception,
      );
    }
  }

  /**
   * Checks whether the request failed because a service is down.
   *
   * Hakuvahti answers 502 when its search service is down. 503 and 504 come
   * from the platform in front of hakuvahti. A request without any response
   * means hakuvahti could not be reached, timed out or dropped the connection.
   */
  private static function isUnavailable(GuzzleException $exception): bool {
    if ($exception instanceof ConnectException) {
      return TRUE;
    }

    if (!$exception instanceof RequestException) {
      return FALSE;
    }

    $response = $exception->getResponse();

    return !$response || in_array($response->getStatusCode(), self::UNAVAILABLE_STATUSES, TRUE);
  }

}
