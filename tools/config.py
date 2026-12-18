#!/usr/bin/env python3
"""Shared path configuration for the Sims 4 extraction tools.

Resolution order for each setting:
  1. environment variable (SIMS4_DIR, SIMS4_TMP_DIR)
  2. config.json in the repository root (gitignored — keep machine-specific
     paths out of version control)
  3. fallback defaults

config.json format:
    {
      "SIMS4_DIR":   "/path/with/ClientFullBuild*.package files",
      "SIMS4_TMP_DIR": "/tmp/sims4-extract"
    }
"""
import json
import os
import sys

REPO_ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
CONFIG_FILE = os.path.join(REPO_ROOT, "config.json")

_cache = None


def _load():
    global _cache
    if _cache is not None:
        return _cache
    _cache = {}
    if os.path.exists(CONFIG_FILE):
        try:
            with open(CONFIG_FILE, "r", encoding="utf-8") as f:
                _cache = json.load(f)
        except (json.JSONDecodeError, OSError) as e:
            print(f"warning: ignoring {CONFIG_FILE}: {e}", file=sys.stderr)
    return _cache


def get(key, fallback=None):
    """Get a setting: env var (SIMS4_DIR / SIMS4_TMP_DIR) > config.json > fallback."""
    env = os.environ.get(key)
    if env:
        return env
    val = _load().get(key)
    if val:
        return val
    if fallback is not None:
        return fallback
    raise SystemExit(
        f"error: {key} is not set.\n"
        f"  Set the environment variable {key}, or create {CONFIG_FILE} with:\n"
        f'    {{"{key}": "/your/path/here"}}\n'
        f"  (see config.json.example)")


def sims4_dir():
    """Directory containing the Sims 4 .package files (and extracted_music/)."""
    return get("SIMS4_DIR")


def tmp_dir():
    """Scratch directory for intermediate files (stripped streams, demuxed layers)."""
    return get("SIMS4_TMP_DIR", fallback="/tmp/sims4-extract")