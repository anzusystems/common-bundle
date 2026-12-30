use std::fs;
use std::path::{Path, PathBuf};

use anzu_ecs::MigrationPrimaryKeyFirst;
use ecs_rust::extend::{Fixer, Stream};

const UNSORTED: &str = "<?php\n$this->addSql('CREATE TABLE foo (name VARCHAR(255) NOT NULL, id INT UNSIGNED AUTO_INCREMENT NOT NULL, PRIMARY KEY(id))');\n";
const SORTED: &str = "<?php\n$this->addSql('CREATE TABLE foo (id INT UNSIGNED AUTO_INCREMENT NOT NULL, name VARCHAR(255) NOT NULL, PRIMARY KEY(id))');\n";

/// A src/Migrations directory with Version<n>.php for each n.
fn migrations(test: &str, versions: std::ops::RangeInclusive<u32>) -> PathBuf {
    let dir = std::env::temp_dir()
        .join(format!("anzu-ecs-{test}-{}", std::process::id()))
        .join("src/Migrations");
    let _ = fs::remove_dir_all(&dir);
    fs::create_dir_all(&dir).unwrap();
    for n in versions {
        fs::write(version(&dir, n), "").unwrap();
    }
    dir
}

fn version(dir: &Path, n: u32) -> PathBuf {
    dir.join(format!("Version2026010100{n:04}.php"))
}

fn fix(path: &Path, src: &str) -> String {
    let mut s = Stream::from_source(src.as_bytes());
    s.path = Some(path.to_path_buf());
    let fixer = MigrationPrimaryKeyFirst;
    if fixer.is_candidate(&s) {
        fixer.fix(&mut s);
    }
    String::from_utf8(s.render()).unwrap()
}

#[test]
fn moves_the_primary_key_first_in_the_last_migrations() {
    let dir = migrations("last", 1..=12);
    assert_eq!(fix(&version(&dir, 12), UNSORTED), SORTED);
    assert_eq!(fix(&version(&dir, 3), UNSORTED), SORTED);
    assert_eq!(fix(&version(&dir, 12), SORTED), SORTED);
}

#[test]
fn keeps_older_migrations_and_other_files() {
    let dir = migrations("older", 1..=12);
    assert_eq!(fix(&version(&dir, 2), UNSORTED), UNSORTED);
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
    let dir = migrations("heredoc", 1..=1);
    let src = "<?php\n$this->addSql(<<<SQL\nCREATE TABLE a (b INT, a INT, PRIMARY KEY(a))\nSQL);\n$this->addSql(\"CREATE TABLE c (d INT, c_id INT, PRIMARY KEY(c_id))\");\n$this->addSql('CREATE TABLE e (e INT, f INT)');\n";
    let want = "<?php\n$this->addSql(<<<SQL\nCREATE TABLE a (a INT, b INT, PRIMARY KEY(a))\nSQL);\n$this->addSql(\"CREATE TABLE c (c_id INT, d INT, PRIMARY KEY(c_id))\");\n$this->addSql('CREATE TABLE e (e INT, f INT)');\n";
    assert_eq!(fix(&version(&dir, 1), src), want);
}
