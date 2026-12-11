<?php

declare(strict_types=1);

namespace Drupal\helfi_hakuvahti\Event;

use Drupal\helfi_hakuvahti\HakuvahtiRequest;

/**
 * Alter subscription event.
 *
 * Subscribers can stop the subscription: an \InvalidArgumentException rejects
 * the request as invalid, and a
 * \Drupal\helfi_hakuvahti\HakuvahtiUnavailableException tells the user that a
 * service is temporarily unavailable.
 */
final class SubscriptionAlterEvent {

  public function __construct(
    private HakuvahtiRequest $request,
    private readonly ?string $configId = NULL,
  ) {
  }

  /**
   * Gets hakuvahti request.
   */
  public function getHakuvahtiRequest(): HakuvahtiRequest {
    return $this->request;
  }

  /**
   * Sets hakuvahti request.
   */
  public function setHakuvahtiRequest(HakuvahtiRequest $request): void {
    $this->request = $request;
  }

  /**
   * Gets the config id.
   */
  public function getConfigId(): ?string {
    return $this->configId;
  }

}
