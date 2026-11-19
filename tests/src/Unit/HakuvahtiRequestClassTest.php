<?php

declare(strict_types=1);

namespace Drupal\Tests\helfi_hakuvahti\Unit;

use Drupal\helfi_hakuvahti\HakuvahtiRequest;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests rekry specific hakuvahti features.
 */
#[Group('helfi_hakuvahti')]
#[CoversClass(HakuvahtiRequest::class)]
class HakuvahtiRequestClassTest extends UnitTestCase {

  /**
   * Test the request class.
   *
   * @phpstan-param array<string, mixed> $request
   * @phpstan-param array<string, mixed>|null $expected
   */
  #[DataProvider('data')]
  public function testRequestClass(array $request, ?array $expected = NULL): void {
    if (!$expected) {
      $this->expectException(\InvalidArgumentException::class);
    }

    $hakuvahtiRequest = new HakuvahtiRequest($request);

    if ($expected) {
      $serviceRequestData = $hakuvahtiRequest->getServiceRequestData();
      $this->assertEquals($serviceRequestData, $expected);
    }
  }

  /**
   * Tests that the query must stay on the site's own origin.
   */
  #[DataProvider('queryData')]
  public function testQueryValidation(string $query, bool $valid): void {
    if (!$valid) {
      $this->expectException(\InvalidArgumentException::class);
    }

    $request = new HakuvahtiRequest([
      'email' => 'valid@email.fi',
      'lang' => 'fi',
      'siteId' => 'rekry',
      'query' => $query,
      'elasticQuery' => 'this-is_the_base64_encoded_elasticsearch_query',
      'searchDescription' => '',
    ]);

    $this->assertSame($query, $request->getServiceRequestData()['query']);
  }

  /**
   * Data provider for testQueryValidation().
   *
   * @return array<string, array{string, bool}>
   *   The test data.
   */
  public static function queryData(): array {
    return [
      'empty' => ['', TRUE],
      'path and query' => ['/fi/avoimet-tyopaikat/etsi?area_filter=eastern&employment=90&page=1', TRUE],
      'query string' => ['?query=123&parameters=4567', TRUE],
      'encoded characters' => ['/fi/haku?q=%22%3Cb%3E&topic=%C3%A4', TRUE],
      'backslash in query string' => ['/fi/haku?keyword=C\\', TRUE],
      'query string only with backslash' => ['?a=\\b', TRUE],
      'unencoded query characters' => ['/fi/x?a={b}|c^`', TRUE],
      'exactly max length' => ['/' . str_repeat('a', 2047), TRUE],
      'backslash in path' => ['/fi\\attacker.example/', FALSE],
      'trailing newline' => ["/fi/haku?q=a\n", FALSE],
      'userinfo redirect' => ['@attacker.example/', FALSE],
      'protocol relative' => ['//attacker.example/', FALSE],
      'backslash' => ['/\\attacker.example/', FALSE],
      'absolute url' => ['https://attacker.example/', FALSE],
      'javascript' => ['javascript:alert(1)', FALSE],
      'attribute breakout' => ['/fi/haku?q="><script>alert(1)</script>', FALSE],
      'whitespace' => ["/fi/haku?q=a b", FALSE],
      'newline' => ["/fi/haku\nInjected: header", FALSE],
      'too long' => ['/' . str_repeat('a', 2048), FALSE],
    ];
  }

  /**
   * Tests that non-string values are rejected with InvalidArgumentException.
   */
  #[DataProvider('typeData')]
  public function testFieldTypes(string $field, mixed $value): void {
    $this->expectException(\InvalidArgumentException::class);

    new HakuvahtiRequest([
      'email' => 'valid@email.fi',
      'lang' => 'fi',
      'siteId' => 'rekry',
      'query' => '',
      'elasticQuery' => 'query',
      'searchDescription' => '',
      $field => $value,
    ]);
  }

  /**
   * Data provider for testFieldTypes().
   *
   * @return array<string, array{string, mixed}>
   *   The test data.
   */
  public static function typeData(): array {
    return [
      'query int' => ['query', 123],
      'query array' => ['query', ['/fi']],
      'elasticQuery array' => ['elasticQuery', ['query' => []]],
      'lang int' => ['lang', 1],
      'siteId bool' => ['siteId', TRUE],
      'searchDescription array' => ['searchDescription', ['x']],
      'email array' => ['email', ['valid@email.fi']],
      'sms int' => ['sms', 401234567],
      'elasticQueryAtv string' => ['elasticQueryAtv', 'yes'],
      'elasticQueryAtv int' => ['elasticQueryAtv', 1],
    ];
  }

  /**
   * Get tests data.
   *
   * @phpstan-return array<int, array{request: array<string, mixed>, expected?: array<string, mixed>}>
   */
  public static function data(): array {
    return [
      // Email only request.
      [
        'request' => [
          'email' => 'valid@email.fi',
          'lang' => 'fi',
          'siteId' => 'rekry',
          'query' => '?query=123&parameters=4567',
          'elasticQuery' => 'this-is_the_base64_encoded_elasticsearch_query',
          'searchDescription' => 'This, is the query filters string, separated, by comma',
        ],
        'expected' => [
          'email' => 'valid@email.fi',
          'sms' => NULL,
          'lang' => 'fi',
          'site_id' => 'rekry',
          'query' => '?query=123&parameters=4567',
          'elastic_query' => 'this-is_the_base64_encoded_elasticsearch_query',
          'elastic_query_atv' => FALSE,
          'search_description' => 'This, is the query filters string, separated, by comma',
        ],
      ],
      // Phone-number-only request.
      [
        'request' => [
          'sms' => '044 123 4567',
          'lang' => 'fi',
          'siteId' => 'rekry',
          'query' => '?query=123&parameters=4567',
          'elasticQuery' => 'this-is_the_base64_encoded_elasticsearch_query',
          'elasticQueryAtv' => TRUE,
          'searchDescription' => 'This, is the query filters string, separated, by comma',
        ],
        'expected' => [
          'email' => NULL,
          'sms' => '044 123 4567',
          'lang' => 'fi',
          'site_id' => 'rekry',
          'query' => '?query=123&parameters=4567',
          'elastic_query' => 'this-is_the_base64_encoded_elasticsearch_query',
          'elastic_query_atv' => TRUE,
          'search_description' => 'This, is the query filters string, separated, by comma',
        ],
      ],
      // Test that an exception is thrown if the request has missing parameters.
      [
        'request' => [],
      ],
      // Test that an exception is thrown if parameters fail validation.
      [
        'request' => [
          'email' => 'invalid@email',
          'lang' => 'fi',
          'siteId' => 'rekry',
          'query' => '?query=123&parameters=4567',
          'elasticQuery' => 'this-is_the_base64_encoded_elasticsearch_query',
          'searchDescription' => 'This, is the query filters string, separated, by comma',
        ],
      ],
    ];
  }

}
