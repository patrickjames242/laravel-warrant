//! The Zed extension for Warrant: it starts the Warrant language server that
//! ships with laravel-warrant, for `.warrant` files and, once enabled for PHP,
//! for the Warrant inside PHP files.

pub mod launch;

use launch::{initialization_options, LaunchSettings};
use zed_extension_api::{self as zed, serde_json::Value, settings::LspSettings, LanguageServerId, Worktree};

/// The language server's name in `extension.toml` and in `lsp` settings.
const SERVER: &str = "warrant";

struct WarrantExtension;

impl zed::Extension for WarrantExtension {
    fn new() -> Self {
        Self
    }

    fn language_server_command(&mut self, _id: &LanguageServerId, worktree: &Worktree) -> zed::Result<zed::Command> {
        let binary = LspSettings::for_worktree(SERVER, worktree).ok().and_then(|settings| settings.binary);
        let settings = LaunchSettings {
            php: binary.as_ref().and_then(|binary| binary.path.clone()),
            arguments: binary.as_ref().and_then(|binary| binary.arguments.clone()),
        };
        let launch = launch::launch(&settings, &worktree.root_path(), worktree.which("php"))?;
        let mut env = worktree.shell_env();
        env.extend(binary.and_then(|binary| binary.env).unwrap_or_default());

        Ok(zed::Command { command: launch.command, args: launch.args, env })
    }

    fn language_server_initialization_options(&mut self, _id: &LanguageServerId, worktree: &Worktree) -> zed::Result<Option<Value>> {
        let user = LspSettings::for_worktree(SERVER, worktree).ok().and_then(|settings| settings.initialization_options);

        Ok(Some(initialization_options(user)))
    }
}

zed::register_extension!(WarrantExtension);
