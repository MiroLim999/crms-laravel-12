# syntax=docker/dockerfile:1
#
# The CRMS OCR service: the FastAPI app in ml/api that reads line crops with
# TrOCR. Laravel and the queue worker call it at http://ocr:8001 inside Docker;
# the browser reaches it at http://127.0.0.1:8001 to upload models.
#
# The model weights are not in the image (2.6 GB): docker-compose.yml shares
# ml/models from this computer, so models uploaded in the OCR workspace are kept.

FROM python:3.13-slim-bookworm

ENV PIP_NO_CACHE_DIR=1 \
    PIP_DISABLE_PIP_VERSION_CHECK=1 \
    PIP_DEFAULT_TIMEOUT=120 \
    PIP_RETRIES=10 \
    PYTHONUNBUFFERED=1

# torch 2.14, the version Kraken uses in the app image (2.6 had 23 known
# security advisories; pip-audit, 2026-11-29). Before switching, 200 real line
# crops were read with both and compared. A CPU build unless told otherwise:
# Docker cannot use an Apple GPU, and a Mac has no NVIDIA card.
# docker-compose.gpu.yml builds it with TORCH_BUILD=cu126 (CUDA 12.6), for
# computers with an NVIDIA card.
ARG TORCH_BUILD=cpu
ARG TORCH_VERSION=2.14.0
ARG TORCHVISION_VERSION=0.29.0
RUN pip install torch==${TORCH_VERSION} torchvision==${TORCHVISION_VERSION} \
    --index-url https://download.pytorch.org/whl/${TORCH_BUILD}

COPY docker/ocr/requirements.txt /tmp/requirements.txt
RUN pip install -r /tmp/requirements.txt

# The user the service runs as, never root. The same number as the app image's
# crms, so both can read the model folders shared with this computer.
ARG APP_UID=1000
RUN groupadd --gid ${APP_UID} crms \
    && useradd --uid ${APP_UID} --gid crms --create-home --shell /usr/sbin/nologin crms

# Same layout as the repository, so ml/api/main.py finds its neighbours
# (trocr_common.py, dataset_registry.py) and ml/models where it expects them.
# The code belongs to root and the service can only read it; it writes only
# into ml/models (shared with this computer) and the temporary folder.
WORKDIR /app
COPY ml/api ml/api
COPY ml/*.py ml/
RUN mkdir -p ml/models && chown crms:crms ml/models

ENV HOME=/home/crms
USER crms

EXPOSE 8001

# 0.0.0.0 inside the container so the other containers can reach it.
# docker-compose.yml still publishes it on 127.0.0.1 only, so on this
# computer it stays loopback-only, as serve.ps1 keeps it.
CMD ["python", "-m", "uvicorn", "ml.api.main:app", "--host", "0.0.0.0", "--port", "8001"]
