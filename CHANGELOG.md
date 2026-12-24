# Changelog

All notable changes to `kalprajsolutions/laravel-onedrive-filesystem` are documented here.

## [Unreleased]

### Added

- Laravel 8 support through a dedicated Flysystem 1 adapter (`OneDriveV1Adapter`) implementing `League\Flysystem\AdapterInterface` and exposing `getUrl()`.
- Automatic selection between the Flysystem 1 adapter (Laravel 8) and the Flysystem 3 adapter (`OneDriveAdapter`, Laravel 9-13).
- `GraphClient` with all Microsoft Graph HTTP operations, token provider injection, upload-session retries, copy monitor polling, and per-segment path encoding.
- Mocked Guzzle test suite covering both adapters and token handling.
- CI matrix covering Laravel 8-13 across PHP 8.0-8.5.

### Changed

- Expanded package support to PHP `^8.0`, Laravel 8-13, Flysystem `^1.1|^3.0`, and Guzzle `^7.0.1`.
- Token cache now stores only the access token string with a TTL of `expires_in` minus 60 seconds; the cache key includes a SHA-256 hash of the client secret.
- Access tokens are resolved per Graph request so queue workers and long-running processes recover after expiry. Legacy array/Carbon cache entries are ignored.
- `Storage::url()` resolves sharing URLs through the adapter `getUrl()` method on both Flysystem versions.

### Fixed

- `move()` now sends a single PATCH with `@microsoft.graph.conflictBehavior=replace` instead of copying and deleting.
- `copy()` sends the correct `parentReference.path` (`/drive/root:/folder`) and waits for the async monitor URL to complete, fail, or time out.
- `listContents()` follows `@odata.nextLink` pagination and no longer swallows non-404 Graph API errors.
- Path segments are percent-encoded, including spaces, `#`, `%`, and `?`, and base paths are normalized and encoded.
- `delete()` and `deleteDirectory()` treat HTTP 404 responses as success.
- Large uploads use pre-authenticated upload-session URLs without sending the Graph `Authorization` header, and copy monitor polling omits it as well.

## [1.2]

- Added Laravel 13 support.

## [1.1]

- Added chunked upload support for files larger than 4 MiB through Microsoft Graph upload sessions.
