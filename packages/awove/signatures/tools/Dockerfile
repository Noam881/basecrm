FROM python:3.12-slim-bookworm@sha256:44cf1793efa7c7a476bb0f2cff81443f4a072c90c1cb127e2924933daa3e8c64

# Native packages stay on Debian's security-updated ABI. Record their actual versions in preflight.
RUN apt-get update && apt-get install -y --no-install-recommends libpangocairo-1.0-0 libfontconfig1 \
    && rm -rf /var/lib/apt/lists/*
WORKDIR /opt/base-signatures
COPY requirements.lock ./
RUN pip install --no-cache-dir --require-hashes -r requirements.lock
COPY pdf_worker.py ./
COPY fonts ./fonts
ENV LANG=C.UTF-8 LC_ALL=C.UTF-8
USER 65534:65534
ENTRYPOINT ["python", "/opt/base-signatures/pdf_worker.py"]
