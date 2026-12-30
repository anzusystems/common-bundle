use std::process::ExitCode;

use anzu_ecs::{MigrationPrimaryKeyFirst, PromotedPropertyAttributeSpacing};
use ecs_rust::extend::{ECSConfig, Fixer};

#[cfg(target_env = "musl")]
#[global_allocator]
static GLOBAL: mimalloc::MiMalloc = mimalloc::MiMalloc;

fn main() -> ExitCode {
    ECSConfig::configure()
        .with_rules([
            MigrationPrimaryKeyFirst::class,
            PromotedPropertyAttributeSpacing::class,
        ])
        .run()
}
