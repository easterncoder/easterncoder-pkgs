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

To force a specific release version via release-please footer:

```bash
composer release -- --version 1.2.3
```

The command:
- validates clean `main`
- pushes `main`
- waits for the release-please PR
- merges that PR
- when `--version` is provided, it creates an empty commit with `Release-As: <version>` before pushing

## Environment variables

- `RELEASE_PR_WAIT_SECONDS` (default `180`)
- `RELEASE_PR_POLL_SECONDS` (default `5`)
