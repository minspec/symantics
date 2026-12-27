# syntax=docker/dockerfile:1.7
ARG DEBIAN_IMAGE=docker.io/library/debian:trixie-slim@sha256:56244f212769b6f0f0209e2f23e62f3b5f4b3e5b3f856d72b9c79b5cc5b12345
ARG CUE_VERSION=v0.17.1
ARG CUE_SHA256=
ARG RATTLE_REV=3237c1496bb7566637d2bacf51c67d8c984d4e56
ARG ANTT_RUST_TOOLCHAIN=nightly-2026-08-15
ARG CARGO_BUILD_JOBS=2

FROM docker.io/library/rust:1.99-trixie AS antt-builder

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

ARG RATTLE_REV
ARG ANTT_RUST_TOOLCHAIN
ARG CARGO_BUILD_JOBS

RUN export DEBIAN_FRONTEND=noninteractive \
    && apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl git build-essential pkg-config \
    && rm -rf /var/lib/apt/lists/* \
    && rustup toolchain install "${ANTT_RUST_TOOLCHAIN}" --profile minimal

RUN git init /opt/rattle \
    && git -C /opt/rattle remote add origin https://github.com/anthropics/rattle.git \
    && git -C /opt/rattle fetch --depth=1 origin "${RATTLE_REV}" \
    && git -C /opt/rattle checkout --detach FETCH_HEAD \
    && test "$(git -C /opt/rattle rev-parse HEAD)" = "${RATTLE_REV}" \
    && cd /opt/rattle/antt \
    && CARGO_BUILD_JOBS="${CARGO_BUILD_JOBS}" CARGO_PROFILE_RELEASE_LTO=false \
        cargo "+${ANTT_RUST_TOOLCHAIN}" build --release -p antt -p antt-core \
    && install -m 0755 target/release/antt /usr/local/bin/antt \
    && install -m 0755 target/release/antt-core /usr/local/bin/antt-core \
    && cp -rL /opt/rattle/antt/lib /opt/antt-lib

FROM docker.io/library/debian:trixie-slim

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

ARG CUE_VERSION=v0.17.1
RUN export DEBIAN_FRONTEND=noninteractive \
    && apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl git python3 jq \
    && curl -fsSL "https://github.com/cue-lang/cue/releases/download/${CUE_VERSION}/cue_${CUE_VERSION}_linux_amd64.tar.gz" \
        | tar -xz -C /usr/local/bin cue \
    && chmod +x /usr/local/bin/cue \
    && rm -rf /var/lib/apt/lists/*

COPY --from=antt-builder /usr/local/bin/antt /usr/local/bin/antt
COPY --from=antt-builder /usr/local/bin/antt-core /usr/local/bin/antt-core
COPY --from=antt-builder /opt/antt-lib /opt/antt-lib

ENV ANTT_STDLIB=/opt/antt-lib
WORKDIR /workspace
CMD ["bash"]
