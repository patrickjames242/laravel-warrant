//! Starts the language server the way Zed does, with PHP and the launcher from
//! `launch::finder`, and checks that it answers. Skipped when no `php` is on
//! the PATH.

use std::io::{BufRead, BufReader, Read, Write};
use std::path::{Path, PathBuf};
use std::process::{Command, Stdio};

use zed_warrant::launch::finder;

/// The laravel-warrant repository, which has the server script in `bin/`.
fn repository() -> PathBuf {
    Path::new(env!("CARGO_MANIFEST_DIR")).join("../..").canonicalize().unwrap()
}

fn php() -> Option<String> {
    let found = Command::new("php").arg("-v").output().ok()?;
    found.status.success().then(|| "php".to_string())
}

/// Sends `initialize` to a server started under `root` and returns the
/// `serverInfo.name` it answers with, or the server's error output when it
/// exits instead.
fn initialize(root: &Path) -> Result<String, String> {
    let mut server = Command::new(php().unwrap())
        .args(["-r", &finder(root.to_str().unwrap())])
        .current_dir(std::env::temp_dir())
        .stdin(Stdio::piped())
        .stdout(Stdio::piped())
        .stderr(Stdio::piped())
        .spawn()
        .unwrap();

    let body = r#"{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"rootUri":null,"capabilities":{},"initializationOptions":{"vocabulary":"off"}}}"#;
    let mut stdin = server.stdin.take().unwrap();
    write!(stdin, "Content-Length: {}\r\n\r\n{}", body.len(), body).unwrap();
    stdin.flush().unwrap();

    let mut stdout = BufReader::new(server.stdout.take().unwrap());
    let mut length = None;
    loop {
        let mut line = String::new();
        if stdout.read_line(&mut line).unwrap() == 0 {
            drop(stdin);
            let mut error = String::new();
            server.stderr.take().unwrap().read_to_string(&mut error).unwrap();
            let status = server.wait().unwrap();
            return Err(format!("exited with {status}: {error}"));
        }
        let line = line.trim_end();
        if line.is_empty() {
            break;
        }
        if let Some(value) = line.strip_prefix("Content-Length: ") {
            length = Some(value.parse::<usize>().unwrap());
        }
    }

    let mut answer = vec![0; length.unwrap()];
    stdout.read_exact(&mut answer).unwrap();
    drop(stdin);
    server.kill().ok();
    server.wait().ok();

    let answer: serde_json::Value = serde_json::from_slice(&answer).unwrap();
    Ok(answer["result"]["serverInfo"]["name"].as_str().unwrap_or_default().to_string())
}

/// A scratch project directory, removed when dropped.
struct Project(PathBuf);

impl Project {
    fn new(name: &str) -> Self {
        let path = std::env::temp_dir().join(format!("zed-warrant-{name}-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&path);
        std::fs::create_dir_all(&path).unwrap();
        Project(path)
    }
}

impl Drop for Project {
    fn drop(&mut self) {
        let _ = std::fs::remove_dir_all(&self.0);
    }
}

#[test]
fn starts_the_script_in_the_repository() {
    if php().is_none() {
        return;
    }

    assert_eq!(initialize(&repository()).unwrap(), "warrant-language-server");
}

#[test]
fn starts_the_script_through_a_composer_proxy() {
    if php().is_none() {
        return;
    }

    let project = Project::new("proxy");
    let bin = project.0.join("vendor/bin");
    std::fs::create_dir_all(&bin).unwrap();
    let real = repository().join("bin/warrant-language-server");
    // The shape Composer writes: a PHP file with a shebang that includes the real script.
    std::fs::write(
        bin.join("warrant-language-server"),
        format!("#!/usr/bin/env php\n<?php\n\n$GLOBALS['_composer_bin_dir'] = __DIR__;\n\nreturn include {:?};\n", real.to_str().unwrap()),
    )
    .unwrap();

    assert_eq!(initialize(&project.0).unwrap(), "warrant-language-server");
}

#[test]
fn says_where_it_looked_when_there_is_no_script() {
    if php().is_none() {
        return;
    }

    let project = Project::new("empty");
    let error = initialize(&project.0).unwrap_err();

    assert!(error.contains("exit status: 1"), "{error}");
    assert!(error.contains("No warrant-language-server script was found under"), "{error}");
    assert!(error.contains(project.0.to_str().unwrap()), "{error}");
}
