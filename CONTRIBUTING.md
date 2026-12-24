# Contributing

Thanks for considering a contribution to `laravel-onedrive-filesystem`!

## Setup

Requirements: PHP 8.0+ and Composer.

```bash
git clone https://github.com/kalprajsolutions/laravel-onedrive-filesystem.git
cd laravel-onedrive-filesystem
composer install
```

## Checks

Run these before opening a PR (the CI workflow runs the same ones):

```bash
composer validate
find src tests -name '*.php' -print0 | xargs -0 -n1 php -l
composer test
```

The test suite uses mocked Guzzle responses and never calls the real Microsoft Graph API. CI runs it against Laravel 8-13 and PHP 8.0-8.5.

## Opening a PR

1. Fork the repo and create a branch from `main`.
2. Keep the PR focused: one fix or one feature.
3. Describe what changed and why.

## Reporting issues

Use the issue templates so reports arrive with the details needed. Questions are welcome in Discussions.
