use ecs_rust::extend::{Fixer, Kind, Stream};

use crate::SOURCE_BASE;

const PROMOTION_KEYWORDS: &[&[u8]] = &[
    b"public",
    b"protected",
    b"private",
    b"readonly",
    b"public(set)",
    b"protected(set)",
    b"private(set)",
];

/// Port of PromotedPropertyAttributeSpacingFixer: in a multi-line constructor
/// with an attributed promoted parameter, a parameter with an attribute or a
/// comment above it is set off by one blank line, other parameters follow each
/// other without one.
#[derive(Default)]
pub struct PromotedPropertyAttributeSpacing;

/// First and last token of a parameter, without the commas.
type Span = (usize, usize);

impl Fixer for PromotedPropertyAttributeSpacing {
    fn name(&self) -> &'static str {
        r"AnzuSystems\CommonBundle\CodingStandard\Fixer\PromotedPropertyAttributeSpacingFixer"
    }

    fn source_url(&self) -> String {
        format!("{SOURCE_BASE}PromotedPropertyAttributeSpacingFixer.php")
    }

    fn priority(&self) -> i32 {
        -1
    }

    fn is_candidate(&self, s: &Stream) -> bool {
        let index = s.index();
        index.has_kind(Kind::AttributeStart)
            && index.has_word(b"__construct")
            && index.has_any_word(PROMOTION_KEYWORDS)
    }

    fn fix(&self, s: &mut Stream) -> bool {
        let mut changed = false;
        for i in 0..s.len() {
            if !s.is_keyword(Some(i), b"function") {
                continue;
            }
            let Some(name) = s.next_meaningful(i) else {
                continue;
            };
            if s.kind(name) != Kind::Ident || !s.at(name).value.eq_ignore_ascii_case(b"__construct")
            {
                continue;
            }
            let Some(open) = s.next_punct(name, &[b"("]) else {
                continue;
            };
            let Some(close) = s.match_forward(open) else {
                continue;
            };
            if !(open..=close).any(|j| s.at(j).value.contains(&b'\n')) {
                continue;
            }
            let parameters = find_parameters(s, open, close);
            if !parameters.iter().any(|&p| is_attributed_promoted(s, p)) {
                continue;
            }
            changed |= fix_parameter_list(s, open, close, &parameters);
        }
        changed
    }
}

fn fix_parameter_list(s: &mut Stream, open: usize, close: usize, parameters: &[Span]) -> bool {
    let mut changed = set_line_breaks(s, open + 1, 1);
    changed |= set_line_breaks(s, close - 1, 1);
    let mut previous_has_header = None;
    for &(start, end) in parameters {
        let separator = find_separator(s, start);
        let has_header = has_header(s, (separator.unwrap_or(start), end));
        if let (Some(separator), Some(previous)) = (separator, previous_has_header) {
            let line_breaks = if previous || has_header { 2 } else { 1 };
            changed |= set_line_breaks(s, separator, line_breaks);
        }
        previous_has_header = Some(has_header);
    }
    changed
}

/// The parameters between the parentheses at open and close, skipping nested
/// blocks.
fn find_parameters(s: &Stream, open: usize, close: usize) -> Vec<Span> {
    let mut parameters = Vec::new();
    let mut start = open + 1;
    let mut i = start;
    while i < close {
        if let Some(end) = block_end(s, i) {
            i = end + 1;
            continue;
        }
        if s.is_punct(Some(i), b",") {
            parameters.push((start, i - 1));
            start = i + 1;
        }
        i += 1;
    }
    if s.next_meaningful(start - 1)
        .is_some_and(|next| next < close)
    {
        parameters.push((start, close - 1));
    }
    parameters
}

/// The last token of an attribute or a bracketed block that starts at i.
fn block_end(s: &Stream, i: usize) -> Option<usize> {
    if s.kind(i) == Kind::AttributeStart {
        return s.attribute_end(i);
    }
    if s.is_any_punct(Some(i), &[b"(", b"[", b"{"]) {
        return s.match_forward(i);
    }
    None
}

fn is_promotion(s: &Stream, i: usize) -> bool {
    s.is_any_keyword(Some(i), PROMOTION_KEYWORDS)
}

fn is_attributed_promoted(s: &Stream, (start, end): Span) -> bool {
    (start..=end).any(|i| s.kind(i) == Kind::AttributeStart)
        && (start..=end).any(|i| is_promotion(s, i))
}

fn has_header(s: &Stream, (start, end): Span) -> bool {
    (start..=end).any(|i| s.kind(i) == Kind::AttributeStart || s.at(i).is_comment())
}

/// The first whitespace with a line break among the whitespace and comments at
/// start.
fn find_separator(s: &Stream, start: usize) -> Option<usize> {
    (start..s.len())
        .take_while(|&i| s.at(i).is_trivia())
        .find(|&i| is_line_break(s, i))
}

/// Sets the whitespace at i to that many line breaks, keeping the indentation
/// of its last line.
fn set_line_breaks(s: &mut Stream, i: usize, line_breaks: usize) -> bool {
    if !is_line_break(s, i) {
        return false;
    }
    let value = &s.at(i).value;
    let indent_start = value.iter().rposition(|&b| b == b'\n').map_or(0, |p| p + 1);
    let mut fixed = b"\n".repeat(line_breaks);
    fixed.extend_from_slice(&value[indent_start..]);
    if fixed == value.as_ref() {
        return false;
    }
    s.set_value(i, fixed);
    true
}

fn is_line_break(s: &Stream, i: usize) -> bool {
    i < s.len() && s.kind(i) == Kind::Whitespace && s.at(i).value.contains(&b'\n')
}
