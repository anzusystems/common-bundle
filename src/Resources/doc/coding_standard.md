# Coding Standard

The bundle has two fixers for [ECS](https://github.com/ecsphp/ecs). Register them in the `ecs.php` of the host:

* `MigrationPrimaryKeyFirstFixer`: in a `CREATE TABLE` statement of the last 10 migrations in `src/Migrations/`, the primary key column comes first.
* `PromotedPropertyAttributeSpacingFixer`: in a multi-line constructor where a promoted parameter has an attribute, a parameter with an attribute or a comment above it is set off by one blank line, other parameters follow each other without one.

## Blink engine

ECS runs `vendor/bin/ecs check` in its fast blink engine when the engine knows every rule of `ecs.php`. The engine bundled with ECS does not know these two fixers, so ECS falls back to its PHP engine.

`tools/ecs` is a build of the engine with both fixers, for Linux on amd64. Pass it to `withBlinkBinary()` in `ecs.php`, which needs ECS 13.4.1 or newer:

```php
use AnzuSystems\CommonBundle\CodingStandard\BlinkBinary;

return ECSConfig::configure()
    ->withBlinkBinary(BlinkBinary::path())
```

`BlinkBinary::path()` gives the binary when it runs on Linux on amd64 and `tools/ecs/blink.version` is the same as `bin/blink.version` of the installed ECS. With another version it prints a warning and gives `null`, as on another platform, and ECS keeps its default lookup and uses its PHP engine. `ECS_BLINK_BIN` set in the environment wins over the binary.

## Upgrade of ECS

A new version of ECS with a new `bin/blink.version` needs a new binary. Until then `BlinkBinaryTest` fails and projects with the new ECS run the PHP engine.

1. Find the commit of [ecs-src](https://github.com/ecsphp/ecs-src) whose `rust/` directory has the tree hash in `vendor/symplify/easy-coding-standard/bin/blink.version` of the new ECS (`ecs-rust-<hash>`). `git rev-parse --short=12 <commit>:rust` prints the hash of a commit.
2. Set it as `rev` of `ecs-rust` in `tools/ecs/Cargo.toml`, copy that `blink.version` to `tools/ecs/blink.version`, run `cargo update -p ecs-rust` in `tools/ecs` and raise `symplify/easy-coding-standard` in `composer.json`.
3. Push the branch. The workflow `ECS binaries` tests the port, checks `blink.version` against `rev`, builds the binary and commits it to `tools/ecs/bin`. Pull that commit before the next push. GitHub does not start the checks of a commit pushed by a workflow, so approve or re-run them in the pull request.

The pull request fails when the committed binary is not the one its source builds. `tools/ecs/rust-toolchain.toml` pins the Rust version, so the same source gives the same binary.

The Rust API of ecs-rust can change between versions. When the build fails, port the change from the PHP fixer or the ECS docs into `tools/ecs/src`.

## Change of a fixer

A change of a fixer in `src/CodingStandard/Fixer` goes into its Rust port in `tools/ecs/src` too, with a test in `tools/ecs/tests`. Both have to give the same output.
