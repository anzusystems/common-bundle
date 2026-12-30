use std::fs;
use std::path::{Path, PathBuf};

use anzu_ecs::MigrationPrimaryKeyFirst;
use ecs_rust::extend::{Fixer, Stream};

const UNSORTED: &str = "<?php\n$this->addSql('CREATE TABLE foo (name VARCHAR(255) NOT NULL, id INT UNSIGNED AUTO_INCREMENT NOT NULL, PRIMARY KEY(id))');\n";
const SORTED: &str = "<?php\n$this->addSql('CREATE TABLE foo (id INT UNSIGNED AUTO_INCREMENT NOT NULL, name VARCHAR(255) NOT NULL, PRIMARY KEY(id))');\n";

/// A src/Migrations directory with Version<n>.php for each n, removed at the end of the test.
struct Migrations {
    root: PathBuf,
    dir: PathBuf,
}

impl Migrations {
    fn new(test: &str, versions: std::ops::RangeInclusive<u32>) -> Self {
        let root = std::env::temp_dir().join(format!("anzu-ecs-{test}-{}", std::process::id()));
        let dir = root.join("src/Migrations");
        let _ = fs::remove_dir_all(&root);
        fs::create_dir_all(&dir).unwrap();
        for n in versions {
            fs::write(version(&dir, n), "").unwrap();
        }
        Self { root, dir }
    }
}

impl Drop for Migrations {
    fn drop(&mut self) {
        let _ = fs::remove_dir_all(&self.root);
    }
}

fn version(dir: &Path, n: u32) -> PathBuf {
    dir.join(format!("Version2026010100{n:04}.php"))
}

fn fix(path: &Path, src: &str) -> String {
    String::from_utf8(fix_bytes(path, src.as_bytes())).unwrap()
}

fn fix_bytes(path: &Path, src: &[u8]) -> Vec<u8> {
    let mut s = Stream::from_source(src);
    s.path = Some(path.to_path_buf());
    let fixer = MigrationPrimaryKeyFirst;
    let changed = fixer.is_candidate(&s) && fixer.fix(&mut s);
    let out = s.render();
    assert_eq!(
        changed,
        out != src,
        "fix() reports a change only when it changed the code"
    );
    out
}

#[test]
fn moves_the_primary_key_first_in_the_last_migrations() {
    let m = Migrations::new("last", 1..=12);
    let dir = &m.dir;
    assert_eq!(fix(&version(dir, 12), UNSORTED), SORTED);
    assert_eq!(fix(&version(dir, 3), UNSORTED), SORTED);
    assert_eq!(fix(&version(dir, 12), SORTED), SORTED);
}

#[test]
fn keeps_older_migrations_and_other_files() {
    let m = Migrations::new("older", 1..=12);
    let dir = &m.dir;
    assert_eq!(fix(&version(dir, 2), UNSORTED), UNSORTED);
    assert_eq!(
        fix(Path::new("/app/src/Entity/Foo.php"), UNSORTED),
        UNSORTED
    );
    let s = Stream::from_source(UNSORTED.as_bytes());
    assert!(
        !MigrationPrimaryKeyFirst.is_candidate(&s),
        "a stream without a path"
    );
}

#[test]
fn reads_heredocs_and_several_statements() {
    let m = Migrations::new("heredoc", 1..=1);
    let dir = &m.dir;
    let src = "<?php\n$this->addSql(<<<SQL\nCREATE TABLE a (b INT, a INT, PRIMARY KEY(a))\nSQL);\n$this->addSql(\"CREATE TABLE c (d INT, c_id INT, PRIMARY KEY(c_id))\");\n$this->addSql('CREATE TABLE e (e INT, f INT)');\n";
    let want = "<?php\n$this->addSql(<<<SQL\nCREATE TABLE a (a INT, b INT, PRIMARY KEY(a))\nSQL);\n$this->addSql(\"CREATE TABLE c (c_id INT, d INT, PRIMARY KEY(c_id))\");\n$this->addSql('CREATE TABLE e (e INT, f INT)');\n";
    assert_eq!(fix(&version(dir, 1), src), want);
    assert_eq!(fix(&version(dir, 1), want), want);
}

#[test]
fn finds_the_key_column_by_its_whole_name() {
    let m = Migrations::new("name", 1..=1);
    let src = "<?php\n$this->addSql('CREATE TABLE foo (id_old INT, name INT, id INT, PRIMARY KEY(id))');\n";
    let want = "<?php\n$this->addSql('CREATE TABLE foo (id INT, id_old INT, name INT, PRIMARY KEY(id))');\n";
    assert_eq!(fix(&version(&m.dir, 1), src), want);
}

/// The PHP fixer throws on SQL that is not UTF-8, the port leaves it as it is.
#[test]
fn keeps_a_string_that_is_not_utf8() {
    let m = Migrations::new("latin1", 1..=1);
    let src =
        b"<?php\n$this->addSql('CREATE TABLE foo (n\xE1zov INT, id INT, PRIMARY KEY(id))');\n";
    assert_eq!(fix_bytes(&version(&m.dir, 1), src), src);
}
