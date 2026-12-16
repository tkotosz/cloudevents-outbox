# tkotosz/cloudevents-outbox

CloudEvents through a transactional outbox (`src/`, namespace `Tkotosz\CloudEventsOutbox\`): a
framework-free core, a Symfony Messenger adapter, trace context carried along. At run time it
needs `cloudevents/sdk-php`, `open-telemetry/api` and `open-telemetry/context`, and `psr/clock`;
Messenger and Doctrine DBAL are suggested. It follows the package skeleton
(`php-packages-project/php-package-skeleton`).

- Install: `composer install --ignore-platform-req=ext-amqp` locally (CI installs ext-amqp, for
  `symfony/amqp-messenger`); `composer.lock` is not committed: CI resolves the dependencies fresh,
  highest and lowest.
- Tests: `vendor/bin/phpunit`: the core, the Messenger adapter, and the README's usage example
  (`tests/ReadmeTest.php`: it runs the example and compares its output with the `text` block
  after it; PHP's notices go to stderr).
- Static analysis: `vendor/bin/phpstan analyse` (level max, `src/` and `tests/`; with the
  deprecation rules, the PHPUnit extension, the strict rules with `?:` allowed, and
  thecodingmachine/safe's rule: the tests call PHP's functions as their `Safe\` versions; its
  DateTimeImmutable check is silenced, with the reason, in `phpstan.dist.neon`).
- Code style: `vendor/bin/phpcs` (PSR-12, and classes imported with `use`, root-namespace ones too),
  `vendor/bin/phpcbf` fixes what it reports; long lines are wrapped by hand.
- Mutation testing: `infection` (CI: PHP 8.4 with pcov); at least the share of covered mutants set
  in `infection.json5` must be caught. In CI a pull request mutates only the lines it changes
  (`--git-diff-lines --git-diff-base=origin/main --ignore-msi-with-no-mutations`, the same locally
  on a branch); a push to `main` and the weekly run mutate all of `src/`, and an escaped mutant
  found there is fixed in a pull request of its own.
- CI (`.github/workflows/ci.yml`): its job names are the required checks of the "CI must pass"
  ruleset; renaming a job or changing the matrix means updating the ruleset. Dependabot watches
  the GitHub Actions and, weekly, new major versions of the dependencies.
