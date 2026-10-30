#!/usr/bin/env python3
"""Turns docker-compose.yml into the compose Coolify runs.

The repo's docker-compose.yml builds the image (`build:`), for local runs. On
Coolify the pipeline has already built it: every service with `build:` becomes
`image: <registry>:${IMAGE_TAG}`. Everything else (env, volumes, healthchecks)
stays as is, so there is one source of truth.

Usage: coolify-compose.py <image-without-tag> [docker-compose.yml]  -> stdout
"""
import sys

import yaml

image = sys.argv[1]
source = sys.argv[2] if len(sys.argv) > 2 else "docker-compose.yml"

with open(source, encoding="utf-8") as f:
    compose = yaml.safe_load(f)

for service in compose["services"].values():
    if service.pop("build", None) is not None:
        service["image"] = image + ":${IMAGE_TAG}"

yaml.safe_dump(compose, sys.stdout, sort_keys=False, allow_unicode=True, width=200)
