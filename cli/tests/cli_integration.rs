use std::path::PathBuf;
use std::process::Command;

fn devcove_bin() -> PathBuf {
    PathBuf::from(env!("CARGO_BIN_EXE_devcove"))
}

#[test]
fn version_prints_cli_and_stack_hash() {
    let out = Command::new(devcove_bin())
        .arg("version")
        .output()
        .expect("run devcove version");
    assert!(out.status.success());
    let text = String::from_utf8_lossy(&out.stdout);
    assert!(text.starts_with("devcove "), "got: {text}");
    assert!(text.contains("(stack "), "got: {text}");
}

#[test]
fn docker_start_and_up_expose_expected_flags() {
    let docker_help = Command::new(devcove_bin())
        .args(["docker", "start", "--help"])
        .output()
        .expect("run devcove docker start --help");
    assert!(docker_help.status.success());
    let docker_text = String::from_utf8_lossy(&docker_help.stdout);
    assert!(docker_text.contains("--timeout"), "got: {docker_text}");
    assert!(docker_text.contains("--no-wait"), "got: {docker_text}");

    let up_help = Command::new(devcove_bin())
        .args(["up", "--help"])
        .output()
        .expect("run devcove up --help");
    assert!(up_help.status.success());
    let up_text = String::from_utf8_lossy(&up_help.stdout);
    assert!(up_text.contains("--no-start-docker"), "got: {up_text}");
}

#[test]
fn init_config_and_doctor_json_work_without_git_clone() {
    let tmp = std::env::temp_dir().join(format!("devcove-cli-int-{}", std::process::id()));
    let _ = std::fs::remove_dir_all(&tmp);
    let stack_dir = tmp.join("stack");
    let config_dir = tmp.join("config");
    let projects_a = tmp.join("projects-a");
    let projects_b = tmp.join("projects-b");
    std::fs::create_dir_all(&projects_a).unwrap();
    std::fs::create_dir_all(&projects_b).unwrap();

    // 1. init extracts embedded stack and writes .env
    let init = Command::new(devcove_bin())
        .args(["init", projects_a.to_str().unwrap(), "--skip-hosts"])
        .env("DEVCOVE_STACK_DIR", &stack_dir)
        .env("DEVCOVE_CONFIG_DIR", &config_dir)
        .output()
        .expect("run devcove init");
    assert!(
        init.status.success(),
        "init failed: {}",
        String::from_utf8_lossy(&init.stderr)
    );
    assert!(stack_dir.join("docker-compose.yml").is_file());
    assert!(stack_dir.join(".stack-version").is_file());
    let env_text = std::fs::read_to_string(stack_dir.join(".env")).unwrap();
    let canon_a = std::fs::canonicalize(&projects_a).unwrap();
    let expected_a = devcove_core::stack::env_path(&canon_a);
    assert!(
        env_text.contains(&format!("SOURCE_DIR={expected_a}")),
        "expected SOURCE_DIR={expected_a} in .env:\n{env_text}"
    );
    assert!(env_text.contains("COMPOSE_PROJECT_NAME=devcove"));

    #[cfg(unix)]
    {
        use std::os::unix::fs::PermissionsExt;
        let mode = std::fs::metadata(stack_dir.join("scripts/docker/entrypoint.sh"))
            .unwrap()
            .permissions()
            .mode();
        assert_ne!(mode & 0o111, 0, "entrypoint.sh must be executable after init");
    }

    // 2. config get/set source
    let get_out = Command::new(devcove_bin())
        .args(["config", "get", "source"])
        .env("DEVCOVE_STACK_DIR", &stack_dir)
        .env("DEVCOVE_CONFIG_DIR", &config_dir)
        .output()
        .expect("run devcove config get source");
    assert!(get_out.status.success());
    assert_eq!(
        String::from_utf8_lossy(&get_out.stdout).trim(),
        expected_a
    );

    let set_out = Command::new(devcove_bin())
        .args(["config", "set", "source", projects_b.to_str().unwrap()])
        .env("DEVCOVE_STACK_DIR", &stack_dir)
        .env("DEVCOVE_CONFIG_DIR", &config_dir)
        .output()
        .expect("run devcove config set source");
    assert!(set_out.status.success());
    let canon_b = std::fs::canonicalize(&projects_b).unwrap();
    let expected_b = devcove_core::stack::env_path(&canon_b);
    let env_after = std::fs::read_to_string(stack_dir.join(".env")).unwrap();
    assert!(
        env_after.contains(&format!("SOURCE_DIR={expected_b}")),
        "expected SOURCE_DIR={expected_b} in .env:\n{env_after}"
    );

    // 3. doctor --json emits valid JSON with expected fields
    let doc_out = Command::new(devcove_bin())
        .args(["doctor", "--json"])
        .env("DEVCOVE_STACK_DIR", &stack_dir)
        .env("DEVCOVE_CONFIG_DIR", &config_dir)
        .output()
        .expect("run devcove doctor --json");
    assert!(doc_out.status.success());
    let parsed: serde_json::Value =
        serde_json::from_slice(&doc_out.stdout).expect("doctor --json must be valid json");
    assert_eq!(parsed["stack_initialized"], true);
    assert_eq!(parsed["source_exists"], true);
    assert!(parsed.get("docker_found").is_some());
    assert!(parsed.get("docker_running").is_some());
    assert!(parsed.get("manager").is_some());

    // 4. init rejects nonexistent directory without --create
    let bad = Command::new(devcove_bin())
        .args(["init", tmp.join("does-not-exist").to_str().unwrap(), "--skip-hosts"])
        .env("DEVCOVE_STACK_DIR", &stack_dir)
        .env("DEVCOVE_CONFIG_DIR", &config_dir)
        .output()
        .expect("run devcove init nonexistent");
    assert!(!bad.status.success());

    std::fs::remove_dir_all(&tmp).unwrap();
}
