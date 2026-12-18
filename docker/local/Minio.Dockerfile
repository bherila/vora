# Base images are pinned by digest, so this file names its whole input. CI
# caches the built image under a hash of this file (real-media-staging.yml).
FROM golang:1.24-bookworm@sha256:1a6d4452c65dea36aac2e2d606b01b4a029ec90cc1ae53890540ce6173ea77ac AS build
WORKDIR /source
# Build pinned upstream source instead of relying on the availability of a
# historical prebuilt image. This is disposable local infrastructure.
RUN git init && git remote add origin https://github.com/minio/minio.git \
    && git fetch --depth 1 origin 01ce918d8279a20e4706b96a64396146894adee4 \
    && git checkout --detach FETCH_HEAD
RUN CGO_ENABLED=0 GOMAXPROCS=2 go build -p 2 -trimpath -o /out/minio .

FROM debian:bookworm-slim@sha256:e67eeead736ff7bbe258ef088bff683635c561b1fcfefad0806c1df4ab49ce0e
COPY --from=build /out/minio /usr/local/bin/minio
COPY --from=build /etc/ssl/certs/ca-certificates.crt /etc/ssl/certs/
ENTRYPOINT ["minio"]
