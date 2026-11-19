<?php

declare(strict_types=1);

namespace Drupal\helfi_hakuvahti\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\helfi_hakuvahti\Event\SubscriptionAlterEvent;
use Drupal\helfi_hakuvahti\Event\SubscriptionEvent;
use Drupal\helfi_hakuvahti\HakuvahtiException;
use Drupal\helfi_hakuvahti\HakuvahtiInterface;
use Drupal\helfi_hakuvahti\HakuvahtiRequest;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Creates new subscription.
 */
final class HakuvahtiSubscribeController extends ControllerBase {

  private const string FLOOD_EVENT = 'helfi_hakuvahti.subscribe';
  private const int FLOOD_THRESHOLD = 10;
  private const int FLOOD_WINDOW = 3600;

  public function __construct(
    private readonly HakuvahtiInterface $hakuvahti,
    private readonly EventDispatcherInterface $eventDispatcher,
    private readonly FloodInterface $flood,
    #[Autowire(service: 'logger.channel.helfi_hakuvahti')]
    private readonly LoggerChannelInterface $logger,
  ) {
  }

  /**
   * A method to handle the POST request for subscription.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The JSON response based on the subscription request.
   */
  public function post(Request $request): JsonResponse {
    if (!$this->flood->isAllowed(self::FLOOD_EVENT, self::FLOOD_THRESHOLD, self::FLOOD_WINDOW)) {
      return new JsonResponse(['success' => FALSE, 'error' => 'Too many requests, please try again later.'], Response::HTTP_TOO_MANY_REQUESTS);
    }

    $this->flood->register(self::FLOOD_EVENT, self::FLOOD_WINDOW);

    try {
      $requestData = json_decode($request->getContent(), TRUE, flags: JSON_THROW_ON_ERROR);
      if (!\is_array($requestData)) {
        throw new \InvalidArgumentException('Request body must be a JSON object.');
      }

      // Get config ID from query parameter, default to 'default'.
      $configId = $request->query->get('config') ?? 'default';

      // Try to load configuration entity.
      /** @var \Drupal\helfi_hakuvahti\Entity\HakuvahtiConfig|null $config */
      $config = $this->entityTypeManager()
        ->getStorage('hakuvahti_config')
        ->load($configId);

      if (!$config) {
        throw new \InvalidArgumentException("Hakuvahti configuration '$configId' not found.");
      }

      // Use site_id from configuration entity.
      $requestData['siteId'] = $config->getSiteId();

      // The frontend gets api url from the DrupalSettings service. The
      // service sets language prefixed subscribe urls, so the frontend
      // does not need to keep track of the current language, we know it
      // from the request context.
      $requestData['lang'] = $this->languageManager()->getCurrentLanguage()->getId();

      // The search description is shown in emails sent to any address the
      // subscriber enters, so it must never come from the client. Sites
      // build it on the backend from the parsed query by implementing a
      // SubscriptionAlterEvent subscriber.
      $requestData['searchDescription'] = '';

      // Allows other modules to alter the request. Subscribers build a new
      // request object, so its validation can fail here too.
      $requestEvent = new SubscriptionAlterEvent(new HakuvahtiRequest($requestData), (string) $config->id());
      $this->eventDispatcher->dispatch($requestEvent);
      $requestObject = $requestEvent->getHakuvahtiRequest();
    }
    catch (\InvalidArgumentException | \JsonException $e) {
      // The frontend should not send invalid requests.
      $this->logger->error('Hakuvahti initial subscription failed: ' . $e->getMessage());
      return new JsonResponse(['success' => FALSE, 'error' => 'Error while handling the request.'], Response::HTTP_BAD_REQUEST);
    }

    try {
      $this->hakuvahti->subscribe($requestObject);

      // Notify other modules about the subscription.
      $this->eventDispatcher->dispatch(new SubscriptionEvent($requestObject));
    }
    catch (HakuvahtiException $e) {
      $this->logger->error("Unable to send Hakuvahti-request - Code {$e->getCode()}: {$e->getMessage()}");
      return new JsonResponse(['success' => FALSE, 'error' => 'Error while handling the request.'], Response::HTTP_INTERNAL_SERVER_ERROR);
    }

    return new JsonResponse(['success' => TRUE], Response::HTTP_OK);
  }

}
