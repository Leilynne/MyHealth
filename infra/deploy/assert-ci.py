#!/usr/bin/env python3
"""Require a successful latest main-commit CI gate; never print credentials."""
import json
import os
from pathlib import Path
import re
import sys
from urllib.request import Request, urlopen

CONTEXT = "MyHealth CI / CI · Required checks (push)"


def latest_gate(statuses):
    """Forgejo lists newest first; a pending retry supersedes an older success."""
    return next((item["status"] for item in statuses if item["context"] == CONTEXT), None)


def require_ci(sha):
    if not re.fullmatch(r"[0-9a-f]{40}", sha):
        raise ValueError("Expected a full lowercase commit SHA")
    deploy_dir = Path(os.environ.get("MYHEALTH_DEPLOY_DIR", Path.home() / "myhealth-deploy"))
    token = (deploy_dir / "read-token").read_text().strip()
    server = os.environ.get("MYHEALTH_FORGEJO_URL") or (deploy_dir / "forgejo-url").read_text().strip()
    base = server.rstrip("/") + "/api/v1/repos/Leilynne/MyHealth"
    page = 1
    while True:
        request = Request(f"{base}/commits/{sha}/statuses?limit=50&page={page}")
        request.add_header("Authorization", "token " + token)
        with urlopen(request, timeout=30) as response:
            statuses = json.load(response)
        state = latest_gate(statuses)
        if state is not None:
            if state != "success":
                raise RuntimeError(f"Exact commit CI gate is {state}; deployment refused")
            return
        if len(statuses) < 50:
            raise RuntimeError("Exact commit has no successful main-push CI gate; deployment refused")
        page += 1


if __name__ == "__main__":
    try:
        require_ci(sys.argv[1])
    except Exception as error:
        raise SystemExit(f"CI verification failed: {error}") from None
