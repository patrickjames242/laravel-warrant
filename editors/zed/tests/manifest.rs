//! The extension's manifest and language config agree with each other and with
//! what the code expects.

use std::path::Path;

fn read(path: &str) -> toml::Table {
    let text = std::fs::read_to_string(Path::new(env!("CARGO_MANIFEST_DIR")).join(path)).unwrap();
    text.parse::<toml::Table>().unwrap()
}

#[test]
fn the_server_serves_the_language_the_config_declares_and_php_on_request() {
    let manifest = read("extension.toml");
    let config = read("languages/warrant/config.toml");
    let server = &manifest["language_servers"]["warrant"];
    let language = config["name"].as_str().unwrap();

    assert_eq!(server["languages"].as_array().unwrap(), &vec![toml::Value::from(language), toml::Value::from("PHP")]);
    assert_eq!(server["opt_in_languages"].as_array().unwrap(), &vec![toml::Value::from("PHP")]);
    assert_eq!(server["language_ids"][language].as_str(), Some("warrant"));
}

#[test]
fn the_language_uses_the_grammar_the_manifest_fetches() {
    let manifest = read("extension.toml");
    let config = read("languages/warrant/config.toml");
    let grammar = config["grammar"].as_str().unwrap();

    assert!(manifest["grammars"].as_table().unwrap().contains_key(grammar));
    assert_eq!(manifest["grammars"][grammar]["path"].as_str(), Some("editors/tree-sitter-warrant"));
}

#[test]
fn the_crate_and_the_extension_have_one_version() {
    assert_eq!(read("extension.toml")["version"].as_str(), Some(env!("CARGO_PKG_VERSION")));
}

#[test]
fn the_extension_api_is_the_version_the_manifest_names() {
    let cargo = read("Cargo.toml");

    assert_eq!(read("extension.toml")["lib"]["version"].as_str(), cargo["dependencies"]["zed_extension_api"].as_str());
}

#[test]
fn quotes_are_not_closed_inside_the_scopes_the_overrides_query_names() {
    let config = read("languages/warrant/config.toml");
    let overrides = std::fs::read_to_string(Path::new(env!("CARGO_MANIFEST_DIR")).join("languages/warrant/overrides.scm")).unwrap();

    for bracket in config["brackets"].as_array().unwrap() {
        for scope in bracket.get("not_in").and_then(|scopes| scopes.as_array()).into_iter().flatten() {
            assert!(overrides.contains(&format!("@{}", scope.as_str().unwrap())), "overrides.scm has no @{scope} scope");
        }
    }
}

#[test]
fn the_icon_theme_gives_the_language_s_files_the_warrant_icon() {
    let root = Path::new(env!("CARGO_MANIFEST_DIR"));
    let config = read("languages/warrant/config.toml");
    let theme: serde_json::Value = serde_json::from_str(&std::fs::read_to_string(root.join("icon_themes/warrant.json")).unwrap()).unwrap();
    let theme = &theme["themes"][0];

    for suffix in config["path_suffixes"].as_array().unwrap() {
        let key = theme["file_suffixes"][suffix.as_str().unwrap()].as_str().unwrap();
        let path = theme["file_icons"][key]["path"].as_str().unwrap();

        assert!(root.join(path).is_file(), "{path} is not a file");
    }
}
