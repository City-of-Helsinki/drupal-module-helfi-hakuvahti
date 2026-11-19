<?php

declare(strict_types=1);

namespace Drupal\helfi_hakuvahti;

use Drupal\Component\Utility\Unicode;

/**
 * Hakuvahti request data object.
 *
 * Contains required fields & data for hakuvahti service request.
 */
final readonly class HakuvahtiRequest {

  private const int MAX_SEARCH_DESCRIPTION_LENGTH = 999;
  private const int MAX_QUERY_LENGTH = 2048;

  /**
   * A root-relative path, an optional query string, or both.
   *
   * Rejects protocol-relative ('//host') and backslash ('/\host') forms,
   * whitespace, control characters, double quotes and angle brackets.
   * Browsers leave a backslash unencoded in the query string, so it is only
   * rejected in the path.
   */
  private const string QUERY_PATTERN = '/^(?:\/(?![\/\\\\])[^\x00-\x20\x7F"<>\\\\?]*)?(?:\?[^\x00-\x20\x7F"<>]*)?$/D';
  private const array REQUIRED_FIELDS = [
    'lang',
    'siteId',
    'query',
    'elasticQuery',
    'searchDescription',
  ];

  private const array REQUIRED_VALUES = [
    'elasticQuery',
  ];

  /**
   * The email address.
   */
  public ?string $email;

  /**
   * User phone number.
   */
  public ?string $sms;

  /**
   * Language id.
   */
  public string $lang;

  /**
   * The site id.
   */
  public string $siteId;

  /**
   * The request parameters from the request uri.
   */
  public string $query;

  /**
   * The elastic query as base64-encoded string.
   *
   * The query that is used to find out if there are new hits in elasticsearch.
   */
  public string $elasticQuery;

  /**
   * If true, the elastic query is stored in ATV.
   *
   * Use this if the query can contain user data.
   */
  public bool $elasticQueryAtv;

  /**
   * The search description.
   *
   * Search description is a string required by hakuvahti. According to
   * the initial spec, it's a comma-separated string of the selected search
   * filters, but it could be any other string as well.
   */
  public string $searchDescription;

  /**
   * Constructs a HakuvahtiRequest.
   *
   * @param array<array-key, mixed> $requestData
   *   Request payload from the frontend.
   */
  public function __construct(array $requestData) {
    foreach (self::REQUIRED_FIELDS as $fieldName) {
      if (!isset($requestData[$fieldName])) {
        throw new \InvalidArgumentException("Request is missing field: $fieldName");
      }
    }

    foreach (self::REQUIRED_VALUES as $fieldName) {
      if (empty($requestData[$fieldName])) {
        throw new \InvalidArgumentException("Required field value is empty: $fieldName");
      }
    }

    $this->lang = self::requireString($requestData, 'lang');
    $this->siteId = self::requireString($requestData, 'siteId');
    $this->query = self::requireString($requestData, 'query');
    $this->elasticQuery = self::requireString($requestData, 'elasticQuery');
    $this->searchDescription = self::requireString($requestData, 'searchDescription');
    $this->email = self::optionalString($requestData, 'email');
    $this->sms = self::optionalString($requestData, 'sms');

    $elasticQueryAtv = $requestData['elasticQueryAtv'] ?? FALSE;
    if (!\is_bool($elasticQueryAtv)) {
      throw new \InvalidArgumentException('Field must be a boolean: elasticQueryAtv');
    }
    $this->elasticQueryAtv = $elasticQueryAtv;

    // User chooses which notification type they get. Either field can be NULL.
    if ($this->email && !filter_var($this->email, FILTER_VALIDATE_EMAIL)) {
      throw new \InvalidArgumentException("Email must be a valid email address");
    }

    if (\mb_strlen($this->searchDescription) > self::MAX_SEARCH_DESCRIPTION_LENGTH) {
      throw new \InvalidArgumentException("Search description is too long.");
    }

    // The service builds the search link in emails from the site's base url
    // and this value, so it must stay on the site's own origin.
    if (
      $this->query !== '' &&
      (\strlen($this->query) > self::MAX_QUERY_LENGTH || !\preg_match(self::QUERY_PATTERN, $this->query))
    ) {
      throw new \InvalidArgumentException("Query must be a relative path or a query string.");
    }
  }

  /**
   * Returns a copy of the request with the given search description.
   *
   * The description must be plain text: the hakuvahti service escapes it for
   * HTML emails and sends it as is in SMS. A longer value is truncated.
   */
  public function withSearchDescription(string $description): self {
    return new self(array_merge(get_object_vars($this), [
      'searchDescription' => Unicode::truncate($description, self::MAX_SEARCH_DESCRIPTION_LENGTH, add_ellipsis: TRUE),
    ]));
  }

  /**
   * Decodes the elastic query.
   *
   * @return array<array-key, mixed>
   *   The decoded query.
   *
   * @throws \InvalidArgumentException
   *   If the query is not a base64-encoded JSON object.
   */
  public function decodeElasticQuery(): array {
    $json = base64_decode($this->elasticQuery, TRUE);

    try {
      $query = $json === FALSE ? NULL : json_decode($json, TRUE, flags: JSON_THROW_ON_ERROR);
    }
    catch (\JsonException $e) {
      throw new \InvalidArgumentException('Elastic query is not valid JSON.', previous: $e);
    }

    if (!\is_array($query)) {
      throw new \InvalidArgumentException('Elastic query is not a base64-encoded JSON object.');
    }

    return $query;
  }

  /**
   * Return the data to be sent for hakuvahti services subscription endpoint.
   *
   * @return array<string, mixed>
   *   Subscription payload.
   */
  public function getServiceRequestData(): array {
    return [
      'email' => $this->email,
      'sms' => $this->sms,
      'lang' => $this->lang,
      'site_id' => $this->siteId,
      'query' => $this->query,
      'elastic_query' => $this->elasticQuery,
      'elastic_query_atv' => $this->elasticQueryAtv,
      'search_description' => $this->searchDescription,
    ];
  }

  /**
   * Gets a required string field.
   *
   * @param array<array-key, mixed> $data
   *   The request data.
   * @param string $field
   *   The field name.
   */
  private static function requireString(array $data, string $field): string {
    $value = $data[$field] ?? NULL;
    if (!\is_string($value)) {
      throw new \InvalidArgumentException("Field must be a string: $field");
    }
    return $value;
  }

  /**
   * Gets an optional string field.
   *
   * @param array<array-key, mixed> $data
   *   The request data.
   * @param string $field
   *   The field name.
   */
  private static function optionalString(array $data, string $field): ?string {
    $value = $data[$field] ?? NULL;
    if ($value !== NULL && !\is_string($value)) {
      throw new \InvalidArgumentException("Field must be a string: $field");
    }
    return $value;
  }

}
