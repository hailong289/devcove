//! The Docker stack bundled with Devcove (Desktop App and CLI).
//! Installed to `~/.devcove/stack` (or `~/.multi-php/stack` if an existing legacy install is present).
use std::io::{self, Read};
use std::path::{Component, Path, PathBuf};

use flate2::read::GzDecoder;
use tar::Archive;

/// Files the Manager or the user edit in place: written on first install, never replaced by an update.
fn keep_existing(rel: &str) -> bool {
    rel.ends_with("/php.ini") || rel == "mysql/my.cnf" || rel == "postgres/postgresql.conf"
}

fn home_dir() -> Option<PathBuf> {
    std::env::var_os(if cfg!(windows) { "USERPROFILE" } else { "HOME" }).map(PathBuf::from)
}

/// Resolves the stack directory with deterministic precedence:
/// 1. Explicit `override_dir` (`DEVCOVE_STACK_DIR`)
/// 2. Legacy `~/.multi-php/stack` when it already contains `docker-compose.yml`
/// 3. `~/.devcove/stack` for fresh installations
pub fn resolve_stack_dir(override_dir: Option<&Path>, home: &Path) -> PathBuf {
    if let Some(dir) = override_dir.filter(|p| !p.as_os_str().is_empty()) {
        return dir.to_path_buf();
    }
    let legacy = home.join(".multi-php").join("stack");
    if legacy.join("docker-compose.yml").is_file() {
        return legacy;
    }
    home.join(".devcove").join("stack")
}

/// Canonical stack directory (no spaces in default path: compose and shell scripts pass it unquoted).
pub fn stack_dir() -> Option<PathBuf> {
    let override_dir = std::env::var_os("DEVCOVE_STACK_DIR")
        .filter(|v| !v.is_empty())
        .map(PathBuf::from);
    if let Some(dir) = override_dir {
        return Some(dir);
    }
    let home = home_dir()?;
    Some(resolve_stack_dir(None, &home))
}

/// Reads the installed stack's `.stack-version` hash (trimmed), if present.
pub fn read_version(dir: &Path) -> Option<String> {
    std::fs::read_to_string(dir.join(".stack-version"))
        .ok()
        .map(|s| s.trim().to_string())
        .filter(|s| !s.is_empty())
}

/// Reads `.stack-version` from an embedded `.tar.gz` stack archive.
pub fn read_tar_gz_version(tar_gz: &[u8]) -> io::Result<String> {
    let mut archive = Archive::new(GzDecoder::new(tar_gz));
    for entry in archive.entries()? {
        let mut entry = entry?;
        let path = entry.path()?;
        if normalize_rel(&path).as_deref() == Some(".stack-version") {
            let mut version = String::new();
            entry.read_to_string(&mut version)?;
            return Ok(version.trim().to_string());
        }
    }
    Err(io::Error::new(
        io::ErrorKind::NotFound,
        ".stack-version missing from bundled stack archive",
    ))
}

fn files(dir: &Path, base: &Path, out: &mut Vec<PathBuf>) -> io::Result<()> {
    for entry in std::fs::read_dir(dir)? {
        let path = entry?.path();
        if path.is_dir() {
            files(&path, base, out)?;
        } else {
            out.push(path.strip_prefix(base).unwrap().to_path_buf());
        }
    }
    Ok(())
}

/// Normalizes a relative path and rejects traversal or absolute paths.
fn normalize_rel(path: &Path) -> Option<String> {
    let mut parts = Vec::new();
    for comp in path.components() {
        match comp {
            Component::CurDir => {}
            Component::Normal(seg) => parts.push(seg.to_string_lossy().into_owned()),
            Component::ParentDir | Component::RootDir | Component::Prefix(_) => return None,
        }
    }
    if parts.is_empty() {
        None
    } else {
        Some(parts.join("/"))
    }
}

/// `- path: compose/x.yml` include entries (two lines each) of a docker-compose.yml.
fn includes(yml: &str) -> Vec<String> {
    yml.lines()
        .filter(|l| l.trim_start().starts_with("- path: compose/"))
        .map(|l| l.trim().trim_start_matches("- path: ").to_string())
        .collect()
}

/// Puts back include entries the Manager added (PHP versions installed from its catalog) into a new docker-compose.yml.
fn merge_includes(old: &str, new: &str) -> String {
    let present = includes(new);
    let extra: String = includes(old)
        .into_iter()
        .filter(|p| !present.contains(p))
        .map(|p| format!("  - path: {p}\n    project_directory: .\n"))
        .collect();
    match new.find("\nservices:") {
        Some(i) if !extra.is_empty() => {
            format!("{}\n{extra}{}", new[..i].trim_end_matches('\n'), &new[i..])
        }
        _ => new.to_string(),
    }
}

fn is_prepend_line(line: &str) -> bool {
    line.trim_start().strip_prefix("auto_prepend_file").is_some_and(|rest| rest.trim_start().starts_with('='))
}

/// A kept php.ini predating the per-site env feature has no auto_prepend_file, so the feature never turns on.
/// Appends the bundle's line (and the comment above it) when the user has none of their own.
fn with_bundled_prepend(existing: &str, bundled: &str) -> Option<String> {
    let has_value = existing.lines().filter(|l| is_prepend_line(l)).any(|l| {
        let value = l.split_once('=').map_or("", |(_, v)| v);
        !value.trim().trim_matches('"').is_empty()
    });
    if has_value {
        return None;
    }
    let lines: Vec<&str> = bundled.lines().collect();
    let i = lines.iter().position(|l| is_prepend_line(l))?;
    let block = match i.checked_sub(1).map(|j| lines[j]) {
        Some(comment) if comment.trim_start().starts_with(';') => format!("{comment}\n{}\n", lines[i]),
        _ => format!("{}\n", lines[i]),
    };
    let base = if existing.ends_with('\n') || existing.is_empty() { existing.to_string() } else { format!("{existing}\n") };
    Some(format!("{base}\n{block}"))
}

fn write_stack_file(target: &Path, rel_str: &str, bytes: &[u8], unix_mode: Option<u32>) -> io::Result<()> {
    let to = target.join(rel_str);
    if to.exists() && keep_existing(rel_str) {
        if rel_str.ends_with("/php.ini") {
            let existing = std::fs::read_to_string(&to)?;
            if let Some(updated) = with_bundled_prepend(&existing, &String::from_utf8_lossy(bytes)) {
                std::fs::write(&to, updated)?;
            }
        }
        return Ok(());
    }
    if let Some(parent) = to.parent() {
        std::fs::create_dir_all(parent)?;
    }
    if rel_str == "docker-compose.yml" && to.exists() {
        let old = std::fs::read_to_string(&to)?;
        let new = std::str::from_utf8(bytes)
            .map_err(|e| io::Error::new(io::ErrorKind::InvalidData, e))?;
        let merged = merge_includes(&old, new);
        std::fs::write(&to, merged)?;
        return Ok(());
    }
    std::fs::write(&to, bytes)?;
    #[cfg(unix)]
    if let Some(mode) = unix_mode {
        use std::os::unix::fs::PermissionsExt;
        let perms = std::fs::Permissions::from_mode(if mode & 0o111 != 0 { 0o755 } else { 0o644 });
        std::fs::set_permissions(&to, perms)?;
    }
    #[cfg(not(unix))]
    let _ = unix_mode;
    Ok(())
}

/// Copies the bundled stack over `target` when its .stack-version differs. Files the stack creates at runtime
/// (env.json, .env, runtime/, ssl, logs, added PHP versions) are not in the bundle, so they are never touched.
pub fn install(bundled: &Path, target: &Path) -> io::Result<bool> {
    let version = std::fs::read_to_string(bundled.join(".stack-version"))?;
    if std::fs::read_to_string(target.join(".stack-version")).is_ok_and(|v| v == version) {
        return Ok(false);
    }
    let mut list = vec![];
    files(bundled, bundled, &mut list)?;
    for rel in list {
        let from = bundled.join(&rel);
        let rel_str = rel.to_string_lossy().replace('\\', "/");
        if rel_str == ".stack-version" {
            continue;
        }
        let bytes = std::fs::read(&from)?;
        #[cfg(unix)]
        let mode = {
            use std::os::unix::fs::PermissionsExt;
            Some(std::fs::metadata(&from)?.permissions().mode())
        };
        #[cfg(not(unix))]
        let mode = None;
        write_stack_file(target, &rel_str, &bytes, mode)?;
    }
    // Write .stack-version last so an interrupted install retries cleanly on the next launch.
    std::fs::create_dir_all(target)?;
    std::fs::write(target.join(".stack-version"), version)?;
    Ok(true)
}

/// Extracts an embedded `.tar.gz` stack over `target` when its `.stack-version` differs.
/// Applies the exact same user-file preservation and `docker-compose.yml` include merge as `install()`.
pub fn install_tar_gz(tar_gz: &[u8], target: &Path) -> io::Result<bool> {
    let version = read_tar_gz_version(tar_gz)?;
    if read_version(target).as_deref() == Some(version.as_str()) {
        return Ok(false);
    }
    let mut archive = Archive::new(GzDecoder::new(tar_gz));
    for entry in archive.entries()? {
        let mut entry = entry?;
        if !entry.header().entry_type().is_file() {
            continue;
        }
        let path = entry.path()?;
        let Some(rel_str) = normalize_rel(&path) else {
            return Err(io::Error::new(
                io::ErrorKind::InvalidData,
                format!("unsafe path in stack archive: {}", path.display()),
            ));
        };
        if rel_str == ".stack-version" {
            continue;
        }
        let mode = entry.header().mode().ok();
        let mut bytes = Vec::new();
        entry.read_to_end(&mut bytes)?;
        write_stack_file(target, &rel_str, &bytes, mode)?;
    }
    std::fs::create_dir_all(target)?;
    std::fs::write(target.join(".stack-version"), format!("{version}\n"))?;
    Ok(true)
}

/// Path form for SOURCE_DIR in .env. Compose accepts forward slashes on Windows too.
/// Strips Windows verbatim prefixes (`\\?\C:\...` / `\\?\UNC\server\share`) returned by `std::fs::canonicalize`.
pub fn env_path(dir: &Path) -> String {
    let s = dir.display().to_string().replace('\\', "/");
    if let Some(unc) = s.strip_prefix("//?/UNC/") {
        format!("//{unc}")
    } else if let Some(rest) = s.strip_prefix("//?/") {
        rest.to_string()
    } else {
        s
    }
}

/// Reads a single `KEY=value` from the stack's `.env`.
pub fn get_env(stack: &Path, key: &str) -> Option<String> {
    let text = std::fs::read_to_string(stack.join(".env")).ok()?;
    for line in text.lines() {
        let trimmed = line.trim();
        if trimmed.is_empty() || trimmed.starts_with('#') {
            continue;
        }
        if let Some((k, v)) = trimmed.split_once('=') {
            if k.trim() == key {
                return Some(v.trim().trim_matches('"').trim_matches('\'').to_string());
            }
        }
    }
    None
}

/// Sets `KEY=value` lines in the stack's .env, keeping every other line (the Manager writes there too).
pub fn set_env(stack: &Path, pairs: &[(&str, &str)]) -> io::Result<()> {
    let file = stack.join(".env");
    let mut lines: Vec<String> = std::fs::read_to_string(&file)
        .unwrap_or_default()
        .lines()
        .map(String::from)
        .collect();
    for (key, value) in pairs {
        let line = format!("{key}={value}");
        match lines.iter_mut().find(|l| l.split('=').next() == Some(key)) {
            Some(existing) => *existing = line,
            None => lines.push(line),
        }
    }
    std::fs::write(file, lines.join("\n") + "\n")
}

/// Ensures `COMPOSE_PROJECT_NAME` is present in `.env` (defaults to `multi-php` for GUI/CLI parity).
pub fn ensure_default_project_name(stack: &Path) -> io::Result<()> {
    if get_env(stack, "COMPOSE_PROJECT_NAME").is_none() {
        set_env(stack, &[("COMPOSE_PROJECT_NAME", "multi-php")])?;
    }
    Ok(())
}

#[cfg(test)]
mod tests {
    use super::*;
    use flate2::write::GzEncoder;
    use flate2::Compression;
    use tar::Builder;

    fn make_tar_gz(entries: &[(&str, &[u8], u32)]) -> Vec<u8> {
        let enc = GzEncoder::new(Vec::new(), Compression::default());
        let mut tar = Builder::new(enc);
        for (path, data, mode) in entries {
            let mut header = tar::Header::new_gnu();
            header.set_size(data.len() as u64);
            header.set_mode(*mode);
            header.set_cksum();
            tar.append_data(&mut header, path, *data).unwrap();
        }
        tar.into_inner().unwrap().finish().unwrap()
    }

    #[test]
    fn resolves_stack_dir_with_override_and_legacy_fallback() {
        let tmp = std::env::temp_dir().join(format!("devcove-stack-dir-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&tmp);
        let home = tmp.join("home");
        std::fs::create_dir_all(&home).unwrap();

        // Fresh install uses ~/.devcove/stack
        assert_eq!(resolve_stack_dir(None, &home), home.join(".devcove/stack"));

        // Explicit override always wins
        let custom = tmp.join("custom");
        assert_eq!(resolve_stack_dir(Some(&custom), &home), custom);

        // Existing legacy ~/.multi-php/stack/docker-compose.yml is preserved
        let legacy = home.join(".multi-php/stack");
        std::fs::create_dir_all(&legacy).unwrap();
        std::fs::write(legacy.join("docker-compose.yml"), "services:\n  manager: {}\n").unwrap();
        assert_eq!(resolve_stack_dir(None, &home), legacy);

        // Explicit override still wins over legacy
        assert_eq!(resolve_stack_dir(Some(&custom), &home), custom);

        std::fs::remove_dir_all(&tmp).unwrap();
    }

    #[test]
    fn install_updates_but_keeps_user_files() {
        let tmp = std::env::temp_dir().join(format!("mpd-stack-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&tmp);
        let (bundle, target) = (tmp.join("bundle"), tmp.join("target"));
        std::fs::create_dir_all(bundle.join("configs/php8")).unwrap();
        std::fs::write(bundle.join(".stack-version"), "v1").unwrap();
        std::fs::write(bundle.join("configs/php8/php.ini"), "bundled").unwrap();
        std::fs::write(
            bundle.join("docker-compose.yml"),
            "include:\n  - path: compose/php-8.2.yml\n    project_directory: .\n\nservices:\n  a: {}\n",
        )
        .unwrap();
        assert!(install(&bundle, &target).unwrap());
        assert!(!install(&bundle, &target).unwrap(), "same version is a no-op");

        // User edits php.ini, Manager adds a PHP version and env.json; then the app updates.
        std::fs::write(target.join("configs/php8/php.ini"), "mine").unwrap();
        std::fs::write(target.join("env.json"), "{}").unwrap();
        let compose = std::fs::read_to_string(target.join("docker-compose.yml")).unwrap();
        std::fs::write(
            target.join("docker-compose.yml"),
            compose.replace("\nservices:", "  - path: compose/php-9.0.yml\n    project_directory: .\n\nservices:"),
        )
        .unwrap();
        std::fs::write(bundle.join(".stack-version"), "v2").unwrap();
        std::fs::write(
            bundle.join("docker-compose.yml"),
            "include:\n  - path: compose/php-8.2.yml\n    project_directory: .\n\nservices:\n  b: {}\n",
        )
        .unwrap();
        assert!(install(&bundle, &target).unwrap());

        let compose = std::fs::read_to_string(target.join("docker-compose.yml")).unwrap();
        assert!(compose.contains("  b: {}") && compose.contains("compose/php-9.0.yml") && compose.contains("compose/php-8.2.yml"));
        assert_eq!(compose.matches("php-8.2").count(), 1);
        assert_eq!(std::fs::read_to_string(target.join("configs/php8/php.ini")).unwrap(), "mine");
        assert!(target.join("env.json").exists());
        std::fs::remove_dir_all(&tmp).unwrap();
    }

    #[test]
    fn kept_php_ini_gets_the_bundled_auto_prepend_line() {
        let bundled = "[PHP]\n; Managed by the manager: loads the site env file named by APP_ENV_FILE.\nauto_prepend_file = /var/scripts/php/env-prepend.php\nmemory_limit = 512M\n";
        let added = with_bundled_prepend("[PHP]\nmemory_limit = 2G\n", bundled).unwrap();
        assert_eq!(
            added,
            "[PHP]\nmemory_limit = 2G\n\n; Managed by the manager: loads the site env file named by APP_ENV_FILE.\nauto_prepend_file = /var/scripts/php/env-prepend.php\n"
        );
        // Missing trailing newline and a commented-out line still count as "no prepend".
        let added = with_bundled_prepend("memory_limit = 2G\n;auto_prepend_file = /x.php", bundled).unwrap();
        assert!(added.ends_with("\nauto_prepend_file = /var/scripts/php/env-prepend.php\n"));
        assert!(added.contains(";auto_prepend_file = /x.php\n"));
        // An existing value, ours or the user's own, is left alone.
        assert_eq!(with_bundled_prepend("auto_prepend_file = /mine.php\n", bundled), None);
        assert_eq!(with_bundled_prepend("auto_prepend_file=\"/var/scripts/php/env-prepend.php\"\n", bundled), None);
        // A bundle without the line adds nothing.
        assert_eq!(with_bundled_prepend("memory_limit = 2G\n", "[PHP]\n"), None);
    }

    #[test]
    fn install_tar_gz_preserves_user_files_includes_and_exec_modes() {
        let tmp = std::env::temp_dir().join(format!("devcove-tar-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&tmp);
        let target = tmp.join("target");

        let v1 = make_tar_gz(&[
            (".stack-version", b"aaaaaaaaaaaaaaaa\n", 0o644),
            ("configs/php8/php.ini", b"bundled-ini", 0o644),
            ("scripts/run.sh", b"#!/bin/sh\necho hi\n", 0o755),
            (
                "docker-compose.yml",
                b"include:\n  - path: compose/php-8.2.yml\n    project_directory: .\n\nservices:\n  a: {}\n",
                0o644,
            ),
        ]);
        assert_eq!(read_tar_gz_version(&v1).unwrap(), "aaaaaaaaaaaaaaaa");
        assert!(install_tar_gz(&v1, &target).unwrap());
        assert!(!install_tar_gz(&v1, &target).unwrap(), "same tar version is a no-op");

        #[cfg(unix)]
        {
            use std::os::unix::fs::PermissionsExt;
            let mode = std::fs::metadata(target.join("scripts/run.sh")).unwrap().permissions().mode();
            assert_ne!(mode & 0o111, 0, "scripts/run.sh must be executable");
        }

        // User edits php.ini and Manager adds php-9.0.yml include
        std::fs::write(target.join("configs/php8/php.ini"), "user-ini").unwrap();
        std::fs::write(target.join("env.json"), "{}").unwrap();
        let compose = std::fs::read_to_string(target.join("docker-compose.yml")).unwrap();
        std::fs::write(
            target.join("docker-compose.yml"),
            compose.replace("\nservices:", "  - path: compose/php-9.0.yml\n    project_directory: .\n\nservices:"),
        )
        .unwrap();

        let v2 = make_tar_gz(&[
            (".stack-version", b"bbbbbbbbbbbbbbbb\n", 0o644),
            ("configs/php8/php.ini", b"bundled-ini-v2", 0o644),
            ("scripts/run.sh", b"#!/bin/sh\necho v2\n", 0o755),
            (
                "docker-compose.yml",
                b"include:\n  - path: compose/php-8.2.yml\n    project_directory: .\n\nservices:\n  b: {}\n",
                0o644,
            ),
        ]);
        assert!(install_tar_gz(&v2, &target).unwrap());
        assert_eq!(read_version(&target).as_deref(), Some("bbbbbbbbbbbbbbbb"));
        assert_eq!(std::fs::read_to_string(target.join("configs/php8/php.ini")).unwrap(), "user-ini");
        assert!(target.join("env.json").exists());
        let updated = std::fs::read_to_string(target.join("docker-compose.yml")).unwrap();
        assert!(updated.contains("  b: {}"));
        assert!(updated.contains("compose/php-9.0.yml"));
        assert_eq!(updated.matches("php-8.2").count(), 1);
        #[cfg(unix)]
        {
            use std::os::unix::fs::PermissionsExt;
            let mode = std::fs::metadata(target.join("scripts/run.sh")).unwrap().permissions().mode();
            assert_ne!(mode & 0o111, 0, "updated scripts/run.sh must stay executable");
        }
        std::fs::remove_dir_all(&tmp).unwrap();
    }

    #[test]
    fn env_lines_are_upserted_and_read_back() {
        let tmp = std::env::temp_dir().join(format!("mpd-env-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&tmp);
        std::fs::create_dir_all(&tmp).unwrap();
        std::fs::write(tmp.join(".env"), "NGINX_SCALE=1\nSOURCE_DIR=/old\n").unwrap();
        set_env(&tmp, &[("SOURCE_DIR", "/new"), ("COMPOSE_PROJECT_NAME", "multi-php")]).unwrap();
        assert_eq!(
            std::fs::read_to_string(tmp.join(".env")).unwrap(),
            "NGINX_SCALE=1\nSOURCE_DIR=/new\nCOMPOSE_PROJECT_NAME=multi-php\n"
        );
        assert_eq!(get_env(&tmp, "SOURCE_DIR").as_deref(), Some("/new"));
        assert_eq!(get_env(&tmp, "COMPOSE_PROJECT_NAME").as_deref(), Some("multi-php"));
        assert_eq!(get_env(&tmp, "MISSING"), None);
        std::fs::remove_dir_all(&tmp).unwrap();
    }

    #[test]
    fn env_path_strips_windows_verbatim_prefixes() {
        assert_eq!(env_path(Path::new(r"\\?\C:\Users\dev\code")), "C:/Users/dev/code");
        assert_eq!(env_path(Path::new(r"\\?\UNC\server\share\code")), "//server/share/code");
        assert_eq!(env_path(Path::new("/Users/dev/code")), "/Users/dev/code");
    }
}
