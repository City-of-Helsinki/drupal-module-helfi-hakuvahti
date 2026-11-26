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

    $hakuvahtiRequest = new HakuvahtiRequest($request, 'This, is the query filters string, separated, by comma');

    if ($expected) {
      $serviceRequestData = $hakuvahtiRequest->getServiceRequestData();
      $this->assertEquals($serviceRequestData, $expected);
    }
  }

  /**
   * Tests withSearchDescription().
   */
  public function testWithSearchDescription(): void {
    $request = new HakuvahtiRequest([
      'sms' => '044 123 4567',
      'lang' => 'sv',
      'siteId' => 'kymp',
      'query' => '/sv/x?a=1',
      'elasticQuery' => 'query',
      'elasticQueryAtv' => TRUE,
    ], '');

    $changed = $request->withSearchDescription('Built on the backend');
    $this->assertSame('', $request->searchDescription);
    $this->assertSame(
      array_merge($request->getServiceRequestData(), ['search_description' => 'Built on the backend']),
      $changed->getServiceRequestData(),
    );

    $this->assertSame(str_repeat('a', 999), $request->withSearchDescription(str_repeat('a', 999))->searchDescription);

    $truncated = $request->withSearchDescription(str_repeat('ä', 1000))->searchDescription;
    $this->assertSame(999, mb_strlen($truncated));
    $this->assertStringEndsWith('…', $truncated);
  }

  /**
   * Tests decodeElasticQuery().
   *
   * @param string $elasticQuery
   *   The elastic query.
   * @param array<mixed>|null $expected
   *   The decoded query, or NULL if decoding must fail.
   */
  #[DataProvider('elasticQueryData')]
  public function testDecodeElasticQuery(string $elasticQuery, ?array $expected): void {
    $request = new HakuvahtiRequest([
      'email' => 'valid@email.fi',
      'lang' => 'fi',
      'siteId' => 'rekry',
      'query' => '',
      'elasticQuery' => $elasticQuery,
    ], '');

    if ($expected === NULL) {
      $this->expectException(\InvalidArgumentException::class);
    }

    $this->assertSame($expected, $request->decodeElasticQuery());
  }

  /**
   * Data provider for testDecodeElasticQuery().
   *
   * @return array<string, array{string, array<mixed>|null}>
   *   The test data.
   */
  public static function elasticQueryData(): array {
    return [
      'json object' => [base64_encode('{"query":{"match_all":{}}}'), ['query' => ['match_all' => []]]],
      'not base64' => ['this-is_the_base64_encoded_elasticsearch_query', NULL],
      'not json' => [base64_encode('not json'), NULL],
      'json string' => [base64_encode('"x"'), NULL],
      'json number' => [base64_encode('1'), NULL],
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
        ],
      ],
    ];
  }

}
