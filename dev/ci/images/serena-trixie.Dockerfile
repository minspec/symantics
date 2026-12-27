# syntax=docker/dockerfile:1.7
ARG PHP_TRIXIE_IMAGE=symantics-php-8.5:trixie
ARG UV_IMAGE=ghcr.io/astral-sh/uv:0.14.0@sha256:63f073253f2826c7776cfd6072c08003422c4ada0ed87c7edc734ad2358f2c7f
ARG SERENA_REV=b79e2a55f9d4072084977dd35bd07d31146d88b9

FROM ${UV_IMAGE} AS uv-bin
FROM ${PHP_TRIXIE_IMAGE}

SHELL ["/bin/bash", "-o", "pipefail", "-c"]

COPY --from=uv-bin /uv /usr/local/bin/uv

RUN export DEBIAN_FRONTEND=noninteractive \
    && apt-get update \
    && apt-get install -y --no-install-recommends python3-venv python3-dev \
    && rm -rf /var/lib/apt/lists/*

ARG SERENA_REV
RUN git init /opt/serena-src \
    && git -C /opt/serena-src remote add origin https://github.com/oraios/serena.git \
    && git -C /opt/serena-src fetch --depth=1 origin "${SERENA_REV}" \
    && git -C /opt/serena-src checkout --detach FETCH_HEAD \
    && test "$(git -C /opt/serena-src rev-parse HEAD)" = "${SERENA_REV}" \
    && uv --no-cache venv --python /usr/bin/python3 /opt/serena-env \
    && UV_PROJECT_ENVIRONMENT=/opt/serena-env UV_PYTHON_DOWNLOADS=never \
        uv --no-cache sync --project /opt/serena-src --python /usr/bin/python3 --locked --no-dev --no-editable \
    && ln -s /opt/serena-env/bin/serena /usr/local/bin/serena

ENV PATH="/opt/serena-env/bin:${PATH}"
WORKDIR /workspace
CMD ["bash"]
