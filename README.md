# easterncoder-pkgs

Shared release tooling for Easterncoder repositories.

## Install

```bash
composer require --dev easterncoder/easterncoder-pkgs
```

## Use in your project

```json
{
  "scripts": {
    "release": "easterncoder-release"
  }
}
```

Then run:

```bash
composer release
```

The command:
- validates clean `main`
- pushes `main`
- waits for the release-please PR
- merges that PR

## Environment variables

- `RELEASE_PR_WAIT_SECONDS` (default `180`)
- `RELEASE_PR_POLL_SECONDS` (default `5`)
