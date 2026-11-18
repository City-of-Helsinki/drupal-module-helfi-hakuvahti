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
  $request = $event->getHakuvahtiRequest();
  $event->setHakuvahtiRequest(new HakuvahtiRequest(array_merge((array) $request, [
    'searchDescription' => $this->buildDescription($request->elasticQuery, $request->lang),
  ])));
}
```

Never copy text from the request into the description without validating
it against a fixed list of allowed values. When the description is empty,
hakuvahti uses its generic "no search criteria" text.

The `query` value must be a root-relative path (`/fi/search?…`) or a
query string (`?…`). Any other value is rejected with HTTP 400.
