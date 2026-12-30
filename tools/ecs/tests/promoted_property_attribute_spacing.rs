use anzu_ecs::PromotedPropertyAttributeSpacing;
use ecs_rust::extend::{Fixer, Stream};
use ecs_rust::json::Value;

/// Cases shared with tests/CodingStandard/Fixer/PromotedPropertyAttributeSpacingFixerTest.php
#[test]
fn fixes_like_the_php_fixer() {
    let json = include_str!("promoted_property_attribute_spacing.json");
    let cases = Value::parse(json).unwrap();
    let cases = cases.as_array().unwrap();
    assert!(!cases.is_empty());
    for case in cases {
        let name = case.get("name").and_then(Value::as_str).unwrap();
        let input = case.get("input").and_then(Value::as_str).unwrap();
        let expected = case.get("expected").and_then(Value::as_str).unwrap();
        assert_eq!(fix(input), expected, "{name}");
        assert_eq!(fix(expected), expected, "{name}, already fixed");
    }
}

fn fix(src: &str) -> String {
    let mut s = Stream::from_source(src.as_bytes());
    let fixer = PromotedPropertyAttributeSpacing;
    let changed = fixer.is_candidate(&s) && fixer.fix(&mut s);
    let out = String::from_utf8(s.render()).unwrap();
    assert_eq!(
        changed,
        out != src,
        "fix() reports a change only when it changed the code"
    );
    out
}
