//! Shared CLI configuration (`config.json`).
use std::io;
use std::path::{Path, PathBuf};

#[derive(serde::Serialize, serde::Deserialize, Default, Clone, Debug, PartialEq, Eq)]
pub struct Config {
    pub source_dir: Option<PathBuf>,
}

pub fn default_config_path() -> Option<PathBuf> {
    if let Some(dir) = std::env::var_os("DEVCOVE_CONFIG_DIR").filter(|v| !v.is_empty()) {
        return Some(PathBuf::from(dir).join("config.json"));
    }
    if cfg!(windows) {
        let base = std::env::var_os("APPDATA")
            .or_else(|| std::env::var_os("USERPROFILE"))?;
        return Some(PathBuf::from(base).join("Devcove").join("config.json"));
    }
    if let Some(xdg) = std::env::var_os("XDG_CONFIG_HOME").filter(|v| !v.is_empty()) {
        return Some(PathBuf::from(xdg).join("devcove").join("config.json"));
    }
    let home = std::env::var_os("HOME")?;
    Some(PathBuf::from(home).join(".config").join("devcove").join("config.json"))
}

pub fn load(path: &Path) -> Config {
    std::fs::read_to_string(path)
        .ok()
        .and_then(|s| serde_json::from_str(&s).ok())
        .unwrap_or_default()
}

pub fn save(path: &Path, cfg: &Config) -> io::Result<()> {
    if let Some(parent) = path.parent() {
        std::fs::create_dir_all(parent)?;
    }
    let body = serde_json::to_string_pretty(cfg)
        .map_err(|e| io::Error::new(io::ErrorKind::InvalidData, e))?;
    std::fs::write(path, body + "\n")
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn round_trips_config_json() {
        let tmp = std::env::temp_dir().join(format!("devcove-cfg-{}", std::process::id()));
        let path = tmp.join("nested/config.json");
        assert_eq!(load(&path), Config::default());
        let cfg = Config {
            source_dir: Some(PathBuf::from("/tmp/php-projects")),
        };
        save(&path, &cfg).unwrap();
        assert_eq!(load(&path), cfg);
        std::fs::remove_dir_all(&tmp).unwrap();
    }
}
