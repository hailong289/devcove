# MinIO discontinued public images on Docker Hub and Quay; use Chainguard's multi-arch build.
# Keep root user so existing root-owned `minio-data` volumes stay writable without chown.
FROM cgr.dev/chainguard/minio:latest
USER 0
