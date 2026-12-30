use std::fs;
use std::path::Path;
use std::sync::LazyLock;

use ecs_rust::extend::{Fixer, Kind, Stream};
use regex::bytes::{Captures, Regex};

use crate::SOURCE_BASE;

const LAST_MIGRATIONS_COUNT: usize = 10;

static CREATE_TABLE: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"(?i)CREATE\s+TABLE\s+\S+\s*\((.+)\)").unwrap());
static PRIMARY_KEY: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"(?i-u)PRIMARY\s+KEY\s*\((\w+)\)").unwrap());
static COLUMN: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"(?-u)(?:[^,(]+|\([^)]*\))+").unwrap());

/// Port of MigrationPrimaryKeyFirstFixer: in the CREATE TABLE statements of the
/// last migrations, the primary key column comes first.
#[derive(Default)]
pub struct MigrationPrimaryKeyFirst;

impl Fixer for MigrationPrimaryKeyFirst {
    fn name(&self) -> &'static str {
        r"AnzuSystems\CommonBundle\CodingStandard\Fixer\MigrationPrimaryKeyFirstFixer"
    }

    fn source_url(&self) -> String {
        format!("{SOURCE_BASE}MigrationPrimaryKeyFirstFixer.php")
    }

    fn priority(&self) -> i32 {
        0
    }

    fn is_candidate(&self, s: &Stream) -> bool {
        s.path.as_deref().is_some_and(is_last_migration)
            && (0..s.len()).any(|i| s.kind(i) == Kind::String)
    }

    fn fix(&self, s: &mut Stream) -> bool {
        if !self.is_candidate(s) {
            return false;
        }
        let mut changed = false;
        for i in 0..s.len() {
            if s.kind(i) != Kind::String {
                continue;
            }
            let content = &s.at(i).value;
            let upper = content.to_ascii_uppercase();
            if !contains(&upper, b"CREATE TABLE") || !contains(&upper, b"PRIMARY KEY") {
                continue;
            }
            let fixed = CREATE_TABLE.replace_all(content, |m: &Captures| fix_columns(&m[0], &m[1]));
            if fixed.as_ref() != content.as_ref() {
                let fixed = fixed.into_owned();
                s.set_value(i, fixed);
                changed = true;
            }
        }
        changed
    }
}

/// One of the last migrations in its directory, by file name.
fn is_last_migration(path: &Path) -> bool {
    if !path.to_string_lossy().contains("src/Migrations/") {
        return false;
    }
    let (Some(dir), Some(name)) = (path.parent(), path.file_name()) else {
        return false;
    };
    let Ok(entries) = fs::read_dir(dir) else {
        return false;
    };
    let mut migrations: Vec<_> = entries
        .filter_map(|entry| entry.ok()?.file_name().into_string().ok())
        .filter(|file| file.starts_with("Version") && file.ends_with(".php"))
        .collect();
    migrations.sort();
    let last = &migrations[migrations.len().saturating_sub(LAST_MIGRATIONS_COUNT)..];
    last.iter().any(|file| name == file.as_str())
}

/// The CREATE TABLE statement with its primary key column first.
fn fix_columns(full: &[u8], columns: &[u8]) -> Vec<u8> {
    let parts: Vec<&[u8]> = COLUMN
        .find_iter(columns)
        .map(|m| php_trim(m.as_bytes()))
        .collect();
    let Some(key) = parts.iter().find_map(|part| {
        PRIMARY_KEY
            .captures(part)
            .map(|c| c.get(1).unwrap().as_bytes())
    }) else {
        return full.to_vec();
    };
    let key = String::from_utf8_lossy(key);
    let name = Regex::new(&format!(r"(?i-u)^\s*{}\b", regex::escape(&key))).unwrap();
    let Some(index) = parts.iter().position(|part| name.is_match(part)) else {
        return full.to_vec();
    };
    if index == 0 {
        return full.to_vec();
    }
    let mut reordered = vec![parts[index]];
    reordered.extend(
        parts
            .iter()
            .enumerate()
            .filter(|&(i, _)| i != index)
            .map(|(_, part)| *part),
    );
    replace_all(full, columns, &reordered.join(&b", "[..]))
}

fn contains(haystack: &[u8], needle: &[u8]) -> bool {
    haystack.windows(needle.len()).any(|w| w == needle)
}

/// PHP's str_replace().
fn replace_all(haystack: &[u8], from: &[u8], to: &[u8]) -> Vec<u8> {
    let mut out = Vec::with_capacity(haystack.len());
    let mut i = 0;
    while i < haystack.len() {
        if haystack[i..].starts_with(from) {
            out.extend_from_slice(to);
            i += from.len();
        } else {
            out.push(haystack[i]);
            i += 1;
        }
    }
    out
}

/// PHP's trim(): " \t\n\r\0\x0B".
fn php_trim(s: &[u8]) -> &[u8] {
    let is_space = |b: &u8| matches!(b, b' ' | b'\t' | b'\n' | b'\r' | b'\0' | b'\x0B');
    let start = s.iter().position(|b| !is_space(b)).unwrap_or(s.len());
    let end = s
        .iter()
        .rposition(|b| !is_space(b))
        .map_or(start, |e| e + 1);
    &s[start..end]
}
