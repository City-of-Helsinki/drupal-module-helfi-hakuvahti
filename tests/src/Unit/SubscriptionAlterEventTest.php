<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_hakuvahti\Unit;

use Drupal\helfi_hakuvahti\Event\SubscriptionAlterEvent;
use Drupal\helfi_hakuvahti\HakuvahtiRequest;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the subscription alter event.
 */
#[Group('helfi_hakuvahti')]
#[CoversClass(SubscriptionAlterEvent::class)]
class SubscriptionAlterEventTest extends UnitTestCase {

  /**
   * Tests the event getters and setters.
   */
  public function testEvent(): void {
    $request = new HakuvahtiRequest([
      'email' => 'valid@email.fi',
      'lang' => 'fi',
      'siteId' => 'etusivu',
      'query' => '',
      'elasticQuery' => 'query',
      'searchDescription' => '',
    ]);

    $this->assertNull((new SubscriptionAlterEvent($request))->getConfigId());

    $event = new SubscriptionAlterEvent($request, 'news_archive');
    $this->assertSame('news_archive', $event->getConfigId());
    $this->assertSame($request, $event->getHakuvahtiRequest());

    $changed = $request->withSearchDescription('Liikenne');
    $event->setHakuvahtiRequest($changed);
    $this->assertSame($changed, $event->getHakuvahtiRequest());
  }

}
