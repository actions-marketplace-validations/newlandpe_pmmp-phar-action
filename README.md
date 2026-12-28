# PocketMine-MP PHAR Build

[![Test](https://github.com/newlandpe/pmmp-phar-action/actions/workflows/test.yml/badge.svg)](https://github.com/newlandpe/pmmp-phar-action/actions/workflows/test.yml)
[![Test Coverage](https://img.shields.io/codecov/c/github/newlandpe/pmmp-phar-action?label=Test%20Coverage&logo=codecov)](https://app.codecov.io/gh/newlandpe/pmmp-phar-action)

A GitHub Action that builds PocketMine-MP, Axolotl-PM and Altay plugin and virion PHARs the way Poggit CI did, using the `.poggit.yml` you already have.

## Usage

```yaml
name: Build

on:
  push:
    branches: [main]
    tags: ['v*']
  pull_request:

permissions:
  contents: read

jobs:
  build:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7

      - uses: newlandpe/pmmp-phar-action@v1
        id: build

      - uses: actions/upload-artifact@v7
        with:
          name: phar
          path: build/*.phar*

  release:
    needs: build
    if: startsWith(github.ref, 'refs/tags/v')
    runs-on: ubuntu-latest
    permissions:
      contents: write
    steps:
      - uses: actions/download-artifact@v8
        with:
          name: phar
          path: dist
      - uses: softprops/action-gh-release@v2
        with:
          files: dist/*
```

## Inputs

| Input            | Default            | Description                                               |
|------------------|--------------------|-----------------------------------------------------------|
| `path`           | `.`                | Project directory, only used without `.poggit.yml`        |
| `project`        | all                | Build a single `.poggit.yml` project                      |
| `output-dir`     | `build`            | Where the PHARs and `.sha256` files are written           |
| `php-version`    | `8.2`              | PHP used to build; match your server                      |
| `token`          | `github.token`     | Token for fetching virions, needed for private ones       |
| `strict`         | `false`            | Fail on lint warnings                                     |
| `summary`        | `true`             | Write build and PHPStan report to GitHub Job Summary      |
| `phpstan`        | `true`             | Run PHPStan static analysis on each project               |
| `phpstan-level`  | `5`                | Default PHPStan rule level without `phpstan.neon`         |
| `phpstan-config` |                    | Path to a custom PHPStan configuration file               |
| `phpstan-deps`   |                    | Plugin dependencies (`depend`/`softdepend`) for PHPStan   |
| `phpstan-timeout`| `600`              | Maximum time in seconds for PHPStan analysis (`0` disables) |
| `phpstan-fail`   | `false`            | Fail the build on PHPStan issues, independent of `strict` |
| `pmmp-version`   | latest for `api`   | PocketMine-MP release tag or PHAR path for PHPStan        |
| `pmmp-repo`      | `pmmp/PocketMine-MP` | Server PHAR repository (`owner/repo`) or preset (`pmmp`, `axolotl-pm`, `altay`) for PHPStan |
| `pmmp-cache`     | `true`             | Cache `PocketMine-MP.phar` across CI runs for PHPStan     |
| `php-extensions` |                    | Extra PHP extensions for `setup-php`, comma-separated     |

Outputs: `phar`, `phars` (one path per line), `name`, `version`.

## Configuration

```yaml
projects:
  MyPlugin:
    path: ""
    libs:
      - src: SOF3/await-generator/await-generator # owner/repo/project
        version: ^3.0
```

Supported project keys: `path`, `type` (`library` builds a virion), `libs` (`src`, `version`, `branch`, `epitope`, `shade`), `includeDirs`, `includeFiles`, `excludeDirs`, `excludeFiles`, `stub`, `lint`, `compressBuilds`, `fullGzip`, and `shadeVendor` (see below). `LICENSE` is packaged when present.

### Virions

Poggit kept a database of virion builds. This action reads the virion's git repository instead:

1. Tags satisfying `version` are tried, newest first. The `virion.yml` at that tag must also satisfy `version` and the plugin's `api`.
2. If none does, the default branch is used and a warning names the commit.

To pin a virion to an exact revision, specify a tag, branch or full commit SHA with `ref:`. `branch:` also works. Virions declaring their own `libs` are handled recursively.

### Composer

Runtime packages from `require` are bundled in `vendor/`. Your plugin has to load them:

```php
require_once $this->getFile() . "vendor/autoload.php";
```

- Without `composer.lock`, `require-dev` is removed in a temporary copy before installing. Composer otherwise resolves it even with `--no-dev`, and PocketMine-MP / Axolotl-PM then demands extensions such as `ext-chunkutils2` that the runner does not have. `pocketmine/pocketmine-mp`, `axolotl-pm/pocketmine-mp` and `altayofficial/altay` are treated as server core packages and excluded from bundling.
- With `composer.lock`, the locked versions are installed.
- `ext-*` requirements are not checked: your **server** must provide them (for example `ext-grpc` and `ext-protobuf`).
- Composer scripts and plugins do not run. Commit generated code such as protobuf classes.

### Composer virions

A package in `require` that declares `extra.virion` is injected into the plugin like a virion instead of being bundled in `vendor/`:

```json
{
    "extra": { "virion": { "spec": "3.1", "namespace-root": "Vendor\\Library" } }
}
```

- Its classes are placed under `src/` and shaded to `<YourNamespace>\libs\Vendor\Library`, so no `require_once` is needed for them.
- Virions required by a virion are included too. A virion reached only through an ordinary package is not.
- Files outside `namespace-root` are skipped with a warning, and virions declaring `autoload.files` are rejected.

### Shading Composer packages

Two plugins bundling different versions of one package would otherwise share whichever class loads first. Enable shading to give your plugin its own copy:

```yaml
projects:
  MyPlugin:
    path: ""
    shadeVendor: true            # or a list: [grpc/grpc]
```

`Grpc\BaseStub` then becomes `<YourNamespace>\vendor\Grpc\BaseStub`, and references in `src/`, virions and `vendor/` are rewritten. Your source files stay unchanged.

- Only namespaced symbols declared by the packages are renamed. Extension classes such as `Grpc\Channel`, and global polyfills, keep their names.
- With `shadeVendor: true`, `google/protobuf` is left alone when `ext-protobuf` is required, because the extension provides those classes. Naming it in a list shades it anyway and uses the slower pure-PHP implementation.
- Class names assembled at runtime from string fragments cannot be rewritten.
- Your own generated classes (for example `GPBMetadata\...` under `src/`) are not renamed.

### PHPStan

Static analysis runs on every project before virion and Composer shading, reporting findings as warnings (which fail the build when `strict: 'true'`), or as errors that fail the build when `phpstan-fail: 'true'` is set without enforcing `strict` on style lints.

- **PocketMine-MP, Axolotl-PM, Altay & extensions**: The latest `PocketMine-MP.phar` (`Altay.phar` for Altay) release matching the project's `api` is downloaded and cached across CI runs via `actions/cache` keyed by the resolved repository and version (disable with `pmmp-cache: 'false'`), alongside bundled stubs for PocketMine-MP's C extensions (`pmmpthread`, `chunkutils2`, `encoding`, `leveldb`, `crypto`, `morton`, `igbinary`, `libdeflate`, `xxhash`). Override the version or local PHAR path with `pmmp-version`, and target Axolotl-PM, Altay or any compatible fork with `pmmp-repo` (presets: `pmmp`, `axolotl-pm`, `altay`, or any GitHub `owner/repo`):
  ```yaml
  - uses: newlandpe/pmmp-phar-action@v1
    with:
      pmmp-repo: axolotl-pm
  ```
- **Virions & Composer**: Unshaded virions from `libs` and runtime packages from `composer.json` are included automatically so their types resolve during analysis.
- **Plugin dependencies (`depend` / `softdepend`)**: Sibling plugins declared in the same `.poggit.yml` are included automatically when named in `depend` or `softdepend`. External plugins can be supplied via `phpstan-deps` (one per line: local `.phar` files, plugin directories, directories of `.phar` files, direct `.phar` URLs, or GitHub `owner/repo[/project][@ref]`) or per project in `.poggit.yml` under `lint.phpstanDeps` (string or `{ src, version, branch, ref }` entries).
- **Configuration**: If the project contains `phpstan.neon`, `phpstan.neon.dist` or `phpstan.dist.neon` (or `phpstan-config` is set), its rules, `level`, and `ignoreErrors` are used; otherwise `phpstan-level` (default `5`) applies to `src/`.
- **Timeout**: Analysis is limited to `600` seconds by default (`phpstan-timeout`, set `0` to disable).
- **Disabling**: Set `phpstan: 'false'` in the workflow, or disable per project in `.poggit.yml` with `lint: { phpstan: false }` (or `lint: false`).

### Job Summary

By default (`summary: 'true'`), each run writes a Markdown summary to the GitHub Actions Job Summary (`GITHUB_STEP_SUMMARY`) listing built PHARs, sizes, SHA-256 digests, resolved PocketMine-MP versions, injected virions, and up to 100 Linter and PHPStan findings even when the build fails. Set `summary: 'false'` to disable it.

## Differences from Poggit

- Virions are fetched from GitHub only. `vendor: raw` and `format: composer` are rejected.
- Commit message commands (`poggit build`, `poggit skip`) are ignored. Use workflow triggers, or `[skip ci]`.
- There are no build numbers, release submission or review. Use GitHub Releases.

## Development

```sh
composer install
php -d phar.readonly=0 vendor/bin/phpunit
```

Requires PHP 8.1+ with `yaml` and `zlib`, plus `git` and Composer.

## Contributing

Contributions are welcome and appreciated! Here's how you can contribute:

1. Fork the project
2. Create your feature branch (`git checkout -b feature/AmazingFeature`)
3. Commit your changes (`git commit -m 'Add some AmazingFeature'`)
4. Push to the branch (`git push origin feature/AmazingFeature`)
5. Open a Pull Request

Please make sure to update tests as appropriate and adhere to the existing coding style.

## License

This project is licensed under the CSSM Unlimited License v2.0 (CSSM-ULv2). See the [LICENSE](LICENSE) file for details.
