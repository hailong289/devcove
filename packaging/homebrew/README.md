# Homebrew Tap Setup for Devcove

`packaging/homebrew/generate.mjs` generates both:
- `Formula/devcove.rb` — the `devcove` CLI binary (macOS Apple Silicon, Linux x64/arm64)
- `Casks/devcove.rb` — the `Devcove.app` desktop installer (macOS Apple Silicon)

## How the tap works

The Homebrew tap lives in a dedicated repository named `hailong289/homebrew-devcove` (configurable via the `HOMEBREW_TAP_REPO` repository variable). Because its name starts with `homebrew-`, users can tap it with `brew tap hailong289/devcove` without passing a URL, and Homebrew only clones the two Ruby files instead of the entire source repository.

When a `vX.Y.Z` tag is pushed, `.github/workflows/release.yml` generates both Ruby files with verified SHA256 checksums, uploads them as a workflow artifact, and pushes them to `hailong289/homebrew-devcove` using the `HOMEBREW_TAP_TOKEN` secret. If `HOMEBREW_TAP_TOKEN` is not set, the workflow skips the push without failing the release so you can upload the files from the artifact by hand.

## One-time setup

1. Create a public GitHub repository named **`hailong289/homebrew-devcove`** (initialize it with a README or leave it empty).
2. Create a Fine-grained Personal Access Token in GitHub (**Settings → Developer settings → Personal access tokens → Fine-grained tokens**):
   - **Repository access:** Only select repositories → `hailong289/homebrew-devcove`
   - **Repository permissions:** **Contents → Read and write**
3. Save that token as a repository secret named **`HOMEBREW_TAP_TOKEN`** in `hailong289/devcove` (**Settings → Secrets and variables → Actions → New repository secret**).
4. *(Optional)* If you use a different tap repository name, set a repository variable **`HOMEBREW_TAP_REPO`** (e.g. `hailong289/homebrew-tap`).

## End-user commands

```bash
brew tap hailong289/devcove
brew trust hailong289/devcove # Homebrew 6+
brew install devcove          # CLI
brew install --cask devcove   # Desktop App (macOS)
```
