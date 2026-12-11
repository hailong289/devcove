# Homebrew Tap Setup for Devcove

`packaging/homebrew/generate.mjs` generates both:
- `Formula/devcove.rb` — the `devcove` CLI binary (macOS Apple Silicon, Linux x64/arm64)
- `Casks/devcove.rb` — the `Devcove.app` desktop installer (macOS Apple Silicon)

## How the tap works

This repository doubles as the Homebrew tap: Homebrew reads `Formula/devcove.rb` and `Casks/devcove.rb` from its root. No separate tap repository or token is needed.

When a `vX.Y.Z` tag is pushed, `.github/workflows/release.yml` generates both Ruby files with verified SHA256 checksums, uploads them as a workflow artifact, and commits them to the default branch using `GITHUB_TOKEN`. If the default branch is protected against pushes from GitHub Actions, that commit fails; allow the `github-actions[bot]` push or commit the files from the artifact by hand.

## End-user commands

```bash
brew tap hailong289/devcove https://github.com/hailong289/multi-php-docker
brew install devcove          # CLI
brew install --cask devcove   # Desktop App (macOS)
```
