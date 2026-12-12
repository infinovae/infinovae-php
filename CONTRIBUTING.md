# Contributing

Thank you for helping. A few rules keep this library in step with Infinovae.

## The generated code is never edited by hand

Everything under `src/Generated/` is written by `bin/generate` from
Infinovae's public contract (`packages/contracts/openapi.public.json` in the
Infinovae repository). A wrong type or a missing operation is fixed:

- in Infinovae, when the contract says it wrong (the route's schema); or
- in `bin/generate`, when the generation is at fault;

then generated again. A pull request changing `src/Generated/` by hand is
not merged, and the tests fail when the generated code is not what
`bin/generate` writes from the contract next door.

```sh
# with Infinovae checked out next to this repository (../infinovae):
composer generate
# or with a contract elsewhere:
php bin/generate path/to/openapi.public.json
INFINOVAE_CONTRACT=path/to/openapi.public.json composer generate
```

Generation refuses, rather than writing code that would not work, a
duplicate name, a name PHP cannot take, two methods differing only by case,
a pager colliding with an operation, or a namespace that would shadow a
member of `Infinovae\Client`.

The generated code is committed: users install from Packagist and never
generate.

## The hand-written layer

`src/Client.php` (requests, retries, idempotency, errors, pages),
`src/File.php`, `src/Upload.php`, `src/Multipart.php`, `src/Money.php`,
`src/Webhook.php`, `src/Exception/`. It depends only on the PSR interfaces
and php-http/discovery. Keep it that way.

The same layer exists in the JavaScript and Python libraries: a change of
behaviour here (a retry rule, a helper) is a change to make there too.

## Checks

```sh
composer install
composer analyse                 # PHPStan, level max, on the hand-written layer, tests and examples
composer analyse:generated       # PHPStan, level 8, on the generated code
composer test                    # unit tests; the integration test is skipped
```

The integration test runs against an Infinovae installation of your own,
read-only: give it a read-only token of a test installation.

```sh
INFINOVAE_URL=https://test.example.com INFINOVAE_TOKEN=inv_… composer test:integration
```

## Commits

English messages, signed off (`git commit -s`): by signing off you certify
the [Developer Certificate of Origin](https://developercertificate.org/).
