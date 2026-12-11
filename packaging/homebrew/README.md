# Homebrew Tap Setup for Devcove

`packaging/homebrew/generate.mjs` generates both:
- `Formula/devcove.rb` — the `devcove` CLI binary (macOS Apple Silicon, Linux x64/arm64)
- `Casks/devcove.rb` — the `Devcove.app` desktop installer (macOS Apple Silicon)

## One-time GitHub setup

1. Create a public GitHub repository named **`hailong289/homebrew-tap`** (or set repo variable `HOMEBREW_TAP_REPO` if using another name).
2. Create a Fine-Grained Personal Access Token with **Contents: Read and write** on `hailong289/homebrew-tap`.
3. Add it as a repository secret in `hailong289/multi-php-docker`:
   - Secret name: `HOMEBREW_TAP_TOKEN`

When a `vX.Y.Z` tag is pushed, `.github/workflows/release.yml` automatically generates both Ruby files with verified SHA256 checksums, uploads them as a workflow artifact, and commits them to `hailong289/homebrew-tap` whenever `HOMEBREW_TAP_TOKEN` is configured.

## End-user commands

```bash
brew tap hailong289/tap
brew install devcove          # CLI
brew install --cask devcove   # Desktop App (macOS)
```
