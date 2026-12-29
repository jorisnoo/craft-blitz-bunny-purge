# Changelog

All notable changes to this project will be documented in this file.

## [1.2.2] - 2026-12-29

### Fixed

- When Bunny rejects the access key with `401`, one failed job now keeps every page that is still unsent, instead of one failed job per page. After correcting the key, retry that job in Craft's queue to purge those pages. Pages purged earlier are not sent again.

## [1.2.1] - 2026-12-29

### Fixed

- A slow or failed Bunny purge no longer interrupts Blitz's cache refresh before it finds the other pages that show the edited content. Inside a queue job, the purger sends what one run allows and leaves the rest, retries and failures to its own purge job.
- Queued page purges now wait for Blitz. When Blitz keeps serving old pages until they are regenerated, the purge starts only afterwards, so Bunny cannot cache an old page again.
- One rejected page no longer stops the purge of other pages queued with it. After fixing the cause, retry the failed job in Craft's queue to purge its pages with the current settings.

## [1.2.0] - 2026-12-03

### Breaking

- Requires Blitz 5.16 or later.

### Fixed

- Queued purges work with Blitz 5.16, which removed the payload from its driver jobs. Purges failed with “Setting unknown property: putyourlightson\blitz\jobs\DriverJob::siteUris”, which also failed every cache refresh. Queued purges and their retries now run in their own job, which Blitz still releases when it cancels pending purges. Purge jobs queued by version 1.1 under Blitz 5.16 do nothing; retry failed refresh jobs after updating.

## [1.1.1] - 2026-11-19

### Fixed

- Preserve the exact URL cache key in Bunny Core API purges, including encoded slashes, spaces and query parameters within the URL being purged.

## [1.1.0] - 2026-11-19

### Fixed

- Send Bunny Core API purges using its documented URL query parameter; compatible custom gateways retain bounded JSON batches. Exact and wildcard paths have separate pacing, including trailing-slash paths with a query.
- Honor rate limits and timeouts, isolate retries by batch and report missing credentials, permanent failures and exhausted retries. Explicitly inline purges finish or throw; full refreshes can cancel pending purger jobs.
- Validate the endpoint and authentication mode and use a read-only request for the Blitz settings connection test. See the README for custom gateway and permission requirements.

### Added

- The bundled cache warmer is now selectable as **Bunny HTTP Generator** in Blitz.

## [1.0.1](https://github.com/jorisnoo/craft-blitz-bunny-purge/releases/tag/1.0.1) (2026-07-14)

### Features

- make batch size configurable for Bunny CDN purge requests ([b0f0152](https://github.com/jorisnoo/craft-blitz-bunny-purge/commit/b0f0152df2db4be9d49b8bfb5378a9dfec109ebe))

### Chores

- tidy composer.json metadata and add justfile ([fecf4f8](https://github.com/jorisnoo/craft-blitz-bunny-purge/commit/fecf4f87d8e146cd247a3f1abafcbc1d36e55a0f))
- **deps:** bump actions/checkout from 6 to 7 ([9caa4ae](https://github.com/jorisnoo/craft-blitz-bunny-purge/commit/9caa4ae60694c1d0683bf91f395e21f26913e2d8))
## [1.0.0](https://github.com/jorisnoo/craft-blitz-bunny-purge/releases/tag/1.0.0) (2026-05-12)

### ⚠ BREAKING CHANGES

- require Craft CMS 5.0 and Blitz 5.0 ([8106b2d](https://github.com/jorisnoo/craft-blitz-bunny-purge/commit/8106b2d104f8524d0c537dfcd7150b2b2bd11736))

### Features

- add HttpGenerator with custom User-Agent header ([75de2e5](https://github.com/jorisnoo/craft-blitz-bunny-purge/commit/75de2e522144d462e8121ec5332f0677f1561e68))

### Continuous Integration

- simplify dependabot auto-merge workflow ([d51f343](https://github.com/jorisnoo/craft-blitz-bunny-purge/commit/d51f3435c4328af87c8980a6cb4bda8c4968cd09))
- add dependabot configuration and auto-merge workflow ([0d9197e](https://github.com/jorisnoo/craft-blitz-bunny-purge/commit/0d9197e4ccae31fb8405d3a24d6c66c68b188025))

### Chores

- add .gitignore for vendor and composer.lock ([6f59165](https://github.com/jorisnoo/craft-blitz-bunny-purge/commit/6f59165950dd380d754d2f981af1162b007e7c4d))
- require Craft CMS 5.0 and Blitz 5.0 ([8106b2d](https://github.com/jorisnoo/craft-blitz-bunny-purge/commit/8106b2d104f8524d0c537dfcd7150b2b2bd11736))
## [0.1.0](https://github.com/jorisnoo/craft-blitz-bunny-purge/releases/tag/0.1.0) (2026-03-10)

### Documentation

- add config file setup instructions to README ([563c5e3](https://github.com/jorisnoo/craft-blitz-bunny-purge/commit/563c5e3a5953aa33b07c869a4ea95a3c78d94960))

### Continuous Integration

- add release workflow, shipmark config, and changelog ([15701d1](https://github.com/jorisnoo/craft-blitz-bunny-purge/commit/15701d1eff7c926b012fd0542071b471ab7e2c51))

### Chores

- add craft-plugin type to composer.json ([75392fd](https://github.com/jorisnoo/craft-blitz-bunny-purge/commit/75392fdead17be45bb72eab0b021d71d4035e4aa))
