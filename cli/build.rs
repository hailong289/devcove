use std::env;
use std::path::{Path, PathBuf};
use std::process::Command;

fn main() {
    println!("cargo:rerun-if-env-changed=DEVCOVE_STACK_TAR");
    println!("cargo:rerun-if-changed=../scripts/bundle-stack.mjs");

    let out_dir = PathBuf::from(env::var("OUT_DIR").expect("OUT_DIR missing"));
    let out_tar = out_dir.join("devcove-stack.tar.gz");

    let manifest_dir = PathBuf::from(env::var("CARGO_MANIFEST_DIR").expect("CARGO_MANIFEST_DIR missing"));
    let repo_root = manifest_dir.parent().expect("cli must live under repo root");

    let prebuilt = env::var_os("DEVCOVE_STACK_TAR")
        .filter(|v| !v.is_empty())
        .map(PathBuf::from)
        .or_else(|| {
            let candidate = repo_root.join("target").join("devcove-stack.tar.gz");
            candidate.is_file().then_some(candidate)
        });

    if let Some(src) = prebuilt {
        if !src.is_file() {
            panic!(
                "DEVCOVE_STACK_TAR points to missing file: {}. Run `node scripts/bundle-stack.mjs --tar target/devcove-stack.tar.gz` first.",
                src.display()
            );
        }
        println!("cargo:rerun-if-changed={}", src.display());
        std::fs::copy(&src, &out_tar).unwrap_or_else(|e| {
            panic!("failed to copy {} to {}: {e}", src.display(), out_tar.display())
        });
    } else {
        generate_with_node(repo_root, &out_tar);
    }

    println!("cargo:rustc-env=DEVCOVE_STACK_TAR_PATH={}", out_tar.display());
}

fn generate_with_node(repo_root: &Path, out_tar: &Path) {
    let bundler = repo_root.join("scripts").join("bundle-stack.mjs");
    let status = Command::new("node")
        .arg(&bundler)
        .arg("--tar")
        .arg(out_tar)
        .current_dir(repo_root)
        .status();

    match status {
        Ok(s) if s.success() => {}
        Ok(s) => panic!(
            "scripts/bundle-stack.mjs exited with {s}. Or set DEVCOVE_STACK_TAR to a pre-built devcove-stack.tar.gz."
        ),
        Err(e) => panic!(
            "could not run `node scripts/bundle-stack.mjs` ({e}). Install Node.js or run `node scripts/bundle-stack.mjs --tar target/devcove-stack.tar.gz` and set DEVCOVE_STACK_TAR."
        ),
    }
}
