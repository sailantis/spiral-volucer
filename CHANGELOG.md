# Changelog

All notable changes to `sailantis/spiral-volucer` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

Version numbers follow `sailantis/volucer-worker`, and `dev-main` is aliased to
`0.8.x-dev` to match.

## [0.6.0] - 2026-12-09

### Added

- **gRPC support.** The worker serves HTTP and gRPC calls, identifying gRPC by content type.
  Register services in `grpc-services.php`. The adapter resolves handlers through the container
  and delegates call processing to `sailantis/volucer-worker`'s `ServiceDispatcher`, which removes
  request framing, parses the payload into the method's `protoc`-generated request class, and
  frames the reply.
- Each gRPC call runs in its own `grpc` scope, separate from the `http` scope. No PSR-7 request is
  bound in this scope, and objects resolved there are released when the scope ends.

### Changed

- Requires `sailantis/volucer-worker` `^0.7` for the dispatcher and shared registration loader.
  Use `dev-main` until that release is tagged.

## [0.5.0] - 2026-12-02

No code changes. This release tracks `sailantis/volucer-worker` 0.5.0 and widens the worker requirement to `^0.5`.

## [0.4.2] - 2026-11-16

First tagged release.

### Added

- A bridge and worker runner that run a Spiral dispatcher inside a per-request scope on a
  persistent volucer worker, so the framework resets the state it was built to reset.
- Multipart uploads, so a worker request reaches `getUploadedFiles()`.
- Requires `sailantis/volucer-worker` `^0.4.2`.
