//! How the Warrant language server is started for a project, kept apart from
//! Zed's API so it can be tested without Zed.
//!
//! The server is a PHP script that ships with laravel-warrant. It is always
//! handed to PHP, never executed itself: the Composer proxy in `vendor/bin` is a
//! PHP file, and that is the one form that runs the same way on every platform.

use serde_json::{json, Map, Value};

/// Where the server script is looked for, relative to the project root: the
/// Composer proxy, the script inside the installed package, and the script in
/// the laravel-warrant repository itself.
pub const SERVER_CANDIDATES: [&str; 3] = [
    "vendor/bin/warrant-language-server",
    "vendor/patrickhanna/laravel-warrant/bin/warrant-language-server",
    "bin/warrant-language-server",
];

/// What the user's `lsp.warrant` settings say about starting the server.
#[derive(Debug, Default, Clone, PartialEq, Eq)]
pub struct LaunchSettings {
    /// `lsp.warrant.binary.path`: the PHP executable.
    pub php: Option<String>,
    /// `lsp.warrant.binary.arguments`: what PHP is given, in place of the
    /// script found in the project.
    pub arguments: Option<Vec<String>>,
}

/// The program and arguments that start the server.
#[derive(Debug, Clone, PartialEq, Eq)]
pub struct Launch {
    pub command: String,
    pub args: Vec<String>,
}

/// How to start the server for the project at `root`.
///
/// PHP is the configured executable, or else the `php` on the project's `PATH`
/// as `which_php` finds it. PHP is given the configured arguments when there
/// are some, and otherwise a short program that runs the first of
/// [`SERVER_CANDIDATES`] that exists. The script is found by PHP rather than
/// here because Zed lets an extension read only the files it has indexed, and
/// it leaves an ignored `vendor/` unindexed.
pub fn launch(settings: &LaunchSettings, root: &str, which_php: Option<String>) -> Result<Launch, String> {
    let command = match settings.php.as_deref().map(str::trim) {
        Some(php) if !php.is_empty() => php.to_string(),
        _ => which_php.ok_or_else(|| {
            "PHP was not found on the PATH. Install PHP 8.2 or later, or set lsp.warrant.binary.path to the PHP executable.".to_string()
        })?,
    };

    let args = match &settings.arguments {
        Some(arguments) if !arguments.is_empty() => arguments.clone(),
        _ => vec!["-r".to_string(), finder(root)],
    };

    Ok(Launch { command, args })
}

/// A PHP program that runs the first of [`SERVER_CANDIDATES`] under `root`
/// that exists, as though PHP had been started with it, and otherwise says
/// where it looked and exits with 1.
///
/// The script names itself by `__FILE__` to run itself again for the running
/// application's schemas, so requiring it serves exactly as running it does.
pub fn finder(root: &str) -> String {
    let candidates = SERVER_CANDIDATES
        .iter()
        .map(|candidate| php_string(&format!("{}/{}", root.trim_end_matches(['/', '\\']), candidate)))
        .collect::<Vec<_>>()
        .join(", ");

    format!(
        "foreach ([{candidates}] as $script) {{ if (is_file($script)) {{ $argv = $_SERVER['argv'] = [$script]; $argc = $_SERVER['argc'] = 1; require $script; exit(0); }} }} \
         fwrite(STDERR, 'No warrant-language-server script was found under ' . {root} . '. Install laravel-warrant with Composer, or set lsp.warrant.binary.arguments to the script.' . PHP_EOL); exit(1);",
        root = php_string(root),
    )
}

/// `text` as a single-quoted PHP string.
fn php_string(text: &str) -> String {
    format!("'{}'", text.replace('\\', "\\\\").replace('\'', "\\'"))
}

/// The options the server is initialized with: the user's
/// `lsp.warrant.initialization_options` over a default vocabulary of `auto`,
/// with the two requests Zed needs the server to answer itself.
///
/// - `usageRequests`: Zed has no client of its own for Warrant's usages, so the
///   server answers the standard references, rename, highlight and code lens
///   requests.
/// - `ruleTextTokens`: Zed highlights the Warrant inside a PHP file only by the
///   server's semantic tokens, so those carry every token of its rule text.
pub fn initialization_options(user: Option<Value>) -> Value {
    let mut options = Map::new();
    options.insert("vocabulary".to_string(), json!("auto"));

    if let Some(Value::Object(user)) = user {
        options.extend(user);
    }

    options.insert("usageRequests".to_string(), json!(true));
    options.insert("ruleTextTokens".to_string(), json!(true));

    Value::Object(options)
}

#[cfg(test)]
mod tests {
    use super::*;

    fn found_php() -> Option<String> {
        Some("/usr/bin/php".to_string())
    }

    #[test]
    fn runs_the_php_on_the_path_with_the_finder() {
        let launch = launch(&LaunchSettings::default(), "/projects/app", found_php()).unwrap();

        assert_eq!(launch.command, "/usr/bin/php");
        assert_eq!(launch.args, vec!["-r".to_string(), finder("/projects/app")]);
    }

    #[test]
    fn prefers_the_configured_php() {
        let settings = LaunchSettings { php: Some("/opt/php83/bin/php".to_string()), arguments: None };

        assert_eq!(launch(&settings, "/projects/app", found_php()).unwrap().command, "/opt/php83/bin/php");
    }

    #[test]
    fn a_blank_configured_php_is_no_php_configured() {
        let settings = LaunchSettings { php: Some("  ".to_string()), arguments: None };

        assert_eq!(launch(&settings, "/projects/app", found_php()).unwrap().command, "/usr/bin/php");
    }

    #[test]
    fn says_how_to_fix_a_missing_php() {
        let error = launch(&LaunchSettings::default(), "/projects/app", None).unwrap_err();

        assert!(error.contains("lsp.warrant.binary.path"), "{error}");
    }

    #[test]
    fn a_configured_php_needs_none_on_the_path() {
        let settings = LaunchSettings { php: Some("php8.3".to_string()), arguments: None };

        assert_eq!(launch(&settings, "/projects/app", None).unwrap().command, "php8.3");
    }

    #[test]
    fn hands_php_the_configured_arguments_in_place_of_the_finder() {
        let settings = LaunchSettings { php: None, arguments: Some(vec!["tools/warrant-language-server".to_string()]) };

        assert_eq!(launch(&settings, "/projects/app", found_php()).unwrap().args, vec!["tools/warrant-language-server"]);
    }

    #[test]
    fn empty_configured_arguments_leave_the_finder() {
        let settings = LaunchSettings { php: None, arguments: Some(vec![]) };

        assert_eq!(launch(&settings, "/projects/app", found_php()).unwrap().args[0], "-r");
    }

    #[test]
    fn the_finder_looks_in_each_candidate_in_order() {
        let code = finder("/projects/app/");
        let positions: Vec<usize> = SERVER_CANDIDATES
            .iter()
            .map(|candidate| code.find(&format!("'/projects/app/{candidate}'")).expect(candidate))
            .collect();

        assert!(positions.windows(2).all(|pair| pair[0] < pair[1]), "{code}");
    }

    #[test]
    fn the_finder_quotes_a_root_holding_quotes_and_backslashes() {
        let code = finder(r"C:\Users\o'neil\app");

        assert!(code.contains(r"'C:\\Users\\o\'neil\\app/vendor/bin/warrant-language-server'"), "{code}");
    }

    #[test]
    fn initialization_options_default_to_auto_vocabulary() {
        assert_eq!(
            initialization_options(None),
            json!({ "vocabulary": "auto", "usageRequests": true, "ruleTextTokens": true }),
        );
    }

    #[test]
    fn initialization_options_keep_what_the_user_sets() {
        let options = initialization_options(Some(json!({ "vocabulary": "static", "other": 1 })));

        assert_eq!(options["vocabulary"], "static");
        assert_eq!(options["other"], 1);
    }

    #[test]
    fn initialization_options_always_ask_for_what_zed_needs() {
        let options = initialization_options(Some(json!({ "usageRequests": false, "ruleTextTokens": false })));

        assert_eq!(options["usageRequests"], true);
        assert_eq!(options["ruleTextTokens"], true);
    }

    #[test]
    fn initialization_options_that_are_not_an_object_are_ignored() {
        assert_eq!(initialization_options(Some(json!("static")))["vocabulary"], "auto");
    }
}
