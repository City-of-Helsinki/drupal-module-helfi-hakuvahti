# drupal-module-helfi-hakuvahti
A module which handles the communication between Drupal and helfi-hakuvahti service

## Local development

Add to your `local.settings.php`:

```php
$config['helfi_hakuvahti.settings']['base_url'] = 'http://hakuvahti:3000';
$config['helfi_hakuvahti.settings']['api_key'] = '123';
```

These are default credentials for [locally running hakuvahti](https://github.com/City-of-Helsinki/helfi-hakuvahti/blob/main/.env.dist#L28).

## Search description

The search description is shown in the emails hakuvahti sends, and the
subscriber can enter any email address. To stop anyone from sending their
own text through the city's email service, the subscribe endpoint
**ignores the `searchDescription` sent by the client** and starts from an
empty string.

Sites that want a description must build it on the backend from data they
trust, for example taxonomy term labels looked up from the parsed
`elasticQuery`. Do this with a `SubscriptionAlterEvent` subscriber:

```php
public function onSubscriptionAlter(SubscriptionAlterEvent $event): void {
  if ($event->getConfigId() !== 'my_config') {
    return;
  }
  $request = $event->getHakuvahtiRequest();
  $labels = $this->getLabels($request->decodeElasticQuery(), $request->lang);
  $event->setHakuvahtiRequest($request->withSearchDescription(implode(', ', $labels)));
}
```

- `getConfigId()` is the id of the `hakuvahti_config` the client used.
- `decodeElasticQuery()` throws `\InvalidArgumentException` for a query that
  is not a base64-encoded JSON object. Any `\InvalidArgumentException` from a
  subscriber makes the endpoint return HTTP 400.
- `withSearchDescription()` truncates the description to the maximum length.
- The description must be plain text. Take the language from `$request->lang`,
  not from the query.

Never copy text from the request into the description without validating
it against a fixed list of allowed values. When the description is empty,
hakuvahti uses its generic "no search criteria" text.

The `query` value must be a root-relative path (`/fi/search?…`), a
query string (`?…`) or both. A backslash is only allowed in the query
string. Any other value is rejected with HTTP 400.
