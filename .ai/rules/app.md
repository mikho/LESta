---
paths:
  - 'app/**'
---

# App

## Run PHPStan before a commit; CI runs it after the format check
composer ci:check runs pint, eslint, prettier on resources/ (the guides in resources/docs included, not only resources/js), tsc, phpstan and Pest in that order, and stops at the first failure, so a red format check hides PHPStan errors. Locally PHPStan needs `vendor/bin/phpstan analyse --memory-limit=2G` (the default 256M crashes). Five errors from the December audit packages reached main this way.
