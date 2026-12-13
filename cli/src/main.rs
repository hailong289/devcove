use std::io::{self, Write};
use std::path::{Path, PathBuf};
use std::process::{Command, ExitCode};
use std::time::Duration;

use clap::{Parser, Subcommand};
use devcove_core::{config, docker, stack};

const EMBEDDED_STACK: &[u8] = include_bytes!(env!("DEVCOVE_STACK_TAR_PATH"));
const CLI_VERSION: &str = env!("CARGO_PKG_VERSION");

#[derive(Parser)]
#[command(
    name = "devcove",
    version = CLI_VERSION,
    about = "Devcove — zero-clone local PHP development environment powered by Docker"
)]
struct Cli {
    #[command(subcommand)]
    command: Commands,
}

#[derive(Subcommand)]
enum Commands {
    /// Initialize Devcove stack and bind your PHP projects folder
    Init {
        /// Folder containing your PHP projects (defaults to current working directory)
        source_dir: Option<PathBuf>,
        /// Create the source directory if it does not exist yet
        #[arg(long)]
        create: bool,
        /// Skip registering the OS hosts helper
        #[arg(long)]
        skip_hosts: bool,
    },
    /// Start Devcove (Manager + DNS); starts Docker and pulls missing pre-built images automatically
    Up {
        /// Optional source folder to initialize or update before starting
        #[arg(long)]
        source: Option<PathBuf>,
        /// Pull latest pre-built images before starting
        #[arg(long)]
        pull: bool,
        /// Build images locally before starting
        #[arg(long)]
        build: bool,
        /// Do not wait for Manager HTTP readiness on 127.0.0.1:8080
        #[arg(long)]
        no_wait: bool,
        /// Do not automatically start Docker if the daemon is stopped
        #[arg(long)]
        no_start_docker: bool,
    },
    /// Manage the local Docker engine
    Docker {
        #[command(subcommand)]
        action: DockerAction,
    },
    /// Stop all running Devcove containers without removing them
    Stop,
    /// Restart Devcove containers
    Restart,
    /// Stop and remove Devcove containers/network (database volumes are preserved)
    Down {
        /// Skip confirmation prompt
        #[arg(short = 'y', long)]
        yes: bool,
    },
    /// Show Docker, Manager, and service container status
    Status {
        /// Output machine-readable JSON
        #[arg(long)]
        json: bool,
    },
    /// Open Server Manager in the default web browser
    Open,
    /// Show or follow logs for a stack service
    Logs {
        /// Compose service name (default: manager)
        #[arg(default_value = "manager")]
        service: String,
        /// Stream logs continuously
        #[arg(short = 'f', long)]
        follow: bool,
        /// Number of lines to show from the end of the logs
        #[arg(long, default_value_t = 200)]
        tail: usize,
    },
    /// Open an interactive shell inside a running service container
    Shell {
        /// Compose service name (e.g. php-8.5, nginx, mysql, manager)
        service: String,
    },
    /// Sync bundled stack files and pull the latest pre-built Docker images
    Update {
        /// Only pull images without syncing embedded stack files
        #[arg(long)]
        pull_only: bool,
    },
    /// Read or modify Devcove configuration
    Config {
        #[command(subcommand)]
        action: ConfigAction,
    },
    /// Check Docker, Compose, port 8080, and stack configuration
    Doctor {
        /// Output machine-readable JSON
        #[arg(long)]
        json: bool,
    },
    /// Print CLI version and embedded stack hash
    Version,
}

#[derive(Subcommand)]
enum DockerAction {
    /// Start the local Docker engine (Docker Desktop, OrbStack, Rancher Desktop, Colima) and wait until ready
    Start {
        /// Maximum seconds to wait for the Docker daemon to become ready
        #[arg(long, default_value_t = 120)]
        timeout: u64,
        /// Launch Docker without waiting for the daemon to respond
        #[arg(long)]
        no_wait: bool,
    },
}

#[derive(Subcommand)]
enum ConfigAction {
    /// Read a configuration value (e.g. `source`, `stack`)
    Get {
        /// Key to inspect (`source`, `stack`, or omit for all)
        key: Option<String>,
    },
    /// Update a configuration value
    Set {
        /// Configuration key (`source`)
        key: String,
        /// New value
        value: String,
    },
}

fn main() -> ExitCode {
    let cli = Cli::parse();
    match run(cli) {
        Ok(()) => ExitCode::SUCCESS,
        Err(msg) => {
            eprintln!("Error: {msg}");
            ExitCode::FAILURE
        }
    }
}

fn run(cli: Cli) -> Result<(), String> {
    match cli.command {
        Commands::Version => cmd_version(),
        Commands::Init {
            source_dir,
            create,
            skip_hosts,
        } => cmd_init(source_dir, create, skip_hosts),
        Commands::Up {
            source,
            pull,
            build,
            no_wait,
            no_start_docker,
        } => cmd_up(source, pull, build, no_wait, no_start_docker),
        Commands::Docker { action } => cmd_docker(action),
        Commands::Stop => cmd_simple_compose("stop"),
        Commands::Restart => cmd_simple_compose("restart"),
        Commands::Down { yes } => cmd_down(yes),
        Commands::Status { json } => cmd_status(json),
        Commands::Open => cmd_open(),
        Commands::Logs {
            service,
            follow,
            tail,
        } => cmd_logs(&service, follow, tail),
        Commands::Shell { service } => cmd_shell(&service),
        Commands::Update { pull_only } => cmd_update(pull_only),
        Commands::Config { action } => cmd_config(action),
        Commands::Doctor { json } => cmd_doctor(json),
    }
}

fn embedded_version() -> String {
    stack::read_tar_gz_version(EMBEDDED_STACK).unwrap_or_else(|_| "unknown".to_string())
}

fn require_stack_dir() -> Result<PathBuf, String> {
    stack::stack_dir().ok_or_else(|| "could not determine home directory for stack".to_string())
}

fn require_initialized_stack() -> Result<PathBuf, String> {
    let dir = require_stack_dir()?;
    if !docker::is_project_dir(&dir) {
        return Err(format!(
            "Devcove stack is not initialized at {}.\nRun `devcove init <path-to-your-projects>` first.",
            dir.display()
        ));
    }
    Ok(dir)
}

fn resolve_source_path(input: Option<PathBuf>, create: bool) -> Result<PathBuf, String> {
    let raw = match input {
        Some(p) => p,
        None => std::env::current_dir().map_err(|e| format!("could not read current directory: {e}"))?,
    };
    if !raw.exists() {
        if create {
            std::fs::create_dir_all(&raw)
                .map_err(|e| format!("could not create directory {}: {e}", raw.display()))?;
        } else {
            return Err(format!(
                "source directory does not exist: {} (pass --create to create it)",
                raw.display()
            ));
        }
    }
    if !raw.is_dir() {
        return Err(format!("not a directory: {}", raw.display()));
    }
    std::fs::canonicalize(&raw).map_err(|e| format!("could not resolve {}: {e}", raw.display()))
}

fn current_source_dir(stack_path: &Path) -> Option<PathBuf> {
    if let Some(from_env) = stack::get_env(stack_path, "SOURCE_DIR") {
        let p = PathBuf::from(from_env);
        if !p.as_os_str().is_empty() {
            return Some(p);
        }
    }
    config::default_config_path()
        .and_then(|p| config::load(&p).source_dir)
}

fn save_source_config(stack_path: &Path, source: &Path) -> Result<(), String> {
    let env_str = stack::env_path(source);
    stack::set_env(stack_path, &[("SOURCE_DIR", &env_str)])
        .map_err(|e| format!("failed to write SOURCE_DIR to .env: {e}"))?;
    stack::ensure_default_project_name(stack_path)
        .map_err(|e| format!("failed to ensure COMPOSE_PROJECT_NAME in .env: {e}"))?;
    if let Some(cfg_path) = config::default_config_path() {
        let mut cfg = config::load(&cfg_path);
        cfg.source_dir = Some(source.to_path_buf());
        config::save(&cfg_path, &cfg)
            .map_err(|e| format!("failed to save config {}: {e}", cfg_path.display()))?;
    }
    Ok(())
}

fn setup_hosts_helper(stack_path: &Path) {
    if cfg!(windows) {
        let script = stack_path.join("scripts/hosts/ensure_hosts_env.ps1");
        if script.is_file() {
            let status = Command::new("powershell.exe")
                .args(["-NoProfile", "-ExecutionPolicy", "Bypass", "-File"])
                .arg(&script)
                .status();
            if !status.is_ok_and(|s| s.success()) {
                eprintln!("Warning: hosts helper setup failed; you can run {} manually later.", script.display());
            }
        }
    } else if cfg!(target_os = "macos") {
        let script = stack_path.join("scripts/hosts/ensure_hosts_env.sh");
        if script.is_file() {
            let status = Command::new("bash").arg(&script).status();
            if !status.is_ok_and(|s| s.success()) {
                eprintln!("Warning: hosts helper setup failed; you can run {} manually later.", script.display());
            }
        }
    } else {
        println!(
            "Tip (Linux/WSL): run `{}` when you want automatic /etc/hosts syncing.",
            stack_path.join("scripts/hosts/add_hostname.sh --watch").display()
        );
    }
}

fn cmd_version() -> Result<(), String> {
    let stack_ver = embedded_version();
    println!("devcove {CLI_VERSION} (stack {stack_ver})");
    Ok(())
}

fn cmd_init(source_dir: Option<PathBuf>, create: bool, skip_hosts: bool) -> Result<(), String> {
    let source = resolve_source_path(source_dir, create)?;
    let target = require_stack_dir()?;
    let updated = stack::install_tar_gz(EMBEDDED_STACK, &target)
        .map_err(|e| format!("failed to install bundled stack to {}: {e}", target.display()))?;
    save_source_config(&target, &source)?;

    println!(
        "{} Devcove stack at {}",
        if updated { "Installed" } else { "Verified" },
        target.display()
    );
    println!("Source directory: {}", source.display());

    if !skip_hosts {
        setup_hosts_helper(&target);
    }

    println!("\nNext step: run `devcove up` to start Server Manager.");
    Ok(())
}

fn format_docker_start_error(err: String) -> String {
    if err == "docker_app_not_found" {
        return "Could not find Docker Desktop, OrbStack, Rancher Desktop, or Colima. Start Docker manually and try again.".to_string();
    }
    if err == "docker_admin_required" {
        return "Starting the Windows Docker Engine service requires Administrator privileges. Open an Administrator terminal and run `Start-Service docker` (or `devcove docker start`), then try again.".to_string();
    }
    if err == "docker_manual" {
        if cfg!(windows) {
            return "Could not start Docker automatically. Start Docker Desktop, run `Start-Service docker` in an Administrator terminal (for Windows Docker Engine), or start Docker inside WSL2, then try again.".to_string();
        }
        return "Automatic Docker start is not available on this Linux setup. Start Docker manually (for example, `sudo systemctl start docker` or `sudo service docker start`) and try again.".to_string();
    }
    if err == "docker_engine_timeout" {
        return "Timed out waiting for Docker daemon to become ready. Check Docker Desktop / OrbStack and try again.".to_string();
    }
    if let Some(detail) = err.strip_prefix("docker_start_failed|") {
        return format!("Failed to start Docker ({detail}). Start it manually and try again.");
    }
    err
}

fn ensure_docker_ready() -> Result<(), String> {
    if docker::docker_bin().is_none() {
        return Err("Docker CLI not found in PATH. Install Docker Desktop, OrbStack, or Docker Engine first.".to_string());
    }
    if !docker::docker_running() {
        return Err("Docker daemon is not running. Run `devcove docker start` (or start Docker Desktop / OrbStack / Docker Engine) and try again.".to_string());
    }
    Ok(())
}

fn start_docker_engine(timeout_secs: u64, no_wait: bool) -> Result<(), String> {
    if docker::docker_bin().is_none() {
        return Err("Docker CLI not found in PATH. Install Docker Desktop, OrbStack, or Docker Engine first.".to_string());
    }
    if docker::docker_running() {
        return Ok(());
    }
    println!("Starting Docker...");
    docker::open_docker_desktop().map_err(format_docker_start_error)?;
    if no_wait {
        println!("Docker launch requested (not waiting for daemon readiness).");
        return Ok(());
    }
    print!("Waiting for Docker daemon...");
    let _ = io::stdout().flush();
    docker::wait_for_docker_engine(Duration::from_secs(timeout_secs))
        .map_err(format_docker_start_error)?;
    println!(" ready!");
    Ok(())
}

fn cmd_docker(action: DockerAction) -> Result<(), String> {
    match action {
        DockerAction::Start { timeout, no_wait } => {
            if docker::docker_bin().is_none() {
                return Err("Docker CLI not found in PATH. Install Docker Desktop, OrbStack, or Docker Engine first.".to_string());
            }
            if docker::docker_running() {
                println!("Docker is already running.");
                return Ok(());
            }
            start_docker_engine(timeout, no_wait)
        }
    }
}

fn stream_compose(dir: &Path, action: &str) -> Result<(), String> {
    let code = docker::run_compose(dir, action, |line| println!("{line}"))?;
    if code != 0 {
        return Err(format!("`docker compose {action}` exited with code {code}"));
    }
    Ok(())
}

fn cmd_up(source: Option<PathBuf>, pull: bool, build: bool, no_wait: bool, no_start_docker: bool) -> Result<(), String> {
    let target = require_stack_dir()?;
    if let Some(src) = source {
        let resolved = resolve_source_path(Some(src), false)?;
        let _ = stack::install_tar_gz(EMBEDDED_STACK, &target)
            .map_err(|e| format!("failed to install bundled stack: {e}"))?;
        save_source_config(&target, &resolved)?;
    } else if !docker::is_project_dir(&target) {
        return Err(format!(
            "Devcove is not initialized yet.\nRun `devcove init <path-to-your-projects>` (or `devcove up --source <path>`)."
        ));
    } else {
        // Keep installed stack synchronized with this CLI binary's embedded version.
        if stack::install_tar_gz(EMBEDDED_STACK, &target)
            .map_err(|e| format!("failed to update bundled stack: {e}"))?
        {
            println!("Updated bundled stack files in {}", target.display());
        }
    }

    if no_start_docker {
        ensure_docker_ready()?;
    } else {
        start_docker_engine(120, false)?;
    }
    if docker::manager_port() == docker::Port::Other {
        let owner = docker::port_owner().unwrap_or_else(|| "another process".to_string());
        return Err(format!("Port 8080 is already in use by {owner}."));
    }

    if pull {
        println!("Pulling pre-built images...");
        stream_compose(&target, "pull")?;
    }
    if build {
        println!("Building local images...");
        stream_compose(&target, "build")?;
    }

    println!("Starting Devcove stack...");
    stream_compose(&target, "up")?;

    if !no_wait {
        print!("Waiting for Server Manager on {} ", docker::MANAGER_URL);
        let _ = io::stdout().flush();
        if docker::wait_for_manager(Duration::from_secs(30)) {
            println!("ready!");
        } else {
            println!("timed out (container may still be starting).");
        }
    }
    println!("Server Manager: {}", docker::MANAGER_URL);
    Ok(())
}

fn cmd_simple_compose(action: &str) -> Result<(), String> {
    let target = require_initialized_stack()?;
    ensure_docker_ready()?;
    stream_compose(&target, action)
}

fn cmd_down(yes: bool) -> Result<(), String> {
    let target = require_initialized_stack()?;
    ensure_docker_ready()?;
    if !yes {
        print!("Stop and remove Devcove containers and network (database volumes are kept)? [y/N] ");
        let _ = io::stdout().flush();
        let mut answer = String::new();
        io::stdin()
            .read_line(&mut answer)
            .map_err(|e| format!("failed to read confirmation: {e}"))?;
        let trimmed = answer.trim().to_ascii_lowercase();
        if trimmed != "y" && trimmed != "yes" {
            println!("Cancelled.");
            return Ok(());
        }
    }
    let code = docker::run_compose_down(&target, |line| println!("{line}"))?;
    if code != 0 {
        return Err(format!("`docker compose down` exited with code {code}"));
    }
    Ok(())
}

fn cmd_status(json: bool) -> Result<(), String> {
    let stack_path = require_stack_dir()?;
    let initialized = docker::is_project_dir(&stack_path);
    let source = current_source_dir(&stack_path);
    let docker_found = docker::docker_bin().is_some();
    let docker_up = docker_found && docker::docker_running();
    let port = docker::manager_port();
    let services = if initialized && docker_up {
        docker::services(&stack_path)
    } else {
        vec![]
    };

    if json {
        let out = serde_json::json!({
            "version": CLI_VERSION,
            "stack_dir": stack_path,
            "stack_initialized": initialized,
            "stack_version": stack::read_version(&stack_path),
            "source_dir": source,
            "docker_found": docker_found,
            "docker_running": docker_up,
            "manager": port,
            "manager_url": docker::MANAGER_URL,
            "services": services,
        });
        println!("{}", serde_json::to_string_pretty(&out).unwrap());
        return Ok(());
    }

    println!("Devcove {CLI_VERSION}");
    println!("  Stack dir:   {} ({})", stack_path.display(), if initialized { "initialized" } else { "not initialized" });
    println!(
        "  Source dir:  {}",
        source
            .as_ref()
            .map(|p| p.display().to_string())
            .unwrap_or_else(|| "(not set)".to_string())
    );
    println!(
        "  Docker:      {}",
        if !docker_found {
            "not installed"
        } else if docker_up {
            "running"
        } else {
            "stopped"
        }
    );
    println!(
        "  Manager:     {}",
        match port {
            docker::Port::Manager => format!("running ({})", docker::MANAGER_URL),
            docker::Port::Other => format!(
                "port 8080 occupied by {}",
                docker::port_owner().unwrap_or_else(|| "another process".to_string())
            ),
            docker::Port::Closed => "stopped".to_string(),
        }
    );
    if !services.is_empty() {
        println!("\nServices:");
        for svc in services {
            println!("  {:<18} {:<10} {}", svc.name, svc.state, svc.status);
        }
    }
    Ok(())
}

fn cmd_open() -> Result<(), String> {
    if docker::manager_port() != docker::Port::Manager {
        eprintln!("Note: Manager does not appear to be responding yet on {}.", docker::MANAGER_URL);
    }
    docker::open_url(docker::MANAGER_URL)
}

fn cmd_logs(service: &str, follow: bool, tail: usize) -> Result<(), String> {
    let target = require_initialized_stack()?;
    ensure_docker_ready()?;
    docker::check_service(&target, service)
        .map_err(|_| format!("service `{service}` is not present in the Devcove stack"))?;
    let tail_str = tail.to_string();
    let mut args = vec!["compose", "logs", "--tail", &tail_str];
    if follow {
        args.push("-f");
    }
    args.push(service);
    let code = docker::run_streaming(Some(&target), &args, |line| println!("{line}"))?;
    if code != 0 {
        return Err(format!("logs exited with code {code}"));
    }
    Ok(())
}

fn cmd_shell(service: &str) -> Result<(), String> {
    let target = require_initialized_stack()?;
    ensure_docker_ready()?;
    let code = docker::exec_interactive(&target, service)
        .map_err(|e| {
            if e.starts_with("unknown_service|") {
                format!("service `{service}` is not present in the Devcove stack")
            } else {
                e
            }
        })?;
    if code != 0 {
        return Err(format!("shell exited with code {code}"));
    }
    Ok(())
}

fn cmd_update(pull_only: bool) -> Result<(), String> {
    let target = require_initialized_stack()?;
    ensure_docker_ready()?;
    if !pull_only {
        let updated = stack::install_tar_gz(EMBEDDED_STACK, &target)
            .map_err(|e| format!("failed to update bundled stack: {e}"))?;
        if updated {
            println!("Synced bundled stack files to {}", embedded_version());
        } else {
            println!("Stack files are already up to date ({}).", embedded_version());
        }
    }
    println!("Pulling latest pre-built Docker images...");
    stream_compose(&target, "pull")?;
    println!("Recreating updated services...");
    stream_compose(&target, "up")?;
    println!("\nTip: to upgrade the `devcove` binary itself, run `brew upgrade devcove` or re-run the install script.");
    Ok(())
}

fn cmd_config(action: ConfigAction) -> Result<(), String> {
    let target = require_stack_dir()?;
    match action {
        ConfigAction::Get { key } => match key.as_deref() {
            None => {
                println!("stack={}", target.display());
                println!(
                    "source={}",
                    current_source_dir(&target)
                        .map(|p| p.display().to_string())
                        .unwrap_or_default()
                );
                if let Some(repo) = stack::get_env(&target, "DEVCOVE_IMAGE_REPO") {
                    println!("image_repo={repo}");
                }
                Ok(())
            }
            Some("source") => {
                if let Some(src) = current_source_dir(&target) {
                    println!("{}", src.display());
                }
                Ok(())
            }
            Some("stack") => {
                println!("{}", target.display());
                Ok(())
            }
            Some(other) => Err(format!("unknown config key `{other}` (supported: source, stack)")),
        },
        ConfigAction::Set { key, value } => match key.as_str() {
            "source" => {
                let resolved = resolve_source_path(Some(PathBuf::from(value)), false)?;
                std::fs::create_dir_all(&target)
                    .map_err(|e| format!("failed to prepare {}: {e}", target.display()))?;
                save_source_config(&target, &resolved)?;
                println!("Updated source directory to {}", resolved.display());
                if docker::is_project_dir(&target) && docker::docker_running() {
                    println!("Run `devcove up` to recreate containers with the new SOURCE_DIR mount.");
                }
                Ok(())
            }
            other => Err(format!("cannot set config key `{other}` (supported: source)")),
        },
    }
}

fn cmd_doctor(json: bool) -> Result<(), String> {
    let stack_path = require_stack_dir()?;
    let initialized = docker::is_project_dir(&stack_path);
    let source = current_source_dir(&stack_path);
    let source_exists = source.as_ref().is_some_and(|p| p.is_dir());
    let env_json_exists = stack_path.join("env.json").is_file();
    let docker_path = docker::docker_bin();
    let docker_found = docker_path.is_some();
    let docker_up = docker_found && docker::docker_running();
    let compose_ver = docker::compose_version();
    let port = docker::manager_port();
    let port_owner = (port == docker::Port::Other).then(docker::port_owner).flatten();

    if json {
        let out = serde_json::json!({
            "version": CLI_VERSION,
            "embedded_stack_version": embedded_version(),
            "installed_stack_version": stack::read_version(&stack_path),
            "stack_dir": stack_path,
            "stack_initialized": initialized,
            "source_dir": source,
            "source_exists": source_exists,
            "env_json_exists": env_json_exists,
            "docker_found": docker_found,
            "docker_bin": docker_path,
            "docker_running": docker_up,
            "compose_version": compose_ver,
            "manager": port,
            "port_owner": port_owner,
        });
        println!("{}", serde_json::to_string_pretty(&out).unwrap());
        return Ok(());
    }

    let mark = |ok: bool| if ok { "[OK]" } else { "[!!]" };
    println!("Devcove Doctor ({CLI_VERSION})\n");
    println!(
        "  {} Docker CLI:       {}",
        mark(docker_found),
        docker_path
            .as_ref()
            .map(|p| p.display().to_string())
            .unwrap_or_else(|| "not found".to_string())
    );
    println!(
        "  {} Docker daemon:    {}",
        mark(docker_up),
        if docker_up { "running" } else { "not running" }
    );
    println!(
        "  {} Docker Compose:   {}",
        mark(compose_ver.is_some()),
        compose_ver.as_deref().unwrap_or("not found")
    );
    println!(
        "  {} Stack directory:  {} ({})",
        mark(initialized),
        stack_path.display(),
        if initialized { "ready" } else { "run `devcove init`" }
    );
    println!(
        "  {} Source directory: {}",
        mark(source_exists),
        source
            .as_ref()
            .map(|p| p.display().to_string())
            .unwrap_or_else(|| "not configured".to_string())
    );
    println!(
        "  {} Port 8080:        {}",
        mark(port != docker::Port::Other),
        match port {
            docker::Port::Manager => "Devcove Manager running".to_string(),
            docker::Port::Closed => "available".to_string(),
            docker::Port::Other => format!(
                "occupied by {}",
                port_owner.as_deref().unwrap_or("another process")
            ),
        }
    );
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn formats_docker_start_errors() {
        assert!(format_docker_start_error("docker_app_not_found".into()).contains("OrbStack"));
        assert!(format_docker_start_error("docker_admin_required".into()).contains("Start-Service docker"));
        assert!(format_docker_start_error("docker_manual".into()).contains("Start Docker"));
        assert!(format_docker_start_error("docker_engine_timeout".into()).contains("Timed out"));
        assert!(format_docker_start_error("docker_start_failed|Docker Desktop".into()).contains("Docker Desktop"));
        assert_eq!(format_docker_start_error("custom error".into()), "custom error");
    }
}
