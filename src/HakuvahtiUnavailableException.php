<?php

declare(strict_types=1);

namespace Drupal\helfi_hakuvahti;

/**
 * A service needed by hakuvahti is temporarily unavailable.
 *
 * Thrown when hakuvahti cannot be reached, or when it reports that one of its
 * own services, such as the search, is down. Subscribers of the subscription
 * events can throw it when a service they depend on is down.
 */
class HakuvahtiUnavailableException extends HakuvahtiException {
}
