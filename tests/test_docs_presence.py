"""
Charter presence tests for public docs (humans + Grok Bot).

Small pytest smoke so a required guide cannot disappear silently.
Runnable via:
  pytest tests/test_docs_presence.py -v
"""

from __future__ import annotations

import re
from pathlib import Path

import pytest

ROOT = Path(__file__).resolve().parents[1]
DOCS = ROOT / "docs"

# New operator/agent guides this charter added (SPEC “required new guides”).

# Phase 0 inventory: built-in ap-cli --help command groups.

PRIVATE_MARKERS = (
    "roland",
    "stallboy",
    "mail.0shits.com",
    "0shits.com",
    "keepass",
    "stalwart",
    "jarvis",
    "blindvault",
    "mensbs",
    "agorapress_addons",
)

# RFC 2606 examples, loopback, already-public product site, public references.
PUBLIC_SAFE_HOSTS = {
    "localhost",
    "127.0.0.1",
    "example.com",
    "example.net",
    "example.org",
    "smtp.example.com",
    "your-domain.example",
    "agorapress.extrovertednerd.com",
    "github.com",
    "docs.docker.com",
    "www.gnu.org",
    "gnu.org",
    "keepachangelog.com",
    "semver.org",
}

PUBLIC_SAFE_VAR_WWW = {"agorapress", "html", "site"}
# Other-product names. Allowed only in docs/bot_handbook.md as "not in core".
OTHER_PRODUCT_MARKERS = ("haultn", "themis", "logos")
URL_HOST = re.compile(r"https?://([a-zA-Z0-9.-]+)", re.IGNORECASE)
MAILBOX = re.compile(r"[A-Z0-9._%+\-]+@([A-Z0-9.\-]+\.[A-Z]{2,})", re.IGNORECASE)
ORG_HOST = re.compile(r"[a-z0-9.-]*extrovertednerd\.com", re.IGNORECASE)
PRIVATE_FS_PATH = re.compile(r"(?<![A-Za-z0-9])/(?:home|root|srv|opt|etc)/[^\s`'\" )\]]+")
VAR_WWW = re.compile(r"/var/www/([A-Za-z0-9._-]*)")

@pytest.fixture(scope="module")
def docs_root() -> Path:
    assert DOCS.is_dir(), "Missing docs/ directory"
    return DOCS

def test_bot_handbook_states_public_safe_rule_and_do_not_invent_surfaces(
    docs_root: Path,
) -> None:
    path = docs_root / "bot_handbook.md"
    assert path.is_file(), "Missing docs/bot_handbook.md"
    text = path.read_text(encoding="utf-8")
    lower = text.lower()
    assert (
        "public-safe" in lower
        or "this repository is **public**" in lower
        or "this repository is public" in lower
    ), "docs/bot_handbook.md should state the public-safe / public-repository rule"
    assert (
        "do not invent surfaces" in lower or "do **not invent** surfaces" in lower
    ), "docs/bot_handbook.md should say do not invent surfaces"
    assert "never write" in lower
    assert "not in core" in lower
    for heading in (
        r"(?im)^##\s+How to use these docs\s*$",
        r"(?im)^##\s+Public-safe rule\s*$",
        r"(?im)^##\s+Do not invent surfaces\s*$",
        r"(?im)^##\s+When to say \*\*not in core\*\*\s*$",
        r"(?im)^##\s+Diagnose from generic symptoms\s*$",
        r"(?im)^##\s+File a Heph bug\s*$",
        r"(?im)^##\s+Close the customer loop\s*$",
    ):
        assert re.search(heading, text), f"bot_handbook.md missing heading: {heading}"
    assert "readme.md" in lower
    assert "troubleshooting.md" in lower
    assert "registry name **agorapress**" in lower
    assert "agent_api.md" in lower
    assert "do not duplicate" in lower
    assert "job id" in lower
    assert "haultn" in lower
    assert "gutenberg" in lower
    assert "ap_telemetry" in lower
    for banned in PRIVATE_MARKERS:
        assert banned not in lower, (
            f"docs/bot_handbook.md must not contain private marker: {banned}"
        )

def _docs_markdown_names(docs_root: Path) -> list[str]:
    return sorted(path.name for path in docs_root.glob("*.md"))

@pytest.mark.parametrize("name", _docs_markdown_names(DOCS) if DOCS.is_dir() else [])
def test_docs_file_contains_no_private_markers(docs_root: Path, name: str) -> None:
    text = (docs_root / name).read_text(encoding="utf-8").lower()
    for banned in PRIVATE_MARKERS:
        assert banned not in text, (
            f"docs/{name} must not contain private marker: {banned}"
        )

@pytest.mark.parametrize(
    "relative",
    ("README.md", "CHANGELOG.md", "CHANGELOG-archive.md", "ap-config-sample.php"),
)
def test_public_product_file_contains_no_private_markers(relative: str) -> None:
    path = ROOT / relative
    assert path.is_file(), f"Missing public file: {relative}"
    text = path.read_text(encoding="utf-8").lower()
    for banned in PRIVATE_MARKERS:
        assert banned not in text, (
            f"{relative} must not contain private marker: {banned}"
        )

def _public_safe_landing_files() -> list[str]:
    names = [f"docs/{path.name}" for path in sorted(DOCS.glob("*.md"))] if DOCS.is_dir() else []
    names.extend(
        [
            "README.md",
            "CHANGELOG.md",
            "CHANGELOG-archive.md",
            "ap-config-sample.php",
            "composer.json",
            "ap-content/themes/agora/style.css",
        ]
    )
    return names

def _is_allowed_public_host(host: str) -> bool:
    if host in PUBLIC_SAFE_HOSTS:
        return True
    for suffix in (".example.com", ".example.net", ".example.org"):
        if host.endswith(suffix) and len(host) > len(suffix):
            return True
    return bool(re.fullmatch(r"(?:[a-z0-9-]+\.)+example", host))

def _is_allowed_example_mailbox_domain(domain: str) -> bool:
    domain = domain.lower()
    for root in ("example.com", "example.net", "example.org"):
        if domain == root or domain.endswith("." + root):
            return True
    return False

def _assert_document_is_public_safe(relative: str, text: str) -> None:
    lower = text.lower()
    for banned in PRIVATE_MARKERS:
        assert banned not in lower, f"{relative} must not contain private marker: {banned}"
    if relative != "docs/bot_handbook.md":
        for banned in OTHER_PRODUCT_MARKERS:
            assert banned not in lower, (
                f"{relative} must not name other-product {banned} (not in core)"
            )
    for hit in ORG_HOST.findall(text):
        assert hit.lower() == "agorapress.extrovertednerd.com", (
            f"{relative} may name only the public product host, not fleet inventory ({hit})"
        )
    for domain in MAILBOX.findall(text):
        assert _is_allowed_example_mailbox_domain(domain), (
            f"{relative} mailbox must be @example.com (or .net/.org), got @{domain}"
        )
    for host in URL_HOST.findall(text):
        host = host.lower()
        if not host or "…" in host or "..." in host:
            continue
        assert _is_allowed_public_host(host), f"{relative} must not name private host {host}"
    private_paths = PRIVATE_FS_PATH.findall(text)
    assert private_paths == [], f"{relative} must not document private host paths: {private_paths}"
    for leaf in VAR_WWW.findall(text):
        assert leaf in PUBLIC_SAFE_VAR_WWW, (
            f"{relative} /var/www/{leaf} is not a shipped generic example"
        )

@pytest.mark.parametrize("relative", _public_safe_landing_files())
def test_public_landing_file_stays_public_safe(relative: str) -> None:
    """SPEC: no private hosts, persona mailboxes, or live fleet inventory."""
    path = ROOT / relative
    assert path.is_file(), f"Missing public file: {relative}"
    _assert_document_is_public_safe(relative, path.read_text(encoding="utf-8"))

_SHIPPED_SOURCE_ROOTS = (
    "ap-includes",
    "ap-admin",
    "install",
    "bin",
    "ap-content/themes",
)
_SHIPPED_SOURCE_FILES = (
    "ap-cli",
    "index.php",
    "ap-config-sample.php",
    "composer.json",
    "docker-compose.yml",
    "docker/nginx.conf.example",
    "docker/apache-vhost.conf",
)
_SHIPPED_SOURCE_SUFFIXES = {".php", ".css", ".js"}

def _iter_shipped_product_text_files() -> list[Path]:
    files: list[Path] = []
    for rel in _SHIPPED_SOURCE_ROOTS:
        root = ROOT / rel
        if not root.is_dir():
            continue
        for path in root.rglob("*"):
            if path.is_file() and path.suffix.lower() in _SHIPPED_SOURCE_SUFFIXES:
                files.append(path)
    for rel in _SHIPPED_SOURCE_FILES:
        path = ROOT / rel
        if path.is_file():
            files.append(path)
    # Unique, stable order.
    seen: set[str] = set()
    out: list[Path] = []
    for path in files:
        key = str(path)
        if key in seen:
            continue
        seen.add(key)
        out.append(path)
    return out

def _is_allowed_shipped_mailbox_domain(domain: str) -> bool:
    domain = domain.lower()
    if domain.endswith((".example", ".test", ".invalid", ".localhost")):
        return True
    return _is_allowed_example_mailbox_domain(domain)

def test_shipped_product_files_stay_public_safe() -> None:
    """INSTRUCTIONS: no private hosts, persona mailboxes, or fleet in shipped comments."""
    files = _iter_shipped_product_text_files()
    assert files, "expected shipped product source files"
    for path in files:
        relative = path.relative_to(ROOT).as_posix()
        text = path.read_text(encoding="utf-8")
        lower = text.lower()
        for banned in PRIVATE_MARKERS:
            assert banned not in lower, (
                f"{relative} must not contain private marker: {banned}"
            )
        for hit in ORG_HOST.findall(text):
            assert hit.lower() == "agorapress.extrovertednerd.com", (
                f"{relative} may name only the public product host, not fleet inventory ({hit})"
            )
        for domain in MAILBOX.findall(text):
            assert _is_allowed_shipped_mailbox_domain(domain), (
                f"{relative} mailbox must be a generic example, got @{domain}"
            )

CHARTER_PUBLIC_SAFE_GUIDES = (
    "admin.md",
    "themes.md",
    "editor.md",
    "forums.md",
    "troubleshooting.md",
    "features_and_functions.md",
)

CHARTER_PUBLIC_SAFE_SECTIONS = (
    ("forums.md", "Last Post"),
    ("forums.md", "Moderation"),
    ("admin.md", "Topics (move and merge)"),
    ("troubleshooting.md", "Last Post points at a deleted topic"),
    ("troubleshooting.md", "Cannot move a topic"),
    ("features_and_functions.md", "Forum moderation"),
)

def _markdown_h2_section(text: str, heading: str) -> str:
    match = re.search(rf"(?im)^##\s+{re.escape(heading)}\s*$", text)
    assert match, f"Missing ## {heading}"
    rest = text[match.end() :]
    nxt = re.search(r"(?im)^##\s+", rest)
    if nxt:
        return text[match.start() : match.end() + nxt.start()]
    return text[match.start() :]

@pytest.mark.parametrize("name", CHARTER_PUBLIC_SAFE_GUIDES)
def test_charter_guide_states_public_safe_rule(docs_root: Path, name: str) -> None:
    """Phase 6 guides restate: no private hosts, persona mailboxes, or fleet inventory."""
    text = (docs_root / name).read_text(encoding="utf-8")
    _assert_document_is_public_safe(f"docs/{name}", text)
    lower = text.lower()
    assert "private host" in lower, f"docs/{name} should forbid private hosts"
    assert "persona mailbox" in lower, f"docs/{name} should forbid persona mailboxes"
    assert "fleet inventory" in lower, f"docs/{name} should forbid live fleet inventory"
    assert "example.com" in text, f"docs/{name} should use generic example.com"

@pytest.mark.parametrize("name,heading", CHARTER_PUBLIC_SAFE_SECTIONS)
def test_charter_section_states_public_safe_rule(
    docs_root: Path, name: str, heading: str
) -> None:
    """Last Post / move / merge / split / report sections restate public-safe in-section."""
    text = (docs_root / name).read_text(encoding="utf-8")
    section = _markdown_h2_section(text, heading)
    _assert_document_is_public_safe(f"docs/{name}#{heading}", section)
    lower = section.lower()
    assert "private host" in lower, f"docs/{name} ## {heading} should forbid private hosts"
    assert "persona mailbox" in lower, (
        f"docs/{name} ## {heading} should forbid persona mailboxes"
    )
    assert "fleet inventory" in lower, (
        f"docs/{name} ## {heading} should forbid live fleet inventory"
    )
    assert "example.com" in section, (
        f"docs/{name} ## {heading} should use generic example.com"
    )

def test_docs_index_and_handbook_state_fleet_and_persona_rule() -> None:
    for relative in ("docs/README.md", "docs/bot_handbook.md"):
        text = (ROOT / relative).read_text(encoding="utf-8")
        lower = text.lower()
        assert "persona" in lower, f"{relative} should mention persona mailboxes as forbidden"
        assert "inventory" in lower or "fleet" in lower, (
            f"{relative} should mention live-site / fleet inventory as forbidden"
        )
        assert "private host" in lower
        assert "example.com" in text
        assert "admin@example.com" in text

def test_public_safe_mail_examples_appear_in_operator_docs() -> None:
    for relative in (
        "docs/README.md",
        "docs/bot_handbook.md",
        "docs/admin.md",
        "docs/security.md",
        "docs/install.md",
        "docs/troubleshooting.md",
        "docs/cli.md",
        "docs/forums.md",
        "ap-config-sample.php",
    ):
        path = ROOT / relative
        assert path.is_file(), f"Missing {relative}"
        text = path.read_text(encoding="utf-8")
        assert "smtp.example.com" in text, (
            f"{relative} should use generic SMTP host smtp.example.com"
        )
        assert "noreply@example.com" in text, (
            f"{relative} should use generic from-address noreply@example.com"
        )

def test_spec_success_root_readme_has_no_private_markers() -> None:
    """SPEC: public landing doc names no private host, mailbox, or Addons skin."""
    readme = (ROOT / "README.md").read_text(encoding="utf-8").lower()
    for banned in PRIVATE_MARKERS:
        assert banned not in readme, f"README.md must not contain private marker: {banned}"
