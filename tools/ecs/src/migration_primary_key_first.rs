use std::fs;
use std::path::Path;
use std::sync::LazyLock;

use ecs_rust::extend::{Fixer, Kind, Stream};
use regex::{Captures, Regex};

use crate::SOURCE_BASE;

const LAST_MIGRATIONS_COUNT: usize = 10;
/// The characters PHP's trim() removes.
const PHP_TRIM: &[char] = &[' ', '\t', '\n', '\r', '\0', '\x0B'];

static CREATE_TABLE: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"(?i)CREATE\s+TABLE\s+\S+\s*\((.+)\)").unwrap());
static PRIMARY_KEY: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"(?i-u)PRIMARY\s+KEY\s*\((\w+)\)").unwrap());
static COLUMN: LazyLock<Regex> = LazyLock::new(|| Regex::new(r"(?:[^,(]+|\([^)]*\))+").unwrap());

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
        s.path.as_deref().is_some_and(is_last_migration) && s.index().has_kind(Kind::String)
    }

    fn fix(&self, s: &mut Stream) -> bool {
        let mut changed = false;
        for i in 0..s.len() {
            if s.kind(i) != Kind::String {
                continue;
            }
            // the PHP fixer reads the SQL as a UnicodeString, which needs valid UTF-8
            let Ok(content) = std::str::from_utf8(&s.at(i).value) else {
                continue;
            };
            let upper = content.to_ascii_uppercase();
            if !upper.contains("CREATE TABLE") || !upper.contains("PRIMARY KEY") {
                continue;
            }
            let fixed = CREATE_TABLE.replace_all(content, |m: &Captures| fix_columns(&m[0], &m[1]));
            if fixed != content {
                let fixed = fixed.into_owned().into_bytes();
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
fn fix_columns(full: &str, columns: &str) -> String {
    let parts: Vec<&str> = COLUMN
        .find_iter(columns)
        .map(|m| m.as_str().trim_matches(PHP_TRIM))
        .collect();
    let Some(key) = parts.iter().find_map(|part| {
        PRIMARY_KEY
            .captures(part)
            .map(|c| c.get(1).unwrap().as_str())
    }) else {
        return full.to_string();
    };
    let name = Regex::new(&format!(r"(?i-u)^\s*{}\b", regex::escape(key))).unwrap();
    let Some(index) = parts.iter().position(|part| name.is_match(part)) else {
        return full.to_string();
    };
    if index == 0 {
        return full.to_string();
    }
    let mut reordered = vec![parts[index]];
    reordered.extend(
        parts
            .iter()
            .enumerate()
            .filter(|&(i, _)| i != index)
            .map(|(_, part)| *part),
    );
    full.replace(columns, &reordered.join(", "))
}
