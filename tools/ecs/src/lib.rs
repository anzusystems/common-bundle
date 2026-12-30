//! Ports of the PHP fixers in src/CodingStandard/Fixer, for ECS's blink engine.

mod migration_primary_key_first;
mod promoted_property_attribute_spacing;

pub use migration_primary_key_first::MigrationPrimaryKeyFirst;
pub use promoted_property_attribute_spacing::PromotedPropertyAttributeSpacing;

const SOURCE_BASE: &str =
    "https://github.com/anzusystems/common-bundle/blob/main/src/CodingStandard/Fixer/";
